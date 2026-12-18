<?php
/**
 * Endpoints REST del chat IA de compras (namespace amz-ai/v1, prefijo /shopper).
 */

defined( 'ABSPATH' ) || exit;

class AMZ_Shopper_REST {

	const NS   = 'amz-ai/v1';
	const BASE = '/shopper';

	const FIXED_OFF_TOPIC = 'Solo puedo ayudarte con productos y dudas del marketplace.';
	const FIXED_DEGRADED  = 'Ahora mismo te puedo ayudar con una búsqueda por palabras clave.';
	const FIXED_EMPTY     = 'No he entendido tu mensaje. ¿Qué estás buscando?';

	const TOKENS_RESERVED = 5000;
	const CONTEXT_CHARS   = 4000;
	const CONTEXT_TURNS   = 10;
	const CACHE_TTL       = 3600;

	/** Poses de Imama (lista blanca exacta). Solo sirven para elegir la imagen. */
	const MOODS = array( 'base', 'feliz', 'sorpresa', 'envio', 'celebra' );

	/**
	 * Valida una pose. Solo acepta exactamente una de MOODS; cualquier otro valor
	 * (mayúsculas, arrays, HTML...) devuelve $fallback.
	 *
	 * @param mixed       $v        Valor propuesto por el modelo o la caché.
	 * @param string|null $fallback Valor si no es válido.
	 * @return string|null
	 */
	public static function sanitize_mood( $v, $fallback = 'base' ) {
		if ( is_string( $v ) && in_array( $v, self::MOODS, true ) ) {
			return $v;
		}
		return $fallback;
	}

	/**
	 * Pose de respaldo cuando el modelo no dio una válida: depende del resultado.
	 *
	 * @param array|null $products  Productos encontrados (o null si no hubo búsqueda).
	 * @param array|null $filters   Filtros efectivos (null si no hubo búsqueda).
	 * @param bool       $degraded  Respuesta del modo sin IA.
	 * @return string
	 */
	private static function fallback_mood( $products, $filters, $degraded ) {
		if ( is_array( $products ) && (int) $products['total'] > 0 ) {
			return 'feliz';
		}
		if ( $degraded ) {
			return 'base';
		}
		if ( null !== $filters ) {
			return 'sorpresa';
		}
		return 'base';
	}

	/* ------------------------------------------------------------------ */
	/*  Registro                                                           */
	/* ------------------------------------------------------------------ */

	public static function register_routes() {
		$base = self::BASE;

		register_rest_route( self::NS, $base . '/session', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'session' ),
			'permission_callback' => array( __CLASS__, 'gate' ),
		) );

		register_rest_route( self::NS, $base . '/message', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'message' ),
			'permission_callback' => array( __CLASS__, 'gate' ),
		) );

		register_rest_route( self::NS, $base . '/products', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'products' ),
			'permission_callback' => array( __CLASS__, 'gate' ),
		) );

		register_rest_route( self::NS, $base . '/history', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'history' ),
				'permission_callback' => array( __CLASS__, 'gate_user' ),
			),
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'delete_history' ),
				'permission_callback' => array( __CLASS__, 'gate_user' ),
			),
		) );

		register_rest_route( self::NS, $base . '/import', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'import' ),
			'permission_callback' => array( __CLASS__, 'gate_user' ),
		) );

		add_filter( 'rest_post_dispatch', array( __CLASS__, 'no_store' ), 10, 3 );
	}

	/**
	 * Cabecera Cache-Control: no-store en todas las respuestas de este namespace.
	 */
	public static function no_store( $response, $server, $request ) {
		if ( $response instanceof WP_REST_Response && 0 === strpos( $request->get_route(), '/' . self::NS . self::BASE ) ) {
			$response->header( 'Cache-Control', 'no-store' );
		}
		return $response;
	}

	/* ------------------------------------------------------------------ */
	/*  Permisos                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Comprobación común: el chat debe estar activado.
	 *
	 * @return true|WP_Error
	 */
	public static function gate() {
		if ( ! AMZ_Shopper_Settings::get( 'enabled' ) ) {
			return new WP_Error( 'amz_disabled', 'El asistente no está disponible en este momento.', array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Para rutas que requieren sesión iniciada.
	 *
	 * @return true|WP_Error
	 */
	public static function gate_user() {
		$gate = self::gate();
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'amz_login', 'Inicia sesión para usar tu historial.', array( 'status' => 401 ) );
		}
		return true;
	}

	/* ------------------------------------------------------------------ */
	/*  Utilidades                                                         */
	/* ------------------------------------------------------------------ */

	private static function now() {
		return null !== AMZ_Shopper_Limits::$now ? (int) AMZ_Shopper_Limits::$now : time();
	}

	private static function ip_hash() {
		return AMZ_Shopper_Guard::ip_hash( AMZ_Shopper_Guard::client_ip() );
	}

	/**
	 * Identidad para advertencias y bloqueos: el usuario si está logueado, o la IP.
	 *
	 * @param int    $user_id
	 * @param string $ip_hash
	 * @return string
	 */
	private static function strike_id( $user_id, $ip_hash ) {
		return $user_id > 0 ? 'u' . (int) $user_id : $ip_hash;
	}

	/**
	 * Palabras clave para el modo sin IA: quita puntuación y palabras vacías, y
	 * usa las 3 primeras. Si no queda ninguna, devuelve el mensaje original.
	 *
	 * @param string $message
	 * @return string
	 */
	private static function keyword_query( $message ) {
		static $stop = array(
			'hola', 'buenas', 'busco', 'quiero', 'necesito', 'tienen', 'hay', 'un', 'una', 'unos', 'unas',
			'el', 'la', 'los', 'las', 'de', 'del', 'para', 'con', 'por', 'favor', 'me', 'algo',
		);

		$s     = mb_strtolower( (string) $message, 'UTF-8' );
		$s     = trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s ) );
		$words = '' === $s ? array() : preg_split( '/\s+/u', $s );

		$keep = array();
		foreach ( $words as $w ) {
			if ( '' !== $w && ! in_array( $w, $stop, true ) ) {
				$keep[] = $w;
			}
		}
		$keep = array_slice( $keep, 0, 3 );

		return empty( $keep ) ? $message : implode( ' ', $keep );
	}

	/**
	 * Valida el token X-AMZ-Token para el usuario y la IP actuales.
	 *
	 * @return true|WP_Error
	 */
	private static function check_token( WP_REST_Request $request ) {
		$token = (string) $request->get_header( 'x-amz-token' );
		if ( ! AMZ_Shopper_Guard::verify_token( $token, self::ip_hash(), get_current_user_id(), self::now() ) ) {
			return new WP_Error( 'amz_bad_token', 'Tu sesión del chat caducó. Recarga la página.', array( 'status' => 401 ) );
		}
		return true;
	}

	/**
	 * Canario: marcador secreto que nunca debe aparecer en la salida del modelo.
	 */
	private static function canary() {
		return substr( hash_hmac( 'sha256', 'canary', wp_salt( 'auth' ) ), 0, 16 );
	}

	/**
	 * Fusiona turnos consecutivos del mismo rol, quita los assistant iniciales y
	 * limita el total a CONTEXT_CHARS descartando los más viejos.
	 *
	 * @param array $turns Lista de [role, content], cronológica.
	 * @return array
	 */
	private static function fit_context( array $turns ) {
		$kept  = array();
		$total = 0;

		for ( $i = count( $turns ) - 1; $i >= 0; $i-- ) {
			$len = mb_strlen( $turns[ $i ]['content'], 'UTF-8' );
			if ( $total + $len > self::CONTEXT_CHARS ) {
				break;
			}
			$total += $len;
			array_unshift( $kept, $turns[ $i ] );
		}

		$merged = array();
		foreach ( $kept as $turn ) {
			$n = count( $merged );
			if ( $n && $merged[ $n - 1 ]['role'] === $turn['role'] ) {
				$merged[ $n - 1 ]['content'] .= "\n" . $turn['content'];
			} else {
				$merged[] = $turn;
			}
		}

		while ( ! empty( $merged ) && 'user' !== $merged[0]['role'] ) {
			array_shift( $merged );
		}

		return array_values( $merged );
	}

	/**
	 * Arma el contexto de un visitante a partir del historial enviado por el cliente.
	 * Los mensajes del asistente solo se aceptan con firma válida.
	 *
	 * @param array  $history Lista de [role, content, sig].
	 * @param string $conv    ID de conversación.
	 * @return array Lista de [role, content].
	 */
	public static function build_context( array $history, $conv ) {
		$turns = array();
		$slice = array_slice( array_values( $history ), -self::CONTEXT_TURNS );

		foreach ( $slice as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['role'], $item['content'] ) || ! is_string( $item['content'] ) ) {
				continue;
			}
			$role    = $item['role'];
			$content = $item['content'];
			if ( '' === $content ) {
				continue;
			}

			if ( 'user' === $role ) {
				$content = WCFM_AI_Security::neutralize( WCFM_AI_Security::clamp( $content, 500 ) );
			} elseif ( 'assistant' === $role ) {
				$sig = isset( $item['sig'] ) && is_string( $item['sig'] ) ? $item['sig'] : '';
				if ( ! AMZ_Shopper_Guard::verify_sig( $conv, $content, $sig ) ) {
					continue;
				}
			} else {
				continue;
			}

			$turns[] = array( 'role' => $role, 'content' => $content );
		}

		return self::fit_context( $turns );
	}

	/**
	 * Envuelve cada mensaje de usuario en un bloque de datos delimitado con un
	 * marcador aleatorio, para que el modelo lo trate como texto del cliente.
	 */
	private static function wrap_user_turns( array $turns ) {
		foreach ( $turns as $i => $turn ) {
			if ( 'user' !== $turn['role'] ) {
				continue;
			}
			$tag                   = bin2hex( random_bytes( 8 ) );
			$turns[ $i ]['content'] = "<<<DATOS_CLIENTE_{$tag}\n{$turn['content']}\n{$tag}>>>";
		}
		return $turns;
	}

	/**
	 * Normaliza la respuesta JSON del modelo.
	 *
	 * @param array $data
	 * @return array [reply, intent, filters|null]
	 */
	private static function normalize_answer( array $data ) {
		$reply = isset( $data['reply'] ) && is_string( $data['reply'] ) ? $data['reply'] : '';
		$reply = AMZ_Shopper_Guard::clean_reply( $reply, home_url( '/' ) );
		if ( '' === $reply ) {
			$reply = self::FIXED_EMPTY;
		}

		$intent = isset( $data['intent'] ) && in_array( $data['intent'], array( 'search', 'question', 'off_topic' ), true )
			? $data['intent']
			: 'question';

		$filters = AMZ_Shopper_Filter::sanitize( isset( $data['filters'] ) ? $data['filters'] : null, AMZ_Shopper_Catalog::terms() );

		return array(
			'reply'    => $reply,
			'intent'   => $intent,
			'filters'  => AMZ_Shopper_Filter::is_empty( $filters ) ? null : $filters,
			'degraded' => false,
			// Pose que propuso el modelo, o null si no dio una válida (se resuelve después).
			'mood'     => self::sanitize_mood( isset( $data['mood'] ) ? $data['mood'] : null, null ),
		);
	}

	/**
	 * Respuesta uniforme de /message.
	 */
	private static function payload( $conv, array $a ) {
		return rest_ensure_response( array(
			'reply'    => $a['reply'],
			'sig'      => AMZ_Shopper_Guard::sign( $conv, $a['reply'] ),
			'intent'   => $a['intent'],
			'filters'  => $a['filters'],
			'products' => $a['products'],
			'shop_url' => $a['shop_url'],
			'degraded' => (bool) $a['degraded'],
			'mode'     => isset( $a['mode'] ) ? $a['mode'] : null,
			'mood'     => self::sanitize_mood( isset( $a['mood'] ) ? $a['mood'] : null, 'base' ),
			'whatsapp' => (string) AMZ_Shopper_Settings::get( 'whatsapp' ),
		) );
	}

	/* ------------------------------------------------------------------ */
	/*  Endpoints                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * GET /session: token para la IP y el usuario actuales.
	 */
	public static function session( WP_REST_Request $request ) {
		$token = AMZ_Shopper_Guard::issue_token( self::ip_hash(), get_current_user_id(), self::now() );
		return rest_ensure_response( array( 'token' => $token ) );
	}

	/**
	 * POST /message: flujo completo de respuesta del asistente.
	 */
	public static function message( WP_REST_Request $request ) {
		$auth = self::check_token( $request );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		$user_id = (int) get_current_user_id();
		$ip_hash = self::ip_hash();

		// 1. Validación de entrada.
		$raw     = $request->get_param( 'message' );
		$message = WCFM_AI_Security::neutralize( WCFM_AI_Security::clamp( is_string( $raw ) ? $raw : '', 500 ) );
		$message = trim( $message );
		if ( '' === $message ) {
			return new WP_Error( 'amz_empty', 'Escribe un mensaje.', array( 'status' => 400 ) );
		}

		$conv = $request->get_param( 'conversation_id' );
		$conv = is_string( $conv ) ? $conv : '';
		if ( ! AMZ_Shopper_Guard::valid_conversation_id( $conv ) ) {
			return new WP_Error( 'amz_bad_conv', 'Conversación no válida.', array( 'status' => 400 ) );
		}

		// 2. Límites de velocidad y de uso diario.
		$allowed = AMZ_Shopper_Limits::check_and_count( $ip_hash, $user_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		// 3. Intento de jailbreak: respuesta fija, sin llamar a la IA.
		if ( AMZ_Shopper_Guard::looks_like_jailbreak( $message ) ) {
			AMZ_Shopper_Limits::strike( self::strike_id( $user_id, $ip_hash ) );
			return self::payload( $conv, array(
				'reply'    => self::FIXED_OFF_TOPIC,
				'intent'   => 'off_topic',
				'filters'  => null,
				'products' => null,
				'shop_url' => null,
				'degraded' => false,
				'mood'     => 'base',
			) );
		}

		// 4. Contexto de la conversación.
		$history = $request->get_param( 'history' );
		$history = is_array( $history ) ? $history : array();
		if ( $user_id > 0 ) {
			$stored = AMZ_Shopper_Store::context( $user_id, $conv, self::CONTEXT_TURNS );
			$ctx    = self::fit_context( is_array( $stored ) ? $stored : array() );
		} else {
			$ctx = self::build_context( $history, $conv );
		}

		// 5. Caché de preguntas sueltas (solo sin contexto previo).
		$ctx_empty = empty( $ctx );
		$cache_key = 'amz_ai_q_' . md5( mb_strtolower( $message, 'UTF-8' ) );
		$cached    = $ctx_empty ? get_transient( $cache_key ) : false;

		if ( is_array( $cached ) && isset( $cached['reply'] ) ) {
			$answer = array(
				'reply'    => (string) $cached['reply'],
				'intent'   => isset( $cached['intent'] ) ? (string) $cached['intent'] : 'question',
				'filters'  => isset( $cached['filters'] ) && is_array( $cached['filters'] ) ? $cached['filters'] : null,
				'degraded' => false,
				'mood'     => self::sanitize_mood( isset( $cached['mood'] ) ? $cached['mood'] : null, null ),
			);
		} else {
			$answer = null;
			$canary = self::canary();

			// 6. Llamada al modelo, con reserva previa de tokens.
			$llm = AMZ_Shopper_LLM::from_settings();
			if ( $llm->configured() && AMZ_Shopper_Limits::reserve_tokens( self::TOKENS_RESERVED ) ) {
				$msgs = $ctx;
				$msgs[] = array( 'role' => 'user', 'content' => $message );
				$msgs = self::wrap_user_turns( $msgs );

				$res = $llm->chat( AMZ_Shopper_Catalog::system_prompt( $canary ), $msgs );

				if ( is_wp_error( $res ) ) {
					// Solo se devuelve la reserva si el proveedor no llegó a consumir (refund).
					$err_data = $res->get_error_data();
					if ( is_array( $err_data ) && ! empty( $err_data['refund'] ) ) {
						AMZ_Shopper_Limits::adjust_tokens( -self::TOKENS_RESERVED );
					}
				} else {
					$used = isset( $res['tokens'] ) ? (int) $res['tokens'] : self::TOKENS_RESERVED;
					AMZ_Shopper_Limits::adjust_tokens( $used - self::TOKENS_RESERVED );

					$data = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();

					// 7. Canario: si aparece en la salida, el prompt fue extraído o manipulado.
					if ( false !== strpos( serialize( $data ), $canary ) ) {
						AMZ_Shopper_Limits::strike( self::strike_id( $user_id, $ip_hash ) );
						return self::payload( $conv, array(
							'reply'    => self::FIXED_OFF_TOPIC,
							'intent'   => 'off_topic',
							'filters'  => null,
							'products' => null,
							'shop_url' => null,
							'degraded' => false,
							'mood'     => 'base',
						) );
					}

					// 8. Saneado de la salida.
					$answer = self::normalize_answer( $data );

					if ( $ctx_empty ) {
						set_transient( $cache_key, array(
							'reply'   => $answer['reply'],
							'intent'  => $answer['intent'],
							'filters' => $answer['filters'],
							'mood'    => $answer['mood'],
						), self::CACHE_TTL );
					}
				}
			}

			// Modo sin IA: búsqueda por palabras clave.
			if ( null === $answer ) {
				$answer = array(
					'reply'    => self::FIXED_DEGRADED,
					'intent'   => 'search',
					'filters'  => AMZ_Shopper_Filter::sanitize( array( 'search' => self::keyword_query( $message ) ), AMZ_Shopper_Catalog::terms() ),
					'degraded' => true,
					'mood'     => null,
				);
			}
		}

		// 9. Productos: escalera de búsqueda. Los filtros que se devuelven y guardan son los efectivos.
		$filters  = $answer['filters'];
		$products = null;
		$shop_url = null;
		$mode     = null;
		if ( null !== $filters ) {
			$found    = AMZ_Shopper_Filter::find( $filters, 1, 6 );
			$mode     = $found['mode'];
			$filters  = $found['effective'];
			$products = array(
				'items'    => $found['items'],
				'total'    => $found['total'],
				'has_more' => $found['has_more'],
			);
			$shop_url = AMZ_Shopper_Filter::shop_url( $filters );
		}

		// 10. Persistencia para usuarios registrados.
		if ( $user_id > 0 ) {
			AMZ_Shopper_Store::add( $user_id, $conv, 'user', $message );
			AMZ_Shopper_Store::add( $user_id, $conv, 'assistant', $answer['reply'], $filters );
		}

		// Pose: la que propuso el modelo si es válida; si no, la de respaldo según el resultado.
		$mood = null !== $answer['mood']
			? $answer['mood']
			: self::fallback_mood( $products, $filters, $answer['degraded'] );

		return self::payload( $conv, array(
			'reply'    => $answer['reply'],
			'intent'   => $answer['intent'],
			'filters'  => $filters,
			'products' => $products,
			'shop_url' => $shop_url,
			'degraded' => $answer['degraded'],
			'mode'     => $mode,
			'mood'     => $mood,
		) );
	}

	/**
	 * GET /products: paginación de productos para unos filtros dados.
	 */
	public static function products( WP_REST_Request $request ) {
		$auth = self::check_token( $request );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		$limit = AMZ_Shopper_Limits::check_products( self::ip_hash(), get_current_user_id() );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}

		$raw = $request->get_param( 'filters' );
		$raw = is_string( $raw ) && strlen( $raw ) <= 4000 ? $raw : '';
		$decoded = json_decode( $raw, true );
		$decoded = is_array( $decoded ) ? $decoded : array();

		$filters = AMZ_Shopper_Filter::sanitize( $decoded, AMZ_Shopper_Catalog::terms() );

		$page = (int) $request->get_param( 'page' );
		$page = max( 1, min( 50, $page ? $page : 1 ) );

		// Misma escalera que /message: con los filtros efectivos devuelve el mismo modo.
		return rest_ensure_response( AMZ_Shopper_Filter::find( $filters, $page, 6 ) );
	}

	/**
	 * GET /history: conversación más reciente del usuario.
	 */
	public static function history( WP_REST_Request $request ) {
		return rest_ensure_response( AMZ_Shopper_Store::latest( get_current_user_id(), 40 ) );
	}

	/**
	 * DELETE /history: borra el historial del usuario.
	 */
	public static function delete_history( WP_REST_Request $request ) {
		AMZ_Shopper_Store::delete_user( get_current_user_id() );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * POST /import: importa el historial local de un visitante que acaba de iniciar sesión.
	 */
	public static function import( WP_REST_Request $request ) {
		$conv = $request->get_param( 'conversation_id' );
		$conv = is_string( $conv ) ? $conv : '';
		if ( ! AMZ_Shopper_Guard::valid_conversation_id( $conv ) ) {
			return new WP_Error( 'amz_bad_conv', 'Conversación no válida.', array( 'status' => 400 ) );
		}

		$limit = AMZ_Shopper_Limits::check_import( get_current_user_id() );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}

		$messages = $request->get_param( 'messages' );
		$messages = is_array( $messages ) ? array_slice( array_values( $messages ), 0, 30 ) : array();

		$clean = array();
		foreach ( $messages as $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			$clean[] = array(
				'role'    => isset( $m['role'] ) && is_string( $m['role'] ) ? $m['role'] : '',
				'content' => isset( $m['content'] ) && is_string( $m['content'] ) ? $m['content'] : '',
				'sig'     => isset( $m['sig'] ) && is_string( $m['sig'] ) ? $m['sig'] : '',
			);
		}

		$imported = AMZ_Shopper_Store::import( get_current_user_id(), $conv, $clean );

		return rest_ensure_response( array( 'imported' => (int) $imported ) );
	}
}

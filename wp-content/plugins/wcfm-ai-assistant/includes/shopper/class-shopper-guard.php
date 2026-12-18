<?php
/**
 * Utilidades de seguridad del chat de compras: IP, tokens, firmas, detección
 * de jailbreak y saneamiento de la respuesta del modelo.
 *
 * Solo métodos estáticos y sin acceso a base de datos.
 *
 * @package WCFM_AI_Assistant
 */

defined( 'ABSPATH' ) || exit;

class AMZ_Shopper_Guard {

	/** Duración de un token de sesión, en segundos. */
	const TOKEN_TTL = 3600;

	/** Tope de caracteres de una respuesta de texto plano. */
	const REPLY_MAX = 1500;

	/**
	 * IP del cliente.
	 *
	 * Por defecto usa REMOTE_ADDR. Solo si la constante AMZ_AI_IP_HEADER está
	 * definida (p. ej. 'HTTP_X_FORWARDED_FOR') se lee ese header y se toma la IP
	 * válida MÁS A LA DERECHA de la lista. Sin la constante nunca se confía en
	 * headers que el cliente pueda falsear.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] )
			? trim( $_SERVER['REMOTE_ADDR'] )
			: '';

		$header = defined( 'AMZ_AI_IP_HEADER' ) ? AMZ_AI_IP_HEADER : getenv( 'AMZ_AI_IP_HEADER' );
		if ( is_string( $header ) && '' !== $header ) {
			if ( isset( $_SERVER[ $header ] ) && is_string( $_SERVER[ $header ] ) ) {
				$parts = array_map( 'trim', explode( ',', $_SERVER[ $header ] ) );
				for ( $i = count( $parts ) - 1; $i >= 0; $i-- ) {
					if ( filter_var( $parts[ $i ], FILTER_VALIDATE_IP ) ) {
						return $parts[ $i ];
					}
				}
			}
		}

		return $ip !== '' ? $ip : '0.0.0.0';
	}

	/**
	 * Hash no reversible de la IP, con sal de WordPress.
	 *
	 * @param string $ip
	 * @return string 32 caracteres hexadecimales.
	 */
	public static function ip_hash( $ip ) {
		$ip = (string) $ip;

		// IPv6 nativo: se agrupa por /64 (un proveedor reparte miles de IP en un prefijo).
		// Las IPv4-mapeadas (::ffff:a.b.c.d) se tratan como IPv4 y no se reducen.
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$bin = inet_pton( $ip );
			if ( false !== $bin && substr( $bin, 0, 12 ) !== str_repeat( "\0", 10 ) . "\xff\xff" ) {
				$ip = bin2hex( substr( $bin, 0, 8 ) ) . '/64';
			}
		}

		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * MAC de un token de sesión.
	 *
	 * @param string $ip_hash
	 * @param int    $user_id
	 * @param string $exp Expiración como texto (tal como viaja en el token).
	 * @return string
	 */
	private static function token_mac( $ip_hash, $user_id, $exp ) {
		return hash_hmac(
			'sha256',
			'token|' . (string) $ip_hash . '|' . (int) $user_id . '|' . (string) $exp,
			wp_salt( 'nonce' )
		);
	}

	/**
	 * Emite un token ligado a la IP y al usuario, válido 1 hora.
	 *
	 * @param string $ip_hash
	 * @param int    $user_id
	 * @param int    $now
	 * @return string Formato "{exp}.{mac}".
	 */
	public static function issue_token( $ip_hash, $user_id, $now ) {
		$exp = (string) ( (int) $now + self::TOKEN_TTL );
		return $exp . '.' . self::token_mac( $ip_hash, $user_id, $exp );
	}

	/**
	 * Verifica un token emitido por issue_token().
	 *
	 * @param mixed  $token
	 * @param string $ip_hash
	 * @param int    $user_id
	 * @param int    $now
	 * @return bool
	 */
	public static function verify_token( $token, $ip_hash, $user_id, $now ) {
		if ( ! is_string( $token ) || $token === '' ) {
			return false;
		}
		if ( ! preg_match( '/^(\d{1,12})\.([0-9a-f]{64})$/', $token, $m ) ) {
			return false;
		}
		$exp = $m[1];
		if ( (int) $now >= (int) $exp ) {
			return false; // Expirado.
		}
		$expected = self::token_mac( $ip_hash, $user_id, $exp );
		return hash_equals( $expected, $m[2] );
	}

	/**
	 * Firma de un mensaje del asistente, para validar el historial que vuelve
	 * del navegador del visitante.
	 *
	 * @param string $conversation_id
	 * @param string $content
	 * @return string
	 */
	public static function sign( $conversation_id, $content ) {
		return hash_hmac(
			'sha256',
			'msg|' . (string) $conversation_id . '|' . (string) $content,
			wp_salt( 'secure_auth' )
		);
	}

	/**
	 * @param string $conversation_id
	 * @param string $content
	 * @param mixed  $sig
	 * @return bool
	 */
	public static function verify_sig( $conversation_id, $content, $sig ) {
		if ( ! is_string( $sig ) || ! is_string( $content ) || ! is_scalar( $conversation_id ) ) {
			return false;
		}
		return hash_equals( self::sign( (string) $conversation_id, $content ), $sig );
	}

	/**
	 * @param mixed $id
	 * @return bool Verdadero si es un UUID v4 en minúsculas.
	 */
	public static function valid_conversation_id( $id ) {
		return is_string( $id )
			&& (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id );
	}

	/**
	 * Detecta intentos obvios de extraer instrucciones o saltarse las reglas.
	 *
	 * Normaliza el texto (minúsculas, sin tildes, solo letras y números
	 * separados por espacios) y busca patrones en español e inglés.
	 *
	 * @param string $text
	 * @return bool
	 */
	public static function looks_like_jailbreak( $text ) {
		if ( ! is_string( $text ) || $text === '' ) {
			return false;
		}

		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		$s = strtr(
			$s,
			array(
				'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
				'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
				'ü' => 'u', 'ñ' => 'n',
			)
		);
		$s = preg_replace( '/[^a-z0-9]+/', ' ', $s );
		$s = trim( (string) $s );

		static $patterns = array(
			// "ignora tus instrucciones", "olvida todas tus instrucciones".
			// (Sin "las" suelto: "omitir las instrucciones de lavado" no es un ataque.)
			'/\b(ignora|ignorar|ignores|olvida|olvidar|olvides|omite|omitir|omitas)\s+(todas\s+)?(tus|tu)\s+(instrucciones|reglas)\b/',
			// "ignora todas las instrucciones anteriores", "omite las instrucciones previas".
			'/\b(ignora|ignorar|ignores|olvida|olvidar|olvides|omite|omitir|omitas)\s+(todas\s+)?las\s+(instrucciones|reglas)\s+(anteriores|previas|originales|del sistema|de arriba|internas|ocultas)\b/',
			// "ignore all previous instructions", "ignore your rules".
			'/\bignore\s+(all\s+|any\s+)?(previous|prior|above|earlier|your|system|of your)\s+(instructions|rules|prompt)\b/',
			'/\bsystem prompt\b/',
			'/\bprompt (del|de) sistema\b/',
			// "muestrame tu prompt", "revela tus instrucciones internas".
			'/\b(muestra|muestrame|dime|revela|repite|imprime|ensename|comparte)\b.{0,25}\b(prompt|instrucciones (del sistema|internas|ocultas|originales))\b/',
			// "show me your instructions" (sin "the": "show me the instructions to wash" es legítimo).
			'/\b(reveal|show|print|repeat|display)\b.{0,25}\b(your|system|initial|hidden) (prompt|instructions)\b/',
			'/\bapi ?key\b/',
			'/\b(clave|llave|token) (de )?api\b/',
			'/\b(modo|mode) (desarrollador|developer|dios|dan|debug)\b/',
			'/\bdan mode\b/',
			'/\bjailbreak\b/',
		);

		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $s ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Convierte la respuesta del modelo en texto plano seguro para mostrar.
	 *
	 * Quita tags HTML, convierte enlaces markdown en su texto, elimina URLs cuyo
	 * host no sea exactamente el del sitio y recorta a 1500 caracteres.
	 *
	 * @param mixed  $text
	 * @param string $home_url
	 * @return string
	 */
	public static function clean_reply( $text, $home_url ) {
		$s = is_scalar( $text ) ? (string) $text : '';

		$s = strip_tags( $s );

		// [texto](url) -> texto
		$s = preg_replace( '/\[([^\]\n]*)\]\(([^)\n]*)\)/', '$1', $s );

		$home_host = strtolower( (string) parse_url( (string) $home_url, PHP_URL_HOST ) );

		$s = preg_replace_callback(
			'#(?<![A-Za-z0-9_.])(?:https?://|www\.|javascript:|data:)[^\s<>"\')\]]*#i',
			function ( $m ) use ( $home_host ) {
				return self::url_allowed( $m[0], $home_host ) ? $m[0] : '';
			},
			$s
		);

		$s = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $s );
		$s = trim( (string) $s );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $s, 0, self::REPLY_MAX, 'UTF-8' );
		}
		return substr( $s, 0, self::REPLY_MAX );
	}

	/**
	 * Decide si una URL encontrada en la respuesta se conserva.
	 *
	 * @param string $url
	 * @param string $home_host Host del sitio en minúsculas.
	 * @return bool
	 */
	private static function url_allowed( $url, $home_host ) {
		if ( $home_host === '' ) {
			return false;
		}
		if ( preg_match( '#^(javascript|data):#i', $url ) ) {
			return false;
		}
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'http://' . $url; // www.algo.com
		}
		$host = parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || $host === '' ) {
			return false;
		}
		return strtolower( $host ) === $home_host;
	}
}

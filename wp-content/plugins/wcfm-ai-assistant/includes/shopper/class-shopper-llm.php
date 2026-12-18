<?php
defined( 'ABSPATH' ) || exit;

/**
 * Cliente de LLM para el asistente de compras. Reutiliza los mismos endpoints que WCFM_AI_API.
 */
class AMZ_Shopper_LLM {

	const TIMEOUT    = 30;
	const MAX_TOKENS = 800;
	const ERROR_MSG  = 'El asistente no está disponible en este momento.';

	private $provider;
	private $api_key;
	private $model;

	/** Mismos endpoints que WCFM_AI_API (formato OpenAI). */
	private static $endpoints = array(
		'deepseek' => 'https://api.deepseek.com/v1/chat/completions',
		'openai'   => 'https://api.openai.com/v1/chat/completions',
		'mistral'  => 'https://api.mistral.ai/v1/chat/completions',
		'groq'     => 'https://api.groq.com/openai/v1/chat/completions',
	);

	private static $default_models = array(
		'deepseek' => 'deepseek-chat',
		'openai'   => 'gpt-4o-mini',
		'mistral'  => 'mistral-small-latest',
		'groq'     => 'llama-3.1-8b-instant',
		'claude'   => 'claude-sonnet-4-6',
		'gemini'   => 'gemini-2.0-flash',
	);

	public function __construct( $provider, $api_key, $model ) {
		$provider = is_string( $provider ) ? strtolower( trim( $provider ) ) : '';
		$allowed  = class_exists( 'WCFM_AI_Security' ) ? WCFM_AI_Security::allowed_providers() : array();
		$this->provider = in_array( $provider, $allowed, true ) ? $provider : '';

		$this->api_key = is_string( $api_key ) ? trim( $api_key ) : '';

		$model = is_string( $model ) ? $model : '';
		$model = class_exists( 'WCFM_AI_Security' ) ? WCFM_AI_Security::sanitize_model( $model ) : '';
		if ( '' === $model && isset( self::$default_models[ $this->provider ] ) ) {
			$model = self::$default_models[ $this->provider ];
		}
		$this->model = $model;
	}

	/**
	 * Instancia con la configuración del chat: ajustes propios, o las opciones de WCFM AI.
	 * La API key viene de la constante AMZ_AI_CHAT_API_KEY si está definida, o de la opción.
	 * Nunca se imprime ni se registra.
	 *
	 * @return self
	 */
	public static function from_settings() {
		$sec = class_exists( 'WCFM_AI_Security' );

		// Proveedor y modelo de WCFM AI (la fuente por defecto).
		$wcfm_provider = $sec
			? WCFM_AI_Security::sanitize_provider( get_option( 'wcfm_ai_provider', 'deepseek' ) )
			: (string) get_option( 'wcfm_ai_provider', 'deepseek' );
		$wcfm_model    = (string) get_option( 'wcfm_ai_model', '' );

		$key = '';
		if ( defined( 'AMZ_AI_CHAT_API_KEY' ) ) {
			$key = trim( (string) constant( 'AMZ_AI_CHAT_API_KEY' ) );
		}

		if ( '' !== $key ) {
			// Clave propia del chat: se puede usar el proveedor y modelo del chat.
			$provider = AMZ_Shopper_Settings::get( 'provider' );
			if ( '' === $provider ) {
				$provider = $wcfm_provider;
			} elseif ( $sec ) {
				$provider = WCFM_AI_Security::sanitize_provider( $provider );
			}
			$model = AMZ_Shopper_Settings::get( 'model' );
			if ( '' === $model && $provider === $wcfm_provider ) {
				$model = $wcfm_model;
			}
		} else {
			// Clave de WCFM AI: el proveedor es el suyo. Se ignora el ajuste del chat,
			// porque enviaría la clave de un proveedor a otro.
			$provider = $wcfm_provider;
			$key      = (string) get_option( 'wcfm_ai_api_key', '' );
			$model    = $wcfm_model;
		}

		return new self( $provider, $key, is_string( $model ) ? $model : '' );
	}

	public function configured() {
		return '' !== $this->provider && '' !== $this->api_key;
	}

	/**
	 * Envía una conversación al modelo y devuelve la respuesta JSON decodificada.
	 *
	 * @param string $system   Prompt de sistema.
	 * @param array  $messages [['role'=>'user'|'assistant','content'=>string], ...]
	 * @return array|WP_Error ['data'=>array, 'tokens'=>int] o WP_Error genérico.
	 */
	public function chat( $system, array $messages ) {
		if ( ! $this->configured() ) {
			return $this->error( array( 'refund' => true ) );
		}

		$system = (string) $system;
		$turns  = self::clean_messages( $messages );
		if ( empty( $turns ) ) {
			return $this->error( array( 'refund' => true ) );
		}

		switch ( $this->provider ) {
			case 'claude':
				$result = $this->call_claude( $system, $turns );
				break;
			case 'gemini':
				$result = $this->call_gemini( $system, $turns );
				break;
			default:
				$result = $this->call_openai_compatible( $system, $turns );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		list( $text, $tokens ) = $result;
		$data = self::parse_json_text( $text );
		if ( null === $data ) {
			error_log( '[AMZ Shopper] proveedor=' . $this->provider . ' respuesta no JSON' );
			return $this->error();
		}

		return array(
			'data'   => $data,
			'tokens' => max( 0, (int) $tokens ),
		);
	}

	/* ------------------------------------------------------------------ */
	/*  Proveedores                                                         */
	/* ------------------------------------------------------------------ */

	private function call_openai_compatible( $system, array $turns ) {
		$messages = array_merge( array( array( 'role' => 'system', 'content' => $system ) ), $turns );

		$body = array(
			'model'           => $this->model,
			'messages'        => $messages,
			'temperature'     => 0.3,
			'max_tokens'      => self::MAX_TOKENS,
			'response_format' => array( 'type' => 'json_object' ),
		);
		// Modelos de razonamiento: pedir el mínimo para dejar presupuesto al JSON.
		if ( 'groq' === $this->provider ) {
			$body['reasoning_effort'] = 'low';
		}

		$response = wp_remote_post( self::$endpoints[ $this->provider ], array(
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( $body ),
			'timeout' => self::TIMEOUT,
		) );

		$data = $this->decode_response( $response );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$text   = isset( $data['choices'][0]['message']['content'] ) && is_string( $data['choices'][0]['message']['content'] )
			? $data['choices'][0]['message']['content'] : '';
		$tokens = isset( $data['usage']['total_tokens'] ) ? (int) $data['usage']['total_tokens'] : 0;

		return array( $text, $tokens );
	}

	private function call_claude( $system, array $turns ) {
		$body = array(
			'model'      => $this->model,
			'max_tokens' => self::MAX_TOKENS,
			'system'     => $system,
			'messages'   => $turns,
		);

		$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', array(
			'headers' => array(
				'x-api-key'         => $this->api_key,
				'anthropic-version' => '2023-06-01',
				'Content-Type'      => 'application/json',
			),
			'body'    => wp_json_encode( $body ),
			'timeout' => self::TIMEOUT,
		) );

		$data = $this->decode_response( $response );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$text   = isset( $data['content'][0]['text'] ) && is_string( $data['content'][0]['text'] ) ? $data['content'][0]['text'] : '';
		$tokens = (int) ( $data['usage']['input_tokens'] ?? 0 ) + (int) ( $data['usage']['output_tokens'] ?? 0 );

		return array( $text, $tokens );
	}

	private function call_gemini( $system, array $turns ) {
		// El modelo va en la ruta de la URL: solo caracteres seguros.
		$model = preg_match( '/^[A-Za-z0-9._-]{1,128}$/', $this->model ) ? $this->model : self::$default_models['gemini'];
		$url   = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent';

		$contents = array();
		foreach ( $turns as $turn ) {
			$contents[] = array(
				'role'  => 'assistant' === $turn['role'] ? 'model' : 'user',
				'parts' => array( array( 'text' => $turn['content'] ) ),
			);
		}

		$body = array(
			'systemInstruction' => array( 'parts' => array( array( 'text' => $system ) ) ),
			'contents'          => $contents,
			'generationConfig'  => array(
				'responseMimeType' => 'application/json',
				'temperature'      => 0.3,
				'maxOutputTokens'  => self::MAX_TOKENS,
			),
		);

		// La clave viaja en cabecera, no en la query string.
		$response = wp_remote_post( $url, array(
			'headers' => array(
				'Content-Type'   => 'application/json',
				'x-goog-api-key' => $this->api_key,
			),
			'body'    => wp_json_encode( $body ),
			'timeout' => self::TIMEOUT,
		) );

		$data = $this->decode_response( $response );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$text   = isset( $data['candidates'][0]['content']['parts'][0]['text'] ) && is_string( $data['candidates'][0]['content']['parts'][0]['text'] )
			? $data['candidates'][0]['content']['parts'][0]['text'] : '';
		$tokens = (int) ( $data['usageMetadata']['promptTokenCount'] ?? 0 ) + (int) ( $data['usageMetadata']['candidatesTokenCount'] ?? 0 );

		return array( $text, $tokens );
	}

	/* ------------------------------------------------------------------ */
	/*  Utilidades                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Valida la respuesta HTTP. Registra solo proveedor y código, nunca cuerpo ni cabeceras.
	 *
	 * @return array|WP_Error Cuerpo decodificado o error genérico.
	 */
	private function decode_response( $response ) {
		if ( is_wp_error( $response ) ) {
			error_log( '[AMZ Shopper] proveedor=' . $this->provider . ' error de conexión' );
			return $this->error();
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			error_log( '[AMZ Shopper] proveedor=' . $this->provider . ' http=' . $code );
			return $this->error( array( 'refund' => true ) );
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			error_log( '[AMZ Shopper] proveedor=' . $this->provider . ' cuerpo no JSON' );
			return $this->error();
		}

		return $data;
	}

	/**
	 * Normaliza los turnos: solo user/assistant, sin vacíos, fusiona turnos consecutivos
	 * del mismo rol y descarta los assistant iniciales (Claude exige empezar por user).
	 *
	 * @return array [['role'=>..., 'content'=>...], ...]
	 */
	private static function clean_messages( array $messages ) {
		$out = array();
		foreach ( $messages as $m ) {
			if ( ! is_array( $m ) || ! isset( $m['role'], $m['content'] ) || ! is_string( $m['content'] ) ) {
				continue;
			}
			if ( 'user' === $m['role'] ) {
				$role = 'user';
			} elseif ( 'assistant' === $m['role'] ) {
				$role = 'assistant';
			} else {
				continue;
			}
			$content = trim( $m['content'] );
			if ( '' === $content ) {
				continue;
			}
			$last = count( $out ) - 1;
			if ( $last >= 0 && $out[ $last ]['role'] === $role ) {
				$out[ $last ]['content'] .= "\n" . $content;
			} else {
				$out[] = array( 'role' => $role, 'content' => $content );
			}
		}

		while ( ! empty( $out ) && 'user' !== $out[0]['role'] ) {
			array_shift( $out );
		}
		return $out;
	}

	/**
	 * Quita vallas de markdown y decodifica el JSON. Devuelve null si no es un JSON válido.
	 *
	 * @return array|null
	 */
	private static function parse_json_text( $text ) {
		$text = trim( (string) $text );
		$text = (string) preg_replace( '/^```(?:json)?\s*/i', '', $text );
		$text = (string) preg_replace( '/\s*```$/', '', $text );

		$data = json_decode( $text, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Error genérico. Con $data = array('refund' => true) el llamador devuelve
	 * la reserva de tokens (no hubo consumo real del proveedor).
	 *
	 * @param array $data
	 * @return WP_Error
	 */
	private function error( $data = array() ) {
		return new WP_Error( 'amz_llm_error', self::ERROR_MSG, $data );
	}
}

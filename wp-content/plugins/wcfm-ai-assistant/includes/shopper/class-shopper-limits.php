<?php
/**
 * Límites de uso del chat de compras: velocidad, cuota diaria, bloqueos por
 * abuso y tope de gasto de tokens.
 *
 * Los contadores viven en wp_options con prefijo `amz_ai_lim_` y autoload
 * 'no'. Cada contador lleva en su nombre el inicio de su ventana (timestamp
 * Unix), lo que permite borrarlos en cleanup(). El incremento es una sola
 * sentencia SQL atómica (INSERT ... ON DUPLICATE KEY UPDATE), igual que
 * WCFM_AI_Quota.
 *
 * @package WCFM_AI_Assistant
 */

defined( 'ABSPATH' ) || exit;

class AMZ_Shopper_Limits {

	/** Prefijo de todos los contadores. */
	const PREFIX = 'amz_ai_lim_';

	/** Duración de un bloqueo por abuso, en segundos. */
	const BLOCK_TTL = 3600;

	/** Advertencias por hora antes de bloquear. */
	const STRIKE_LIMIT = 3;

	/** Importaciones de historial permitidas por usuario y día. */
	const IMPORT_DAILY = 5;

	/**
	 * Reloj inyectable para pruebas. Si no es null, sustituye a time().
	 *
	 * @var int|null
	 */
	public static $now = null;

	/**
	 * @return int
	 */
	private static function now() {
		return null !== self::$now ? (int) self::$now : time();
	}

	/**
	 * Inicio de la ventana de tamaño $size que contiene $now.
	 *
	 * @param int $now
	 * @param int $size Segundos.
	 * @return int
	 */
	private static function bucket( $now, $size ) {
		return (int) floor( $now / $size ) * $size;
	}

	/**
	 * Lee un valor entero directamente de la base de datos (sin caché).
	 *
	 * @param string $name
	 * @return int
	 */
	private static function read( $name ) {
		global $wpdb;
		$val = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name )
		);
		return (int) $val;
	}

	/**
	 * Suma $delta de forma atómica y devuelve el valor resultante.
	 * Nunca baja de 0.
	 *
	 * @param string $name
	 * @param int    $delta
	 * @return int
	 */
	private static function add( $name, $delta ) {
		global $wpdb;
		$delta = (int) $delta;
		$init  = max( 0, $delta );

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
				 VALUES (%s, %s, 'no')
				 ON DUPLICATE KEY UPDATE option_value = GREATEST(CAST(option_value AS SIGNED) + %d, 0)",
				$name,
				(string) $init,
				$delta
			)
		);
		wp_cache_delete( $name, 'options' );

		return self::read( $name );
	}

	/**
	 * Escribe un valor fijo.
	 *
	 * @param string $name
	 * @param int    $value
	 * @return void
	 */
	private static function put( $name, $value ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
				 VALUES (%s, %s, 'no')
				 ON DUPLICATE KEY UPDATE option_value = %s",
				$name,
				(string) (int) $value,
				(string) (int) $value
			)
		);
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Identificador del emisor: usuario registrado o hash de IP para visitantes.
	 *
	 * @param string $ip_hash
	 * @param int    $user_id
	 * @return string
	 */
	private static function identity( $ip_hash, $user_id ) {
		return $user_id > 0 ? 'u' . (int) $user_id : 'g' . (string) $ip_hash;
	}

	/**
	 * Comprueba los límites y, si pasan, cuenta el mensaje.
	 *
	 * Orden: bloqueo -> velocidad (3 s y por minuto) -> cuota diaria.
	 *
	 * @param string $ip_hash
	 * @param int    $user_id
	 * @return true|WP_Error
	 */
	public static function check_and_count( $ip_hash, $user_id ) {
		$now     = self::now();
		$user_id = (int) $user_id;

		// Un usuario registrado se bloquea por su identidad, no por la IP compartida.
		$blocked = $user_id > 0 ? self::is_blocked( 'u' . $user_id ) : self::is_blocked( $ip_hash );
		if ( $blocked ) {
			return new WP_Error(
				'amz_blocked',
				'Tu acceso al chat está temporalmente bloqueado. Inténtalo más tarde.',
				array( 'status' => 429 )
			);
		}

		$id = self::identity( $ip_hash, $user_id );

		// Más de 1 mensaje en una ventana de 3 segundos.
		$burst = self::add( self::PREFIX . 'f_' . $id . '_' . self::bucket( $now, 3 ), 1 );
		if ( $burst > 1 ) {
			return self::too_fast();
		}

		// Más de per_minute mensajes en el minuto.
		$per_minute = (int) AMZ_Shopper_Settings::get( 'per_minute' );
		$minute     = self::add( self::PREFIX . 'm_' . $id . '_' . self::bucket( $now, 60 ), 1 );
		if ( $minute > $per_minute ) {
			return self::too_fast();
		}

		// Cuota diaria (UTC): por usuario registrado o por IP para visitantes.
		$day = self::bucket( $now, 86400 );
		if ( $user_id > 0 ) {
			$limit = (int) AMZ_Shopper_Settings::get( 'user_daily' );
		} else {
			$limit = (int) AMZ_Shopper_Settings::get( 'guest_daily' );
		}
		$daily = self::add( self::PREFIX . 'd_' . $id . '_' . $day, 1 );
		if ( $daily > $limit ) {
			return self::daily_limit();
		}

		// Usuarios registrados: tope también por IP (varias cuentas desde la misma IP).
		if ( $user_id > 0 ) {
			$per_ip = self::add( self::PREFIX . 'di_' . $ip_hash . '_' . $day, 1 );
			if ( $per_ip > 3 * $limit ) {
				return self::daily_limit();
			}
		}

		// Contador global de mensajes aceptados del día (para el panel de ajustes).
		self::add( self::PREFIX . 'n_' . $day, 1 );

		return true;
	}

	/**
	 * Comprueba el límite de productos: más de 30 peticiones por minuto y por
	 * identidad (usuario o IP) devuelve amz_too_fast.
	 *
	 * @param string $ip_hash
	 * @param int    $user_id
	 * @return true|WP_Error
	 */
	public static function check_products( $ip_hash, $user_id ) {
		$now     = self::now();
		$user_id = (int) $user_id;
		$id      = self::identity( $ip_hash, $user_id );

		$n = self::add( self::PREFIX . 'p_' . $id . '_' . self::bucket( $now, 60 ), 1 );
		if ( $n > 30 ) {
			return self::too_fast();
		}
		return true;
	}

	/**
	 * Importaciones de historial por usuario y día (UTC). Más de IMPORT_DAILY -> 429.
	 *
	 * @param int $user_id
	 * @return true|WP_Error
	 */
	public static function check_import( $user_id ) {
		$user_id = (int) $user_id;
		$n       = self::add( self::PREFIX . 'i_u' . $user_id . '_' . self::bucket( self::now(), 86400 ), 1 );
		if ( $n > self::IMPORT_DAILY ) {
			return new WP_Error(
				'amz_import_limit',
				'Ya importaste tu historial varias veces hoy. Inténtalo mañana.',
				array( 'status' => 429 )
			);
		}
		return true;
	}

	/**
	 * @return WP_Error
	 */
	private static function daily_limit() {
		return new WP_Error(
			'amz_daily_limit',
			'Alcanzaste el límite de mensajes de hoy. Vuelve mañana o escríbenos por WhatsApp.',
			array( 'status' => 429 )
		);
	}

	/**
	 * @return WP_Error
	 */
	private static function too_fast() {
		return new WP_Error(
			'amz_too_fast',
			'Escribes muy rápido. Espera unos segundos e inténtalo de nuevo.',
			array( 'status' => 429 )
		);
	}

	/**
	 * Suma una advertencia a la IP en la hora actual. Al llegar a 3, la bloquea
	 * durante una hora.
	 *
	 * @param string $ip_hash
	 * @return void
	 */
	public static function strike( $ip_hash ) {
		$now  = self::now();
		$hour = self::bucket( $now, 3600 );

		$count = self::add( self::PREFIX . 's_' . $ip_hash . '_' . $hour, 1 );
		if ( $count >= self::STRIKE_LIMIT ) {
			self::put( self::PREFIX . 'b_' . $ip_hash, $now + self::BLOCK_TTL );
		}
	}

	/**
	 * @param string $ip_hash
	 * @return bool
	 */
	public static function is_blocked( $ip_hash ) {
		if ( ! is_string( $ip_hash ) || $ip_hash === '' ) {
			return false;
		}
		return self::read( self::PREFIX . 'b_' . $ip_hash ) > self::now();
	}

	/**
	 * Reserva tokens del presupuesto diario (UTC) antes de llamar a la IA.
	 *
	 * Presupuesto = daily_usd / usd_per_million * 1e6 tokens.
	 *
	 * @param int $tokens
	 * @return bool False si la reserva supera el presupuesto (se revierte).
	 */
	public static function reserve_tokens( $tokens ) {
		$tokens = max( 0, (int) $tokens );
		$rate   = (float) AMZ_Shopper_Settings::get( 'usd_per_million' );
		$usd    = (float) AMZ_Shopper_Settings::get( 'daily_usd' );

		if ( $rate <= 0 ) {
			return false;
		}
		$budget = $usd / $rate * 1000000;

		$name  = self::PREFIX . 't_' . self::bucket( self::now(), 86400 );
		$total = self::add( $name, $tokens );

		if ( $total > $budget ) {
			self::add( $name, -$tokens );
			return false;
		}
		return true;
	}

	/**
	 * Corrige la reserva tras la llamada real. Nunca baja de 0.
	 *
	 * @param int $delta Puede ser negativo.
	 * @return void
	 */
	public static function adjust_tokens( $delta ) {
		$name = self::PREFIX . 't_' . self::bucket( self::now(), 86400 );
		self::add( $name, (int) $delta );
	}

	/**
	 * Estadísticas del día (UTC) y bloqueos activos.
	 *
	 * @return array
	 */
	public static function stats() {
		global $wpdb;

		$now   = self::now();
		$day   = self::bucket( $now, 86400 );
		$rate  = (float) AMZ_Shopper_Settings::get( 'usd_per_million' );
		$tokens = self::read( self::PREFIX . 't_' . $day );

		$blocked = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options}
				 WHERE option_name LIKE %s AND CAST(option_value AS SIGNED) > %d",
				$wpdb->esc_like( self::PREFIX . 'b_' ) . '%',
				$now
			)
		);

		return array(
			'messages_today' => self::read( self::PREFIX . 'n_' . $day ),
			'tokens_today'   => $tokens,
			'usd_today'      => round( $tokens / 1000000 * $rate, 4 ),
			'blocked'        => $blocked,
		);
	}

	/**
	 * Borra contadores de más de 2 días y bloqueos vencidos.
	 *
	 * Los contadores terminan en `_{timestamp}`, así que el corte se hace sobre
	 * ese sufijo numérico.
	 *
	 * @return void
	 */
	public static function cleanup() {
		global $wpdb;

		$now    = self::now();
		$cutoff = $now - 2 * 86400;

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options}
				 WHERE option_name LIKE %s
				   AND option_name NOT LIKE %s
				   AND CAST(SUBSTRING_INDEX(option_name, '_', -1) AS UNSIGNED) < %d",
				$wpdb->esc_like( self::PREFIX ) . '%',
				$wpdb->esc_like( self::PREFIX . 'b_' ) . '%',
				$cutoff
			)
		);

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options}
				 WHERE option_name LIKE %s AND CAST(option_value AS SIGNED) < %d",
				$wpdb->esc_like( self::PREFIX . 'b_' ) . '%',
				$now
			)
		);
	}
}

<?php
/**
 * Historial persistente del chat de compras (solo usuarios registrados).
 *
 * Tabla: {$wpdb->prefix}amz_ai_chat. Incluye limpieza diaria por retención,
 * borrado al eliminar usuario y exportador/borrador para la herramienta de
 * privacidad de WordPress.
 *
 * @package WCFM_AI_Assistant
 */

defined( 'ABSPATH' ) || exit;

class AMZ_Shopper_Store {

	/** Versión del esquema, guardada en la opción amz_ai_chat_db. */
	const DB_VERSION = '1';

	/** Opción que guarda la versión instalada. */
	const DB_OPTION = 'amz_ai_chat_db';

	/** Nombre del evento de cron diario. */
	const CRON_HOOK = 'amz_ai_shopper_cleanup';

	/**
	 * Nombre completo de la tabla.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'amz_ai_chat';
	}

	/**
	 * Engancha instalación, cron, borrado de usuarios y privacidad.
	 *
	 * @return void
	 */
	public static function init() {
		// Si init ya se disparó (p. ej. el bootstrap corre dentro de init), instalar ya:
		// un enganche a init en prioridad 5 no se ejecutaría nunca.
		if ( did_action( 'init' ) ) {
			self::maybe_install();
		} else {
			add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
		}
		add_action( self::CRON_HOOK, array( __CLASS__, 'cleanup' ) );
		add_action( 'deleted_user', array( __CLASS__, 'delete_user' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Crea o actualiza la tabla si la versión instalada no coincide.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			conversation_id CHAR(36) NOT NULL,
			role VARCHAR(10) NOT NULL,
			content TEXT NOT NULL,
			filters_json TEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY conversation_id (conversation_id),
			KEY created_at (created_at)
		) {$charset};";

		dbDelta( $sql );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Guarda un mensaje. Solo para usuarios registrados.
	 *
	 * @param int         $user_id
	 * @param string      $conv
	 * @param string      $role    'user' o 'assistant'.
	 * @param string      $content
	 * @param array|null  $filters
	 * @return void
	 */
	public static function add( $user_id, $conv, $role, $content, $filters = null ) {
		global $wpdb;

		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! AMZ_Shopper_Guard::valid_conversation_id( $conv ) ) {
			return;
		}
		if ( $role !== 'user' && $role !== 'assistant' ) {
			return;
		}

		$wpdb->insert(
			self::table(),
			array(
				'user_id'         => $user_id,
				'conversation_id' => (string) $conv,
				'role'            => $role,
				'content'         => (string) $content,
				'filters_json'    => is_array( $filters ) ? wp_json_encode( $filters ) : null,
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Mensajes de la conversación más reciente del usuario, en orden cronológico.
	 *
	 * @param int $user_id
	 * @param int $limit
	 * @return array {conversation_id: string|null, messages: array}
	 */
	public static function latest( $user_id, $limit = 40 ) {
		global $wpdb;

		$user_id = (int) $user_id;
		$limit   = max( 1, min( 100, (int) $limit ) );
		$table   = self::table();

		$conv = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT conversation_id FROM {$table}
				 WHERE user_id = %d
				 ORDER BY created_at DESC, id DESC
				 LIMIT 1",
				$user_id
			)
		);
		if ( ! is_string( $conv ) || ! AMZ_Shopper_Guard::valid_conversation_id( $conv ) ) {
			return array( 'conversation_id' => null, 'messages' => array() );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT role, content, filters_json FROM {$table}
				 WHERE user_id = %d AND conversation_id = %s
				 ORDER BY id DESC
				 LIMIT %d",
				$user_id,
				$conv,
				$limit
			)
		);

		$messages = array();
		foreach ( array_reverse( (array) $rows ) as $row ) {
			$filters = json_decode( (string) $row->filters_json, true );
			$messages[] = array(
				'role'    => $row->role,
				'content' => $row->content,
				'filters' => is_array( $filters ) ? $filters : null,
			);
		}

		return array( 'conversation_id' => $conv, 'messages' => $messages );
	}

	/**
	 * Últimos mensajes de una conversación para dar contexto al modelo.
	 * Siempre filtra por usuario y conversación.
	 *
	 * @param int    $user_id
	 * @param string $conv
	 * @param int    $limit
	 * @return array [['role'=>, 'content'=>], ...] en orden cronológico.
	 */
	public static function context( $user_id, $conv, $limit = 10 ) {
		global $wpdb;

		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! AMZ_Shopper_Guard::valid_conversation_id( $conv ) ) {
			return array();
		}
		$limit = max( 1, min( 50, (int) $limit ) );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT role, content FROM " . self::table() . "
				 WHERE user_id = %d AND conversation_id = %s
				 ORDER BY id DESC
				 LIMIT %d",
				$user_id,
				$conv,
				$limit
			)
		);

		$out = array();
		foreach ( array_reverse( (array) $rows ) as $row ) {
			$out[] = array( 'role' => $row->role, 'content' => $row->content );
		}
		return $out;
	}

	/**
	 * Importa el historial que el visitante tenía en el navegador al iniciar sesión.
	 *
	 * Idempotente: si ya hay filas de ese usuario y conversación, no hace nada.
	 * Los mensajes del asistente solo se aceptan con firma válida. Los del
	 * usuario se acotan y neutralizan. No se importan filtros.
	 *
	 * @param int    $user_id
	 * @param string $conv
	 * @param array  $messages Máximo 30 elementos [{role, content, sig}].
	 * @return int Número de mensajes insertados.
	 */
	public static function import( $user_id, $conv, array $messages ) {
		global $wpdb;

		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! AMZ_Shopper_Guard::valid_conversation_id( $conv ) ) {
			return 0;
		}

		$table  = self::table();
		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND conversation_id = %s",
				$user_id,
				$conv
			)
		);
		if ( $exists > 0 ) {
			return 0;
		}

		$inserted = 0;
		foreach ( array_slice( $messages, 0, 30 ) as $msg ) {
			if ( ! is_array( $msg ) || ! isset( $msg['role'], $msg['content'] ) || ! is_string( $msg['content'] ) ) {
				continue;
			}
			$role    = $msg['role'];
			$content = $msg['content'];

			if ( $role === 'assistant' ) {
				$sig = isset( $msg['sig'] ) ? $msg['sig'] : null;
				if ( ! AMZ_Shopper_Guard::verify_sig( $conv, $content, $sig ) ) {
					continue;
				}
			} elseif ( $role === 'user' ) {
				$content = WCFM_AI_Security::neutralize( WCFM_AI_Security::clamp( $content, 500 ) );
			} else {
				continue;
			}

			if ( trim( $content ) === '' ) {
				continue;
			}

			$ok = $wpdb->insert(
				$table,
				array(
					'user_id'         => $user_id,
					'conversation_id' => (string) $conv,
					'role'            => $role,
					'content'         => $content,
					'filters_json'    => null,
					'created_at'      => gmdate( 'Y-m-d H:i:s' ),
				),
				array( '%d', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( $ok ) {
				$inserted++;
			}
		}

		return $inserted;
	}

	/**
	 * Borra todo el historial de un usuario.
	 *
	 * @param int $user_id
	 * @return void
	 */
	public static function delete_user( $user_id ) {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		$wpdb->delete( self::table(), array( 'user_id' => $user_id ), array( '%d' ) );
	}

	/**
	 * Cron diario: borra mensajes más antiguos que retention_days y limpia
	 * los contadores de límites.
	 *
	 * @return void
	 */
	public static function cleanup() {
		global $wpdb;

		$days = max( 1, (int) AMZ_Shopper_Settings::get( 'retention_days' ) );
		$cut  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM " . self::table() . " WHERE created_at < %s",
				$cut
			)
		);

		AMZ_Shopper_Limits::cleanup();
	}

	/**
	 * @param array $exporters
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['amz-ai-shopper'] = array(
			'exporter_friendly_name' => __( 'Chat IA de compras', 'wcfm-ai-assistant' ),
			'callback'               => array( __CLASS__, 'export_user_data' ),
		);
		return $exporters;
	}

	/**
	 * @param array $erasers
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['amz-ai-shopper'] = array(
			'eraser_friendly_name' => __( 'Chat IA de compras', 'wcfm-ai-assistant' ),
			'callback'             => array( __CLASS__, 'erase_user_data' ),
		);
		return $erasers;
	}

	/**
	 * Exportador de datos personales (todo en una página).
	 *
	 * @param string $email_address
	 * @param int    $page
	 * @return array
	 */
	public static function export_user_data( $email_address, $page = 1 ) {
		global $wpdb;

		$result = array( 'data' => array(), 'done' => true );
		$user   = get_user_by( 'email', $email_address );
		if ( ! $user || (int) $page > 1 ) {
			return $result;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, conversation_id, role, content, created_at FROM " . self::table() . "
				 WHERE user_id = %d ORDER BY id ASC",
				(int) $user->ID
			)
		);

		foreach ( (array) $rows as $row ) {
			$result['data'][] = array(
				'group_id'    => 'amz-ai-shopper',
				'group_label' => __( 'Chat IA de compras', 'wcfm-ai-assistant' ),
				'item_id'     => 'amz-ai-chat-' . $row->id,
				'data'        => array(
					array( 'name' => __( 'Fecha (UTC)', 'wcfm-ai-assistant' ), 'value' => $row->created_at ),
					array( 'name' => __( 'Conversación', 'wcfm-ai-assistant' ), 'value' => $row->conversation_id ),
					array( 'name' => __( 'Autor', 'wcfm-ai-assistant' ), 'value' => $row->role ),
					array( 'name' => __( 'Mensaje', 'wcfm-ai-assistant' ), 'value' => $row->content ),
				),
			);
		}

		return $result;
	}

	/**
	 * Borrador de datos personales.
	 *
	 * @param string $email_address
	 * @param int    $page
	 * @return array
	 */
	public static function erase_user_data( $email_address, $page = 1 ) {
		global $wpdb;

		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		$user = get_user_by( 'email', $email_address );
		if ( ! $user ) {
			return $result;
		}

		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM " . self::table() . " WHERE user_id = %d", (int) $user->ID )
		);
		if ( $count > 0 ) {
			self::delete_user( (int) $user->ID );
			$result['items_removed'] = true;
		}

		return $result;
	}
}

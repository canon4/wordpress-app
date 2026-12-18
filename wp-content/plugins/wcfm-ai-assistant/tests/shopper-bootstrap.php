<?php
/**
 * Arranque común de los tests del chat de compras (test04..test07).
 *
 * No carga WordPress ni necesita base de datos: define stubs de las funciones
 * de WP que usan las clases, un $wpdb falso en memoria y carga las clases reales
 * de includes/shopper/ y la de seguridad WCFM_AI_Security.
 *
 * Los stubs son deterministas: wp_salt() devuelve una sal fija, las opciones y
 * los transients viven en $GLOBALS['amz_test'] y el reloj se controla con
 * AMZ_Shopper_Limits::$now.
 *
 * @package WCFM_AI_Assistant
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

// Los errores de error_log() no deben ensuciar la salida de los tests.
ini_set( 'error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'amz-shopper-test.log' );

$GLOBALS['amz_test'] = array(
	'options'    => array(),
	'transients' => array(),
	'user'       => 0,
	'users'      => array(),
	'terms'      => array(),
	'http'       => array(),
	'handler'    => null,
	'hooks'      => array(), // Enganches registrados: array(hook, callback, prioridad).
	'did'        => array(), // Hooks ya disparados: hook => nº de veces.
);

/* ------------------------------------------------------------------------ */
/*  Clases de WordPress                                                      */
/* ------------------------------------------------------------------------ */

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $errors = array();
		public $error_data = array();

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->errors[ $code ][]     = $message;
			$this->error_data[ $code ] = $data;
		}
		public function get_error_code() {
			$keys = array_keys( $this->errors );
			return $keys ? $keys[0] : '';
		}
		public function get_error_message() {
			$code = $this->get_error_code();
			return $code !== '' ? $this->errors[ $code ][0] : '';
		}
		public function get_error_data() {
			$code = $this->get_error_code();
			return $code !== '' ? $this->error_data[ $code ] : null;
		}
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private $headers = array();
		private $params  = array();

		public function __construct( array $headers = array(), array $params = array() ) {
			foreach ( $headers as $k => $v ) {
				$this->headers[ strtolower( $k ) ] = $v;
			}
			$this->params = $params;
		}
		public function get_header( $key ) {
			$key = strtolower( $key );
			return isset( $this->headers[ $key ] ) ? $this->headers[ $key ] : null;
		}
		public function get_param( $key ) {
			return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null;
		}
	}
}

if ( ! class_exists( 'WP_Term' ) ) {
	class WP_Term {
		public $term_id = 0;
		public $slug    = '';
		public $name    = '';
		public $count   = 0;
	}
}

/* ------------------------------------------------------------------------ */
/*  Funciones de WordPress                                                   */
/* ------------------------------------------------------------------------ */

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'sal-fija-de-prueba-' . $scheme;
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://tienda.example.com' . $path;
	}
}
if ( ! function_exists( 'wc_get_page_permalink' ) ) {
	function wc_get_page_permalink( $page ) {
		return 'https://tienda.example.com/tienda/';
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['amz_test']['hooks'][] = array( $hook, $cb, $prio );
		return true;
	}
}
if ( ! function_exists( 'did_action' ) ) {
	function did_action( $hook ) {
		return isset( $GLOBALS['amz_test']['did'][ $hook ] ) ? (int) $GLOBALS['amz_test']['did'][ $hook ] : 0;
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {
		return true;
	}
}
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook ) {
		return false;
	}
}
if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $ts, $rec, $hook ) {
		return true;
	}
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) {
		return true;
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['amz_test']['options'] ) ? $GLOBALS['amz_test']['options'][ $name ] : $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['amz_test']['options'][ $name ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return array_key_exists( $key, $GLOBALS['amz_test']['transients'] ) ? $GLOBALS['amz_test']['transients'][ $key ] : false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $ttl = 0 ) {
		$GLOBALS['amz_test']['transients'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		unset( $GLOBALS['amz_test']['transients'][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) $GLOBALS['amz_test']['user'];
	}
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return (int) $GLOBALS['amz_test']['user'] > 0;
	}
}
if ( ! function_exists( 'get_user_by' ) ) {
	function get_user_by( $field, $value ) {
		foreach ( $GLOBALS['amz_test']['users'] as $u ) {
			if ( 'email' === $field && $u->user_email === $value ) {
				return $u;
			}
		}
		return false;
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text, $remove_breaks = false ) {
		$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
		return trim( strip_tags( $text ) );
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		return trim( wp_strip_all_tags( (string) $str ) );
	}
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $str ) {
		return trim( wp_strip_all_tags( (string) $str ) );
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return filter_var( (string) $url, FILTER_VALIDATE_URL ) ? (string) $url : '';
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}
if ( ! function_exists( 'rest_ensure_response' ) ) {
	// En los tests la respuesta REST es el propio array.
	function rest_ensure_response( $data ) {
		return $data;
	}
}
if ( ! function_exists( 'get_page_by_path' ) ) {
	function get_page_by_path( $path, $output = 'OBJECT', $post_type = 'page' ) {
		return null;
	}
}
if ( ! function_exists( 'strip_shortcodes' ) ) {
	function strip_shortcodes( $content ) {
		return (string) $content;
	}
}
if ( ! function_exists( 'taxonomy_exists' ) ) {
	function taxonomy_exists( $tax ) {
		return array_key_exists( $tax, $GLOBALS['amz_test']['terms'] );
	}
}
if ( ! function_exists( 'get_terms' ) ) {
	function get_terms( $args ) {
		$tax = isset( $args['taxonomy'] ) ? $args['taxonomy'] : '';
		return isset( $GLOBALS['amz_test']['terms'][ $tax ] ) ? $GLOBALS['amz_test']['terms'][ $tax ] : array();
	}
}
if ( ! function_exists( 'wp_remote_post' ) ) {
	/**
	 * Stub del cliente HTTP. Registra cada llamada y delega en el manejador
	 * de test ($GLOBALS['amz_test']['handler']). Nunca sale a la red.
	 */
	function wp_remote_post( $url, $args = array() ) {
		$GLOBALS['amz_test']['http'][] = array( 'url' => $url, 'args' => $args );
		if ( is_callable( $GLOBALS['amz_test']['handler'] ) ) {
			return call_user_func( $GLOBALS['amz_test']['handler'], $url, $args );
		}
		return new WP_Error( 'http_request_failed', 'sin manejador de prueba' );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return ( is_array( $response ) && isset( $response['response']['code'] ) ) ? (int) $response['response']['code'] : 0;
	}
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return ( is_array( $response ) && isset( $response['body'] ) ) ? (string) $response['body'] : '';
	}
}
if ( ! function_exists( 'wc_get_product' ) ) {
	// Sin WooCommerce: Filter::products() devuelve lista vacía.
}

/* ------------------------------------------------------------------------ */
/*  $wpdb falso en memoria                                                   */
/* ------------------------------------------------------------------------ */

/**
 * Implementa solo las sentencias que emiten las clases del chat. Las sentencias
 * de wp_options (contadores) se reconocen por expresión regular; las de la tabla
 * amz_ai_chat usan un mini motor de SELECT/DELETE con WHERE (=, <, >), AND,
 * ORDER BY y LIMIT.
 */
class AMZ_Fake_WPDB {

	public $prefix  = 'wp_';
	public $options = 'wp_options';
	public $tables  = array();
	private $auto   = 0;

	public function __construct() {
		$this->tables = array(
			'wp_options'      => array(), // option_name => option_value (+ autoload)
			'wp_amz_ai_chat'  => array(),
		);
	}

	public function get_charset_collate() {
		return 'DEFAULT CHARSET=utf8mb4';
	}

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	/**
	 * Sustituye %s y %d en orden. Solo escapa comillas simples: las barras
	 * invertidas de un LIKE (esc_like) se conservan para interpretarlas después.
	 */
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%(s|d)/',
			function ( $m ) use ( &$i, $args ) {
				$v = isset( $args[ $i ] ) ? $args[ $i ] : '';
				$i++;
				if ( 'd' === $m[1] ) {
					return (string) (int) $v;
				}
				return "'" . str_replace( "'", "\\'", (string) $v ) . "'";
			},
			(string) $query
		);
	}

	public function get_var( $sql ) {
		$r = $this->run( $sql );
		return is_array( $r ) ? ( $r ? reset( $r[0] ) : null ) : $r;
	}

	public function get_results( $sql ) {
		$r = $this->run( $sql );
		if ( ! is_array( $r ) ) {
			return array();
		}
		// Igual que wpdb: filas como objetos (las clases usan $row->campo).
		return array_map( function ( $row ) {
			return (object) $row;
		}, $r );
	}

	public function query( $sql ) {
		$r = $this->run( $sql );
		return is_array( $r ) ? count( $r ) : $r;
	}

	public function insert( $table, $data, $format = null ) {
		$name = str_replace( $this->prefix, 'wp_', $table );
		$row  = $data;
		$row['id'] = ++$this->auto;
		$this->tables[ $name ][] = $row;
		return 1;
	}

	public function delete( $table, $where, $format = null ) {
		$name = $table;
		$before = count( $this->tables[ $name ] );
		$this->tables[ $name ] = array_values( array_filter( $this->tables[ $name ], function ( $row ) use ( $where ) {
			foreach ( $where as $k => $v ) {
				if ( (string) $row[ $k ] !== (string) $v ) {
					return true;
				}
			}
			return false;
		} ) );
		return $before - count( $this->tables[ $name ] );
	}

	/* ------------------------------------------------------------------ */

	/** Despacha una sentencia ya preparada. Devuelve escalar, filas o null. */
	private function run( $sql ) {
		$sql = trim( preg_replace( '/\s+/', ' ', (string) $sql ) );

		// --- wp_options: contadores de límites ----------------------------
		if ( preg_match( "/^SELECT option_value FROM wp_options WHERE option_name = '([^']*)'$/", $sql, $m ) ) {
			return $this->opt_get( $m[1] );
		}
		if ( preg_match( "/^INSERT INTO wp_options \(option_name, option_value, autoload\) VALUES \('([^']*)', '([^']*)', 'no'\) ON DUPLICATE KEY UPDATE option_value = GREATEST\(CAST\(option_value AS SIGNED\) \+ (-?\d+), 0\)$/", $sql, $m ) ) {
			$cur = $this->opt_get( $m[1] );
			$new = max( 0, ( null === $cur ? (int) $m[2] : (int) $cur ) + (int) $m[3] );
			if ( null === $cur ) {
				$new = max( 0, (int) $m[2] ); // Inserción: valor inicial.
			}
			$this->tables['wp_options'][ $m[1] ] = (string) $new;
			return 1;
		}
		if ( preg_match( "/^INSERT INTO wp_options \(option_name, option_value, autoload\) VALUES \('([^']*)', '([^']*)', 'no'\) ON DUPLICATE KEY UPDATE option_value = '([^']*)'$/", $sql, $m ) ) {
			$this->tables['wp_options'][ $m[1] ] = $m[3];
			return 1;
		}
		if ( preg_match( "/^SELECT COUNT\(\*\) FROM wp_options WHERE option_name LIKE '([^']*)' AND CAST\(option_value AS SIGNED\) > (\d+)$/", $sql, $m ) ) {
			$re = $this->like_regex( $m[1] );
			$n  = 0;
			foreach ( $this->tables['wp_options'] as $name => $val ) {
				if ( preg_match( $re, $name ) && (int) $val > (int) $m[2] ) {
					$n++;
				}
			}
			return array( array( 'COUNT(*)' => $n ) );
		}
		if ( preg_match( "/^DELETE FROM wp_options WHERE option_name LIKE '([^']*)' AND option_name NOT LIKE '([^']*)' AND CAST\(SUBSTRING_INDEX\(option_name, '_', -1\) AS UNSIGNED\) < (\d+)$/", $sql, $m ) ) {
			$re1 = $this->like_regex( $m[1] );
			$re2 = $this->like_regex( $m[2] );
			foreach ( array_keys( $this->tables['wp_options'] ) as $name ) {
				$parts = explode( '_', $name );
				$suffix = (int) end( $parts );
				if ( preg_match( $re1, $name ) && ! preg_match( $re2, $name ) && $suffix < (int) $m[3] ) {
					unset( $this->tables['wp_options'][ $name ] );
				}
			}
			return true;
		}
		if ( preg_match( "/^DELETE FROM wp_options WHERE option_name LIKE '([^']*)' AND CAST\(option_value AS SIGNED\) < (\d+)$/", $sql, $m ) ) {
			$re = $this->like_regex( $m[1] );
			foreach ( array_keys( $this->tables['wp_options'] ) as $name ) {
				if ( preg_match( $re, $name ) && (int) $this->tables['wp_options'][ $name ] < (int) $m[2] ) {
					unset( $this->tables['wp_options'][ $name ] );
				}
			}
			return true;
		}

		// --- tabla de chat: SELECT / DELETE genéricos ---------------------
		if ( preg_match( '/^SELECT (COUNT\(\*\)|[\w, ]+) FROM (\w+)(?: WHERE (.+?))?(?: ORDER BY (.+?))?(?: LIMIT (\d+))?$/', $sql, $m ) ) {
			$rows = $this->filter_rows( $m[2], isset( $m[3] ) ? $m[3] : '' );
			$rows = $this->order_rows( $rows, isset( $m[4] ) ? $m[4] : '' );
			if ( ! empty( $m[5] ) ) {
				$rows = array_slice( $rows, 0, (int) $m[5] );
			}
			if ( 'COUNT(*)' === $m[1] ) {
				return array( array( 'COUNT(*)' => count( $rows ) ) );
			}
			$cols = array_map( 'trim', explode( ',', $m[1] ) );
			$out  = array();
			foreach ( $rows as $r ) {
				$o = new stdClass();
				foreach ( $cols as $c ) {
					$o->$c = $r[ $c ];
				}
				$out[] = $o;
			}
			// get_var() usa la primera columna de la primera fila.
			return array_map( function ( $o ) {
				return (array) $o;
			}, $out ) ?: array();
		}
		if ( preg_match( '/^DELETE FROM (\w+) WHERE (.+)$/', $sql, $m ) ) {
			$table = $m[1];
			$keep  = array();
			$del   = $this->filter_rows( $table, $m[2] );
			foreach ( $this->tables[ $table ] as $row ) {
				if ( ! in_array( $row, $del, true ) ) {
					$keep[] = $row;
				}
			}
			$this->tables[ $table ] = $keep;
			return true;
		}

		trigger_error( 'AMZ_Fake_WPDB: sentencia no soportada: ' . $sql, E_USER_ERROR );
		return null;
	}

	private function opt_get( $name ) {
		return array_key_exists( $name, $this->tables['wp_options'] ) ? $this->tables['wp_options'][ $name ] : null;
	}

	/** Convierte un patrón LIKE (con \_ escapados) en expresión regular. */
	private function like_regex( $pattern ) {
		$re = '';
		$len = strlen( $pattern );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $pattern[ $i ];
			if ( '\\' === $c && $i + 1 < $len ) {
				$i++;
				$re .= preg_quote( $pattern[ $i ], '/' );
			} elseif ( '%' === $c ) {
				$re .= '.*';
			} elseif ( '_' === $c ) {
				$re .= '.';
			} else {
				$re .= preg_quote( $c, '/' );
			}
		}
		return '/^' . $re . '$/s';
	}

	/** Filtra filas de una tabla por un WHERE con condiciones unidas por AND. */
	private function filter_rows( $table, $where ) {
		$rows = isset( $this->tables[ $table ] ) ? $this->tables[ $table ] : array();
		if ( '' === trim( (string) $where ) ) {
			return $rows;
		}
		$conds = array();
		foreach ( explode( ' AND ', $where ) as $part ) {
			if ( ! preg_match( "/^(\w+) (=|<|>) (?:'([^']*)'|(-?\d+))$/", trim( $part ), $c ) ) {
				trigger_error( 'AMZ_Fake_WPDB: condición no soportada: ' . $part, E_USER_ERROR );
			}
			$conds[] = array( $c[1], $c[2], isset( $c[4] ) && '' !== $c[4] ? $c[4] : $c[3] );
		}
		return array_values( array_filter( $rows, function ( $row ) use ( $conds ) {
			foreach ( $conds as $cond ) {
				list( $col, $op, $val ) = $cond;
				$a = $row[ $col ];
				if ( '=' === $op && (string) $a !== (string) $val ) {
					return false;
				}
				if ( '<' === $op && ! ( (string) $a < (string) $val ) ) {
					return false;
				}
				if ( '>' === $op && ! ( (string) $a > (string) $val ) ) {
					return false;
				}
			}
			return true;
		} ) );
	}

	/** ORDER BY col DESC|ASC, col ... */
	private function order_rows( array $rows, $order ) {
		if ( '' === trim( (string) $order ) ) {
			return $rows;
		}
		$keys = array();
		foreach ( explode( ',', $order ) as $part ) {
			$p = preg_split( '/\s+/', trim( $part ) );
			$keys[] = array( $p[0], isset( $p[1] ) && 'DESC' === strtoupper( $p[1] ) ? -1 : 1 );
		}
		usort( $rows, function ( $x, $y ) use ( $keys ) {
			foreach ( $keys as $k ) {
				$a = $x[ $k[0] ];
				$b = $y[ $k[0] ];
				$cmp = is_numeric( $a ) && is_numeric( $b ) ? ( $a <=> $b ) : strcmp( (string) $a, (string) $b );
				if ( 0 !== $cmp ) {
					return $cmp * $k[1];
				}
			}
			return 0;
		} );
		return $rows;
	}
}

$GLOBALS['wpdb'] = new AMZ_Fake_WPDB();

/* ------------------------------------------------------------------------ */
/*  Carga de las clases reales                                               */
/* ------------------------------------------------------------------------ */

$AMZ_SHOPPER_DIR = dirname( __DIR__ ) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'shopper' . DIRECTORY_SEPARATOR;

require_once dirname( __DIR__ ) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'class-ai-security.php';
require_once $AMZ_SHOPPER_DIR . 'class-shopper-settings.php';
require_once $AMZ_SHOPPER_DIR . 'class-shopper-limits.php';
require_once $AMZ_SHOPPER_DIR . 'class-shopper-guard.php';
require_once $AMZ_SHOPPER_DIR . 'class-shopper-store.php';
require_once $AMZ_SHOPPER_DIR . 'class-shopper-filter.php';
require_once $AMZ_SHOPPER_DIR . 'class-shopper-catalog.php';
require_once $AMZ_SHOPPER_DIR . 'class-shopper-llm.php';
require_once $AMZ_SHOPPER_DIR . 'class-shopper-rest.php';

/* ------------------------------------------------------------------------ */
/*  Utilidades de test                                                       */
/* ------------------------------------------------------------------------ */

/** Devuelve el estado de los stubs y del $wpdb a cero. */
function amz_reset() {
	$GLOBALS['amz_test']['options']    = array();
	$GLOBALS['amz_test']['transients'] = array();
	$GLOBALS['amz_test']['user']       = 0;
	$GLOBALS['amz_test']['http']       = array();
	$GLOBALS['amz_test']['handler']    = null;
	$GLOBALS['amz_test']['hooks']      = array();
	$GLOBALS['amz_test']['did']        = array();
	$GLOBALS['wpdb'] = new AMZ_Fake_WPDB();
	AMZ_Shopper_Limits::$now = null;
}

/** Ajustes del chat para un test: valores por defecto más $over. */
function amz_set_settings( array $over = array() ) {
	update_option( AMZ_Shopper_Settings::OPTION, array_merge( AMZ_Shopper_Settings::defaults(), $over ) );
}

/** Registra una comprobación. */
function amz_check( array &$fails, $cond, $label ) {
	if ( ! $cond ) {
		$fails[] = $label;
	}
}

/**
 * Imprime el resultado en el formato que espera run-all.php y termina.
 *
 * @param int    $n     Número del test.
 * @param string $name  Nombre corto.
 * @param array  $fails Lista de fallos (vacía = PASS).
 */
function amz_finish( $n, $name, array $fails ) {
	if ( empty( $fails ) ) {
		echo "TEST {$n} ({$name}): PASS\n";
		exit( 0 );
	}
	echo "TEST {$n} ({$name}): FAIL\n";
	foreach ( $fails as $f ) {
		echo "  - {$f}\n";
	}
	exit( 1 );
}

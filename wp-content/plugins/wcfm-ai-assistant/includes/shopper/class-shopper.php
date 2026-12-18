<?php
/**
 * Arranque del chat IA de compras para el marketplace.
 *
 * Se invoca desde load_includes() del plugin (corre en `init`).
 */

defined( 'ABSPATH' ) || exit;

class AMZ_Shopper {

	const HANDLE = 'amz-shopper-chat';

	/** Plantillas de WCFM donde nunca se muestra el chat. */
	private static $excluded_templates = array(
		'template-wcfm-dashboard.php',
		'template-community-admin.php',
	);

	public static function init() {
		$dir = WCFM_AI_PATH . 'includes/shopper/';

		require_once $dir . 'class-shopper-settings.php';
		require_once $dir . 'class-shopper-guard.php';
		require_once $dir . 'class-shopper-limits.php';
		require_once $dir . 'class-shopper-store.php';
		require_once $dir . 'class-shopper-catalog.php';
		require_once $dir . 'class-shopper-filter.php';
		require_once $dir . 'class-shopper-llm.php';
		require_once $dir . 'class-shopper-rest.php';

		AMZ_Shopper_Store::init();
		AMZ_Shopper_Catalog::init();
		AMZ_Shopper_Settings::init();

		add_action( 'rest_api_init', array( 'AMZ_Shopper_REST', 'register_routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Indica si la página actual es pública y admite el chat.
	 *
	 * @return bool
	 */
	private static function is_public_page() {
		if ( is_admin() ) {
			return false;
		}
		if ( function_exists( 'is_wcfm_page' ) && is_wcfm_page() ) {
			return false;
		}
		if ( is_page() ) {
			$tpl = get_page_template_slug();
			if ( $tpl && in_array( basename( $tpl ), self::$excluded_templates, true ) ) {
				return false;
			}
		}
		return true;
	}

	public static function enqueue_assets() {
		if ( ! AMZ_Shopper_Settings::get( 'enabled' ) || ! self::is_public_page() ) {
			return;
		}

		$js_path  = WCFM_AI_PATH . 'assets/js/shopper-chat.js';
		$css_path = WCFM_AI_PATH . 'assets/css/shopper-chat.css';

		wp_enqueue_style(
			self::HANDLE,
			WCFM_AI_URL . 'assets/css/shopper-chat.css',
			array(),
			file_exists( $css_path ) ? filemtime( $css_path ) : WCFM_AI_VERSION
		);

		wp_enqueue_script(
			self::HANDLE,
			WCFM_AI_URL . 'assets/js/shopper-chat.js',
			array(),
			file_exists( $js_path ) ? filemtime( $js_path ) : WCFM_AI_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		$user_id = get_current_user_id();

		wp_localize_script( self::HANDLE, 'amzShopper', array(
			'rest'          => rest_url( 'amz-ai/v1/shopper/' ),
			'nonce'         => $user_id ? wp_create_nonce( 'wp_rest' ) : '',
			'userId'        => (int) $user_id,
			'welcome'       => (string) AMZ_Shopper_Settings::get( 'welcome' ),
			'whatsapp'      => (string) AMZ_Shopper_Settings::get( 'whatsapp' ),
			'imamaUrl'      => WCFM_AI_URL . 'assets/imama/',
			'assistantName' => 'Imama',
		) );
	}
}

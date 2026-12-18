<?php
/**
 * Ajustes del chat IA de compras (una sola opción: amz_ai_shopper).
 *
 * La clave de API nunca se muestra ni se guarda desde este panel: solo se indica
 * de dónde viene (constante o ajustes de WCFM AI).
 */

defined( 'ABSPATH' ) || exit;

class AMZ_Shopper_Settings {

	const OPTION = 'amz_ai_shopper';
	const GROUP  = 'amz_ai_shopper_group';
	const PAGE   = 'wcfm-ai-shopper';

	/**
	 * Valores por defecto de cada ajuste.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'         => 0,
			'guest_daily'     => 15,
			'user_daily'      => 50,
			'per_minute'      => 6,
			'daily_usd'       => 2.0,
			'usd_per_million' => 1.0,
			'retention_days'  => 90,
			'welcome'         => '¡Hola! Soy Imama, la guía virtual de Amazonia Market. Cuéntame qué buscas o pregúntame lo que necesites.',
			'whatsapp'        => '',
			'knowledge'       => '',
			'provider'        => '',
			'model'           => '',
		);
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
	}

	/**
	 * Devuelve el valor saneado de un ajuste, o su valor por defecto.
	 *
	 * @param string $key
	 * @return mixed
	 */
	public static function get( $key ) {
		$defaults = self::defaults();
		if ( ! array_key_exists( $key, $defaults ) ) {
			return null;
		}
		$stored = get_option( self::OPTION, array() );
		$raw    = ( is_array( $stored ) && array_key_exists( $key, $stored ) ) ? $stored[ $key ] : $defaults[ $key ];
		return self::clean_value( $key, $raw );
	}

	/* ------------------------------------------------------------------ */
	/*  Saneado                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Sanea un valor según su clave.
	 *
	 * @param string $key
	 * @param mixed  $value
	 * @return mixed
	 */
	private static function clean_value( $key, $value ) {
		$defaults = self::defaults();

		switch ( $key ) {
			case 'enabled':
				return (bool) $value && '0' !== $value;

			case 'guest_daily':
			case 'user_daily':
				return self::clamp_int( $value, 0, 10000, $defaults[ $key ] );

			case 'per_minute':
				return self::clamp_int( $value, 1, 600, $defaults[ $key ] );

			case 'retention_days':
				return self::clamp_int( $value, 1, 3650, $defaults[ $key ] );

			case 'daily_usd':
				return self::clamp_float( $value, 0.0, 100000.0, $defaults[ $key ] );

			case 'usd_per_million':
				return self::clamp_float( $value, 0.01, 1000.0, $defaults[ $key ] );

			case 'welcome':
				$text = trim( sanitize_text_field( (string) $value ) );
				if ( '' === $text ) {
					return $defaults[ $key ];
				}
				return mb_substr( $text, 0, 300, 'UTF-8' );

			case 'whatsapp':
				return (string) substr( preg_replace( '/\D+/', '', (string) $value ), 0, 20 );

			case 'knowledge':
				return mb_substr( sanitize_textarea_field( (string) $value ), 0, 8000, 'UTF-8' );

			case 'provider':
				$v = trim( (string) $value );
				return in_array( $v, WCFM_AI_Security::allowed_providers(), true ) ? $v : '';

			case 'model':
				return WCFM_AI_Security::sanitize_model( $value );
		}

		return $defaults[ $key ];
	}

	private static function clamp_int( $value, $min, $max, $default ) {
		if ( ! is_numeric( $value ) ) {
			return $default;
		}
		return max( $min, min( $max, (int) $value ) );
	}

	private static function clamp_float( $value, $min, $max, $default ) {
		if ( ! is_numeric( $value ) ) {
			return $default;
		}
		return round( max( $min, min( $max, (float) $value ) ), 2 );
	}

	/**
	 * Callback de sanitize para la Settings API. Recibe el formulario completo.
	 *
	 * @param mixed $input
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$out      = array();

		foreach ( $defaults as $key => $default ) {
			// Un checkbox no marcado no llega al formulario: equivale a 0.
			if ( 'enabled' === $key && ! isset( $input[ $key ] ) ) {
				$out[ $key ] = 0;
				continue;
			}
			$value       = isset( $input[ $key ] ) ? $input[ $key ] : $default;
			$out[ $key ] = self::clean_value( $key, $value );
		}

		$out['enabled'] = $out['enabled'] ? 1 : 0;

		return $out;
	}

	/* ------------------------------------------------------------------ */
	/*  Admin                                                              */
	/* ------------------------------------------------------------------ */

	public static function register_setting() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	public static function add_menu() {
		add_submenu_page(
			'woocommerce',
			'Chat IA de compras',
			'Chat IA de compras',
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Origen de la clave de API, sin mostrar su valor.
	 *
	 * @return string
	 */
	private static function api_key_source() {
		if ( defined( 'AMZ_AI_CHAT_API_KEY' ) && '' !== (string) constant( 'AMZ_AI_CHAT_API_KEY' ) ) {
			return 'constante';
		}
		$stored = get_option( 'wcfm_ai_api_key', '' );
		if ( is_string( $stored ) && '' !== trim( $stored ) ) {
			return 'base_datos';
		}
		return 'ninguna';
	}

	private static function field_name( $key ) {
		return self::OPTION . '[' . $key . ']';
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$stats  = AMZ_Shopper_Limits::stats();
		$source = self::api_key_source();
		$opt    = wp_parse_args( get_option( self::OPTION, array() ), self::defaults() );
		$providers = WCFM_AI_Security::allowed_providers();

		?>
		<div class="wrap">
			<h1>Chat IA de compras</h1>

			<?php if ( 'constante' === $source ) : ?>
				<p>La clave de API viene de la constante <code>AMZ_AI_CHAT_API_KEY</code> (no se muestra aquí).</p>
			<?php elseif ( 'base_datos' === $source ) : ?>
				<p>La clave de API viene de los ajustes de WCFM AI (no se muestra aquí).</p>
			<?php else : ?>
				<div class="notice notice-warning inline"><p>No hay clave de API configurada. El chat funcionará en modo de búsqueda por palabras clave.</p></div>
			<?php endif; ?>

			<h2>Uso de hoy</h2>
			<table class="widefat striped" style="max-width:640px">
				<tbody>
					<tr><th>Mensajes</th><td><?php echo esc_html( number_format_i18n( (int) $stats['messages_today'] ) ); ?></td></tr>
					<tr><th>Tokens</th><td><?php echo esc_html( number_format_i18n( (int) $stats['tokens_today'] ) ); ?></td></tr>
					<tr><th>Coste estimado (USD)</th><td><?php echo esc_html( number_format( (float) $stats['usd_today'], 4, '.', '' ) ); ?></td></tr>
					<tr><th>IPs bloqueadas</th><td><?php echo esc_html( number_format_i18n( (int) $stats['blocked'] ) ); ?></td></tr>
				</tbody>
			</table>

			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>

				<h2>General</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Activar chat</th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( self::field_name( 'enabled' ) ); ?>" value="1" <?php checked( (int) $opt['enabled'], 1 ); ?> />
								Mostrar el asistente de compras en la tienda
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="amz-ai-welcome">Mensaje de bienvenida</label></th>
						<td><input type="text" id="amz-ai-welcome" class="large-text" maxlength="300" name="<?php echo esc_attr( self::field_name( 'welcome' ) ); ?>" value="<?php echo esc_attr( $opt['welcome'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="amz-ai-whatsapp">WhatsApp de soporte</label></th>
						<td>
							<input type="text" id="amz-ai-whatsapp" class="regular-text" maxlength="20" name="<?php echo esc_attr( self::field_name( 'whatsapp' ) ); ?>" value="<?php echo esc_attr( $opt['whatsapp'] ); ?>" />
							<p class="description">Solo dígitos, con código de país. Ejemplo: 573001112233.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="amz-ai-knowledge">Base de conocimiento (FAQ)</label></th>
						<td>
							<textarea id="amz-ai-knowledge" class="large-text" rows="8" maxlength="8000" name="<?php echo esc_attr( self::field_name( 'knowledge' ) ); ?>"><?php echo esc_textarea( $opt['knowledge'] ); ?></textarea>
							<p class="description">Envíos, pagos y devoluciones. Máximo 8000 caracteres.</p>
						</td>
					</tr>
				</table>

				<h2>Modelo</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="amz-ai-provider">Proveedor</label></th>
						<td>
							<select id="amz-ai-provider" name="<?php echo esc_attr( self::field_name( 'provider' ) ); ?>">
								<option value="" <?php selected( $opt['provider'], '' ); ?>>Usar el de WCFM AI</option>
								<?php foreach ( $providers as $p ) : ?>
									<option value="<?php echo esc_attr( $p ); ?>" <?php selected( $opt['provider'], $p ); ?>><?php echo esc_html( $p ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="amz-ai-model">Modelo</label></th>
						<td>
							<input type="text" id="amz-ai-model" class="regular-text" maxlength="128" name="<?php echo esc_attr( self::field_name( 'model' ) ); ?>" value="<?php echo esc_attr( $opt['model'] ); ?>" />
							<p class="description">Vacío para usar el de WCFM AI.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="amz-ai-usd-million">USD por millón de tokens</label></th>
						<td><input type="number" step="0.01" min="0.01" max="1000" id="amz-ai-usd-million" name="<?php echo esc_attr( self::field_name( 'usd_per_million' ) ); ?>" value="<?php echo esc_attr( $opt['usd_per_million'] ); ?>" /></td>
					</tr>
				</table>

				<h2>Límites</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="amz-ai-guest">Mensajes diarios por visitante</label></th>
						<td><input type="number" min="0" max="10000" id="amz-ai-guest" name="<?php echo esc_attr( self::field_name( 'guest_daily' ) ); ?>" value="<?php echo esc_attr( $opt['guest_daily'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="amz-ai-user">Mensajes diarios por usuario registrado</label></th>
						<td><input type="number" min="0" max="10000" id="amz-ai-user" name="<?php echo esc_attr( self::field_name( 'user_daily' ) ); ?>" value="<?php echo esc_attr( $opt['user_daily'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="amz-ai-per-minute">Mensajes por minuto</label></th>
						<td><input type="number" min="1" max="600" id="amz-ai-per-minute" name="<?php echo esc_attr( self::field_name( 'per_minute' ) ); ?>" value="<?php echo esc_attr( $opt['per_minute'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="amz-ai-daily-usd">Tope global diario (USD)</label></th>
						<td>
							<input type="number" step="0.01" min="0" max="100000" id="amz-ai-daily-usd" name="<?php echo esc_attr( self::field_name( 'daily_usd' ) ); ?>" value="<?php echo esc_attr( $opt['daily_usd'] ); ?>" />
							<p class="description">Al alcanzarlo, el chat pasa a modo de búsqueda por palabras clave hasta el día siguiente (UTC).</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="amz-ai-retention">Conservar conversaciones (días)</label></th>
						<td><input type="number" min="1" max="3650" id="amz-ai-retention" name="<?php echo esc_attr( self::field_name( 'retention_days' ) ); ?>" value="<?php echo esc_attr( $opt['retention_days'] ); ?>" /></td>
					</tr>
				</table>

				<?php submit_button( 'Guardar cambios' ); ?>
			</form>
		</div>
		<?php
	}
}

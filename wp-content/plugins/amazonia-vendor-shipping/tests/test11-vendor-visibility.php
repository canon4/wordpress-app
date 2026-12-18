<?php
/**
 * Test Fase 11 — Validación de dirección de tienda de vendedores, visibilidad de productos
 * y blindaje contra TypeError en envíos por país de WCFM.
 *
 *   C:\xampp\php\php.exe tests\test11-vendor-visibility.php
 *
 * @package Amazonia_Vendor_Shipping
 */

define( 'ABSPATH', 1 );
define( 'AVS_TEST', 1 );

require_once __DIR__ . '/../includes/avs-functions.php';
require_once __DIR__ . '/../includes/class-avs-validation.php';

$fails = array();

// Dobles mínimos de WordPress: los metadatos salen de $GLOBALS['meta'].
$GLOBALS['meta'] = array();
function get_user_meta( $user_id, $key, $single = false ) {
	return isset( $GLOBALS['meta'][ $user_id ][ $key ] ) ? $GLOBALS['meta'][ $user_id ][ $key ] : '';
}
function absint( $n ) {
	return abs( (int) $n );
}
function delete_transient( $key ) {
	$GLOBALS['cleared'] = $key;
}
class AVS_Origin {
	public static function is_complete( $id ) {
		return ! empty( $GLOBALS['meta'][ $id ]['address_ok'] );
	}
	public static function get_origin_id( $id ) {
		return get_user_meta( $id, '_avs_envia_origin_id', true );
	}
}
class Fake_Rate {
	private $cost;
	public function __construct( $cost ) {
		$this->cost = $cost;
	}
	public function get_cost() {
		return $this->cost;
	}
}

// 1. Verificar métodos en AVS_Validation
$expected_methods = array(
	'is_vendor_address_complete',
	'filter_product_visibility',
	'exclude_incomplete_vendors_from_query',
	'filter_product_purchasable',
	'validate_add_to_cart_vendor',
	'render_incomplete_vendor_notice',
	'render_vendor_dashboard_address_notice',
	'fix_wcfm_shipping_by_country_type_error',
);

foreach ( $expected_methods as $m ) {
	if ( ! method_exists( 'AVS_Validation', $m ) ) {
		$fails[] = "Método AVS_Validation::{$m} no existe.";
	}
}

// 2. Verificar blindaje de TypeError para shipping by country
// Simular cuando la metadata es un string vacío "" (PHP 8 TypeError)
$fixed = AVS_Validation::fix_wcfm_shipping_by_country_type_error( null, 123, '_wcfmmp_shipping_by_country', true );

if ( ! is_array( $fixed ) || ! isset( $fixed[0] ) || ! is_array( $fixed[0] ) ) {
	$fails[] = "fix_wcfm_shipping_by_country_type_error no devolvió el contenedor esperado para get_user_metadata.";
} else {
	$inner = $fixed[0];
	if ( ! isset( $inner['_wcfmmp_additional_qty'] ) || $inner['_wcfmmp_additional_qty'] !== 0 ) {
		$fails[] = "_wcfmmp_additional_qty debe estar definido como 0 en el fallback.";
	}
	if ( ! isset( $inner['_wcfmmp_shipping_type_price'] ) || $inner['_wcfmmp_shipping_type_price'] !== 0 ) {
		$fails[] = "_wcfmmp_shipping_type_price debe estar definido como 0 en el fallback.";
	}
}

// Para otra meta no debe alterar el valor
$other_meta = AVS_Validation::fix_wcfm_shipping_by_country_type_error( null, 123, '_some_other_key', true );
if ( null !== $other_meta ) {
	$fails[] = "fix_wcfm_shipping_by_country_type_error no debe interceptar otras claves de metadatos.";
}

// 3. Verificar validación de dirección con función pura
$complete_addr = array(
	'street'   => 'Cra 5 # 10-20',
	'city'     => 'Florencia',
	'state'    => 'CO-CAQ',
	'country'  => 'CO',
	'postcode' => '',
);

$incomplete_addr = array(
	'street'   => '',
	'city'     => 'Florencia',
	'state'    => 'CO-CAQ',
	'country'  => 'CO',
	'postcode' => '',
);

if ( ! avs_vendor_address_complete( $complete_addr ) ) {
	$fails[] = "Dirección completa para CO debería ser válida.";
}

if ( avs_vendor_address_complete( $incomplete_addr ) ) {
	$fails[] = "Dirección sin calle no debe ser considerada válida.";
}

// 4. Tarifas por país ausentes: nunca deben llegar a WCFM como texto (TypeError)
$GLOBALS['meta'] = array(
	37 => array(),
	27 => array( '_wcfmmp_country_rates' => array( 'CO' => '0' ) ),
	28 => array( '_wcfmmp_country_rates' => '' ),
	29 => array( '_wcfmmp_state_rates' => array( 'CO' => array( 'CO-AMA' => '0' ) ) ),
	31 => array( '_wcfmmp_shipping_by_country' => array( '_free_shipping_amount' => '100000' ) ),
);
foreach ( array( 37, 28 ) as $id ) {
	if ( array( array() ) !== AVS_Validation::fix_wcfm_country_rates_type_error( null, $id, '_wcfmmp_country_rates', true ) ) {
		$fails[] = "Vendedor {$id} sin tarifas debe recibir una lista vacía.";
	}
}
if ( null !== AVS_Validation::fix_wcfm_country_rates_type_error( null, 27, '_wcfmmp_country_rates', true ) ) {
	$fails[] = 'Las tarifas guardadas no deben alterarse.';
}
if ( null !== AVS_Validation::fix_wcfm_country_rates_type_error( null, 37, '_otra', true ) ) {
	$fails[] = 'No debe interceptar otras claves.';
}

// 5. "Envío gratis" solo si la tienda lo configuró
$by_country = 'wcfmmp_product_shipping_by_country:1';
$cases      = array(
	array( 37, 0, false, 'sin tarifas y costo 0 se quita' ),
	array( 37, 5000, true, 'con costo se conserva' ),
	array( 27, 0, true, 'un 0 escrito por la tienda se conserva' ),
	array( 29, 0, true, 'con tarifa por departamento se conserva' ),
	array( 31, 0, true, 'con umbral de envío gratis se conserva' ),
	array( 0, 0, true, 'sin vendedor no se toca' ),
);
foreach ( $cases as $case ) {
	list( $id, $cost, $kept, $label ) = $case;
	$rates = array( $by_country => new Fake_Rate( $cost ), 'local_pickup:1' => new Fake_Rate( 0 ) );
	$out   = AVS_Validation::remove_unconfigured_free_shipping( $rates, array( 'vendor_id' => $id ) );
	if ( isset( $out[ $by_country ] ) !== $kept || ! isset( $out['local_pickup:1'] ) ) {
		$fails[] = "Tarifas: {$label}.";
	}
}

// 6. Quién puede vender: dirección y además origen en Envia o tarifas
$zone = array( '_wcfmmp_user_shipping_type' => 'by_zone' );
$GLOBALS['meta'] = array(
	101 => array(),
	102 => array( 'address_ok' => true ),
	103 => array( 'address_ok' => true, '_avs_envia_origin_id' => '999' ),
	104 => array( 'address_ok' => true, '_wcfmmp_country_rates' => array( 'CO' => '0' ) ),
	105 => array( 'address_ok' => true, '_wcfmmp_shipping_by_country' => array( '_wcfmmp_shipping_type_price' => '8000' ) ),
	106 => array( 'address_ok' => true, '_wcfmmp_shipping' => $zone ),
	107 => array( '_avs_envia_origin_id' => '999' ),
);
$expected = array( 101 => 'address', 102 => 'shipping', 103 => '', 104 => '', 105 => '', 106 => '', 107 => 'address' );
foreach ( $expected as $id => $want ) {
	$got = AVS_Validation::get_vendor_missing( $id );
	if ( $got !== $want ) {
		$fails[] = "Vendedor {$id}: se esperaba '{$want}' y devolvió '{$got}'.";
	}
}

$GLOBALS['cleared'] = '';
AVS_Validation::clear_cache_on_shipping_meta( 1, 102, 'nickname' );
if ( '' !== $GLOBALS['cleared'] ) {
	$fails[] = 'Una meta ajena no debe limpiar la caché.';
}
AVS_Validation::clear_cache_on_shipping_meta( 1, 102, '_avs_envia_origin_id' );
if ( 'avs_incomplete_vendor_ids' !== $GLOBALS['cleared'] ) {
	$fails[] = 'Registrar el origen debe limpiar la caché.';
}

if ( empty( $fails ) ) {
	echo "FASE 11: PASS\n";
	exit( 0 );
}

echo "FASE 11: FAIL\n";
foreach ( $fails as $f ) {
	echo "  - {$f}\n";
}
exit( 1 );

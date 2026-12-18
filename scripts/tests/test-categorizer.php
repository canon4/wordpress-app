<?php
/**
 * Pruebas de AMZ_Product_Categorizer. Sin WordPress ni base de datos.
 * Uso: php scripts/tests/test-categorizer.php  (sale 0 si pasa, 1 si falla)
 */

require_once dirname( __DIR__ ) . '/lib/class-amz-product-categorizer.php';
$reglas = require dirname( __DIR__ ) . '/data/category-rules.php';

$fallos = array();
function amz_test_check( array &$fallos, $ok, $descripcion, $detalle = '' ) {
    if ( ! $ok ) {
        $fallos[] = $descripcion . ( '' !== $detalle ? " ($detalle)" : '' );
    }
}

// Normalización.
amz_test_check( $fallos, 'arbol nino' === AMZ_Product_Categorizer::normalize( '  ÁRBOL: Niño!! ' ), 'normalize quita tildes y signos', AMZ_Product_Categorizer::normalize( '  ÁRBOL: Niño!! ' ) );
amz_test_check( $fallos, 'cafe' === AMZ_Product_Categorizer::normalize( 'Café' ), 'normalize Café => cafe' );

// Reglas.
amz_test_check( $fallos, isset( $reglas['max_new_categories'] ) && 15 === (int) $reglas['max_new_categories'], 'max_new_categories existe en reglas' );

$productos = array(
    1  => 'Aretes Colibrí.',
    2  => 'Pulsera Multicolor.',
    3  => 'Sonajeras de semilla de congolo doble tallado.',
    4  => 'Sonajero de semilla',
    5  => 'Okama: Flores Multicolor.',
    6  => 'Okama: Pendientes largos',
    7  => 'producto test',
    8  => 'Hamaca única',
    9  => 'Licor de viche',
    10 => 'Collar de semillas',
    11 => 'Pulseras',
    12 => 'Bolso de tejido',
    13 => 'Café de origen',
    14 => 'Cafés gourmet',
    15 => 'Zapatilla unica',
    16 => 'Collares de madera',
    17 => 'Chaquira: Rojo intenso',
    18 => 'Chaquira: Azul turquesa',
);

// Existente: 'aretes' (slug) con nombre 'aretes'.
$existentes = array( 'aretes' => 'aretes' );
$plan = AMZ_Product_Categorizer::plan( $productos, $existentes, $reglas );
$a    = $plan['assign'];

amz_test_check( $fallos, 'aretes' === ( $a[1] ?? null ), 'Aretes reutiliza la categoría existente', (string) ( $a[1] ?? '' ) );
amz_test_check( $fallos, ! in_array( 'Aretes', $plan['new_categories'], true ) && ! in_array( 'aretes', $plan['new_categories'], true ), 'Aretes existente no cuenta como nueva' );
amz_test_check( $fallos, 'Pulseras' === ( $a[2] ?? null ) && 'Pulseras' === ( $a[11] ?? null ), 'Pulsera y Pulseras => Pulseras' );
amz_test_check( $fallos, 'Sonajeras' === ( $a[3] ?? null ) && 'Sonajeras' === ( $a[4] ?? null ), 'Sonajeras y sonajero juntas' );
// Okama (= "collar" en el dialecto): regla propia, con el significado en el nombre,
// y NO se mezcla con la categoría genérica 'Collares'.
amz_test_check( $fallos, 'Okamas (Collares)' === ( $a[5] ?? null ) && 'Okamas (Collares)' === ( $a[6] ?? null ), 'Okama => "Okamas (Collares)" por regla' );
amz_test_check( $fallos, 2 === ( $plan['groups']['Okamas (Collares)'] ?? 0 ), 'Okamas (Collares) agrupa 2 productos' );
// Categoría AUTOMÁTICA (sin regla): una palabra compartida por 2+ productos.
amz_test_check( $fallos, 'Chaquira' === ( $a[17] ?? null ) && 'Chaquira' === ( $a[18] ?? null ), 'Chaquira automática con 2 productos' );
amz_test_check( $fallos, 2 === ( $plan['groups']['Chaquira'] ?? 0 ), 'Chaquira agrupa 2 productos' );
amz_test_check( $fallos, 'Licores' === ( $a[9] ?? null ), 'Licor de viche => Licores' );
amz_test_check( $fallos, 'Collares' === ( $a[10] ?? null ) && 'Collares' === ( $a[16] ?? null ), 'Collar y Collares => Collares' );
amz_test_check( $fallos, 'Café' === ( $a[13] ?? null ) && 'Café' === ( $a[14] ?? null ), 'Café y Cafés => Café (con tilde)' );
amz_test_check( $fallos, 'Hamacas' === ( $a[8] ?? null ), 'Hamaca única => Hamacas (regla)' );
amz_test_check( $fallos, isset( $plan['unmatched'][7] ), 'producto test queda sin clasificar' );
amz_test_check( $fallos, isset( $plan['unmatched'][15] ) && ! isset( $a[15] ), 'título único sin regla no crea categoría' );
amz_test_check( $fallos, ! in_array( 'Zapatilla', $plan['new_categories'], true ), 'no se crea categoría de 1 producto' );
amz_test_check( $fallos, in_array( 'Pulseras', $plan['new_categories'], true ), 'Pulseras aparece como nueva' );

if ( empty( $fallos ) ) {
    echo "TEST categorizer: PASS\n";
    exit( 0 );
}
echo "TEST categorizer: FAIL\n";
foreach ( $fallos as $f ) {
    echo " - $f\n";
}
exit( 1 );

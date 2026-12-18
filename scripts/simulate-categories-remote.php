<?php
/**
 * Simulación de la migración de categorías contra CUALQUIER base de datos, en SOLO LECTURA.
 *
 * No carga WordPress (cargarlo contra producción dispararía instalaciones/actualizaciones de
 * plugins que SÍ escriben). Solo ejecuta SELECT, con la sesión en modo READ ONLY, y aplica el
 * mismo categorizador y las mismas reglas que scripts/migrations/001-categorize-products.php.
 *
 * Uso (la contraseña va en la variable de entorno AMZ_SIM_PASS, nunca como argumento):
 *   php scripts/simulate-categories-remote.php --host=127.0.0.1 --port=3307 --user=USUARIO --db=wooecomerce [--prefix=wp_]
 */

if ( php_sapi_name() !== 'cli' ) {
    exit;
}

require_once __DIR__ . '/lib/class-amz-product-categorizer.php';
$reglas = require __DIR__ . '/data/category-rules.php';

$o = array( 'host' => '127.0.0.1', 'port' => '3306', 'user' => '', 'db' => '', 'prefix' => 'wp_' );
foreach ( array_slice( $argv, 1 ) as $a ) {
    if ( preg_match( '/^--(host|port|user|db|prefix)=(.*)$/', $a, $m ) ) {
        $o[ $m[1] ] = $m[2];
    }
}
$clave = (string) getenv( 'AMZ_SIM_PASS' );
if ( '' === $o['user'] || '' === $o['db'] ) {
    fwrite( STDERR, "Faltan --user y --db.\n" );
    exit( 1 );
}
if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $o['prefix'] ) ) {
    fwrite( STDERR, "Prefijo no válido.\n" );
    exit( 1 );
}

mysqli_report( MYSQLI_REPORT_OFF );
$db = mysqli_init();
mysqli_options( $db, MYSQLI_OPT_CONNECT_TIMEOUT, 10 );
if ( ! @$db->real_connect( $o['host'], $o['user'], $clave, $o['db'], (int) $o['port'] ) ) {
    fwrite( STDERR, 'No se pudo conectar: ' . $db->connect_errno . ' ' . $db->connect_error . "\n" );
    exit( 1 );
}
$db->set_charset( 'utf8mb4' );
$db->query( 'SET SESSION TRANSACTION READ ONLY' ); // Red de seguridad: el servidor rechaza cualquier escritura.

$p = $o['prefix'];
$q = function ( $sql ) use ( $db ) {
    $r = $db->query( $sql );
    if ( ! $r ) {
        fwrite( STDERR, 'Consulta fallida: ' . $db->error . "\n" );
        exit( 1 );
    }
    return $r;
};

$r = $q( "SELECT option_value FROM {$p}options WHERE option_name = 'default_product_cat'" );
$row = $r->fetch_row();
$defecto = $row ? (int) $row[0] : 0;

$productos_todos = array();
$r = $q( "SELECT ID, post_title FROM {$p}posts WHERE post_type = 'product' AND post_status IN ('publish','draft','private','pending','future')" );
while ( $f = $r->fetch_row() ) {
    $productos_todos[ (int) $f[0] ] = html_entity_decode( strip_tags( $f[1] ), ENT_QUOTES, 'UTF-8' );
}

$con_categoria_real = array();
$r = $q( "SELECT tr.object_id, tt.term_id FROM {$p}term_relationships tr JOIN {$p}term_taxonomy tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'product_cat'" );
while ( $f = $r->fetch_row() ) {
    if ( (int) $f[1] !== $defecto ) {
        $con_categoria_real[ (int) $f[0] ] = true;
    }
}

$existentes = array();
$r = $q( "SELECT t.name, t.slug FROM {$p}terms t JOIN {$p}term_taxonomy tt ON tt.term_id = t.term_id WHERE tt.taxonomy = 'product_cat'" );
while ( $f = $r->fetch_row() ) {
    $existentes[ $f[1] ] = $f[0];
}

$productos = array();
foreach ( $productos_todos as $id => $titulo ) {
    if ( ! isset( $con_categoria_real[ $id ] ) ) {
        $productos[ $id ] = $titulo;
    }
}

$plan = AMZ_Product_Categorizer::plan( $productos, $existentes, $reglas );
$max  = isset( $reglas['max_new_categories'] ) ? (int) $reglas['max_new_categories'] : 15;

echo "[simulacion-remota] BD {$o['db']} en {$o['host']}:{$o['port']} (solo lectura)\n";
echo '[simulacion-remota] productos totales=' . count( $productos_todos ) . ' con categoría real=' . count( $con_categoria_real ) . ' sin categoría real=' . count( $productos ) . "\n";
echo '[simulacion-remota] categorías existentes: ' . ( $existentes ? implode( ', ', $existentes ) : '(ninguna)' ) . "\n";
arsort( $plan['groups'] );
foreach ( $plan['groups'] as $cat => $n ) {
    $nueva  = in_array( $cat, $plan['new_categories'], true ) ? 'NUEVA' : 'ya existe';
    $ej     = array();
    foreach ( $plan['assign'] as $id => $c ) {
        if ( $c === $cat && count( $ej ) < 3 ) {
            $ej[] = $productos[ $id ];
        }
    }
    echo "[simulacion-remota] {$cat}: {$n} productos ({$nueva}) p. ej.: " . implode( ' | ', $ej ) . "\n";
}
if ( $plan['unmatched'] ) {
    echo '[simulacion-remota] SIN CLASIFICAR (' . count( $plan['unmatched'] ) . '): ' . implode( ' | ', array_slice( $plan['unmatched'], 0, 15 ) ) . "\n";
}
printf(
    "[simulacion-remota] RESUMEN categorias_nuevas=%d asignados=%d sin_clasificar=%d limite_categorias_nuevas=%d %s\n",
    count( $plan['new_categories'] ),
    count( $plan['assign'] ),
    count( $plan['unmatched'] ),
    $max,
    count( $plan['new_categories'] ) > $max ? '=> ABORTARIA (demasiadas categorias nuevas)' : '=> se aplicaria'
);

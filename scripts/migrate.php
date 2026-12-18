<?php
/**
 * Runner de migraciones (solo CLI).
 *
 * Uso:
 *   php scripts/migrate.php            -> SIMULACIÓN (no escribe nada)
 *   php scripts/migrate.php --apply    -> aplica los cambios
 *   php scripts/migrate.php --dry-run  -> simulación explícita
 *
 * Variables de entorno:
 *   AMZ_MIGRATE=off         -> no hace nada.
 *   WORDPRESS_DB_HOST, WORDPRESS_DB_USER, WORDPRESS_DB_PASSWORD, WORDPRESS_DB_NAME
 *                           -> si existe WORDPRESS_DB_HOST (contenedor), espera a la BD antes de cargar WordPress.
 *
 * Siempre termina con código 0 para no bloquear el arranque del contenedor.
 */

if ( php_sapi_name() !== 'cli' ) {
    exit;
}

$argumentos = isset( $argv ) ? array_slice( $argv, 1 ) : array();
$dry_run    = in_array( '--dry-run', $argumentos, true );
$aplicar    = in_array( '--apply', $argumentos, true ) && ! $dry_run;
$modo       = $aplicar ? 'apply' : 'simulacion';
$prefijo    = '[amz-migrate]';

if ( 'off' === getenv( 'AMZ_MIGRATE' ) ) {
    echo "$prefijo AMZ_MIGRATE=off: no se ejecuta ninguna migración.\n";
    exit( 0 );
}

echo "$prefijo Modo: $modo\n";

// 1) En el contenedor, esperar a que la base de datos acepte conexiones.
$host_env = getenv( 'WORDPRESS_DB_HOST' );
if ( false !== $host_env && '' !== $host_env ) {
    $host = $host_env;
    $port = 3306;
    if ( preg_match( '/^(.+):(\d+)$/', $host_env, $m ) ) {
        $host = $m[1];
        $port = (int) $m[2];
    }
    $usuario  = (string) getenv( 'WORDPRESS_DB_USER' );
    $clave    = (string) getenv( 'WORDPRESS_DB_PASSWORD' );
    $nombre   = (string) getenv( 'WORDPRESS_DB_NAME' );

    $conectado = false;
    if ( function_exists( 'mysqli_report' ) ) {
        mysqli_report( MYSQLI_REPORT_OFF );
    }
    for ( $intento = 1; $intento <= 12 && ! $conectado; $intento++ ) {
        try {
            $enlace = @new mysqli( $host, $usuario, $clave, $nombre, $port );
            if ( ! $enlace->connect_errno ) {
                $conectado = true;
                $enlace->close();
                break;
            }
        } catch ( Throwable $e ) {
            // Se reintenta.
        }
        if ( $intento < 12 ) {
            echo "$prefijo Esperando a la base de datos (intento $intento/12)...\n";
            sleep( 5 );
        }
    }
    if ( ! $conectado ) {
        echo "$prefijo AVISO: la base de datos no respondió tras 12 intentos. Migraciones omitidas.\n";
        exit( 0 );
    }
}

// 2) Cargar WordPress.
if ( ! defined( 'WP_USE_THEMES' ) ) {
    define( 'WP_USE_THEMES', false );
}
require dirname( __DIR__ ) . '/wp-load.php';

global $wpdb;

// 3) Bloqueo para que dos arranques no ejecuten migraciones a la vez.
$lock = $wpdb->get_var( "SELECT GET_LOCK('amz_migrations', 0)" );
if ( '1' !== (string) $lock ) {
    echo "$prefijo Otro proceso ya está ejecutando migraciones. Se sale sin hacer nada.\n";
    exit( 0 );
}

// 4) Ejecutar migraciones en orden.
$archivos = glob( __DIR__ . '/migrations/*.php' );
sort( $archivos, SORT_STRING );

$total = array( 'categorias_nuevas' => 0, 'asignados' => 0, 'sin_clasificar' => 0 );
$errores  = 0;
$abortado = false;
$detalle  = array();

foreach ( (array) $archivos as $archivo ) {
    $nombre = basename( $archivo );
    echo "$prefijo Ejecutando $nombre ...\n";
    try {
        $migracion = require $archivo;
        if ( ! is_callable( $migracion ) ) {
            throw new RuntimeException( 'el archivo no devuelve una función' );
        }
        $r = $migracion( array( 'apply' => $aplicar ) );
        $estado = isset( $r['status'] ) ? $r['status'] : 'desconocido';
        echo "$prefijo $nombre: estado=$estado\n";
        if ( 'abortado' === $estado ) {
            $abortado = true;
            echo "$prefijo $nombre: motivo: " . ( isset( $r['motivo'] ) ? $r['motivo'] : '-' ) . "\n";
        }
        foreach ( $total as $k => $_ ) {
            $total[ $k ] += isset( $r[ $k ] ) ? (int) $r[ $k ] : 0;
        }
        if ( ! empty( $r['detalle'] ) && is_array( $r['detalle'] ) ) {
            foreach ( $r['detalle'] as $cat => $cant ) {
                $detalle[ $cat ] = ( isset( $detalle[ $cat ] ) ? $detalle[ $cat ] : 0 ) + (int) $cant;
            }
        }
    } catch ( Throwable $e ) {
        $errores++;
        echo "$prefijo ERROR en $nombre (no bloqueante): " . $e->getMessage() . "\n";
    }
}

// 5) Detalle por categoría y resumen.
arsort( $detalle );
foreach ( $detalle as $cat => $cant ) {
    echo "$prefijo DETALLE $cat: $cant\n";
}

$estado_final = $abortado ? 'abortado' : ( $errores ? 'con-errores' : 'ok' );
$resumen = sprintf(
    '%s RESUMEN modo=%s estado=%s categorias_nuevas=%d asignados=%d sin_clasificar=%d errores=%d',
    $prefijo,
    $modo,
    $estado_final,
    $total['categorias_nuevas'],
    $total['asignados'],
    $total['sin_clasificar'],
    $errores
);
echo $resumen . "\n";

// 6) Guardar último resultado (solo en modo apply).
if ( $aplicar && function_exists( 'update_option' ) ) {
    update_option(
        'amz_migrate_last_run',
        array(
            'fecha'   => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
            'resumen' => $resumen,
            'detalle' => $detalle,
        ),
        false
    );
}

$wpdb->get_var( "SELECT RELEASE_LOCK('amz_migrations')" );
exit( 0 );

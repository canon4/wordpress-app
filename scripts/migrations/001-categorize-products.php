<?php
/**
 * Migración 001: asigna categorías (product_cat) a los productos que NO tienen
 * categoría real, deduciéndola de su nombre.
 *
 * Solo toca productos sin categoría real (ninguna, o solo la categoría por defecto).
 * Nunca modifica productos que ya tienen una categoría propia.
 *
 * Requiere WordPress cargado (lo carga scripts/migrate.php).
 */

require_once dirname( __DIR__ ) . '/lib/class-amz-product-categorizer.php';

return function ( array $opts ): array {
    $aplicar = ! empty( $opts['apply'] );
    $reglas  = require dirname( __DIR__ ) . '/data/category-rules.php';
    $maximo  = isset( $reglas['max_new_categories'] ) ? (int) $reglas['max_new_categories'] : 15;
    $defecto = (int) get_option( 'default_product_cat', 0 );

    $vacio = array(
        'categorias_nuevas' => 0,
        'asignados'         => 0,
        'sin_clasificar'    => 0,
        'detalle'           => array(),
    );

    // 1) Productos sin categoría real.
    $ids = get_posts( array(
        'post_type'      => 'product',
        'post_status'    => array( 'publish', 'draft', 'private', 'pending', 'future' ),
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'no_found_rows'  => true,
    ) );

    $productos = array();
    foreach ( $ids as $id ) {
        $terminos = wp_get_object_terms( $id, 'product_cat', array( 'fields' => 'ids' ) );
        if ( is_wp_error( $terminos ) ) {
            continue;
        }
        $reales = array_diff( array_map( 'intval', $terminos ), array( $defecto ) );
        if ( empty( $reales ) ) {
            $productos[ $id ] = html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES, 'UTF-8' );
        }
    }

    // 2) Categorías existentes.
    $terminos_cat = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
    if ( is_wp_error( $terminos_cat ) ) {
        return array_merge( $vacio, array(
            'status' => 'abortado',
            'motivo' => 'No se pudieron leer las categorías: ' . $terminos_cat->get_error_message(),
        ) );
    }
    $existentes = array();
    $id_por_nombre = array();
    foreach ( $terminos_cat as $t ) {
        $existentes[ $t->slug ] = $t->name;
        $id_por_nombre[ $t->name ] = (int) $t->term_id;
    }

    // 3) Plan (función pura).
    $plan = AMZ_Product_Categorizer::plan( $productos, $existentes, $reglas );

    $resultado = array(
        'status'            => $aplicar ? 'aplicado' : 'simulacion',
        'categorias_nuevas' => count( $plan['new_categories'] ),
        'asignados'         => count( $plan['assign'] ),
        'sin_clasificar'    => count( $plan['unmatched'] ),
        'detalle'           => $plan['groups'],
        'nombres_nuevas'    => $plan['new_categories'],
        'sin_clasificar_titulos' => array_values( $plan['unmatched'] ),
    );

    // 4) Protección: demasiadas categorías nuevas => no aplicar nada.
    if ( count( $plan['new_categories'] ) > $maximo ) {
        return array_merge( $resultado, array(
            'status'    => 'abortado',
            'motivo'    => sprintf(
                'El plan crea %d categorías nuevas (máximo permitido %d). Revisa scripts/data/category-rules.php.',
                count( $plan['new_categories'] ),
                $maximo
            ),
            'asignados' => 0,
        ) );
    }

    if ( ! $aplicar ) {
        return $resultado;
    }

    // 5) Aplicar: crear categorías faltantes y asignar.
    foreach ( $plan['new_categories'] as $nombre ) {
        if ( isset( $id_por_nombre[ $nombre ] ) ) {
            continue;
        }
        $ins = wp_insert_term( $nombre, 'product_cat' );
        if ( is_wp_error( $ins ) ) {
            $ex = term_exists( $nombre, 'product_cat' );
            if ( ! $ex ) {
                continue;
            }
            $id_por_nombre[ $nombre ] = (int) ( is_array( $ex ) ? $ex['term_id'] : $ex );
        } else {
            $id_por_nombre[ $nombre ] = (int) $ins['term_id'];
        }
    }

    $asignados = 0;
    $tocadas   = array();
    foreach ( $plan['assign'] as $pid => $nombre ) {
        if ( ! isset( $id_por_nombre[ $nombre ] ) ) {
            continue;
        }
        $tid = $id_por_nombre[ $nombre ];
        $r   = wp_set_object_terms( $pid, array( $tid ), 'product_cat', false );
        if ( is_wp_error( $r ) ) {
            continue;
        }
        $asignados++;
        $tocadas[ $tid ] = true;
        clean_object_term_cache( $pid, 'product' );
    }

    if ( ! empty( $tocadas ) ) {
        clean_term_cache( array_keys( $tocadas ), 'product_cat' );
    }
    if ( function_exists( 'wp_cache_flush_group' ) ) {
        wp_cache_flush_group( 'product_cat' );
    }
    delete_transient( 'amz_ai_catalog' );

    return array_merge( $resultado, array( 'asignados' => $asignados ) );
};

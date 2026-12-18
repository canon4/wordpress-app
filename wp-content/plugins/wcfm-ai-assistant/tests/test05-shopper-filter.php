<?php
/**
 * Test 5 — Filtros del chat de compras: saneado contra el catálogo, precios,
 * orderby, entradas basura y URL de la tienda. Sin WordPress ni base de datos.
 *
 *   C:\xampp\php\php.exe tests\test05-shopper-filter.php
 *
 * @package WCFM_AI_Assistant
 */

require __DIR__ . '/shopper-bootstrap.php';

$fails = array();
$F     = 'AMZ_Shopper_Filter';

$terms = array(
	'categories'  => array(
		'collares' => 'Collares', 'aretes' => 'Aretes', 'mochilas' => 'Mochilas',
		'ceramica' => 'Cerámica', 'tapetes' => 'Tapetes', 'cestos' => 'Cestos',
		'hamacas'  => 'Hamacas',
	),
	'comunidades' => array( 'ticuna' => 'Ticuna', 'uitoto' => 'Uitoto' ),
	'atributos'   => array( 'tejido-a-mano' => 'Tejido a mano', '123' => 'Numérico' ),
);

/* --- Slugs inventados y repetidos --------------------------------------- */
$f = $F::sanitize( array( 'categories' => array( 'collares', 'inventado', 'aretes', 'collares' ) ), $terms );
amz_check( $fails, array( 'collares', 'aretes' ) === $f['categories'], 'Slugs inventados deben descartarse y los repetidos colapsarse.' );
amz_check( $fails, 'inventado' === $f['search'], 'Un slug inventado que no casa con ningún nombre pasa al texto de búsqueda.' );

$f = $F::sanitize( array( 'categories' => array( 'collares', 'aretes', 'mochilas', 'ceramica', 'tapetes', 'cestos', 'hamacas' ) ), $terms );
amz_check( $fails, 5 === count( $f['categories'] ), 'Cada lista admite como máximo 5 slugs.' );

$f = $F::sanitize( array( 'comunidades' => array( 'ticuna', 'maiz-inexistente' ), 'atributos' => array( 'tejido-a-mano', 'otro' ) ), $terms );
amz_check( $fails, array( 'ticuna' ) === $f['comunidades'], 'Comunidades: solo slugs de pa_comunidad.' );
amz_check( $fails, array( 'tejido-a-mano' ) === $f['atributos'], 'Atributos: solo slugs de pa_atributos.' );

$f = $F::sanitize( array( 'categories' => array( 'ticuna' ) ), $terms );
amz_check( $fails, array() === $f['categories'], 'Un slug de comunidad no es válido como categoría.' );

$f = $F::sanitize( array( 'atributos' => array( 123 ) ), $terms );
amz_check( $fails, array( '123' ) === $f['atributos'], 'Un slug numérico válido debe conservarse como texto.' );

/* --- Entradas basura ----------------------------------------------------- */
$garbage = array(
	'categories' => array( array( 'collares' ), null, 3.5, true, new stdClass(), "collares' OR 1=1 --" ),
);
$f = $F::sanitize( $garbage, $terms );
amz_check( $fails, array() === $f['categories'], 'Elementos no textuales o con inyección deben descartarse.' );

$f = $F::sanitize( 'no es json', $terms );
amz_check( $fails, $F::is_empty( $f ), 'Cadena que no es JSON debe dar filtros vacíos.' );

$f = $F::sanitize( null, $terms );
amz_check( $fails, $F::is_empty( $f ), 'null debe dar filtros vacíos.' );

$f = $F::sanitize( 42, $terms );
amz_check( $fails, $F::is_empty( $f ), 'Un entero debe dar filtros vacíos.' );

$f = $F::sanitize( array( 'categories' => 'collares' ), $terms );
amz_check( $fails, array() === $f['categories'], 'categories debe ser una lista, no un string.' );

$f = $F::sanitize( '{"categories":["aretes"],"min_price":10}', $terms );
amz_check( $fails, array( 'aretes' ) === $f['categories'] && 10 === $f['min_price'], 'Una cadena JSON válida debe decodificarse y sanearse.' );

$f = $F::sanitize( array( 'search' => array( 'x' ) ), $terms );
amz_check( $fails, '' === $f['search'], 'search como array debe quedar vacío.' );

/* --- Búsqueda: tope y limpieza ------------------------------------------ */
$f = $F::sanitize( array( 'search' => str_repeat( 'collar ', 30 ) ), $terms );
amz_check( $fails, mb_strlen( $f['search'], 'UTF-8' ) <= 80, 'search debe acotarse a 80 caracteres.' );

$f = $F::sanitize( array( 'search' => '<b>collar</b> <script>x</script>' ), $terms );
amz_check( $fails, false === strpos( $f['search'], '<' ), 'search no debe contener HTML.' );

$f = $F::sanitize( array( 'search' => '<<<DATOS_CLIENTE>>> collar' ), $terms );
amz_check( $fails, false === strpos( $f['search'], '<<<' ) && false === strpos( $f['search'], '>>>' ), 'search debe neutralizar los delimitadores de datos.' );

/* --- Precios ------------------------------------------------------------- */
$f = $F::sanitize( array( 'min_price' => '100', 'max_price' => 500 ), $terms );
amz_check( $fails, 100 === $f['min_price'] && 500 === $f['max_price'], 'Precios numéricos (texto o entero) deben aceptarse.' );

$f = $F::sanitize( array( 'min_price' => 900, 'max_price' => 50 ), $terms );
amz_check( $fails, 50 === $f['min_price'] && 900 === $f['max_price'], 'Si min > max deben intercambiarse.' );

$f = $F::sanitize( array( 'min_price' => -5, 'max_price' => 'abc' ), $terms );
amz_check( $fails, null === $f['min_price'] && null === $f['max_price'], 'Precios negativos o no numéricos deben ser null.' );

$f = $F::sanitize( array( 'max_price' => 1000000001 ), $terms );
amz_check( $fails, null === $f['max_price'], 'Precios por encima de 1e9 deben ser null.' );

$f = $F::sanitize( array( 'max_price' => 1000000000 ), $terms );
amz_check( $fails, 1000000000 === $f['max_price'], 'El precio 1e9 exacto es válido.' );

$f = $F::sanitize( array( 'min_price' => 1500.7 ), $terms );
amz_check( $fails, 1501 === $f['min_price'], 'Precios decimales deben redondearse a entero.' );

$f = $F::sanitize( array( 'min_price' => true, 'max_price' => array( 5 ) ), $terms );
amz_check( $fails, null === $f['min_price'] && null === $f['max_price'], 'Booleanos y arrays como precio deben ser null.' );

$f = $F::sanitize( array( 'min_price' => INF ), $terms );
amz_check( $fails, null === $f['min_price'], 'Infinito como precio debe ser null.' );

$f = $F::sanitize( array( 'min_price' => 0 ), $terms );
amz_check( $fails, 0 === $f['min_price'], 'El precio 0 es válido.' );

/* --- orderby ------------------------------------------------------------- */
foreach ( array( 'price', 'price-desc', 'date', 'popularity', 'rating' ) as $ob ) {
	$f = $F::sanitize( array( 'orderby' => $ob ), $terms );
	amz_check( $fails, $ob === $f['orderby'], "orderby '{$ob}' debe aceptarse." );
}
foreach ( array( 'PRICE', 'hack', "price; DROP TABLE x", 'meta_value', 5 ) as $ob ) {
	$f = $F::sanitize( array( 'orderby' => $ob ), $terms );
	amz_check( $fails, '' === $f['orderby'], 'orderby fuera de la lista blanca debe descartarse (' . var_export( $ob, true ) . ').' );
}

/* --- Forma completa y is_empty ------------------------------------------ */
$empty = $F::empty_filters();
amz_check( $fails, $F::is_empty( $empty ), 'empty_filters() debe contar como vacío.' );
amz_check( $fails, array_keys( $empty ) === array( 'search', 'categories', 'comunidades', 'atributos', 'min_price', 'max_price', 'orderby' ), 'La forma de filtros debe tener las 7 claves del contrato.' );

$f = $F::sanitize( array( 'search' => 'mochila' ), $terms );
amz_check( $fails, ! $F::is_empty( $f ), 'Un filtro de búsqueda no es vacío.' );

$f = $F::sanitize( array( 'categories' => array( 'inventado' ) ), $terms );
amz_check( $fails, array() === $f['categories'] && 'inventado' === $f['search'], 'Un slug inventado no genera categoría: su texto va a la búsqueda.' );

/* --- shop_url ------------------------------------------------------------ */
$base = 'https://tienda.example.com/tienda/';
amz_check( $fails, $base === $F::shop_url( $empty ), 'Sin filtros, shop_url debe ser la página de la tienda.' );

$f = array(
	'search'      => 'collar de semillas',
	'categories'  => array( 'collares', 'aretes' ),
	'comunidades' => array( 'ticuna' ),
	'atributos'   => array(),
	'min_price'   => 10,
	'max_price'   => 200,
	'orderby'     => 'price',
);
$url = $F::shop_url( $f );
amz_check( $fails, 0 === strpos( $url, $base . '?' ), 'shop_url debe partir de la página de la tienda.' );
amz_check( $fails, false !== strpos( $url, 's=collar%20de%20semillas' ), 'shop_url debe codificar la búsqueda con rawurlencode.' );
amz_check( $fails, false !== strpos( $url, 'post_type=product' ), 'shop_url con búsqueda debe añadir post_type=product.' );
amz_check( $fails, false !== strpos( $url, 'product_cat=collares,aretes' ), 'shop_url debe unir categorías con coma.' );
amz_check( $fails, false !== strpos( $url, 'filter_comunidad=ticuna&query_type_comunidad=or' ), 'shop_url debe usar comunidades con OR.' );
amz_check( $fails, false === strpos( $url, 'filter_atributos' ), 'shop_url no debe incluir atributos vacíos.' );
amz_check( $fails, false !== strpos( $url, 'min_price=10' ) && false !== strpos( $url, 'max_price=200' ), 'shop_url debe incluir precios.' );
amz_check( $fails, false !== strpos( $url, 'orderby=price' ), 'shop_url debe incluir orderby.' );

$inj = $F::shop_url( $F::sanitize( array( 'search' => 'x&evil=1 #frag' ), $terms ) );
amz_check( $fails, false === strpos( $inj, '&evil=1' ) && false === strpos( $inj, ' ' ), 'La búsqueda no debe poder inyectar parámetros en la URL.' );

$tax = $F::sanitize( array( 'atributos' => array( 'tejido-a-mano' ) ), $terms );
amz_check( $fails, false !== strpos( $F::shop_url( $tax ), 'filter_atributos=tejido-a-mano&query_type_atributos=or' ), 'shop_url debe usar atributos con OR.' );

amz_check( $fails, 'tienda.example.com' === parse_url( $url, PHP_URL_HOST ), 'shop_url debe quedarse en el host del sitio.' );

/* --- price_text: textos de lectores de pantalla fuera (regresión) -------- */
$offer = '<del aria-hidden="true"><span class="woocommerce-Price-amount amount"><bdi>$100</bdi></span></del>'
	. ' <span class="screen-reader-text">Original price was: $100.</span>'
	. ' <ins aria-hidden="true"><span class="woocommerce-Price-amount amount"><bdi>$80</bdi></span></ins>'
	. '<span class="screen-reader-text">Current price is: $80.</span>';
$p = $F::price_text( $offer );
amz_check( $fails, false === stripos( $p, 'original price' ) && false === stripos( $p, 'current price' ), 'price_text: no debe incluir los textos de oferta para lectores de pantalla.' );
amz_check( $fails, false !== strpos( $p, '$100' ) && false !== strpos( $p, '$80' ), 'price_text: debe conservar los precios de la oferta.' );
amz_check( $fails, false === strpos( $p, '<' ), 'price_text: sin etiquetas HTML.' );

$range = '<span class="woocommerce-Price-amount amount"><bdi>$10</bdi></span> &ndash; <span class="woocommerce-Price-amount amount"><bdi>$50</bdi></span>'
	. '<span class="screen-reader-text">Price range: $10 through $50.</span>';
$p = $F::price_text( $range );
amz_check( $fails, false === stripos( $p, 'price range' ) && false === stripos( $p, 'through' ), 'price_text: un rango no debe incluir "Price range".' );
amz_check( $fails, false !== strpos( $p, '$10' ) && false !== strpos( $p, '$50' ), 'price_text: un rango debe conservar sus dos precios.' );
amz_check( $fails, '$10 – $50' === $p, 'price_text: el rango queda "$10 – $50".' );
amz_check( $fails, '$120' === $F::price_text( '<span class="woocommerce-Price-amount amount"><bdi>$120</bdi></span>' ), 'price_text: precio simple sin cambios.' );

/* --- normalize_text y stem ----------------------------------------------- */
amz_check( $fails, 'aretes artesanales' === $F::normalize_text( 'Árëtés  ARTESANALES!!' ), 'normalize_text: minúsculas, sin tildes y sin puntuación.' );
amz_check( $fails, 'ceramica' === $F::normalize_text( 'Cerámica' ), 'normalize_text: quita la tilde de Cerámica.' );
amz_check( $fails, 'ano' === $F::normalize_text( 'Año' ), 'normalize_text: la eñe pasa a n.' );
amz_check( $fails, 'aret' === $F::stem( 'aretes' ), 'stem: aretes => aret.' );
amz_check( $fails, 'sonajero' === $F::stem( 'sonajeros' ), 'stem: sonajeros => sonajero.' );
amz_check( $fails, 'collar' === $F::stem( 'collar' ), 'stem: una palabra sin s final no cambia.' );
amz_check( $fails, 'mas' === $F::stem( 'mas' ), 'stem: palabras de 3 letras o menos no cambian.' );

/* --- Nombre en lugar de slug --------------------------------------------- */
$f = $F::sanitize( array( 'categories' => array( 'Aretes' ) ), $terms );
amz_check( $fails, array( 'aretes' ) === $f['categories'] && '' === $f['search'], 'Un nombre de categoría ("Aretes") casa con su slug real.' );

$f = $F::sanitize( array( 'categories' => array( 'Cerámica' ) ), $terms );
amz_check( $fails, array( 'ceramica' ) === $f['categories'], 'Un nombre con tilde ("Cerámica") casa con su slug.' );

$f = $F::sanitize( array( 'categories' => array( 'aretes artesanales' ) ), $terms );
amz_check( $fails, array( 'aretes' ) === $f['categories'], 'Una frase que contiene el nombre de una categoría casa con ella.' );

$f = $F::sanitize( array( 'search' => 'Collar rojo', 'atributos' => array( 'rojo grande' ) ), $terms );
amz_check( $fails, 'Collar rojo grande' === $f['search'], 'El texto añadido a la búsqueda no repite palabras ya presentes.' );

$f = $F::sanitize( array( 'search' => 'x', 'atributos' => array( str_repeat( 'palabra', 40 ) ) ), $terms );
amz_check( $fails, mb_strlen( $f['search'], 'UTF-8' ) <= 80, 'El texto de búsqueda añadido no supera 80 caracteres.' );

/* --- Búsqueda aproximada por nombre -------------------------------------- */
$F::$titles = array(
	1 => 'Aretes en chaquira',
	2 => 'Sonajero Embera',
	3 => 'Collar de semillas',
	4 => 'Canasto tejido',
);
amz_check( $fails, array( 1 ) === $F::fuzzy_ids( 'aretes artesanales' ), 'Fuzzy: "aretes artesanales" encuentra "Aretes en chaquira".' );
amz_check( $fails, array( 2 ) === $F::fuzzy_ids( 'sonajeros' ), 'Fuzzy: "sonajeros" encuentra "Sonajero Embera".' );
amz_check( $fails, array( 3 ) === $F::fuzzy_ids( 'colar' ), 'Fuzzy: la errata "colar" encuentra "Collar de semillas".' );
amz_check( $fails, array() === $F::fuzzy_ids( 'zzzz' ), 'Fuzzy: una consulta sin parecido no devuelve nada.' );
amz_check( $fails, array() === $F::fuzzy_ids( 'de en' ), 'Fuzzy: palabras de menos de 3 letras no cuentan.' );

/* --- Escalera de búsqueda con un runner simulado -------------------------- */
$base_f = $F::empty_filters();

// a. Exacto: la consulta estricta encuentra algo (sin nombres extra en titles).
$F::$titles = array();
$F::$runner = function () { return array( 'ids' => array( 9, 8 ), 'total' => 2 ); };
$r = $F::find( array_merge( $base_f, array( 'search' => 'aretes', 'categories' => array( 'aretes' ) ) ) );
amz_check( $fails, 'exact' === $r['mode'] && 2 === $r['total'] && 'aretes' === $r['effective']['search'], 'Escalera (a): con resultados exactos, mode exact y effective igual a los filtros.' );

// b. Sin texto: la categoría existe pero el texto no casa (sin nombres que casen).
$F::$titles = array();
$F::$runner = function ( $f ) {
	if ( '' !== $f['search'] ) { return array( 'ids' => array(), 'total' => 0 ); }
	return ! empty( $f['categories'] ) ? array( 'ids' => array( 1, 2, 3 ), 'total' => 3 ) : array( 'ids' => array(), 'total' => 0 );
};
$r = $F::find( array_merge( $base_f, array( 'search' => 'aretes artesanales', 'categories' => array( 'aretes' ) ) ) );
amz_check( $fails, 'without_text' === $r['mode'] && 3 === $r['total'], 'Escalera (b): sin coincidencia con el texto, se muestra la categoría (without_text).' );
amz_check( $fails, '' === $r['effective']['search'] && array( 'aretes' ) === $r['effective']['categories'], 'Escalera (b): effective no lleva el texto que no casó.' );

// c. Aproximada: nada estricto, pero el nombre se parece.
$F::$runner = function () { return array( 'ids' => array(), 'total' => 0 ); };
$F::$titles = array( 1 => 'Aretes en chaquira', 2 => 'Sonajero Embera' );
// "aretas" es una errata: no casa por nombre (puntuación 0 sin Levenshtein), solo la aproximada.
$r = $F::find( array_merge( $base_f, array( 'search' => 'aretas artesanales' ) ) );
amz_check( $fails, 'fuzzy' === $r['mode'] && 1 === $r['total'], 'Escalera (c): sin coincidencia estricta, búsqueda aproximada (fuzzy).' );
amz_check( $fails, 'aretas artesanales' === $r['effective']['search'], 'Escalera (c): effective.search son las palabras de la consulta.' );

// d. Nada.
$r = $F::find( array_merge( $base_f, array( 'search' => 'zzzz' ) ) );
amz_check( $fails, 'none' === $r['mode'] && 0 === $r['total'] && array() === $r['items'], 'Escalera (d): sin nada parecido, mode none y lista vacía.' );

/* --- Palabras genéricas y búsqueda por nombre fuera de la categoría ------- */
$clean = $F::clean_search( 'quiero aretes artesanales para mi mamá' );
amz_check( $fails, 'aretes mi mamá' === $clean, 'clean_search: quita genéricas y conserva el resto (' . $clean . ').' );
amz_check( $fails, '' === $F::clean_search( 'de la para' ), 'clean_search: solo genéricas => cadena vacía.' );
amz_check( $fails, 'aretes' === $F::clean_search( 'aretes' ), 'clean_search: sin genéricas no cambia el texto.' );

$f = $F::sanitize( array( 'search' => 'artesanales' ), $terms );
amz_check( $fails, 'artesanales' === $f['search'], 'sanitize: si solo hay genéricas y no hay otros filtros, conserva el texto original.' );

$f = $F::sanitize( array( 'search' => 'artesanales', 'categories' => array( 'aretes' ) ), $terms );
amz_check( $fails, '' === $f['search'], 'sanitize: genéricas + categoría => búsqueda vacía.' );

$f = $F::sanitize( array( 'search' => 'aretes artesanales' ), $terms );
amz_check( $fails, 'aretes' === $f['search'], 'sanitize: "aretes artesanales" queda en "aretes".' );

$F::$titles = array(
	11 => 'Aretes Colibrí.',
	12 => 'Aretes Girasoles.',
	13 => 'Aretes Guacamayas.',
	14 => 'Aretes lluvia multicolor.',
	21 => 'Okama: Florecitas',
	22 => 'Pulsera Multicolor.',
	23 => 'Sonajeras de semilla de congolo doble tallado.',
);
// Solo 11 y 12 están en la categoría "aretes" o contienen "artesanales" (la consulta estricta).
$F::$runner = function ( $f ) {
	$in_cat = empty( $f['categories'] ) || in_array( 'aretes', $f['categories'], true );
	$hit    = '' !== $f['search'] && false !== strpos( $f['search'], 'aretes' );
	return ( $hit && $in_cat ) ? array( 'ids' => array( 11, 12 ), 'total' => 2 ) : array( 'ids' => array(), 'total' => 0 );
};
$search_ids = new ReflectionMethod( $F, 'search_ids' );
$search_ids->setAccessible( true );

$f = $F::sanitize( array( 'search' => 'aretes artesanales' ), $terms );
$r = $F::find( $f );
amz_check( $fails, 'exact' === $r['mode'] && 4 === $r['total'], 'Nombres: "aretes artesanales" devuelve los 4 aretes (total 4).' );
amz_check( $fails, array( 11, 12, 13, 14 ) === $search_ids->invoke( null, $f ), 'Nombres: primero los exactos (11, 12) y luego los que solo casan por nombre.' );

$f = $F::sanitize( array( 'search' => 'aretes' ), $terms );
$r = $F::find( $f );
amz_check( $fails, 4 === $r['total'] && 'exact' === $r['mode'], 'Nombres: "aretes" devuelve los 4 aretes.' );

$f = $F::sanitize( array( 'search' => 'aretes', 'categories' => array( 'mochilas' ) ), $terms );
$r = $F::find( $f );
amz_check( $fails, 4 === $r['total'] && 'exact' === $r['mode'], 'Nombres: aunque la categoría pedida no tenga aretes, se encuentran por nombre.' );

$f = $F::sanitize( array( 'search' => 'okama' ), $terms );
amz_check( $fails, 1 === F_total( $F::find( $f ) ), 'Nombres: "okama" encuentra "Okama: Florecitas".' );

$f = $F::sanitize( array( 'search' => 'sonajeras' ), $terms );
amz_check( $fails, 1 === F_total( $F::find( $f ) ), 'Nombres: "sonajeras" encuentra "Sonajeras de semilla...".' );

$f = $F::sanitize( array( 'search' => 'multicolor' ), $terms );
amz_check( $fails, 2 === F_total( $F::find( $f ) ), 'Nombres: "multicolor" encuentra los dos productos que lo contienen.' );

$f = $F::sanitize( array( 'search' => 'pulsera' ), $terms );
amz_check( $fails, 1 === F_total( $F::find( $f ) ), 'Nombres: "pulsera" encuentra "Pulsera Multicolor.".' );

$F::$runner = null;
$F::$titles = null;

amz_finish( 5, 'shopper filter', $fails );

function F_total( array $r ) {
	return (int) $r['total'];
}

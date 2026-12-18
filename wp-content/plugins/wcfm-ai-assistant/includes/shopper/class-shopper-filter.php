<?php
defined( 'ABSPATH' ) || exit;

/**
 * Filtros de búsqueda del asistente de compras: saneado, normalización de texto,
 * búsqueda aproximada por nombre, URL de la tienda y consulta de productos.
 */
class AMZ_Shopper_Filter {

	const MAX_LIST      = 5;
	const MAX_PRICE     = 1000000000;
	const MAX_SEARCH    = 80;
	const MAX_PAGE      = 50;
	const MAX_PER_PAGE  = 24;
	const TITLES_KEY    = 'amz_ai_titles';

	private static $orderbys = array( '', 'price', 'price-desc', 'date', 'popularity', 'rating' );

	/**
	 * Palabras genéricas que no identifican un producto: se quitan del texto de búsqueda
	 * (por palabra exacta y por raíz).
	 *
	 * @var string[]
	 */
	private static $generic = array(
		'artesanal', 'artesanales', 'artesania', 'artesanias', 'producto', 'productos', 'tienda',
		'hecho', 'hechos', 'hecha', 'mano', 'disponible', 'disponibles', 'varios', 'varias',
		'quiero', 'busco', 'necesito', 'tienen', 'hay', 'algo', 'para', 'con', 'de', 'del', 'el',
		'la', 'los', 'las', 'un', 'una', 'unos', 'unas', 'me', 'por', 'favor', 'hola', 'buenas',
		'ver', 'mostrar', 'muestrame',
	);

	/**
	 * Seam para tests: si es callable reemplaza la consulta WP_Query de products().
	 * Recibe ($filters, $page, $per_page) y devuelve ['ids' => int[], 'total' => int].
	 *
	 * @var callable|null
	 */
	public static $runner = null;

	/**
	 * Seam para tests: array id => título que reemplaza la lectura de títulos de fuzzy_ids().
	 *
	 * @var array|null
	 */
	public static $titles = null;

	/**
	 * Forma vacía de filtros.
	 *
	 * @return array
	 */
	public static function empty_filters() {
		return array(
			'search'      => '',
			'categories'  => array(),
			'comunidades' => array(),
			'atributos'   => array(),
			'min_price'   => null,
			'max_price'   => null,
			'orderby'     => '',
		);
	}

	/**
	 * Sanea filtros de origen no confiable.
	 *
	 * Un slug que no exista en $terms se intenta casar primero por nombre normalizado
	 * (igualdad o contención con stem). Si casa, se usa el slug real. Si no, el valor
	 * crudo se añade al texto `search` (sin repetir palabras, máximo MAX_SEARCH).
	 *
	 * @param mixed $raw   Cualquier valor (array, string JSON u otro).
	 * @param array $terms Salida de AMZ_Shopper_Catalog::terms().
	 * @return array Forma completa de filtros.
	 */
	public static function sanitize( $raw, array $terms ) {
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$out = self::empty_filters();

		$search = isset( $raw['search'] ) ? $raw['search'] : '';
		$base   = trim( WCFM_AI_Security::neutralize( wp_strip_all_tags( WCFM_AI_Security::clamp( $search, self::MAX_SEARCH ) ) ) );

		$extras = array();
		foreach ( array( 'categories', 'comunidades', 'atributos' ) as $key ) {
			$names = isset( $terms[ $key ] ) && is_array( $terms[ $key ] ) ? $terms[ $key ] : array();
			// array_keys puede convertir slugs numéricos en enteros; se fuerza a string.
			$allowed = array_map( 'strval', array_keys( $names ) );
			$list    = isset( $raw[ $key ] ) && is_array( $raw[ $key ] ) ? $raw[ $key ] : array();

			$picked = array();
			foreach ( $list as $item ) {
				if ( ! is_string( $item ) && ! is_int( $item ) ) {
					continue;
				}
				$value = (string) $item;
				if ( in_array( $value, $allowed, true ) ) {
					$slug = $value;
				} else {
					$slug = self::match_name( $value, $names );
					if ( null === $slug ) {
						$extras[] = $value;
						continue;
					}
				}
				if ( ! in_array( $slug, $picked, true ) && count( $picked ) < self::MAX_LIST ) {
					$picked[] = $slug;
				}
			}
			$out[ $key ] = $picked;
		}

		$out['search'] = self::append_words( $base, $extras );

		$min = self::price( isset( $raw['min_price'] ) ? $raw['min_price'] : null );
		$max = self::price( isset( $raw['max_price'] ) ? $raw['max_price'] : null );
		if ( null !== $min && null !== $max && $min > $max ) {
			$tmp = $min;
			$min = $max;
			$max = $tmp;
		}
		$out['min_price'] = $min;
		$out['max_price'] = $max;

		$orderby = isset( $raw['orderby'] ) && is_string( $raw['orderby'] ) ? $raw['orderby'] : '';
		$out['orderby']  = in_array( $orderby, self::$orderbys, true ) ? $orderby : '';

		// Sin palabras genéricas. Si no queda nada y hay otros filtros, la búsqueda queda vacía;
		// si no hay otros filtros, se conserva el texto original para no perder la intención.
		$clean = self::clean_search( $out['search'] );
		$has_other = ! empty( $out['categories'] ) || ! empty( $out['comunidades'] ) || ! empty( $out['atributos'] )
			|| null !== $out['min_price'] || null !== $out['max_price'];
		if ( '' !== $clean ) {
			$out['search'] = $clean;
		} elseif ( $has_other ) {
			$out['search'] = '';
		}

		return $out;
	}

	/**
	 * Quita de un texto de búsqueda las palabras genéricas (artesanal, producto, de, para...).
	 * Conserva el resto tal como llegó. Un token se quita solo si todas sus palabras son genéricas.
	 *
	 * @param string $text Texto de búsqueda.
	 * @return string Texto sin genéricas, o cadena vacía si no queda nada.
	 */
	public static function clean_search( $text ) {
		$text = trim( (string) $text );
		if ( '' === $text ) {
			return '';
		}
		$kept = array();
		foreach ( preg_split( '/\s+/u', $text ) as $token ) {
			$words = array_values( array_filter( explode( ' ', self::normalize_text( $token ) ), 'strlen' ) );
			if ( empty( $words ) ) {
				continue;
			}
			$all_generic = true;
			foreach ( $words as $w ) {
				if ( ! self::is_generic( $w ) ) {
					$all_generic = false;
					break;
				}
			}
			if ( ! $all_generic ) {
				$kept[] = $token;
			}
		}
		return implode( ' ', $kept );
	}

	/**
	 * @param array $f Filtros ya saneados.
	 * @return bool True si no hay ningún criterio activo.
	 */
	public static function is_empty( array $f ) {
		return '' === $f['search']
			&& empty( $f['categories'] )
			&& empty( $f['comunidades'] )
			&& empty( $f['atributos'] )
			&& null === $f['min_price']
			&& null === $f['max_price']
			&& '' === $f['orderby'];
	}

	/**
	 * Texto normalizado: minúsculas, sin tildes, solo letras y números separados por
	 * un espacio.
	 *
	 * @param mixed $s Texto de cualquier origen.
	 * @return string
	 */
	public static function normalize_text( $s ) {
		$s = (string) $s;
		if ( function_exists( 'remove_accents' ) ) {
			$s = (string) remove_accents( $s );
		} else {
			$s = strtr( $s, self::accent_map() );
		}
		$s = mb_strtolower( $s, 'UTF-8' );
		$s = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s );
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	/**
	 * Raíz simple de una palabra (ya normalizada): quita "es" final si la palabra tiene
	 * más de 4 letras, o "s" final si tiene más de 3. "aretes" => "aret".
	 *
	 * @param string $w Palabra normalizada.
	 * @return string
	 */
	public static function stem( $w ) {
		$w   = (string) $w;
		$len = mb_strlen( $w, 'UTF-8' );
		if ( $len > 4 && 'es' === substr( $w, -2 ) ) {
			return substr( $w, 0, -2 );
		}
		if ( $len > 3 && 's' === substr( $w, -1 ) ) {
			return substr( $w, 0, -1 );
		}
		return $w;
	}

	/**
	 * URL de la tienda con los filtros aplicados (query de WooCommerce).
	 *
	 * @param array $f Filtros ya saneados.
	 * @return string
	 */
	public static function shop_url( array $f ) {
		$base = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '';
		if ( ! is_string( $base ) || 0 !== strpos( $base, 'http' ) ) {
			$base = home_url( '/' );
		}

		$pairs = array();
		if ( '' !== $f['search'] ) {
			$pairs[] = 's=' . rawurlencode( $f['search'] );
			$pairs[] = 'post_type=product';
		}
		if ( ! empty( $f['categories'] ) ) {
			$pairs[] = 'product_cat=' . self::join_slugs( $f['categories'] );
		}
		if ( ! empty( $f['comunidades'] ) ) {
			$pairs[] = 'filter_comunidad=' . self::join_slugs( $f['comunidades'] );
			$pairs[] = 'query_type_comunidad=or';
		}
		if ( ! empty( $f['atributos'] ) ) {
			$pairs[] = 'filter_atributos=' . self::join_slugs( $f['atributos'] );
			$pairs[] = 'query_type_atributos=or';
		}
		if ( null !== $f['min_price'] ) {
			$pairs[] = 'min_price=' . (int) $f['min_price'];
		}
		if ( null !== $f['max_price'] ) {
			$pairs[] = 'max_price=' . (int) $f['max_price'];
		}
		if ( '' !== $f['orderby'] ) {
			$pairs[] = 'orderby=' . rawurlencode( $f['orderby'] );
		}

		if ( empty( $pairs ) ) {
			return $base;
		}
		return $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . implode( '&', $pairs );
	}

	/**
	 * Productos publicados y visibles en catálogo que cumplen los filtros (consulta estricta).
	 *
	 * @param array $f        Filtros ya saneados.
	 * @param int   $page     Página (1..50).
	 * @param int   $per_page Productos por página (1..24).
	 * @return array ['items'=>[['id','name','price','image','url']], 'total'=>int, 'has_more'=>bool]
	 */
	public static function products( array $f, $page = 1, $per_page = 6 ) {
		$page     = max( 1, min( self::MAX_PAGE, (int) $page ) );
		$per_page = max( 1, min( self::MAX_PER_PAGE, (int) $per_page ) );

		$q     = self::query_ids( $f, $page, $per_page );
		$ids   = $q['ids'];
		$total = $q['total'];

		return array(
			'items'    => self::cards_from_ids( $ids ),
			'total'    => $total,
			'has_more' => ( $page * $per_page ) < $total,
		);
	}

	/**
	 * IDs de productos que cumplen los filtros (consulta estricta), ordenados, máximo $limit.
	 *
	 * @param array $f     Filtros ya saneados.
	 * @param int   $limit Máximo de IDs (1..100).
	 * @return int[]
	 */
	public static function product_ids( array $f, $limit = 100 ) {
		$limit = max( 1, min( 100, (int) $limit ) );
		$q     = self::query_ids( $f, 1, $limit );
		return $q['ids'];
	}

	/**
	 * Escalera de búsqueda. Devuelve lo de products() más:
	 *  - 'mode': exact | without_text | fuzzy | none
	 *  - 'effective': filtros realmente usados (los que deben reflejar la tienda y "Cargar más").
	 *
	 * 1. Con texto: productos que cumplen los filtros (search incluido) y, después, productos
	 *    cuyo NOMBRE contiene el texto aunque no estén en la categoría pedida. Modo exact.
	 *    Sin texto: consulta normal con los filtros.
	 * 2. Si hay texto y filtros estructurados: sin texto.
	 * 3. Búsqueda aproximada por nombre sobre todos los productos (ignora categorías).
	 * 4. Nada.
	 *
	 * @param array $f        Filtros ya saneados.
	 * @param int   $page     Página.
	 * @param int   $per_page Productos por página.
	 * @return array
	 */
	public static function find( array $f, $page = 1, $per_page = 6 ) {
		$page     = max( 1, min( self::MAX_PAGE, (int) $page ) );
		$per_page = max( 1, min( self::MAX_PER_PAGE, (int) $per_page ) );
		$search   = (string) $f['search'];

		if ( '' !== $search ) {
			$ids = self::search_ids( $f );
			if ( ! empty( $ids ) ) {
				$total = count( $ids );
				return array(
					'items'     => self::cards_from_ids( array_slice( $ids, ( $page - 1 ) * $per_page, $per_page ) ),
					'total'     => $total,
					'has_more'  => ( $page * $per_page ) < $total,
					'mode'      => 'exact',
					'effective' => $f,
				);
			}
		} else {
			$r = self::products( $f, $page, $per_page );
			if ( $r['total'] > 0 ) {
				return self::with_mode( $r, 'exact', $f );
			}
		}

		$structured = ! empty( $f['categories'] ) || ! empty( $f['comunidades'] ) || ! empty( $f['atributos'] )
			|| null !== $f['min_price'] || null !== $f['max_price'];
		if ( '' !== $search && $structured ) {
			$no_text = $f;
			$no_text['search'] = '';
			$r = self::products( $no_text, $page, $per_page );
			if ( $r['total'] > 0 ) {
				return self::with_mode( $r, 'without_text', $no_text );
			}
		}

		// Texto para la búsqueda aproximada: la búsqueda, o los slugs pedidos si no hay búsqueda.
		$text = $search;
		if ( '' === $text ) {
			$slugs = array_merge( $f['categories'], $f['comunidades'], $f['atributos'] );
			$text  = implode( ' ', array_map( function ( $s ) {
				return str_replace( '-', ' ', (string) $s );
			}, $slugs ) );
		}

		$ids = self::fuzzy_ids( $text );
		$eff = self::empty_filters();
		if ( ! empty( $ids ) && ( null !== $f['min_price'] || null !== $f['max_price'] ) ) {
			// El rango de precio se conserva solo si no deja el resultado vacío.
			$priced = self::ids_in_price( $ids, $f['min_price'], $f['max_price'] );
			if ( ! empty( $priced ) ) {
				$ids             = $priced;
				$eff['min_price'] = $f['min_price'];
				$eff['max_price'] = $f['max_price'];
			}
		}

		if ( ! empty( $ids ) ) {
			$eff['search'] = self::words_text( $text );
			$total         = count( $ids );
			$slice         = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );
			return array(
				'items'     => self::cards_from_ids( $slice ),
				'total'     => $total,
				'has_more'  => ( $page * $per_page ) < $total,
				'mode'      => 'fuzzy',
				'effective' => $eff,
			);
		}

		return array(
			'items'     => array(),
			'total'     => 0,
			'has_more'  => false,
			'mode'      => 'none',
			'effective' => $f,
		);
	}

	/**
	 * IDs de productos cuyo nombre se parece a $text, ordenados por puntuación.
	 *
	 * Cada palabra de la consulta (stem de 3+ letras) aporta como máximo: 3 si el stem
	 * coincide con el de una palabra del título, 2 si el título contiene el stem, 1 si la
	 * distancia de Levenshtein entre stems es <= 1 (<= 2 si el stem tiene 6+ letras).
	 *
	 * @param string $text Texto de búsqueda.
	 * @return int[]
	 */
	public static function fuzzy_ids( $text ) {
		return array_keys( self::scores( $text, false, 1 ) );
	}

	/**
	 * Puntuación por producto para un texto: id => puntos, de mayor a menor.
	 *
	 * Cada palabra de la consulta (stem de 3+ letras) aporta como máximo: 3 si el stem
	 * coincide con el de una palabra del título, 2 si el título contiene el stem, 1 si la
	 * distancia de Levenshtein entre stems es <= 1 (<= 2 si el stem tiene 6+ letras).
	 *
	 * @param string $text       Texto de búsqueda.
	 * @param bool   $names_only Si true, el aporte de Levenshtein no cuenta (solo nombres reales).
	 * @param int    $min        Puntuación mínima para incluir un producto.
	 * @return array id => puntos
	 */
	private static function scores( $text, $names_only, $min ) {
		$qwords = array();
		foreach ( explode( ' ', self::normalize_text( $text ) ) as $w ) {
			if ( '' === $w ) {
				continue;
			}
			$stem = self::stem( $w );
			if ( mb_strlen( $stem, 'UTF-8' ) >= 3 ) {
				$qwords[] = $stem;
			}
		}
		if ( empty( $qwords ) ) {
			return array();
		}

		$scored = array();
		$order  = 0;
		foreach ( self::titles() as $id => $title ) {
			$title_norm = self::normalize_text( $title );
			$title_stems = array();
			foreach ( explode( ' ', $title_norm ) as $tw ) {
				if ( '' !== $tw ) {
					$title_stems[] = self::stem( $tw );
				}
			}

			$score = 0;
			foreach ( $qwords as $q ) {
				$threshold = mb_strlen( $q, 'UTF-8' ) >= 6 ? 2 : 1;
				$best      = 0;
				if ( in_array( $q, $title_stems, true ) ) {
					$best = 3;
				} elseif ( '' !== $title_norm && false !== strpos( $title_norm, $q ) ) {
					$best = 2;
				} elseif ( ! $names_only ) {
					foreach ( $title_stems as $ts ) {
						if ( levenshtein( $q, $ts ) <= $threshold ) {
							$best = 1;
							break;
						}
					}
				}
				$score += $best;
			}

			if ( $score > 0 && $score >= $min ) {
				$scored[] = array( (int) $id, $score, $order );
			}
			$order++;
		}

		usort( $scored, function ( $a, $b ) {
			if ( $a[1] !== $b[1] ) {
				return $b[1] - $a[1];
			}
			return $a[2] - $b[2];
		} );

		$out = array();
		foreach ( $scored as $row ) {
			$out[ $row[0] ] = $row[1];
		}
		return $out;
	}

	/**
	 * Productos cuyo nombre contiene el texto (coincidencia real, sin Levenshtein),
	 * de cualquier categoría. Aplica el rango de precio si lo hay.
	 *
	 * @param array $f Filtros ya saneados con search no vacío.
	 * @return int[]
	 */
	private static function name_ids( array $f ) {
		$ids = array_keys( self::scores( (string) $f['search'], true, 2 ) );
		if ( null !== $f['min_price'] || null !== $f['max_price'] ) {
			$ids = self::ids_in_price( $ids, $f['min_price'], $f['max_price'] );
		}
		return $ids;
	}

	/**
	 * IDs de la búsqueda con texto: primero los de la consulta estricta (con todos los
	 * filtros) y después los que coinciden por nombre, sin repetir.
	 *
	 * @param array $f Filtros ya saneados con search no vacío.
	 * @return int[]
	 */
	private static function search_ids( array $f ) {
		$exact = self::product_ids( $f, 100 );
		$names = self::name_ids( $f );
		return array_values( array_unique( array_map( 'intval', array_merge( $exact, $names ) ) ) );
	}

	/**
	 * Consulta de IDs y total (runner de test o WP_Query). Sin paginar tarjetas.
	 *
	 * @param array $f        Filtros ya saneados.
	 * @param int   $page     Página.
	 * @param int   $per_page Productos por página.
	 * @return array ['ids'=>int[], 'total'=>int]
	 */
	private static function query_ids( array $f, $page, $per_page ) {
		if ( is_callable( self::$runner ) ) {
			$res   = call_user_func( self::$runner, $f, $page, $per_page );
			$ids   = isset( $res['ids'] ) && is_array( $res['ids'] ) ? array_map( 'intval', $res['ids'] ) : array();
			$total = isset( $res['total'] ) ? (int) $res['total'] : count( $ids );
			return array( 'ids' => $ids, 'total' => $total );
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			return array( 'ids' => array(), 'total' => 0 );
		}

		// AND entre taxonomías, IN (OR) dentro de cada una.
		$tax_query = self::tax_query( $f );
		$meta_query = array();
		if ( null !== $f['min_price'] || null !== $f['max_price'] ) {
			$meta_query = self::price_meta_query( $f['min_price'], $f['max_price'] );
		}

		$search  = isset( $f['search'] ) ? (string) $f['search'] : '';
		$orderby = isset( $f['orderby'] ) ? (string) $f['orderby'] : '';

		$args = array(
			'post_type'           => 'product',
			'post_status'         => 'publish',
			'posts_per_page'      => $per_page,
			'paged'               => $page,
			'ignore_sticky_posts' => true,
			'has_password'        => false,
			'no_found_rows'       => false,
			'tax_query'           => $tax_query,
		);
		if ( ! empty( $meta_query ) ) {
			$args['meta_query'] = $meta_query;
		}
		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		switch ( $orderby ) {
			case 'price':
				$args['meta_key'] = '_price';
				$args['orderby']  = 'meta_value_num';
				$args['order']    = 'ASC';
				break;
			case 'price-desc':
				$args['meta_key'] = '_price';
				$args['orderby']  = 'meta_value_num';
				$args['order']    = 'DESC';
				break;
			case 'popularity':
				$args['meta_key'] = 'total_sales';
				$args['orderby']  = 'meta_value_num';
				$args['order']    = 'DESC';
				break;
			case 'rating':
				$args['meta_key'] = '_wc_average_rating';
				$args['orderby']  = 'meta_value_num';
				$args['order']    = 'DESC';
				break;
			case 'date':
				$args['orderby'] = 'date';
				$args['order']   = 'DESC';
				break;
			default:
				$args['orderby'] = '' !== $search ? 'relevance' : 'date';
				$args['order']   = 'DESC';
		}

		$query = new WP_Query( $args );
		$ids   = array();
		foreach ( $query->posts as $post ) {
			$ids[] = (int) $post->ID;
		}
		return array( 'ids' => $ids, 'total' => (int) $query->found_posts );
	}

	/**
	 * ¿La palabra (normalizada) es genérica? Compara la palabra y su raíz.
	 *
	 * @param string $w Palabra normalizada.
	 * @return bool
	 */
	private static function is_generic( $w ) {
		$keys = self::generic_keys();
		return isset( $keys[ $w ] ) || isset( $keys[ self::stem( $w ) ] );
	}

	/** Palabras genéricas normalizadas y sus raíces, como conjunto (cacheado). */
	private static function generic_keys() {
		static $keys = null;
		if ( null === $keys ) {
			$keys = array();
			foreach ( self::$generic as $g ) {
				$n            = self::normalize_text( $g );
				$keys[ $n ]   = true;
				$keys[ self::stem( $n ) ] = true;
			}
		}
		return $keys;
	}

	/* ------------------------------------------------------------------ */
	/*  Privados                                                           */
	/* ------------------------------------------------------------------ */

	/** Añade modo y filtros efectivos a un resultado de products(). */
	private static function with_mode( array $r, $mode, array $effective ) {
		$r['mode']      = $mode;
		$r['effective'] = $effective;
		return $r;
	}

	/**
	 * Títulos id => texto de todos los productos visibles. Cacheados 1 h.
	 *
	 * @return array
	 */
	private static function titles() {
		if ( is_array( self::$titles ) ) {
			return self::$titles;
		}
		$cached = get_transient( self::TITLES_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$out = array();
		if ( function_exists( 'get_posts' ) ) {
			$ids = get_posts( array(
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => false,
				'tax_query'        => self::visibility_tax_query(),
			) );
			foreach ( (array) $ids as $id ) {
				$out[ (int) $id ] = self::plain( get_the_title( (int) $id ) );
			}
		}

		set_transient( self::TITLES_KEY, $out, HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * Subconjunto de $ids (mismo orden) cuyo precio cae en el rango.
	 *
	 * @return int[]
	 */
	private static function ids_in_price( array $ids, $min, $max ) {
		if ( empty( $ids ) || ! function_exists( 'get_posts' ) ) {
			return array();
		}
		$found = get_posts( array(
			'post_type'        => 'product',
			'post_status'      => 'publish',
			'numberposts'      => -1,
			'fields'           => 'ids',
			'post__in'         => array_map( 'intval', $ids ),
			'meta_query'       => self::price_meta_query( $min, $max ),
			'suppress_filters' => false,
		) );
		$found = array_map( 'intval', (array) $found );
		return array_values( array_filter( $ids, function ( $id ) use ( $found ) {
			return in_array( (int) $id, $found, true );
		} ) );
	}

	/** Tarjetas (id, name, price, image, url) de una lista de IDs, en su orden. */
	private static function cards_from_ids( array $ids ) {
		$items = array();
		if ( ! function_exists( 'wc_get_product' ) ) {
			return $items;
		}
		foreach ( $ids as $id ) {
			$post    = get_post( (int) $id );
			$product = $post ? wc_get_product( $post->ID ) : false;
			if ( ! $post || ! $product ) {
				continue;
			}
			$items[] = array(
				'id'    => (int) $post->ID,
				'name'  => self::plain( $post->post_title ),
				'price' => self::price_text( $product->get_price_html() ),
				'image' => self::http_url( (string) get_the_post_thumbnail_url( $post->ID, 'medium' ) ),
				'url'   => self::http_url( (string) get_permalink( $post->ID ) ),
			);
		}
		return $items;
	}

	/** Excluye productos ocultos en catálogo y en búsqueda. */
	private static function visibility_tax_query() {
		return array(
			array(
				'taxonomy' => 'product_visibility',
				'field'    => 'slug',
				'terms'    => array( 'exclude-from-catalog', 'exclude-from-search' ),
				'operator' => 'NOT IN',
			),
		);
	}

	/** tax_query completa: visibilidad AND categorías AND comunidades AND atributos (OR dentro). */
	private static function tax_query( array $f ) {
		$tax_query = array_merge( array( 'relation' => 'AND' ), self::visibility_tax_query() );
		$map = array(
			'categories'  => 'product_cat',
			'comunidades' => 'pa_comunidad',
			'atributos'   => 'pa_atributos',
		);
		foreach ( $map as $key => $tax ) {
			$list = isset( $f[ $key ] ) && is_array( $f[ $key ] ) ? array_values( $f[ $key ] ) : array();
			if ( empty( $list ) ) {
				continue;
			}
			$tax_query[] = array(
				'taxonomy' => $tax,
				'field'    => 'slug',
				'terms'    => $list,
				'operator' => 'IN',
			);
		}
		return $tax_query;
	}

	/** meta_query del precio (_price numérico) para un rango con uno o ambos extremos. */
	private static function price_meta_query( $min, $max ) {
		$meta = array();
		if ( null !== $min && null !== $max ) {
			$meta[] = array( 'key' => '_price', 'value' => array( (int) $min, (int) $max ), 'type' => 'NUMERIC', 'compare' => 'BETWEEN' );
		} elseif ( null !== $min ) {
			$meta[] = array( 'key' => '_price', 'value' => (int) $min, 'type' => 'NUMERIC', 'compare' => '>=' );
		} elseif ( null !== $max ) {
			$meta[] = array( 'key' => '_price', 'value' => (int) $max, 'type' => 'NUMERIC', 'compare' => '<=' );
		}
		if ( ! empty( $meta ) ) {
			$meta['relation'] = 'AND';
		}
		return $meta;
	}

	/**
	 * Slug de $names cuyo nombre casa con $value: primero igualdad, luego contención
	 * (ambas sobre raíces de palabras). Null si no casa.
	 *
	 * @param string $value Valor crudo del modelo.
	 * @param array  $names slug => nombre.
	 * @return string|null
	 */
	private static function match_name( $value, array $names ) {
		// Solo palabras sueltas: un valor con puntuación o símbolos (p. ej. texto de inyección) no es un nombre.
		if ( 1 !== preg_match( '/^[\p{L}\p{N} ]+$/u', (string) $value ) ) {
			return null;
		}
		$key = self::name_key( $value );
		if ( '' === $key ) {
			return null;
		}
		foreach ( $names as $slug => $name ) {
			if ( self::name_key( $name ) === $key ) {
				return (string) $slug;
			}
		}
		if ( mb_strlen( $key, 'UTF-8' ) < 3 ) {
			return null;
		}
		foreach ( $names as $slug => $name ) {
			$nk = self::name_key( $name );
			if ( mb_strlen( $nk, 'UTF-8' ) >= 3 && ( false !== strpos( $nk, $key ) || false !== strpos( $key, $nk ) ) ) {
				return (string) $slug;
			}
		}
		return null;
	}

	/** Clave de comparación: palabras normalizadas, cada una reducida a su raíz. */
	private static function name_key( $s ) {
		$words = array();
		foreach ( explode( ' ', self::normalize_text( $s ) ) as $w ) {
			if ( '' !== $w ) {
				$words[] = self::stem( $w );
			}
		}
		return implode( ' ', $words );
	}

	/**
	 * Añade a $base las palabras de $extras que no estén ya (normalizadas), máximo MAX_SEARCH.
	 *
	 * @return string
	 */
	private static function append_words( $base, array $extras ) {
		$words = trim( (string) $base );
		$have  = array_values( array_filter( explode( ' ', self::normalize_text( $base ) ), 'strlen' ) );
		foreach ( $extras as $extra ) {
			$clean = self::normalize_text( WCFM_AI_Security::clamp( $extra, self::MAX_SEARCH ) );
			foreach ( explode( ' ', $clean ) as $w ) {
				if ( '' === $w || in_array( $w, $have, true ) ) {
					continue;
				}
				$have[] = $w;
				$words  = trim( $words . ' ' . $w );
			}
		}
		return trim( mb_substr( $words, 0, self::MAX_SEARCH, 'UTF-8' ) );
	}

	/** Palabras normalizadas de un texto, máximo MAX_SEARCH caracteres. */
	private static function words_text( $text ) {
		return trim( mb_substr( self::normalize_text( $text ), 0, self::MAX_SEARCH, 'UTF-8' ) );
	}

	/** Tabla de tildes y eñes para normalize_text() cuando WordPress no está cargado. */
	private static function accent_map() {
		return array(
			'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a',
			'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
			'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
			'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
			'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
			'ñ' => 'n', 'ç' => 'c',
			'Á' => 'a', 'À' => 'a', 'Â' => 'a', 'Ä' => 'a', 'Ã' => 'a',
			'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
			'Í' => 'i', 'Ì' => 'i', 'Î' => 'i', 'Ï' => 'i',
			'Ó' => 'o', 'Ò' => 'o', 'Ô' => 'o', 'Ö' => 'o', 'Õ' => 'o',
			'Ú' => 'u', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u',
			'Ñ' => 'n', 'Ç' => 'c',
		);
	}

	/**
	 * Precio entero entre 0 y MAX_PRICE, o null.
	 *
	 * @param mixed $value
	 * @return int|null
	 */
	private static function price( $value ) {
		if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( $value ) ) ) {
			return null;
		}
		$float = (float) $value;
		if ( ! is_finite( $float ) ) {
			return null;
		}
		$n = (int) round( $float );
		if ( $n < 0 || $n > self::MAX_PRICE ) {
			return null;
		}
		return $n;
	}

	private static function join_slugs( array $slugs ) {
		return implode( ',', array_map( 'rawurlencode', $slugs ) );
	}

	/** Solo URLs http(s); cualquier otra cosa devuelve cadena vacía. */
	private static function http_url( $url ) {
		$url = esc_url_raw( $url );
		return ( '' !== $url && preg_match( '#^https?://#i', $url ) ) ? $url : '';
	}

	/**
	 * Precio en texto plano. WooCommerce añade textos para lectores de pantalla
	 * ("Original price was…", "Current price is…", "Price range…") dentro de
	 * <span class="screen-reader-text">: se quitan antes de convertir a texto.
	 *
	 * @param mixed $html Salida de get_price_html().
	 * @return string
	 */
	public static function price_text( $html ) {
		$html = (string) preg_replace(
			'#<span[^>]*class=["\'][^"\']*screen-reader-text[^"\']*["\'][^>]*>.*?</span>#is',
			' ',
			(string) $html
		);
		$text = self::plain( $html );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/** Texto plano: sin etiquetas y sin entidades HTML. */
	private static function plain( $value ) {
		$text = wp_strip_all_tags( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) );
		return trim( $text );
	}
}

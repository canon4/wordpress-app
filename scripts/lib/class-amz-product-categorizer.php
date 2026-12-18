<?php
/**
 * AMZ_Product_Categorizer: clasifica productos a partir de su NOMBRE.
 *
 * Clase PURA: no usa WordPress ni base de datos, para poder probarla con PHP CLI
 * (ver scripts/tests/test-categorizer.php).
 */
final class AMZ_Product_Categorizer {

    /**
     * Normaliza un texto: minúsculas, sin tildes, solo letras/dígitos y espacios.
     */
    public static function normalize( $texto ) {
        $t = (string) $texto;
        $t = function_exists( 'mb_strtolower' ) ? mb_strtolower( $t, 'UTF-8' ) : strtolower( $t );
        $t = strtr( $t, self::tabla_acentos() );
        if ( function_exists( 'remove_accents' ) ) {
            $t = remove_accents( $t );
        }
        $t = preg_replace( '/[^a-z0-9]+/', ' ', $t );
        return trim( $t );
    }

    /**
     * Quita el plural simple: "es" final (largo > 4) o "s" final (largo > 3).
     */
    public static function stem( $palabra ) {
        $p = (string) $palabra;
        $n = strlen( $p );
        if ( $n > 4 && substr( $p, -2 ) === 'es' ) {
            return substr( $p, 0, -2 );
        }
        if ( $n > 3 && substr( $p, -1 ) === 's' ) {
            return substr( $p, 0, -1 );
        }
        return $p;
    }

    /**
     * Forma canónica para comparar: stem + quitar "e" final.
     * Así "arete", "aretes", "cafe" y "cafes" se comparan iguales.
     */
    private static function canon( $palabra ) {
        $c = self::stem( $palabra );
        if ( strlen( $c ) > 3 && substr( $c, -1 ) === 'e' ) {
            $c = substr( $c, 0, -1 );
        }
        return $c;
    }

    /**
     * Canon de cada palabra de un texto, unidas por espacio.
     */
    private static function canon_frase( $texto ) {
        $partes = array();
        foreach ( self::palabras( $texto ) as $p ) {
            $partes[] = self::canon( $p );
        }
        return implode( ' ', $partes );
    }

    /**
     * Palabras normalizadas de un texto, en orden.
     */
    private static function palabras( $texto ) {
        return array_values( array_filter( explode( ' ', self::normalize( $texto ) ), 'strlen' ) );
    }

    /**
     * Forma visible: la más larga (plural), luego la más frecuente, con mayúscula inicial.
     */
    private static function nombre_visible( array $formas ) {
        $cuenta = array_count_values( $formas );
        $mejor  = null;
        foreach ( $cuenta as $forma => $n ) {
            if ( null === $mejor
                || strlen( $forma ) > strlen( $mejor )
                || ( strlen( $forma ) === strlen( $mejor ) && $n > $cuenta[ $mejor ] ) ) {
                $mejor = $forma;
            }
        }
        return ucfirst( $mejor );
    }

    /**
     * Candidato automático: primera palabra (antes de ":" si lo hay) de al menos
     * 4 letras y que no sea genérica.
     */
    private static function candidato_auto( $titulo, array $stop ) {
        $texto = (string) $titulo;
        $pos   = strpos( $texto, ':' );
        if ( false !== $pos ) {
            $texto = substr( $texto, 0, $pos );
        }
        foreach ( self::palabras( $texto ) as $w ) {
            if ( strlen( $w ) < 4 || ctype_digit( $w ) ) {
                continue;
            }
            $c = self::canon( $w );
            if ( isset( $stop[ $c ] ) ) {
                continue;
            }
            return array( 'clave' => $c, 'forma' => $w );
        }
        return null;
    }

    /**
     * Calcula el plan de categorización.
     *
     * @param array $products id => título del producto (solo los que no tienen categoría real).
     * @param array $existing slug => nombre de las categorías ya existentes.
     * @param array $rules    aliases (palabra => categoría), stop, auto_min, max_new_categories.
     * @return array ['assign' => [id => categoría], 'new_categories' => [nombre], 'unmatched' => [id => título], 'groups' => [nombre => cantidad]]
     */
    public static function plan( array $products, array $existing, array $rules ) {
        $alias = array();
        foreach ( (array) ( isset( $rules['aliases'] ) ? $rules['aliases'] : array() ) as $clave => $nombre ) {
            $alias[ self::canon_frase( $clave ) ] = $nombre;
        }

        $stop = array();
        foreach ( (array) ( isset( $rules['stop'] ) ? $rules['stop'] : array() ) as $p ) {
            foreach ( self::palabras( $p ) as $w ) {
                $stop[ self::canon( $w ) ] = true;
            }
        }

        $auto_min = isset( $rules['auto_min'] ) ? (int) $rules['auto_min'] : 2;

        // Categorías existentes indexadas por forma canónica (slug y nombre).
        $por_clave = array();
        foreach ( $existing as $slug => $nombre ) {
            foreach ( array( (string) $slug, (string) $nombre ) as $txt ) {
                $c = self::canon_frase( $txt );
                if ( '' !== $c && ! isset( $por_clave[ $c ] ) ) {
                    $por_clave[ $c ] = $nombre;
                }
            }
        }

        $assign    = array();
        $unmatched = array();
        $auto      = array();

        foreach ( $products as $id => $titulo ) {
            $hit = null;
            foreach ( self::palabras( $titulo ) as $w ) {
                $c = self::canon( $w );
                if ( isset( $stop[ $c ] ) ) {
                    continue;
                }
                if ( isset( $alias[ $c ] ) ) {
                    $hit = $alias[ $c ];
                    break;
                }
            }
            if ( null !== $hit ) {
                $assign[ $id ] = $hit;
                continue;
            }
            $cand = self::candidato_auto( $titulo, $stop );
            if ( null !== $cand ) {
                $auto[ $id ] = $cand;
            } else {
                $unmatched[ $id ] = $titulo;
            }
        }

        // Categorías automáticas: solo si al menos $auto_min productos comparten la clave.
        $grupos = array();
        foreach ( $auto as $id => $cand ) {
            $grupos[ $cand['clave'] ][ $id ] = $cand['forma'];
        }
        foreach ( $grupos as $miembros ) {
            if ( count( $miembros ) < $auto_min ) {
                foreach ( array_keys( $miembros ) as $id ) {
                    $unmatched[ $id ] = $products[ $id ];
                }
                continue;
            }
            $nombre = self::nombre_visible( array_values( $miembros ) );
            foreach ( array_keys( $miembros ) as $id ) {
                $assign[ $id ] = $nombre;
            }
        }

        // Reutiliza la categoría existente equivalente; si no existe, marca como nueva.
        $nuevas  = array();
        $groups  = array();
        $final   = array();
        foreach ( $assign as $id => $nombre ) {
            $c = self::canon_frase( $nombre );
            if ( isset( $por_clave[ $c ] ) ) {
                $real = $por_clave[ $c ];
            } else {
                $real            = $nombre;
                $nuevas[ $real ] = true;
            }
            $final[ $id ] = $real;
            $groups[ $real ] = isset( $groups[ $real ] ) ? $groups[ $real ] + 1 : 1;
        }

        return array(
            'assign'         => $final,
            'new_categories' => array_map( 'strval', array_keys( $nuevas ) ),
            'unmatched'      => $unmatched,
            'groups'         => $groups,
        );
    }

    private static function tabla_acentos() {
        return array(
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
            'ñ' => 'n',
        );
    }
}

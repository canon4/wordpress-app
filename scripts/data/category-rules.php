<?php
/**
 * Reglas de categorización de productos por nombre (editable).
 *
 * - aliases: palabra clave => nombre de la categoría. La comparación ignora
 *   tildes, mayúsculas y plural/singular ("aretes" = "arete", "cafés" = "cafe").
 * - stop: palabras genéricas que nunca deciden una categoría.
 * - auto_min: cuántos productos deben compartir una palabra para crear una
 *   categoría automática a partir de ella.
 * - max_new_categories: si el plan crea más categorías nuevas que este número,
 *   la migración se aborta sin aplicar nada (protección ante errores de reglas).
 */
return array(
    'aliases' => array(
        'aretes'      => 'Aretes',
        'pulsera'     => 'Pulseras',
        'collar'      => 'Collares',
        // "Okama" significa "collar" en el dialecto de la comunidad: se agrupan en su
        // propia categoría (no en 'Collares') y el nombre lleva el significado.
        'okama'       => 'Okamas (Collares)',
        'licor'       => 'Licores',
        'sonajera'    => 'Sonajeras',
        'sonajero'    => 'Sonajeras',
        'anillo'      => 'Anillos',
        'manilla'     => 'Manillas',
        'mochila'     => 'Mochilas',
        'bolso'       => 'Bolsos',
        'canasto'     => 'Canastos',
        'canasta'     => 'Canastos',
        'cesta'       => 'Canastos',
        'sombrero'    => 'Sombreros',
        'hamaca'      => 'Hamacas',
        'tejido'      => 'Tejidos',
        'vasija'      => 'Vasijas',
        'tambor'      => 'Tambores',
        'flauta'      => 'Flautas',
        'diadema'     => 'Diademas',
        'cinturon'    => 'Cinturones',
        'tapiz'       => 'Tapices',
        'dulce'       => 'Dulces',
        'cafe'        => 'Café',
        'miel'        => 'Miel',
        'chocolate'   => 'Chocolates',
        'aguardiente' => 'Licores',
        'vino'        => 'Licores',
        'ron'         => 'Licores',
    ),
    'stop' => array(
        'producto', 'productos', 'kit', 'set', 'combo', 'pack', 'paquete',
        'nuevo', 'nueva', 'grande', 'pequeno', 'mediano', 'unico', 'unica',
        'de', 'del', 'con', 'para', 'por', 'sin', 'los', 'las', 'el', 'la',
        'un', 'una', 'y', 'en', 'tienda', 'artesanal', 'artesania', 'artesanias',
    ),
    'auto_min'            => 2,
    'max_new_categories'  => 15,
);

<?php
/**
 * Test 6 — Límites del chat de compras: velocidad, cuota diaria de visitante y
 * de usuario, advertencias/bloqueos, presupuesto de tokens y limpieza.
 *
 * Usa el $wpdb falso en memoria y el reloj inyectable AMZ_Shopper_Limits::$now.
 *
 *   C:\xampp\php\php.exe tests\test06-shopper-limits.php
 *
 * @package WCFM_AI_Assistant
 */

require __DIR__ . '/shopper-bootstrap.php';

$fails = array();
$L     = 'AMZ_Shopper_Limits';

// Instante base: múltiplo de 60 (inicio de minuto) y de 3 (inicio de ventana de 3 s).
$T0 = 1200000000;
$DAY = 86400;

/** Código de error de un resultado de check_and_count(), o 'ok'. */
function amz_code( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() : 'ok';
}

/* --- 1. Velocidad: más de 1 mensaje en 3 s ------------------------------- */
amz_reset();
amz_set_settings( array( 'per_minute' => 6 ) );
$L::$now = $T0;
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipA', 0 ) ), 'El primer mensaje debe aceptarse.' );
$r = $L::check_and_count( 'ipA', 0 );
amz_check( $fails, 'amz_too_fast' === amz_code( $r ), 'Un segundo mensaje dentro de 3 s debe ser amz_too_fast.' );
amz_check( $fails, 429 === ( is_wp_error( $r ) ? $r->get_error_data()['status'] : 0 ), 'amz_too_fast debe responder con HTTP 429.' );
$L::$now = $T0 + 3; // Ventana nueva.
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipA', 0 ) ), 'Tras 3 s se vuelve a aceptar.' );

/* --- 2. Velocidad: por minuto (6 por minuto) ----------------------------- */
amz_reset();
amz_set_settings( array( 'per_minute' => 6 ) );
$base = $T0 + 600;
$ok_count = 0;
for ( $i = 0; $i < 6; $i++ ) {
	$L::$now = $base + $i * 5; // 5 s entre mensajes: no cuenta como ráfaga.
	if ( 'ok' === amz_code( $L::check_and_count( 'ipB', 0 ) ) ) {
		$ok_count++;
	}
}
amz_check( $fails, 6 === $ok_count, "Deben aceptarse 6 mensajes por minuto (aceptados {$ok_count})." );
$L::$now = $base + 30;
amz_check( $fails, 'amz_too_fast' === amz_code( $L::check_and_count( 'ipB', 0 ) ), 'El 7º mensaje del minuto debe rechazarse.' );
$L::$now = $base + 60; // Minuto nuevo.
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipB', 0 ) ), 'Al cambiar de minuto se acepta de nuevo.' );

/* --- 3. Cuota diaria de visitante (guest_daily) -------------------------- */
amz_reset();
amz_set_settings( array( 'per_minute' => 600, 'guest_daily' => 3 ) );
$day = (int) ( floor( $T0 / $DAY ) * $DAY ) + 3600; // Dentro de un día UTC.
$L::$now = $day;
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipC', 0 ) ), 'Visitante: mensaje 1 de 3 debe aceptarse.' );
$L::$now = $day + 5;
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipC', 0 ) ), 'Visitante: mensaje 2 de 3 debe aceptarse.' );
$L::$now = $day + 10;
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipC', 0 ) ), 'Visitante: mensaje 3 de 3 debe aceptarse.' );
$L::$now = $day + 15;
$r = $L::check_and_count( 'ipC', 0 );
amz_check( $fails, 'amz_daily_limit' === amz_code( $r ), 'Visitante: el 4º mensaje del día debe ser amz_daily_limit.' );
amz_check( $fails, 429 === ( is_wp_error( $r ) ? $r->get_error_data()['status'] : 0 ), 'amz_daily_limit debe responder con HTTP 429.' );
$L::$now = $day + 20;
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipD', 0 ) ), 'El límite diario es por IP: otra IP no se ve afectada.' );

/* --- 4. Cuota diaria de usuario registrado (user_daily) ------------------ */
amz_reset();
amz_set_settings( array( 'per_minute' => 600, 'guest_daily' => 100, 'user_daily' => 2 ) );
$L::$now = $day;
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipU', 42 ) ), 'Usuario: mensaje 1 de 2 debe aceptarse.' );
$L::$now = $day + 5;
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipU', 42 ) ), 'Usuario: mensaje 2 de 2 debe aceptarse.' );
$L::$now = $day + 10;
amz_check( $fails, 'amz_daily_limit' === amz_code( $L::check_and_count( 'ipU', 42 ) ), 'Usuario: el 3º mensaje debe superar user_daily.' );
$L::$now = $day + 15;
amz_check( $fails, 'amz_daily_limit' === amz_code( $L::check_and_count( 'ipU2', 42 ) ), 'El contador de usuario no depende de la IP (cambiar de IP no salta el límite).' );

/* Un usuario registrado usa user_daily, no guest_daily. */
amz_reset();
amz_set_settings( array( 'per_minute' => 600, 'guest_daily' => 1, 'user_daily' => 5 ) );
$L::$now = $day;
$all_ok = true;
for ( $i = 0; $i < 3; $i++ ) {
	$L::$now = $day + $i * 5;
	$all_ok = $all_ok && 'ok' === amz_code( $L::check_and_count( 'ipE', 7 ) );
}
amz_check( $fails, $all_ok, 'Usuario con user_daily=5 debe poder enviar 3 mensajes aunque guest_daily=1.' );
$L::$now = $day + 20;
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipF', 0 ) ), 'Visitante: guest_daily=1 permite el primer mensaje.' );
$L::$now = $day + 25;
amz_check( $fails, 'amz_daily_limit' === amz_code( $L::check_and_count( 'ipF', 0 ) ), 'Visitante: con guest_daily=1 el 2º mensaje del día se rechaza.' );

/* --- 5. Reinicio diario (UTC) ------------------------------------------- */
amz_reset();
amz_set_settings( array( 'per_minute' => 600, 'user_daily' => 1 ) );
$L::$now = $day;
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipR', 9 ) ), 'Reinicio: primer mensaje del día.' );
$L::$now = $day + 5;
amz_check( $fails, 'amz_daily_limit' === amz_code( $L::check_and_count( 'ipR', 9 ) ), 'Reinicio: segundo mensaje del mismo día se rechaza.' );
$L::$now = $day + $DAY;
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipR', 9 ) ), 'Reinicio: al día siguiente el contador vuelve a cero.' );

/* --- 6. Advertencias y bloqueo ------------------------------------------- */
amz_reset();
$L::$now = $T0;
$L::strike( 'ip-strike' );
$L::$now = $T0 + 3600; // Otra hora: las advertencias no se acumulan entre horas.
$L::strike( 'ip-strike' );
$L::$now = $T0 + 7200;
$L::strike( 'ip-strike' );
amz_check( $fails, false === $L::is_blocked( 'ip-strike' ), 'Una advertencia por hora no bloquea (3 horas distintas).' );

amz_reset();
$L::$now = $T0;
$L::strike( 'ip-bad' );
$L::strike( 'ip-bad' );
amz_check( $fails, false === $L::is_blocked( 'ip-bad' ), 'Dos advertencias en la misma hora no bloquean todavía.' );
$L::strike( 'ip-bad' );
amz_check( $fails, true === $L::is_blocked( 'ip-bad' ), 'La 3ª advertencia en la misma hora debe bloquear.' );
amz_check( $fails, 'amz_blocked' === amz_code( $L::check_and_count( 'ip-bad', 0 ) ), 'Una IP bloqueada debe recibir amz_blocked.' );
amz_check( $fails, 429 === ( is_wp_error( $L::check_and_count( 'ip-bad', 0 ) ) ? $L::check_and_count( 'ip-bad', 0 )->get_error_data()['status'] : 0 ), 'amz_blocked debe responder con HTTP 429.' );
amz_check( $fails, false === $L::is_blocked( 'ip-otra' ), 'El bloqueo solo afecta a la IP bloqueada.' );
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ip-otra', 0 ) ), 'Otra IP sigue pudiendo chatear mientras una está bloqueada.' );

$L::$now = $T0 + 3599;
amz_check( $fails, true === $L::is_blocked( 'ip-bad' ), 'El bloqueo dura 3600 s (sigue activo a 3599 s).' );
$L::$now = $T0 + 3600;
amz_check( $fails, false === $L::is_blocked( 'ip-bad' ), 'El bloqueo termina a los 3600 s.' );

/* --- 7. Presupuesto de tokens: reserve / adjust -------------------------- */
amz_reset();
amz_set_settings( array( 'daily_usd' => 2.0, 'usd_per_million' => 1.0 ) ); // 2.000.000 tokens/día.
$L::$now = $day + 5 * $DAY;
amz_check( $fails, true === $L::reserve_tokens( 1500000 ), 'Reserva dentro del presupuesto debe aceptarse.' );
amz_check( $fails, false === $L::reserve_tokens( 600000 ), 'Reserva que supera el presupuesto debe rechazarse.' );
amz_check( $fails, 1500000 === $L::stats()['tokens_today'], 'Una reserva rechazada debe revertirse (sigue 1.500.000).' );
amz_check( $fails, true === $L::reserve_tokens( 500000 ), 'Reserva que llega exactamente al tope debe aceptarse.' );
amz_check( $fails, false === $L::reserve_tokens( 1 ), 'Con el presupuesto agotado no se reserva más.' );
amz_check( $fails, 2000000 === $L::stats()['tokens_today'], 'Tokens de hoy deben ser 2.000.000 tras el tope.' );

$L::adjust_tokens( -3000 );
amz_check( $fails, 1997000 === $L::stats()['tokens_today'], 'adjust_tokens(-3000) debe corregir el consumo a la baja.' );
$L::adjust_tokens( 500 );
amz_check( $fails, 1997500 === $L::stats()['tokens_today'], 'adjust_tokens(+500) debe sumar.' );
$L::adjust_tokens( -999999999 );
amz_check( $fails, 0 === $L::stats()['tokens_today'], 'adjust_tokens nunca debe bajar de 0.' );

amz_reset();
amz_set_settings( array( 'daily_usd' => 2.0, 'usd_per_million' => 2.0 ) ); // 1.000.000 tokens/día.
$L::$now = $day + 6 * $DAY;
amz_check( $fails, true === $L::reserve_tokens( 1000000 ), 'Con 2 USD por millón el tope son 1.000.000 tokens.' );
amz_check( $fails, false === $L::reserve_tokens( 1 ), 'Con el tope de 1.000.000 no cabe ni un token más.' );

amz_reset();
amz_set_settings( array( 'daily_usd' => 2.0, 'usd_per_million' => 1.0 ) );
$L::$now = $day + 7 * $DAY;
$L::reserve_tokens( 2000000 );
amz_check( $fails, 2.0 === $L::stats()['usd_today'], 'usd_today debe ser tokens/1e6 * USD por millón (2.0).' );

/* --- 8. stats() ---------------------------------------------------------- */
amz_reset();
amz_set_settings( array( 'per_minute' => 600, 'guest_daily' => 100 ) );
$L::$now = $day + 8 * $DAY;
$L::check_and_count( 'ipS1', 0 );
$L::$now += 5;
$L::check_and_count( 'ipS1', 0 );
$L::$now += 5;
$L::check_and_count( 'ipS1', 0 );
$L::$now += 1; // Dentro de 3 s del anterior: rechazado por ráfaga.
$L::check_and_count( 'ipS1', 0 );
$L::strike( 'ipS2' );
$L::strike( 'ipS2' );
$L::strike( 'ipS2' );
$st = $L::stats();
amz_check( $fails, 3 === $st['messages_today'], 'stats(): solo cuenta los mensajes aceptados (3).' );
amz_check( $fails, 1 === $st['blocked'], 'stats(): cuenta las IP bloqueadas activas (1).' );
amz_check( $fails, array_keys( $st ) === array( 'messages_today', 'tokens_today', 'usd_today', 'blocked' ), 'stats(): claves del contrato.' );

/* --- 9. cleanup(): borra contadores de más de 2 días y bloqueos vencidos -- */
amz_reset();
amz_set_settings( array( 'per_minute' => 600, 'guest_daily' => 100 ) );
$old = $T0 - 3 * $DAY;
$L::$now = $old;
$L::check_and_count( 'ipOld', 0 );
$L::strike( 'ipOld' );
$L::strike( 'ipOld' );
$L::strike( 'ipOld' ); // Bloqueo que vence en old + 3600.

$now = $T0;
$L::$now = $now;
$L::reserve_tokens( 1000 );        // Contador de hoy: debe sobrevivir.
$L::check_and_count( 'ipNew', 0 ); // Contador reciente: debe sobrevivir.
$L::cleanup();

$names = array_keys( $GLOBALS['wpdb']->tables['wp_options'] );
$stale = array_filter( $names, function ( $n ) use ( $now ) {
	if ( 0 === strpos( $n, 'amz_ai_lim_b_' ) ) {
		return false;
	}
	$parts = explode( '_', $n );
	return (int) end( $parts ) < $now - 2 * 86400;
} );
amz_check( $fails, empty( $stale ), 'cleanup() debe borrar contadores de más de 2 días (quedan ' . implode( ',', $stale ) . ').' );
amz_check( $fails, ! in_array( 'amz_ai_lim_b_ipOld', $names, true ), 'cleanup() debe borrar bloqueos vencidos.' );
amz_check( $fails, $L::stats()['tokens_today'] === 1000, 'cleanup() no debe borrar el contador de hoy.' );
amz_check( $fails, count( array_filter( $names, function ( $n ) { return false !== strpos( $n, 'ipNew' ); } ) ) > 0, 'cleanup() no debe borrar contadores recientes.' );

/* --- 10. Regresión: bloqueo por identidad, no por IP compartida ---------- */
amz_reset();
$L::$now = $T0;
$L::strike( 'u42' );
$L::strike( 'u42' );
$L::strike( 'u42' );
amz_check( $fails, true === $L::is_blocked( 'u42' ), 'Regresión: tres advertencias bloquean la identidad del usuario (u42).' );
amz_check( $fails, 'amz_blocked' === amz_code( $L::check_and_count( 'ipX', 42 ) ), 'Regresión: un usuario bloqueado recibe amz_blocked.' );
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipX', 43 ) ), 'Regresión: otro usuario desde la misma IP no queda bloqueado.' );

amz_reset();
$L::$now = $T0;
$L::strike( 'ipZ' );
$L::strike( 'ipZ' );
$L::strike( 'ipZ' );
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipZ', 42 ) ), 'Regresión: un usuario logueado no queda bloqueado por el hash de su IP.' );
amz_check( $fails, 'amz_blocked' === amz_code( $L::check_and_count( 'ipZ', 0 ) ), 'Regresión: el visitante de una IP bloqueada sigue bloqueado.' );

/* --- 11. Regresión: tope diario por IP para usuarios registrados ---------- */
amz_reset();
amz_set_settings( array( 'per_minute' => 600, 'user_daily' => 1 ) );
$L::$now = $day;
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipShared', 1 ) ), 'Regresión: cuenta 1 desde la IP compartida dentro de su límite.' );
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipShared', 2 ) ), 'Regresión: cuenta 2 desde la IP compartida dentro de su límite.' );
amz_check( $fails, 'ok' === amz_code( $L::check_and_count( 'ipShared', 3 ) ), 'Regresión: cuenta 3 (3 x user_daily) aún permitida.' );
amz_check( $fails, 'amz_daily_limit' === amz_code( $L::check_and_count( 'ipShared', 4 ) ), 'Regresión: la 4.ª cuenta de la misma IP supera 3 x user_daily.' );
$L::$now = $day + 10; // Fuera de la ventana de 3 s para que se evalúe el tope diario.
amz_check( $fails, 'amz_daily_limit' === amz_code( $L::check_and_count( 'ipShared', 1 ) ), 'Regresión: el límite del propio usuario sigue vigente.' );

/* --- 12. Regresión: límite de productos por minuto (30) ------------------ */
amz_reset();
$L::$now = $T0;
$ok_p = 0;
for ( $i = 0; $i < 30; $i++ ) {
	if ( true === $L::check_products( 'ipP', 0 ) ) {
		$ok_p++;
	}
}
amz_check( $fails, 30 === $ok_p, 'Regresión: 30 peticiones de productos por minuto deben aceptarse.' );
$r = $L::check_products( 'ipP', 0 );
amz_check( $fails, 'amz_too_fast' === amz_code( $r ) && 429 === $r->get_error_data()['status'], 'Regresión: la 31.ª petición de productos del minuto es amz_too_fast (429).' );
amz_check( $fails, true === $L::check_products( 'ipP', 7 ), 'Regresión: el contador de productos es por identidad (otro usuario no se ve afectado).' );
$L::$now = $T0 + 60;
amz_check( $fails, true === $L::check_products( 'ipP', 0 ), 'Regresión: el contador de productos se reinicia al minuto siguiente.' );

/* --- 13. Regresión: importaciones de historial, 5 por usuario y día ------ */
amz_reset();
$L::$now = $day;
$ok_i = 0;
for ( $i = 0; $i < 5; $i++ ) {
	if ( true === $L::check_import( 55 ) ) {
		$ok_i++;
	}
}
amz_check( $fails, 5 === $ok_i, 'Regresión: 5 importaciones por día deben aceptarse.' );
$r = $L::check_import( 55 );
amz_check( $fails, 'amz_import_limit' === amz_code( $r ) && 429 === $r->get_error_data()['status'], 'Regresión: la 6.ª importación del día responde 429.' );
amz_check( $fails, true === $L::check_import( 56 ), 'Regresión: el límite de importación es por usuario.' );

amz_finish( 6, 'shopper limits', $fails );

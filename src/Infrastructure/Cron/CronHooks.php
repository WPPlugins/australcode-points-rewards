<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Cron;

defined( 'ABSPATH' ) || exit;

/**
 * Los eventos de WP-Cron del plugin, en UN lugar: los agendan los servicios, los desagendan
 * `Deactivator` y `Uninstaller`.
 *
 * 🔴 QUÉ DEFECTO CIERRA (pro/P-19 ≡ ciclo/C-13 · ciclo/C-07). Había dos listas literales a mano, y
 * las dos iban atrás del código: ninguna nombraba `acrwd_release_unpaid_redemption` (W1, ADR-022),
 * y `Deactivator` sacaba UNA instancia por hook (`wp_next_scheduled` + `wp_unschedule_event`), así
 * que un evento duplicado sobrevivía a desactivar. Ahora se desagenda con `wp_unschedule_hook()`,
 * que saca TODAS las instancias, con cualquier argumento: el evento único de liberar un canje lleva
 * el id del pedido, y `wp_clear_scheduled_hook( $hook )` sin argumentos ni lo ve.
 * `W5CronHooksParityTest` deriva del código cada `wp_schedule_*` y exige que esté acá.
 *
 * Son nombres, no clases: nada acá referencia código Pro, y en el free desagendar un hook que
 * nadie agendó no hace nada.
 */
final class CronHooks {

	/** Recurrentes (diarios, a hora local fija; los agenda el `register()` de cada servicio). */
	public const RECURRING = array(
		'acrwd_expire_points',          // PointsExpiryService (Pro).
		'acrwd_birthday_tick',          // BirthdayHook (Pro).
		'acrwd_points_expiring_tick',   // RewardEmails (Pro).
		'acrwd_redemption_refund_tick', // RedemptionOptions (Pro).
	);

	/** Únicos, con argumentos (uno por pedido). */
	public const SINGLE = array(
		'acrwd_release_unpaid_redemption', // RedemptionCartHook (core): libera el canje de un pedido impago.
	);

	/**
	 * @return string[]
	 */
	public static function all(): array {
		return array_merge( self::RECURRING, self::SINGLE );
	}

	/**
	 * Desagenda todas las instancias de todos los eventos del plugin.
	 */
	public static function unschedule_all(): void {
		foreach ( self::all() as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Saca los recurrentes DUPLICADOS; el `register()` del servicio lo reagenda una vez, a su hora.
	 *
	 * 1.3.x agendaba a «primer request + 24 h» desde `register()`, y dos requests en frío dejaban dos
	 * eventos con timestamps distintos: el barrido y el recordatorio corrían dos veces por día. Desde
	 * 1.4.0 el timestamp es una hora local fija (dos requests calculan el mismo y el evento colapsa en
	 * la misma clave), pero el duplicado que YA existe en una tienda que actualiza no se va solo: se
	 * limpia acá cuando el build nuevo migra. Un evento único y sano no se toca.
	 *
	 * @return int Hooks que tenían duplicados.
	 */
	public static function dedupe_recurring(): int {
		$cron = _get_cron_array();
		if ( ! is_array( $cron ) ) {
			return 0;
		}

		$limpiados = 0;
		foreach ( self::RECURRING as $hook ) {
			$n = 0;
			foreach ( $cron as $eventos ) {
				$n += ( is_array( $eventos ) && isset( $eventos[ $hook ] ) && is_array( $eventos[ $hook ] ) ) ? count( $eventos[ $hook ] ) : 0;
			}
			if ( $n > 1 ) {
				wp_unschedule_hook( $hook );
				++$limpiados;
			}
		}

		return $limpiados;
	}
}

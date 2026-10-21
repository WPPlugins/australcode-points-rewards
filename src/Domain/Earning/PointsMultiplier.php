<?php

declare(strict_types=1);

namespace Australcode\Rewards\Domain\Earning;

defined( 'ABSPATH' ) || exit;

/**
 * Multiplica puntos por un factor sin perder un punto por el error de la coma flotante.
 *
 * 🔴 QUÉ DEFECTO CIERRA (pro/P-17). `floor( 100 * 1.15 )` es `floor( 114.99999999999999 )` = 114:
 * medido con `php -r`, 100×1,15 → 114, 700×1,15 → 804 y 100×0,29 → 28. Los cuatro escalones del
 * earning (rol → tier → campaña → regla) truncaban así, y el error se acumulaba. El redondeo a 6
 * decimales antes del `floor` borra el error de representación sin cambiar la regla: el resultado
 * sigue siendo el piso del producto exacto (nunca se regala un punto que el factor no da).
 *
 * CORE — no es @fs_premium_only: lo usa el multiplicador por rol (Free) además de los Pro. Una sola
 * implementación, porque dos copias de una regla de contabilidad divergen y nadie se entera.
 */
final class PointsMultiplier {

	/** Decimales a los que se lleva el producto antes del piso. */
	private const PRECISION = 6;

	public static function apply( int $points, float $multiplier ): int {
		return (int) floor( round( $points * $multiplier, self::PRECISION ) );
	}
}

<?php

declare(strict_types=1);

namespace Australcode\Rewards\Domain\Wallet;

/**
 * Escribe la columna `lifetime_net` (DS-03, dinero/D-10) sin tocar las columnas de dinero.
 *
 * POR QUÉ UN PUERTO APARTE Y NO UN PARÁMETRO MÁS DE `BalanceRepository::apply_delta()`. Ese
 * método lo implementan ~20 dobles en memoria de la suite, repartidos en archivos de tests de
 * otras olas; cambiarle la firma los rompe a todos a la vez. `apply_delta()` ya sube el neto
 * junto con `lifetime_earned` (una Earn sube los dos), y lo ÚNICO que falta es bajarlo en una
 * reversa. Eso es este puerto, que implementa sólo la tabla real.
 *
 * No hay atomicidad entre las dos escrituras y no hace falta: cada una es un delta aplicado
 * por MySQL, así que el orden no pierde nada, y el neto sólo alimenta el tier.
 */
interface LifetimeNetLedger {

	/**
	 * Suma `$net_delta` (negativo en una reversa) a `lifetime_net`.
	 */
	public function apply_net_delta( int $user_id, int $net_delta ): void;
}

<?php

declare(strict_types=1);

namespace Australcode\Rewards\Domain\Wallet;

/**
 * Un débito que se aplica SÓLO si el saldo alcanza, en una sola escritura atómica.
 *
 * 🔴 QUÉ DEFECTO CIERRA (wp-auditor/A-30 ≡ dinero/D-12 b). El canje del carrito era
 * chequear-y-actuar: `quote()` leía el saldo y el débito era incondicional, así que dos checkouts
 * simultáneos del mismo cliente gastaban dos veces los mismos puntos y el saldo quedaba negativo.
 * El que llega segundo tiene que perder la carrera, no sobregirar.
 *
 * Puerto aparte de `BalanceRepository` por la misma razón que `LifetimeNetLedger`: ese contrato lo
 * implementan ~20 dobles en memoria de la suite, en archivos de otras olas.
 */
interface ConditionalDebit {

	/**
	 * Resta `$points` (positivo) del saldo si `points_balance >= $points`, y suma `$redeemed_delta`
	 * a `lifetime_redeemed`, todo en la misma escritura.
	 *
	 * @return Balance|null El saldo después del débito, o null si no alcanzaba (no se escribió nada).
	 */
	public function debit_if_available( int $user_id, int $points, int $redeemed_delta ): ?Balance;
}

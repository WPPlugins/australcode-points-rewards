<?php

declare(strict_types=1);

namespace Australcode\Rewards\Domain\Wallet;

defined( 'ABSPATH' ) || exit;

/**
 * What a user's balance row WOULD hold if it were derived from the ledger right
 * now, instead of accumulated one `credit()` at a time.
 *
 * The three figures mirror `WalletService::credit()` exactly, and the mirroring
 * is the whole contract — a recalculation that computed them differently would
 * not repair drift, it would author new drift with an authoritative-sounding
 * name:
 *
 * - `points_balance`   — the sum of EVERY delta, whatever its status. A reversal
 *   writes a compensating `Refund` entry through `credit()` and only flags the
 *   originals, so excluding reverted rows would subtract the same points twice.
 * - `lifetime_earned`  — positive `Earn` deltas, never decremented by a later
 *   refund, because `credit()` never decrements it either.
 * - `lifetime_redeemed` — negative `Redeem` deltas, as a positive figure.
 * - `lifetime_net`     — `lifetime_earned` menos las `Refund` (reversas) escritas desde que
 *   existe la columna (`M0014AddBalanceLifetimeNet::since()`). El corte por fecha es lo que
 *   hace que `recalc` respete lo decidido en DS-03: el neto no es retroactivo, así que una
 *   reversa anterior a la migración no puede bajar de tier a nadie por la puerta de atrás.
 */
final class LedgerTotals {

	/** Lo ganado neto de reversas (DS-03). Sin dato, el bruto. */
	public readonly int $lifetime_net;

	public function __construct(
		public readonly int $user_id,
		public readonly int $points_balance = 0,
		public readonly int $lifetime_earned = 0,
		public readonly int $lifetime_redeemed = 0,
		?int $lifetime_net = null,
	) {
		$this->lifetime_net = $lifetime_net ?? $lifetime_earned;
	}

	/**
	 * Whether a stored balance already agrees with the ledger. `tier_id` and
	 * `updated_at` are outside the ledger's authority and are never compared.
	 */
	public function matches( Balance $balance ): bool {
		return $balance->points_balance === $this->points_balance
			&& $balance->lifetime_earned === $this->lifetime_earned
			&& $balance->lifetime_redeemed === $this->lifetime_redeemed
			&& $balance->lifetime_net === $this->lifetime_net;
	}
}

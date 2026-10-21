<?php

declare(strict_types=1);

namespace Australcode\Rewards\Domain\Wallet;

/**
 * Persistence for the denormalized per-user balance. Implementation in
 * Infrastructure/Wallet keeps the domain testable without a real $wpdb.
 */
interface BalanceRepository {

	/**
	 * Returns an empty balance (zeros) if the user has no row yet.
	 */
	public function find( int $user_id ): Balance;

	public function save( Balance $balance ): void;

	/**
	 * Aplica un DELTA al saldo y devuelve el estado resultante, autoritativo.
	 *
	 * 🔴 POR QUÉ EXISTE, Y POR QUÉ `save()` NO ALCANZA. `save()` escribe valores
	 * ABSOLUTOS que el llamador calculó de una lectura previa: es leer-modificar-escribir,
	 * y dos operaciones concurrentes sobre el mismo usuario se pisan. Medido: dos créditos
	 * de 100 y 50 leen ambos 0, escriben 100 y 50, y el saldo queda en 50 mientras el
	 * ledger —que es inmutable y sí registró los dos— suma 150. Esa es la deriva entre
	 * ledger y saldo que se midió en 3 escenarios.
	 *
	 * El docblock de la implementación decía «atomic upsert»; el SQL escribía un absoluto.
	 *
	 * @param int $user_id          Usuario.
	 * @param int $points_delta     Cuánto sumar (o restar) al saldo.
	 * @param int $earned_delta     Cuánto sumar a lifetime_earned.
	 * @param int $redeemed_delta   Cuánto sumar a lifetime_redeemed.
	 * @return Balance El saldo DESPUÉS de aplicar el delta, releído de la fuente.
	 */
	public function apply_delta( int $user_id, int $points_delta, int $earned_delta, int $redeemed_delta ): Balance;

	/**
	 * Escribe SOLO `tier_id`. Ninguna columna de dinero se toca.
	 *
	 * 🔴 EXISTE POR LA MISMA RAZÓN QUE `apply_delta()`, EN EL SENTIDO CONTRARIO. Cambiar el
	 * tier con `save()` reescribe `points_balance`, `lifetime_earned` y `lifetime_redeemed`
	 * con lo que el llamador leyó ANTES, así que un crédito que aterrice en el medio se
	 * pierde y el ledger —inmutable— queda sumando más que el saldo.
	 *
	 * Y el medio no es un borde: `TierService::refresh_tier()` corre colgado de
	 * `acrwd_points_earned`, o sea pegado a cada crédito. Medido: un cliente con 100 puntos
	 * recibe 70 mientras se promueve su tier y queda en 100 — los 70 desaparecen del saldo
	 * con su fila Earn intacta en el ledger.
	 *
	 * @param int    $user_id Usuario.
	 * @param string $tier_id El tier nuevo; cadena vacía para «ninguno».
	 */
	public function set_tier( int $user_id, string $tier_id ): void;
}

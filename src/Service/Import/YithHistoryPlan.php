<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service\Import;

use Australcode\Rewards\Domain\Wallet\Transaction;

defined( 'ABSPATH' ) || exit;

/**
 * Lo que el importador fiel va a escribir para UN cliente, y lo que eso deja: el resultado puro de
 * `YithHistoryPlanner`, antes de tocar la base. El dry-run informa esto mismo sin escribirlo.
 */
final class YithHistoryPlan {

	/**
	 * @param list<Transaction>                               $entries        Las filas del ledger, en orden, con su
	 *                                                                        fecha original y el remanente de lote
	 *                                                                        que les deja la reproducción.
	 * @param list<array{remaining:int,expires_at:?string}>   $lots           Los lotes que quedan vivos.
	 * @param list<int>                                       $orders_awarded Pedidos con lo ganado vigente.
	 * @param list<int>                                       $orders_reverted Pedidos cuya ganancia YITH revirtió entera.
	 * @param array<int,array{points:int,reverted:bool}>      $orders_redeemed Pedidos con canje: lo canjeado y si
	 *                                                                        YITH ya lo devolvió entero.
	 */
	public function __construct(
		public readonly int $user_id,
		public readonly array $entries,
		public readonly int $log_rows,
		public readonly int $skipped_rows,
		public readonly int $replay_sum,
		public readonly int $yith_total,
		public readonly int $reconciliation,
		public readonly int $reconciliation_rows,
		public readonly int $lotless,
		public readonly array $lots,
		public readonly array $orders_awarded,
		public readonly array $orders_reverted,
		public readonly array $orders_redeemed = array(),
	) {
	}

	/** Si no hubo historial y entró un asiento único con el saldo. */
	public function is_snapshot(): bool {
		return 0 === $this->log_rows;
	}

	/** Lo que el import mueve el saldo del cliente: siempre el saldo de YITH. */
	public function net(): int {
		$total = 0;
		foreach ( $this->entries as $entry ) {
			$total += $entry->points_delta;
		}
		return $total;
	}
}

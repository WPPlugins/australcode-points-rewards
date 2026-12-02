<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service;

use Australcode\Rewards\Domain\Wallet\Balance;
use Australcode\Rewards\Domain\Wallet\BalanceDirectory;
use Australcode\Rewards\Domain\Wallet\BalanceRepository;
use Australcode\Rewards\Domain\Wallet\ExpiryGateway;
use Australcode\Rewards\Domain\Wallet\LedgerAnalytics;
use Australcode\Rewards\Domain\Wallet\LedgerTotals;

defined( 'ABSPATH' ) || exit;

/**
 * Audits the denormalized balance rows against the ledger, and optionally
 * rewrites them from it.
 *
 * `WalletService::credit()` keeps the balance up to date incrementally, which is
 * what makes reads O(1). The cost is that the balance is only correct as long as
 * nobody removes ledger rows behind its back: deleting a transaction does not
 * decrement anything, so the two drift apart silently and nothing in the plugin
 * notices or can put it right. That is not hypothetical — an audit probe seeded
 * 42 entries, deleted them with plain SQL, and left a wallet claiming 210 points
 * the ledger had no record of.
 *
 * No route inside the product deletes ledger rows (there is no personal-data
 * eraser and order deletion is not hooked), so this exists for what happens
 * around the product: support scripts, database tools, migrations, restores.
 *
 * The ledger is the authority. The balance is a cache of it.
 */
final class BalanceRecalculator {

	public function __construct(
		private readonly LedgerAnalytics $analytics,
		private readonly BalanceRepository $balances,
		private readonly BalanceDirectory $directory,
		private readonly ExpiryGateway $lotes,
	) {
	}

	/**
	 * @param int|null $user_id One user, or null for every wallet.
	 * @param bool     $dry_run Report only; write nothing.
	 *
	 * @return array{checked:int,drifted:int,repaired:int,lots:int,details:array<int,array{user_id:int,from:string,to:string}>}
	 */
	public function run( ?int $user_id = null, bool $dry_run = false ): array {
		$ledger = array();
		foreach ( $this->analytics->totals_by_user( $user_id ) as $totals ) {
			$ledger[ $totals->user_id ] = $totals;
		}

		// A wallet whose ledger rows were ALL removed has no group to appear in
		// above, and it is the worst case of the drift this repairs — so the set of
		// users comes from the balances, with the ledger answering for each. The
		// two sources together are what make "checked" mean every wallet.
		$user_ids = null === $user_id ? $this->all_balance_user_ids() : array( $user_id );
		foreach ( array_keys( $ledger ) as $id ) {
			if ( ! in_array( $id, $user_ids, true ) ) {
				$user_ids[] = $id;
			}
		}
		sort( $user_ids );

		$checked  = 0;
		$drifted  = 0;
		$repaired = 0;
		$details  = array();

		foreach ( $user_ids as $id ) {
			++$checked;
			$stored = $this->balances->find( $id );
			$totals = $ledger[ $id ] ?? new LedgerTotals( user_id: $id );

			if ( $totals->matches( $stored ) ) {
				continue;
			}

			++$drifted;
			$details[] = array(
				'user_id' => $id,
				'from'    => $this->describe_balance( $stored ),
				'to'      => $this->describe_totals( $totals ),
			);

			if ( $dry_run ) {
				continue;
			}

			$this->balances->save(
				new Balance(
					user_id: $id,
					points_balance: $totals->points_balance,
					lifetime_earned: $totals->lifetime_earned,
					lifetime_redeemed: $totals->lifetime_redeemed,
					// The tier is assigned by the Pro tier service, not derived from
					// the ledger. Recomputing it here would silently demote customers
					// on a free build, where nothing would ever put it back.
					tier_id: $stored->tier_id,
					lifetime_net: $totals->lifetime_net,
				)
			);
			++$repaired;
		}

		// Y los LOTES, que son la otra mitad de «reparado». El saldo sale de sumar deltas,
		// así que un ledger sano lo deja correcto — pero `points_remaining` se mantiene por
		// escritura, y una fila insertada fuera de `insert()` (un importador, una
		// restauración de base) no lo actualiza. Sin esta pasada, `recalc` devolvía una
		// tienda que se cree reparada y vuelve a expirar puntos ya gastados.
		// dinero/D-23 ≡ api/R-16: el dry-run CUENTA los lotes que la corrida real reescribiría, sin
		// escribirlos. Antes fijaba 0 y podía decir «every balance agrees» con lotes mal.
		$lotes_reescritos = $this->lotes->rebuild_lots( $user_id, $dry_run );

		return array(
			'checked'  => $checked,
			'drifted'  => $drifted,
			'repaired' => $repaired,
			'lots'     => $lotes_reescritos,
			'details'  => $details,
		);
	}

	/**
	 * Sólo los lotes de un cliente, por la misma reproducción que `run()`: para quien ya movió el saldo
	 * por delta y no tiene que reescribirlo (el import de YITH, A-08).
	 *
	 * @return int Lotes reescritos.
	 */
	public function rebuild_lots( int $user_id ): int {
		return $this->lotes->rebuild_lots( $user_id );
	}

	/**
	 * @return int[]
	 */
	private function all_balance_user_ids(): array {
		$ids   = array();
		$total = $this->directory->count();
		$page  = 200;

		for ( $offset = 0; $offset < $total; $offset += $page ) {
			foreach ( $this->directory->paginate( $page, $offset ) as $balance ) {
				$ids[] = $balance->user_id;
			}
		}

		return $ids;
	}

	private function describe_balance( Balance $balance ): string {
		return sprintf(
			'%d (earned %d, redeemed %d, net %d)',
			$balance->points_balance,
			$balance->lifetime_earned,
			$balance->lifetime_redeemed,
			$balance->lifetime_net
		);
	}

	private function describe_totals( LedgerTotals $totals ): string {
		return sprintf(
			'%d (earned %d, redeemed %d, net %d)',
			$totals->points_balance,
			$totals->lifetime_earned,
			$totals->lifetime_redeemed,
			$totals->lifetime_net
		);
	}
}

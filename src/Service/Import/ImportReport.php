<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable outcome of an import run (real or dry-run).
 *
 * - candidates:       source users that have a YITH balance record or a YITH log.
 * - already_imported: candidates skipped because they were imported before (either mode).
 * - eligible:         candidates that would be / were written this run.
 * - points:           sum of the YITH balances of the eligible users.
 * - imported:         users actually written (0 on a dry-run).
 *
 * Desde 1.5.0 (ADR-028) informa también lo del modo fiel: filas del log, conciliaciones, lotes vivos,
 * lo que vence en 30/60/90 días, clientes bloqueados y pedidos marcados. En el modo de saldos esos
 * campos quedan en 0.
 */
final class ImportReport {

	/**
	 * @param list<array{user_id:int,replay:int,yith:int,diff:int}> $reconciliation_cases Los casos de
	 *        mayor diferencia (a lo más 20), para revisarlos a mano.
	 */
	public function __construct(
		public readonly int $candidates,
		public readonly int $already_imported,
		public readonly int $eligible,
		public readonly int $points,
		public readonly int $imported,
		public readonly string $mode = 'balances',
		public readonly bool $dry_run = false,
		public readonly int $legacy_imported = 0,
		public readonly int $log_rows = 0,
		public readonly int $ledger_entries = 0,
		public readonly int $skipped_rows = 0,
		public readonly int $snapshot_users = 0,
		public readonly int $reconciled_users = 0,
		public readonly int $reconciliation_points = 0,
		public readonly array $reconciliation_cases = array(),
		public readonly int $lotless_points = 0,
		public readonly int $live_lots = 0,
		public readonly int $live_lot_points = 0,
		public readonly int $past_due_lots = 0,
		public readonly int $past_due_points = 0,
		public readonly int $expiring_30 = 0,
		public readonly int $expiring_60 = 0,
		public readonly int $expiring_90 = 0,
		public readonly int $blocked = 0,
		public readonly int $coupons_retired = 0,
		public readonly int $orders_marked = 0,
		public readonly int $remaining = 0,
	) {
	}

	/** Si quedó alguien por importar (la corrida se cortó por tiempo: se retoma corriéndola otra vez). */
	public function is_complete(): bool {
		return 0 === $this->remaining;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public static function from_array( array $data ): self {
		$int   = static fn ( string $k ): int => (int) ( $data[ $k ] ?? 0 );
		$cases = array();
		foreach ( (array) ( $data['reconciliation_cases'] ?? array() ) as $case ) {
			if ( is_array( $case ) ) {
				$cases[] = array(
					'user_id' => (int) ( $case['user_id'] ?? 0 ),
					'replay'  => (int) ( $case['replay'] ?? 0 ),
					'yith'    => (int) ( $case['yith'] ?? 0 ),
					'diff'    => (int) ( $case['diff'] ?? 0 ),
				);
			}
		}
		return new self(
			candidates: $int( 'candidates' ),
			already_imported: $int( 'already_imported' ),
			eligible: $int( 'eligible' ),
			points: $int( 'points' ),
			imported: $int( 'imported' ),
			mode: (string) ( $data['mode'] ?? 'balances' ),
			dry_run: (bool) ( $data['dry_run'] ?? false ),
			legacy_imported: $int( 'legacy_imported' ),
			log_rows: $int( 'log_rows' ),
			ledger_entries: $int( 'ledger_entries' ),
			skipped_rows: $int( 'skipped_rows' ),
			snapshot_users: $int( 'snapshot_users' ),
			reconciled_users: $int( 'reconciled_users' ),
			reconciliation_points: $int( 'reconciliation_points' ),
			reconciliation_cases: $cases,
			lotless_points: $int( 'lotless_points' ),
			live_lots: $int( 'live_lots' ),
			live_lot_points: $int( 'live_lot_points' ),
			past_due_lots: $int( 'past_due_lots' ),
			past_due_points: $int( 'past_due_points' ),
			expiring_30: $int( 'expiring_30' ),
			expiring_60: $int( 'expiring_60' ),
			expiring_90: $int( 'expiring_90' ),
			blocked: $int( 'blocked' ),
			coupons_retired: $int( 'coupons_retired' ),
			orders_marked: $int( 'orders_marked' ),
			remaining: $int( 'remaining' ),
		);
	}
}

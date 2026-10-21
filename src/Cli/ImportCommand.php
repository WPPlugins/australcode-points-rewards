<?php

declare(strict_types=1);

namespace Australcode\Rewards\Cli;

use Australcode\Rewards\Service\Import\ImportReport;
use Australcode\Rewards\Service\Import\YithImporter;
use Australcode\Rewards\Service\Import\YithSettingsImporter;

defined( 'ABSPATH' ) || exit;

/**
 * `wp acrwd import <source>` — migrate points from another loyalty plugin into
 * Australcode Points and Rewards. Registered only under WP-CLI.
 */
final class ImportCommand {

	public function __construct(
		private readonly YithImporter $yith,
		private readonly YithSettingsImporter $settings,
	) {
	}

	/**
	 * Imports points from YITH WooCommerce Points and Rewards.
	 *
	 * In full mode (the default) every row of the YITH points log becomes a ledger
	 * entry with its original date, order and a readable reason; earned points open
	 * lots that expire counting from their original date, and debits consume them
	 * oldest first. Each customer's final balance equals their YITH balance: when the
	 * log does not add up to it, a visible reconciliation entry closes the
	 * gap and the case is listed in the report. Customers banned in YITH are blocked;
	 * orders that earned points in YITH are marked as awarded so they are not awarded
	 * twice, and orders paid with YITH points return them when cancelled or refunded,
	 * like a native redemption. When every customer is imported, the redemption
	 * coupons YITH generated are moved to the trash. Balances mode is the 1.4 behaviour: three summary entries per
	 * customer, dated today, without history. Both modes are idempotent and resumable:
	 * customers already imported (in either mode) are skipped.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would be imported without writing anything.
	 *
	 * [--mode=<mode>]
	 * : full or balances.
	 * ---
	 * default: full
	 * options:
	 *   - full
	 *   - balances
	 * ---
	 *
	 * [--batch=<n>]
	 * : Customers per batch.
	 * ---
	 * default: 200
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Preview the migration
	 *     wp acrwd import yith --dry-run
	 *
	 *     # Run it
	 *     wp acrwd import yith
	 *
	 *     # The 1.4 balance-only import
	 *     wp acrwd import yith --mode=balances
	 *
	 * @when after_wp_load
	 *
	 * @param array<int,string>    $args       Positional arguments (unused).
	 * @param array<string,string> $assoc_args Associative arguments.
	 */
	public function yith( array $args, array $assoc_args ): void {
		unset( $args );
		$dry_run = isset( $assoc_args['dry-run'] );
		$mode    = (string) ( $assoc_args['mode'] ?? YithImporter::MODE_FULL );
		if ( ! in_array( $mode, array( YithImporter::MODE_FULL, YithImporter::MODE_BALANCES ), true ) ) {
			\WP_CLI::error( 'The --mode option must be "full" or "balances".' );
		}
		$batch = (int) ( $assoc_args['batch'] ?? 200 );
		if ( $batch < 1 ) {
			\WP_CLI::error( 'The --batch option needs a positive number.' );
		}

		$inicio   = microtime( true );
		$progress = static function ( int $done, int $total ) use ( $inicio ): void {
			\WP_CLI::log( sprintf( '  %d/%d customers (%.1f s, %.0f MB)', $done, $total, microtime( true ) - $inicio, memory_get_usage( true ) / 1048576 ) );
		};

		$report = $this->yith->run( $dry_run, $mode, $batch, $progress );

		foreach ( self::report_lines( $report ) as $line ) {
			\WP_CLI::log( $line );
		}

		// No gettext in WP-CLI output on purpose (see RecalcCommand).
		if ( $dry_run ) {
			\WP_CLI::success( sprintf( 'Dry run — no changes written. %d customer(s) would be imported.', $report->eligible ) );
			return;
		}
		\WP_CLI::success( sprintf( 'Imported %d customer(s) (%d points) in %.1f s.', $report->imported, $report->points, microtime( true ) - $inicio ) );
	}

	/**
	 * Maps the YITH WooCommerce Points and Rewards settings onto this plugin's settings.
	 *
	 * Reads the ywpar_* options the way YITH does (falling back to YITH's own
	 * defaults), writes the ones with an equivalent into acrwd_settings and lists the
	 * ones without one.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show the mapping without writing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp acrwd import yith-settings --dry-run
	 *
	 * @subcommand yith-settings
	 * @when after_wp_load
	 *
	 * @param array<int,string>    $args       Positional arguments (unused).
	 * @param array<string,string> $assoc_args Associative arguments.
	 */
	public function yith_settings( array $args, array $assoc_args ): void {
		unset( $args );
		$dry_run = isset( $assoc_args['dry-run'] );
		$result  = $this->settings->run( $dry_run );

		foreach ( $result['mapped'] as $key => $row ) {
			\WP_CLI::log( sprintf( '%-28s <- ywpar_%-40s = %s', $key, $row['yith'], (string) wp_json_encode( $row['value'] ) ) );
		}
		foreach ( $result['notes'] as $note ) {
			\WP_CLI::log( 'Note: ' . $note );
		}
		if ( array() !== $result['unmapped'] ) {
			\WP_CLI::log( sprintf( 'No equivalent (%d): %s', count( $result['unmapped'] ), implode( ', ', $result['unmapped'] ) ) );
		}

		if ( $dry_run ) {
			\WP_CLI::success( sprintf( 'Dry run — %d setting(s) would be written.', count( $result['mapped'] ) ) );
			return;
		}
		\WP_CLI::success( sprintf( '%d setting(s) written to acrwd_settings.', $result['written'] ? count( $result['mapped'] ) : 0 ) );
	}

	/**
	 * @return list<string>
	 */
	public static function report_lines( ImportReport $r ): array {
		$lines = array(
			sprintf( 'Mode: %s | candidates: %d | already imported: %d | eligible: %d | points: %d', $r->mode, $r->candidates, $r->already_imported, $r->eligible, $r->points ),
		);
		if ( 'full' !== $r->mode ) {
			return $lines;
		}
		if ( $r->legacy_imported > 0 ) {
			$lines[] = sprintf( 'Imported earlier by balances only (history not added): %d', $r->legacy_imported );
		}
		$lines[] = sprintf( 'YITH log rows: %d (skipped, zero amount: %d) | ledger entries: %d | customers without log: %d', $r->log_rows, $r->skipped_rows, $r->ledger_entries, $r->snapshot_users );
		$lines[] = sprintf( 'Reconciled with YITH: %d customer(s), net %d points', $r->reconciled_users, $r->reconciliation_points );
		foreach ( $r->reconciliation_cases as $case ) {
			$lines[] = sprintf( '  customer %d: log adds up to %d, YITH says %d (reconciliation %+d)', $case['user_id'], $case['replay'], $case['yith'], $case['diff'] );
		}
		$lines[] = sprintf( 'Live lots: %d (%d points) | points without a lot (never expire): %d', $r->live_lots, $r->live_lot_points, $r->lotless_points );
		$lines[] = sprintf( 'Already past due (the next expiry sweep takes them): %d lot(s), %d points', $r->past_due_lots, $r->past_due_points );
		$lines[] = sprintf( 'Expiring within 30 / 60 / 90 days: %d / %d / %d points', $r->expiring_30, $r->expiring_60, $r->expiring_90 );
		$lines[] = sprintf( 'Blocked customers (from YITH): %d | orders marked (awarded / redeemed): %d | YITH coupons moved to the trash: %d', $r->blocked, $r->orders_marked, $r->coupons_retired );
		return $lines;
	}
}

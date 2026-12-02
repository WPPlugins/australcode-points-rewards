<?php

declare(strict_types=1);

namespace Australcode\Rewards\Cli;

use Australcode\Rewards\Service\BalanceRecalculator;

defined( 'ABSPATH' ) || exit;

/**
 * `wp acrwd recalc` — rebuild the denormalized point balances from the ledger.
 * Registered only under WP-CLI.
 *
 * Two things about the option block below are load-bearing, and both were found
 * by running the command rather than by reading it:
 *
 * 1. The scoping flag is `--customer`, NOT `--user`. `--user` is a WP-CLI GLOBAL
 *    flag — it sets the acting user — so WP-CLI consumes it and the command never
 *    sees it. Measured: `--user=4` audited every wallet instead of one, and
 *    `--user=0` returned WP-CLI's own "Invalid user ID" rather than this command's
 *    validation. A scoping flag that silently widens its own scope is worse than
 *    no flag.
 * 2. Every line inside `## OPTIONS` is parsed as part of the synopsis, so prose
 *    explaining a flag belongs here and not there. Put a paragraph under an option
 *    and WP-CLI prints one "invalid synopsis part" warning PER WORD, on every run.
 */
final class RecalcCommand {

	public function __construct(
		private readonly BalanceRecalculator $recalculator,
	) {
	}

	/**
	 * Recalculates point balances from the transaction ledger.
	 *
	 * Balances are kept up to date as points move, which is what makes reading
	 * them instant. If ledger rows are ever removed outside the plugin — a support
	 * script, a database tool, a partial restore — the stored balance keeps the
	 * old figure and nothing notices. This command compares every wallet against
	 * its ledger and, unless asked only to report, writes the ledger's answer back.
	 *
	 * Ledger entries are never added, removed or changed in amount. The unspent
	 * remainder of each earned lot (what expiry will take) IS rebuilt from the
	 * ledger when it disagrees, and reported as lots. VIP tier assignments are left
	 * untouched.
	 *
	 * Run the repair outside store hours: it writes each balance as an absolute figure
	 * read from the ledger, so a purchase or redemption by the same customer landing
	 * in between can be overwritten. A dry run only reads.
	 *
	 * ## OPTIONS
	 *
	 * [--customer=<id>]
	 * : Only this customer. Defaults to every customer with a wallet.
	 *
	 * [--dry-run]
	 * : Report the differences without writing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     # See whether any balance disagrees with the ledger
	 *     wp acrwd recalc --dry-run
	 *
	 *     # Repair one customer
	 *     wp acrwd recalc --customer=42
	 *
	 *     # Repair every wallet
	 *     wp acrwd recalc
	 *
	 * @when after_wp_load
	 *
	 * @param array<int,string>    $args       Positional arguments (unused).
	 * @param array<string,string> $assoc_args Associative arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		unset( $args );

		$dry_run = isset( $assoc_args['dry-run'] );
		$user_id = null;
		if ( isset( $assoc_args['customer'] ) ) {
			$user_id = self::parse_customer( (string) $assoc_args['customer'] );
			if ( null === $user_id ) {
				\WP_CLI::error( 'The --customer option needs a positive customer id.' );
			}
		}

		$report = $this->recalculator->run( $user_id, $dry_run );

		foreach ( $report['details'] as $row ) {
			\WP_CLI::log(
				sprintf(
					'Customer %d: %s -> %s',
					$row['user_id'],
					$row['from'],
					$row['to']
				)
			);
		}

		// 🔴 dinero/D-23 ≡ api/R-16. El comando decía «The ledger is never modified» y reescribía
		// los remanentes de lote sin informarlo; el dry-run ni los medía. Ahora los lotes se cuentan
		// en las dos corridas y se imprimen siempre.
		$lots = sprintf( $dry_run ? '%d lot(s) disagree with the ledger.' : '%d lot(s) rebuilt from the ledger.', $report['lots'] );

		if ( 0 === $report['drifted'] && 0 === $report['lots'] ) {
			\WP_CLI::success(
				sprintf(
					// No gettext here on purpose: WP-CLI output is not translated in this
					// plugin (`ImportCommand`, already published, does the same). A stray
					// `translators:` comment above a plain string tells the i18n tooling a
					// call it will never find is missing.
					'%d wallet(s) checked, every balance agrees with the ledger. %s',
					$report['checked'],
					$lots
				)
			);
			return;
		}

		if ( $dry_run ) {
			\WP_CLI::warning(
				sprintf(
					'%d of %d wallet(s) disagree with the ledger. %s Nothing was written (--dry-run).',
					$report['drifted'],
					$report['checked'],
					$lots
				)
			);
			return;
		}

		\WP_CLI::success(
			sprintf(
				'%d of %d wallet(s) rebuilt from the ledger. %s',
				$report['repaired'],
				$report['checked'],
				$lots
			)
		);
	}

	/**
	 * El id de `--customer`, o null si no es un entero positivo escrito tal cual.
	 *
	 * 🔴 api/R-16. `absint( '-5' )` es 5 y `absint( '4abc' )` es 4: la bandera actuaba sobre OTRO
	 * cliente en silencio — lo mismo que el docblock de la clase dice que es peor que no tenerla.
	 */
	public static function parse_customer( string $raw ): ?int {
		$raw = trim( $raw );
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $raw ) ) {
			return null;
		}
		return (int) $raw;
	}
}

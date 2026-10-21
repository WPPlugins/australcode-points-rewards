<?php

declare(strict_types=1);

namespace Australcode\Rewards\Admin;

use Australcode\Rewards\Service\Import\ImportReport;
use Australcode\Rewards\Service\Import\YithImporter;
use Australcode\Rewards\Service\Import\YithSettingsImporter;

defined( 'ABSPATH' ) || exit;

/**
 * "Import" page — admin UI for migrating point balances from another loyalty
 * plugin into Australcode Points and Rewards.
 *
 * The YithImporter (balance-only, idempotent, resumable) already existed but was
 * reachable only through WP-CLI (`wp acrwd import yith`) — invisible to the
 * non-technical merchants who most need to migrate (code-vs-UI audit, 2026-06-25).
 * This page wraps it: a Scan (dry-run) that reports what would be imported, then an
 * Import now button that writes it. Core / both builds (Free includes the migration
 * tools). Mirrors the TiersPage admin-post + nonce + flash pattern.
 *
 * Desde 1.5.0 (ADR-028) la pantalla corre el import FIEL (historial con sus fechas) y la
 * corrida va por tandas con un presupuesto de tiempo: si quedan clientes, el aviso lo dice
 * y «Import now» sigue desde ahí (cada cliente queda marcado al terminar). El WP-CLI
 * equivalente no tiene ese límite. Tiene además el botón que lleva los ajustes de YITH.
 */
final class ImportPage {

	use RendersPageHeader;
	use RendersFlash;

	public const SCAN_ACTION = 'acrwd_import_scan';
	public const RUN_ACTION  = 'acrwd_import_run';

	public const SETTINGS_ACTION = 'acrwd_import_settings';
	public const NONCE           = 'acrwd_import';

	private const CAPABILITY    = 'manage_woocommerce';
	private const PAGE_SLUG     = 'acrwd-import';
	private const FLASH_PREFIX  = 'acrwd_import_notice_';
	private const REPORT_PREFIX = 'acrwd_import_report_';
	private const REPORT_TTL    = 10 * MINUTE_IN_SECONDS;

	/** Segundos por pedido HTTP antes de no empezar otra tanda (bajo el max_execution_time típico de 30). */
	private const TIME_BUDGET = 20.0;

	public function __construct(
		private readonly YithImporter $yith,
		private readonly YithSettingsImporter $settings,
	) {}

	public function register(): void {
		add_action( 'admin_post_' . self::SCAN_ACTION, array( $this, 'handle_scan' ) );
		add_action( 'admin_post_' . self::RUN_ACTION, array( $this, 'handle_run' ) );
		add_action( 'admin_post_' . self::SETTINGS_ACTION, array( $this, 'handle_settings' ) );
		// Core page: registered in AdminMenu's submenu list (no self-register needed —
		// unlike the @fs_premium_only Pro pages). register() only wires the handlers.
	}

	public function handle_scan(): void {
		$this->guard();
		check_admin_referer( self::NONCE );

		$report = $this->yith->run( true, YithImporter::MODE_FULL );
		$this->store_report( $report );

		if ( $report->candidates > 0 ) {
			$this->flash( 'success', __( 'Scan complete — review the results below.', 'australcode-points-rewards' ) );
		} else {
			$this->flash( 'success', __( 'Scan complete — no YITH points data found in this site.', 'australcode-points-rewards' ) );
		}

		$this->redirect();
	}

	public function handle_run(): void {
		$this->guard();
		check_admin_referer( self::NONCE );

		$report = $this->yith->run( false, YithImporter::MODE_FULL, 200, null, microtime( true ) + self::TIME_BUDGET );

		if ( ! $report->is_complete() ) {
			// Quedan clientes: el reporte se conserva para que «Import now» siga desde ahí.
			$this->flash(
				'success',
				sprintf(
					/* translators: 1: customers imported in this pass, 2: customers still to import. */
					__( 'Imported %1$s customers in this pass; %2$s remain. Press “Import now” again to continue — it resumes where it stopped.', 'australcode-points-rewards' ),
					number_format_i18n( $report->imported ),
					number_format_i18n( $report->remaining )
				)
			);
			$this->redirect();
		}

		$this->clear_report();

		$this->flash(
			'success',
			sprintf(
				/* translators: 1: number of customers imported, 2: total points imported. */
				_n(
					'Imported %1$s customer (%2$s points).',
					'Imported %1$s customers (%2$s points).',
					$report->imported,
					'australcode-points-rewards'
				),
				number_format_i18n( $report->imported ),
				number_format_i18n( $report->points )
			)
		);

		$this->redirect();
	}

	/**
	 * Lleva los ajustes de YITH a los de este plugin (`YithSettingsImporter`) y avisa qué quedó sin
	 * equivalente.
	 */
	public function handle_settings(): void {
		$this->guard();
		check_admin_referer( self::NONCE );

		$result = $this->settings->run( false );
		$this->flash(
			'success',
			sprintf(
				/* translators: 1: number of settings written, 2: number of YITH options without an equivalent. */
				__( 'YITH settings imported: %1$s setting(s) written; %2$s YITH option(s) have no equivalent (run “wp acrwd import yith-settings --dry-run” for the full list).', 'australcode-points-rewards' ),
				number_format_i18n( $result['written'] ? count( $result['mapped'] ) : 0 ),
				number_format_i18n( count( $result['unmapped'] ) )
			)
		);
		$this->redirect();
	}

	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'australcode-points-rewards' ) );
		}

		echo '<div class="wrap acds-root acrwd-page"><div class="acds-wrap">';
		$this->render_page_header(
			__( 'Import', 'australcode-points-rewards' ),
			__( 'Migrate existing point balances from another loyalty plugin into Australcode Points and Rewards.', 'australcode-points-rewards' ),
			$this->dashboard_back_action()
		);
		$this->render_flash();

		// El CTA de la tarjeta de arranque es PRIMARIO mientras no haya reporte: al llegar a
		// esta pantalla el escaneo es la única acción, y dejarla en secundaria era una
		// pantalla sin CTA primario. Cuando el reporte aparece, «Import now» toma ese rol y
		// el escaneo baja a secundario — un solo primario por pantalla, como pide el canon.
		$hay_reporte = null !== $this->stored_report();
		$this->render_intro( ! $hay_reporte );
		$this->render_report();
		$this->render_settings();

		echo '</div></div>';
	}

	private function render_intro( bool $primario = true ): void {
		echo '<div class="acds-surface"><div class="acds-surface__head"><h2 class="acds-surface__title">'
			. esc_html__( 'YITH WooCommerce Points and Rewards', 'australcode-points-rewards' ) . '</h2></div>';
		echo '<div class="acds-surface__body">';
		echo '<p class="acds-muted">' . esc_html__( 'Copies each customer’s YITH points history into the ledger, entry by entry, with its original date and order, so earned points expire counting from when they were earned. Points are added to what customers already have here; nothing is overwritten. Each customer ends with exactly their YITH balance: when the YITH log does not add up to it, a balance adjustment entry closes the gap (customers see it as “Balance adjusted when bringing over your history”). Customers banned in YITH are blocked here too. It is safe to run more than once — customers already imported are skipped. YITH can be deactivated first; the data is read straight from the database.', 'australcode-points-rewards' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SCAN_ACTION ) . '" />';
		wp_nonce_field( self::NONCE );
		echo '<button type="submit" name="acrwd_submit" id="acrwd-submit" class="acds-btn '
			. ( $primario ? 'acds-btn--primary' : 'acds-btn--secondary' ) . '">'
			. esc_html__( 'Scan for importable data', 'australcode-points-rewards' ) . '</button>';
		echo '</form>';
		echo '</div></div>';
	}

	/**
	 * La tarjeta de los ajustes de YITH: un solo botón, con confirmación (escribe ajustes).
	 */
	private function render_settings(): void {
		echo '<div class="acds-surface"><div class="acds-surface__head"><h2 class="acds-surface__title">'
			. esc_html__( 'YITH settings', 'australcode-points-rewards' ) . '</h2></div>';
		echo '<div class="acds-surface__body">';
		echo '<p class="acds-muted">' . esc_html__( 'Copies the YITH options that have an equivalent here (earning rate, rounding, order statuses, redemption rate and limits, expiration, labels…) into your settings. Options without an equivalent are left out and counted.', 'australcode-points-rewards' ) . '</p>';
		$confirm = __( 'Overwrite the matching settings with the YITH ones?', 'australcode-points-rewards' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" '
			. 'onsubmit="return confirm(' . esc_attr( (string) wp_json_encode( $confirm ) ) . ');">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SETTINGS_ACTION ) . '" />';
		wp_nonce_field( self::NONCE );
		echo '<button type="submit" class="acds-btn acds-btn--secondary">'
			. esc_html__( 'Import YITH settings', 'australcode-points-rewards' ) . '</button>';
		echo '</form>';
		echo '</div></div>';
	}

	private function render_report(): void {
		$report = $this->stored_report();
		if ( ! $report instanceof ImportReport ) {
			return;
		}

		echo '<div class="acds-surface"><div class="acds-surface__head"><h2 class="acds-surface__title">'
			. esc_html__( 'Scan results', 'australcode-points-rewards' ) . '</h2></div>';
		echo '<div class="acds-surface__body">';

		if ( 0 === $report->candidates ) {
			echo '<div class="acds-empty"><p class="acds-empty__title">'
				. esc_html__( 'No importable data found', 'australcode-points-rewards' ) . '</p>';
			echo '<p class="acds-empty__body">' . esc_html__( 'No YITH WooCommerce Points and Rewards balances exist on this site.', 'australcode-points-rewards' ) . '</p></div>';
			echo '</div></div>';
			return;
		}

		echo '<div class="acrwd-kpi-grid acrwd-kpi-grid--secondary">';
		$this->stat( __( 'Customers found', 'australcode-points-rewards' ), $report->candidates );
		$this->stat( __( 'Already imported', 'australcode-points-rewards' ), $report->already_imported );
		$this->stat( __( 'Ready to import', 'australcode-points-rewards' ), $report->eligible );
		$this->stat( __( 'Points to import', 'australcode-points-rewards' ), $report->points );
		$this->stat( __( 'History entries', 'australcode-points-rewards' ), $report->log_rows );
		$this->stat( __( 'Customers reconciled with YITH', 'australcode-points-rewards' ), $report->reconciled_users );
		$this->stat( __( 'Points expiring within 90 days', 'australcode-points-rewards' ), $report->expiring_90 );
		$this->stat( __( 'Customers blocked in YITH', 'australcode-points-rewards' ), $report->blocked );
		echo '</div>';
		if ( $report->past_due_points > 0 ) {
			echo '<p class="acds-help-text">' . esc_html(
				sprintf(
					/* translators: %s: number of points. */
					__( '%s imported points are already past their expiry date under your expiration policy: the next daily expiry run will expire them.', 'australcode-points-rewards' ),
					number_format_i18n( $report->past_due_points )
				)
			) . '</p>';
		}

		if ( $report->eligible > 0 ) {
			$confirm = sprintf(
				/* translators: %s: number of customers. */
				__( 'Import the YITH history of %s customer(s) now? Their YITH points are added to what they already have here; nothing is overwritten.', 'australcode-points-rewards' ),
				number_format_i18n( $report->eligible )
			);
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" '
				. 'onsubmit="return confirm(' . esc_attr( (string) wp_json_encode( $confirm ) ) . ');">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::RUN_ACTION ) . '" />';
			wp_nonce_field( self::NONCE );
			echo '<button type="submit" name="acrwd_submit" id="acrwd-submit" class="acds-btn acds-btn--primary">'
				. esc_html__( 'Import now', 'australcode-points-rewards' ) . '</button>';
			echo '</form>';
			echo '<p class="acds-help-text">' . esc_html__( 'Large stores: if the import stops early, just run it again — it resumes from where it left off.', 'australcode-points-rewards' ) . '</p>';
		} else {
			echo '<p class="acds-muted">' . esc_html__( 'Every YITH customer has already been imported. Nothing left to do.', 'australcode-points-rewards' ) . '</p>';
		}

		echo '</div></div>';
	}

	private function stat( string $label, int $value ): void {
		echo '<div class="acds-kpi"><span class="acds-kpi__value">' . esc_html( number_format_i18n( $value ) ) . '</span>';
		echo '<span class="acds-kpi__label">' . esc_html( $label ) . '</span></div>';
	}

	private function store_report( ImportReport $report ): void {
		set_transient( self::REPORT_PREFIX . get_current_user_id(), $report->to_array(), self::REPORT_TTL );
	}

	private function stored_report(): ?ImportReport {
		$data = get_transient( self::REPORT_PREFIX . get_current_user_id() );
		if ( ! is_array( $data ) ) {
			return null;
		}
		return ImportReport::from_array( $data );
	}

	private function clear_report(): void {
		delete_transient( self::REPORT_PREFIX . get_current_user_id() );
	}

	private function flash( string $type, string $message ): void {
		set_transient(
			self::FLASH_PREFIX . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
	}


	private function guard(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to import Australcode Rewards data.', 'australcode-points-rewards' ) );
		}
	}

	private function redirect(): void {
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
		exit;
	}
}

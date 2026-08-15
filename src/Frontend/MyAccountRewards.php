<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Service\RedemptionService;
use Australcode\Rewards\Service\WalletService;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Rewards" tab to WooCommerce My Account showing the customer's balance
 * and points history. The rewrite endpoint is registered on init; rewrite rules
 * flush on the first init after activation (acrwd_flush_rewrite option set by
 * the Activator) and whenever the endpoint slug changes, so the URL works
 * without the admin re-saving permalinks.
 */
final class MyAccountRewards {

	private const HISTORY_PER_PAGE = 20;
	private const HISTORY_PAGE_ARG = 'acrwd_history_page';

	public const ENDPOINT = 'rewards';

	public function __construct(
		private readonly WalletService $wallet,
		private readonly SettingsRepository $settings,
		private readonly RedeemFormRenderer $redeem_form,
		private readonly RedemptionService $redemption,
	) {
	}

	public function register(): void {
		add_action( 'init', array( $this, 'add_endpoint' ) );
		add_filter( 'query_vars', array( $this, 'add_query_var' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_item' ) );
	}

	public function add_endpoint(): void {
		$endpoint = $this->endpoint();
		add_rewrite_endpoint( $endpoint, EP_ROOT | EP_PAGES );
		// Registered on init (not construction time) so themes can hook the
		// acrwd_account_endpoint filter from functions.php before it resolves.
		add_action( 'woocommerce_account_' . $endpoint . '_endpoint', array( $this, 'render_content' ) );

		if ( '' !== (string) get_option( 'acrwd_flush_rewrite', '' ) || get_option( 'acrwd_registered_endpoint' ) !== $endpoint ) {
			flush_rewrite_rules();
			delete_option( 'acrwd_flush_rewrite' );
			update_option( 'acrwd_registered_endpoint', $endpoint );
		}
	}

	/**
	 * Endpoint slug, filterable for sites where "rewards" collides with another
	 * plugin or needs localising. Canonical definition of the filter — the other
	 * call sites (FloatingWidget, RedemptionOptions) read the same slug back.
	 *
	 * @hook acrwd_account_endpoint filter ( string $endpoint )
	 */
	private function endpoint(): string {
		$endpoint = (string) apply_filters( 'acrwd_account_endpoint', self::ENDPOINT );
		return '' !== $endpoint ? $endpoint : self::ENDPOINT;
	}

	/**
	 * @param string[] $vars
	 * @return string[]
	 */
	public function add_query_var( array $vars ): array {
		$vars[] = $this->endpoint();
		return $vars;
	}

	/**
	 * Inserts the Rewards item just before Logout.
	 *
	 * @param array<string,string> $items
	 * @return array<string,string>
	 */
	public function add_menu_item( array $items ): array {
		if ( ! $this->settings->get()->show_account_tab ) {
			return $items;
		}

		$logout = null;
		if ( isset( $items['customer-logout'] ) ) {
			$logout = $items['customer-logout'];
			unset( $items['customer-logout'] );
		}

		$items[ $this->endpoint() ] = __( 'Rewards', 'australcode-points-rewards' );

		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}

		return $items;
	}

	public function render_content(): void {
		if ( ! is_user_logged_in() || ! $this->settings->get()->show_account_tab ) {
			return;
		}

		$user_id  = get_current_user_id();
		$balance  = $this->wallet->get_balance( $user_id );
		$settings = $this->settings->get();

		// `acfk acrwd-scope` is the Frontend Kit marker: it declares the tokens for
		// this fragment and switches on the theme inheritance. Every root this
		// plugin injects carries it — N markers per page is normal.
		echo '<div class="acfk acrwd-scope acrwd-rewards">';
		echo '<div class="acfk-grid acrwd-rewards-summary">';
		echo '<div class="acfk-card acrwd-rewards-card"><div class="acfk-stat__value acrwd-stat">'
			. esc_html( number_format_i18n( $balance->points_balance ) ) . '</div><div class="acfk-stat__label">'
			. esc_html__( 'Available points', 'australcode-points-rewards' ) . '</div>';
		// Show what the balance is worth in money (A4) — reuses the redemption rate
		// so customers see the real value of their points, not just a count.
		if ( $settings->show_points_value && $settings->redemption_enabled ) {
			$value = $this->redemption->points_to_amount( $balance->points_balance );
			if ( $value > 0 ) {
				echo '<div class="acrwd-rewards-value">' . sprintf(
					/* translators: %s: the money value of the points balance (e.g. $10.00). */
					esc_html__( 'worth about %s', 'australcode-points-rewards' ),
					wp_kses_post( wc_price( $value ) )
				) . '</div>';
			}
		}
		echo '</div>';
		printf(
			'<div class="acfk-card acrwd-rewards-card"><div class="acfk-stat__value acrwd-stat">%s</div><div class="acfk-stat__label">%s</div></div>',
			esc_html( number_format_i18n( $balance->lifetime_earned ) ),
			esc_html__( 'Total earned', 'australcode-points-rewards' )
		);
		echo '</div>';

		/**
		 * Fires in the My Account Rewards tab after the balance summary. The Pro
		 * VIP-tier renderer (TierProgressRenderer) hooks this to show the tier badge
		 * and progress-to-next-tier bar; stripped (no listener) in the free build, so
		 * the seam keeps MyAccountRewards free of any Pro coupling.
		 *
		 * @hook acrwd_myaccount_after_summary action ( int $user_id, Balance $balance )
		 *
		 * @param int                                          $user_id Customer id.
		 * @param \Australcode\Rewards\Domain\Wallet\Balance $balance The customer's current balance.
		 */
		do_action( 'acrwd_myaccount_after_summary', $user_id, $balance );

		$this->redeem_form->render( $user_id );
		$this->render_history( $user_id );

		echo '</div>';
	}

	/**
	 * The earning rule in one sentence, built from the live setting via the same
	 * ratio the admin form shows — so "1 point for every $1" here and in Settings
	 * are the same number by construction, not by two people keeping them equal.
	 */
	private function earning_sentence(): string {
		$settings = $this->settings->get();
		$ratio    = $settings->earning_ratio();
		$points   = (float) $ratio['points'];
		$label    = 1.0 === $points ? $settings->points_label_singular : $settings->points_label_plural;

		if ( $points <= 0.0 ) {
			return __( 'Points from your orders will show up here.', 'australcode-points-rewards' );
		}

		return sprintf(
			/* translators: 1: points amount, 2: points label, 3: formatted currency amount. */
			__( 'You earn %1$s %2$s for every %3$s you spend here.', 'australcode-points-rewards' ),
			number_format_i18n( $points ),
			$label,
			wp_strip_all_tags( wc_price( (float) $ratio['per'] ) )
		);
	}

	private function render_history( int $user_id ): void {
		// The ledger is the customer's trust surface: this is where someone who asks
		// "where did my points go?" comes to look. Cutting the list at 20 without
		// saying so left them reading a list that does not know it is incomplete —
		// worse here than anywhere else, because the append-only ledger is the thing
		// this plugin says it does better than storing state in usermeta (FU-303).
		$total   = $this->wallet->count_transactions( $user_id );
		$pages   = (int) ceil( $total / self::HISTORY_PER_PAGE );
		$paged   = max( 1, min( $this->history_page(), max( 1, $pages ) ) );
		$entries = $this->wallet->get_transactions(
			$user_id,
			self::HISTORY_PER_PAGE,
			( $paged - 1 ) * self::HISTORY_PER_PAGE
		);
		if ( array() === $entries ) {
			// A customer with zero points is the single most common first contact
			// with the loyalty programme, and "No points activity yet." told them
			// nothing about how to get some — on a bare centred line that shared no
			// finish with the cards right above it. The earning sentence is derived
			// from the merchant's live setting, so it cannot promise a rate the
			// store does not pay.
			echo '<div class="acfk-card acfk-empty acrwd-history-empty">';
			echo '<p class="acfk-card__title">' . esc_html__( 'No points yet', 'australcode-points-rewards' ) . '</p>';
			echo '<p>' . esc_html( $this->earning_sentence() ) . '</p>';
			if ( function_exists( 'wc_get_page_permalink' ) ) {
				echo '<a class="acfk-btn acfk-btn--solid" href="' . esc_url( wc_get_page_permalink( 'shop' ) ) . '">'
					. esc_html__( 'Start shopping', 'australcode-points-rewards' ) . '</a>';
			}
			echo '</div>';
			return;
		}

		// `acfk-table--cards` collapses each row into a card under 600px using the
		// data-label on every cell — a 3-column ledger is unreadable at 375.
		echo '<table class="acfk-table acfk-table--cards acrwd-history"><thead><tr>';
		printf(
			'<th>%s</th><th>%s</th><th>%s</th>',
			esc_html__( 'Date', 'australcode-points-rewards' ),
			esc_html__( 'Activity', 'australcode-points-rewards' ),
			esc_html__( 'Points', 'australcode-points-rewards' )
		);
		echo '</tr></thead><tbody>';

		foreach ( $entries as $entry ) {
			// U+2212 minus matches the admin ledger glyph (CustomersPage::signed()).
			$delta = ( $entry->points_delta < 0 ? '−' : '+' ) . number_format_i18n( abs( $entry->points_delta ) );
			// created_at is stored in UTC (current_time('mysql', true)); render in
			// the store timezone with the site date format, without seconds.
			$when = null !== $entry->created_at
				? wp_date( (string) get_option( 'date_format', 'Y-m-d' ), (int) strtotime( $entry->created_at . ' UTC' ) )
				: '—';
			printf(
				'<tr><td data-label="%1$s">%4$s</td><td data-label="%2$s">%5$s</td><td class="acrwd-delta" data-label="%3$s">%6$s</td></tr>',
				esc_attr__( 'Date', 'australcode-points-rewards' ),
				esc_attr__( 'Activity', 'australcode-points-rewards' ),
				esc_attr__( 'Points', 'australcode-points-rewards' ),
				esc_html( (string) $when ),
				esc_html( $entry->reason ),
				esc_html( $delta )
			);
		}

		echo '</tbody></table>';

		$this->render_history_pagination( $paged, $pages );
	}

	/**
	 * Page links for the history table. Renders nothing on a single page, which is
	 * the shape of most young stores — an empty pager there would be worse than the
	 * truncation it replaces.
	 */
	private function render_history_pagination( int $paged, int $pages ): void {
		if ( $pages <= 1 ) {
			return;
		}

		echo '<nav class="acfk-pagination acrwd-history-nav" aria-label="'
			. esc_attr__( 'Points history pages', 'australcode-points-rewards' ) . '">';
		echo '<span class="acfk-pagination__pages">' . sprintf(
			/* translators: 1: current page number, 2: total pages. */
			esc_html__( 'Page %1$s of %2$s', 'australcode-points-rewards' ),
			esc_html( number_format_i18n( $paged ) ),
			esc_html( number_format_i18n( $pages ) )
		) . '</span>';
		echo '<span class="acfk-button-row">';
		if ( $paged > 1 ) {
			echo '<a class="acfk-btn acfk-btn--ghost" href="' . esc_url( $this->history_page_url( $paged - 1 ) ) . '">'
				. esc_html__( '← Previous', 'australcode-points-rewards' ) . '</a>';
		}
		if ( $paged < $pages ) {
			echo '<a class="acfk-btn acfk-btn--ghost" href="' . esc_url( $this->history_page_url( $paged + 1 ) ) . '">'
				. esc_html__( 'Next →', 'australcode-points-rewards' ) . '</a>';
		}
		echo '</span></nav>';
	}

	/**
	 * The requested history page. Read straight from the query string rather than a
	 * registered query var: `get_query_var()` returns nothing for an unregistered
	 * name, and that failure renders IDENTICALLY to the truncation bug this fixes —
	 * page 1 forever, with a pager that looks like it works.
	 */
	private function history_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination param, no state change.
		$paged = isset( $_GET[ self::HISTORY_PAGE_ARG ] ) ? absint( wp_unslash( $_GET[ self::HISTORY_PAGE_ARG ] ) ) : 1;
		return max( 1, $paged );
	}

	private function history_page_url( int $paged ): string {
		return add_query_arg( self::HISTORY_PAGE_ARG, $paged );
	}
}

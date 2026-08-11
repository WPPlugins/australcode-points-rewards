<?php

declare(strict_types=1);

namespace Australcode\Rewards\Admin;

use Australcode\Rewards\Service\Licensing\LicenseGate;

defined( 'ABSPATH' ) || exit;

/**
 * "Upgrade" page — the unified growth surface (decision 8.117).
 *
 * Registered with priority 12, late in the submenu order: one growth menu item
 * per plugin — less invasive, lifts the ticket. NOTE: priority 12 does not make
 * it literally last. Measured on wp-sandbox with Pro (2026-07-18) the real order
 * is … Help, License, Account, Contact Us — 6th of 8, because the SDK registers
 * Account/Contact after us. The docblock used to claim "LAST … after Freemius's
 * native sub-pages"; it described an intention, not the behaviour.
 *
 * NO family cross-sell (decision 8.133): the "More by Australcode" catalog was
 * retired from the kit after it got this very plugin rejected by WP.org as a
 * "storefront plugin" (review P0TDX330887HGN). Cross-sell lives only on the web
 * landings. The kit partial no longer embeds anything.
 *
 * The surface stays registered on Pro too, with a licence-conditional label
 * (B-416) and a page that CONFIRMS what the licence covers (B-417).
 *
 * Capability degradation (UpgradeCta pattern): the native Freemius
 * pricing/account screens require `manage_options`; a shop manager
 * (`manage_woocommerce` without `manage_options`) who follows the link hits a
 * `wp_die`. So: admin → button; everyone else → "ask an administrator" note.
 * Free (it ships in the free ZIP — it is the cross-sell + upsell surface).
 */
final class UpgradePage {

	use RendersPageHeader;

	private const CAPABILITY = 'manage_woocommerce';
	private const PAGE_SLUG  = 'acrwd-upgrade';

	public function __construct( private LicenseGate $gate ) {}

	public function register(): void {
		// The surface stays registered on Pro too. This class used to hide it
		// (`return` before add_action, visual-pass 2026-06-23: "an Upgrade menu makes
		// no sense to a Pro customer") — the premise was right, the remedy was not.
		// Hiding it leaves the plugin's own capability catalogue homeless: the SDK's
		// Account screen knows about LICENCES, not about what YOUR Pro tier includes.
		// The fix is the licence-conditional label (B-416) + a page that confirms
		// what the licence covers (B-417). See admin-ui-surfaces.md §"Por qué el
		// submenú NO se oculta con Pro".
		// Priority 12 = late in the order, NOT last: the SDK registers Account/Contact
		// after us (measured: 6th of 8). See the class docblock.
		add_action( 'admin_menu', array( $this, 'add_submenu' ), 12 );
	}

	public function add_submenu(): void {
		// Not is_pro_active(): a customer who has paid but is still on the free
		// build was being offered "Upgrade" for something they already own. The
		// GATE stays the composite question; the LABEL follows the entitlement.
		// A lapsed license counts too (B-1193): they own one, it just needs
		// renewing, and "Upgrade" would send them to buy a second.
		$has_license = $this->gate->is_pro_active()
			|| $this->gate->needs_premium_build()
			|| $this->gate->has_lapsed_license();
		add_submenu_page(
			AdminMenu::ROOT_SLUG,
			$has_license
				? __( 'License — Australcode Rewards', 'australcode-points-rewards' )
				: __( 'Upgrade — Australcode Rewards', 'australcode-points-rewards' ),
			$has_license
				? __( 'License', 'australcode-points-rewards' )
				: __( 'Upgrade', 'australcode-points-rewards' ),
			self::CAPABILITY,
			self::PAGE_SLUG,   // INVARIANT (B-416): renaming it breaks bookmarks and the auditor grep
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'australcode-points-rewards' ) );
		}

		// Contract expected by assets/acds/upgrade-page.php (safe defaults inside).
		$acds_upgrade_url        = $this->gate->upgrade_url();
		$acds_can_manage_license = UpgradeCta::can_manage_license();
		$acds_is_pro             = $this->gate->is_pro_active();
		// The kit implements both of these and defaults them to something
		// backwards-compatible, so leaving them unset degraded silently: "Manage
		// license" fell back to the PRICING url, and the third state never
		// rendered at all. The markup was shipping in every customer's ZIP as
		// dead code.
		$acds_account_url         = $this->gate->account_url();
		$acds_needs_premium_build = $this->gate->needs_premium_build();
		// Fourth state (B-1193). Plan 52006 runs is_block_features:true, so an
		// expired license switches Pro off — and without this the page pitches a
		// PURCHASE to someone who only has to renew.
		$acds_has_lapsed_license = $this->gate->has_lapsed_license();
		$acds_pro_features       = array(
			__( 'Earning rules engine with conditions, priority and a dry-run preview', 'australcode-points-rewards' ),
			__( 'Advanced redemption: points become single-use coupons (fixed / percent / free shipping / a free product)', 'australcode-points-rewards' ),
			__( 'VIP tiers with earning multipliers, badges and a progress bar', 'australcode-points-rewards' ),
			__( 'Time-boxed campaigns that stack on the base rate', 'australcode-points-rewards' ),
			__( 'Bonus points: signup, daily login, first order, review, birthday, profile, order-count, cart-total and lifetime spend', 'australcode-points-rewards' ),
			__( 'Two-sided referrals that reward both sides', 'australcode-points-rewards' ),
			__( 'Pro customer management: bulk actions, CSV import and block/unblock', 'australcode-points-rewards' ),
			__( 'Dedicated emails: expiry reminder and manual-adjustment notice', 'australcode-points-rewards' ),
			__( 'Points expiration to keep balances healthy', 'australcode-points-rewards' ),
		);
		echo '<div class="wrap acds-root acrwd-page"><div class="acds-wrap">';
		$this->render_page_header(
			( $acds_is_pro || $acds_needs_premium_build || $acds_has_lapsed_license )
				? __( 'License', 'australcode-points-rewards' )
				: __( 'Upgrade', 'australcode-points-rewards' ),
			$this->header_sub( $acds_is_pro, $acds_needs_premium_build, $acds_has_lapsed_license ),
			$this->dashboard_back_action()
		);
		require ACRWD_PATH . 'assets/acds/upgrade-page.php';
		echo '</div></div>';
	}

	/**
	 * The lede for each of the four states. The two middle ones are the whole
	 * point: "you paid, one install left" and "you paid, it lapsed" instead of a
	 * pitch to buy. Branch order mirrors assets/acds/upgrade-page.php, or the
	 * header and the body would narrate different states on the same screen.
	 */
	private function header_sub( bool $is_pro, bool $needs_build, bool $has_lapsed ): string {
		if ( $is_pro ) {
			return __( 'Your Pro license is active — every growth feature below is included.', 'australcode-points-rewards' );
		}

		if ( $needs_build ) {
			return __( 'Your license is active. Install the Pro version to switch these features on.', 'australcode-points-rewards' );
		}

		if ( $has_lapsed ) {
			return __( 'Your license expired, so the Pro features are paused. Your data is intact and comes back the moment you renew.', 'australcode-points-rewards' );
		}

		return __( 'Unlock the Pro growth engine: earning rules, VIP tiers, campaigns and referrals.', 'australcode-points-rewards' );
	}
}

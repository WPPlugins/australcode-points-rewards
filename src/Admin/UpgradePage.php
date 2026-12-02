<?php

declare(strict_types=1);

namespace Australcode\Rewards\Admin;

use Australcode\Rewards\Service\Licensing\LicenseGate;

defined( 'ABSPATH' ) || exit;

/**
 * "Upgrade" page — the unified growth surface.
 *
 * Registered with priority 12, late in the submenu order: one growth menu item
 * per plugin — less invasive, lifts the ticket. NOTE: priority 12 does not make
 * it literally last. Measured on wp-sandbox with Pro (2026-07-18) the real order
 * is … Help, License, Account, Contact Us — 6th of 8, because the SDK registers
 * Account/Contact after us. The docblock used to claim "LAST … after Freemius's
 * native sub-pages"; it described an intention, not the behaviour.
 *
 * NO family cross-sell: the "More by Australcode" catalog was
 * retired from the kit after it got this very plugin rejected by WP.org as a
 * "storefront plugin" (review P0TDX330887HGN). Cross-sell lives only on the web
 * landings. The kit partial no longer embeds anything.
 *
 * The surface stays registered on Pro too, with a licence-conditional label
 * and a page that CONFIRMS what the licence covers.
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

	/**
	 * El estado de la licencia, en UNA de cinco palabras: `pro`, `install_pending` (pagó y falta el
	 * build premium), `expired`, `key_not_activated` (build premium sin clave) o `free`.
	 *
	 * Vive acá y no en el dashboard (wp-auditor/A-26, DS-12): el dashboard es core, y el estado de la
	 * licencia es cosa de la superficie de upgrade, la única pantalla del free que legítimamente
	 * habla de la licencia. Así el dashboard no consulta la licencia, y las dos superficies no
	 * pueden volver a contradecirse (lo que motivó los estados tres a cinco).
	 */
	public function license_state(): string {
		if ( $this->gate->is_pro_active() && null !== $this->gate->tier() ) {
			return 'pro';
		}
		if ( $this->gate->needs_premium_build() ) {
			return 'install_pending';
		}
		if ( $this->gate->has_lapsed_license() ) {
			return 'expired';
		}
		if ( $this->gate->needs_license_activation() ) {
			return 'key_not_activated';
		}
		return 'free';
	}

	/**
	 * La etiqueta de la tarjeta «License» del dashboard, para cada estado de `license_state()`.
	 *
	 *  - install_pending: ni «Pro» (el código no está en disco) ni «Free» (pagó): se nombra el paso
	 *    que falta, sin contradecir el aviso del SDK en la misma pantalla.
	 *  - expired: el plan 52006 tiene is_block_features:true, así que las features Pro se apagan al
	 *    vencer; llamarle «Free» le dice a quien compró que nunca compró.
	 *  - key_not_activated: el ZIP Pro instalado sin clave; esta pantalla ya lo nombra («Bought Pro
	 *    already? Activate the key…»).
	 */
	public function license_label(): string {
		$tier = $this->gate->tier();
		return match ( $this->license_state() ) {
			'pro'               => null !== $tier ? $tier->label() : __( 'Pro', 'australcode-points-rewards' ),
			'install_pending'   => __( 'Pro — install pending', 'australcode-points-rewards' ),
			'expired'           => __( 'Pro — expired', 'australcode-points-rewards' ),
			'key_not_activated' => __( 'Pro — key not activated', 'australcode-points-rewards' ),
			default             => __( 'Free', 'australcode-points-rewards' ),
		};
	}

	public function upgrade_url(): string {
		return $this->gate->upgrade_url();
	}

	public function register(): void {
		// The surface stays registered on Pro too. This class used to hide it
		// (`return` before add_action, visual-pass 2026-06-23: "an Upgrade menu makes
		// no sense to a Pro customer") — the premise was right, the remedy was not.
		// Hiding it leaves the plugin's own capability catalogue homeless: the SDK's
		// Account screen knows about LICENCES, not about what YOUR Pro tier includes.
		// The fix is the licence-conditional label + a page that confirms
		// what the licence covers. Ver `docs/feature-tier-matrix.md`,
		// submenú NO se oculta con Pro".
		// Priority 12 = late in the order, NOT last: the SDK registers Account/Contact
		// after us (measured: 6th of 8). See the class docblock.
		add_action( 'admin_menu', array( $this, 'add_submenu' ), 12 );
	}

	public function add_submenu(): void {
		// Not is_pro_active(): a customer who has paid but is still on the free
		// build was being offered "Upgrade" for something they already own. The
		// GATE stays the composite question; the LABEL follows the entitlement.
		// A lapsed license counts too: they own one, it just needs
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
			self::PAGE_SLUG,   // INVARIANT: renaming it breaks bookmarks and the auditor grep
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
		// Fourth state. Plan 52006 runs is_block_features:true, so an
		// expired license switches Pro off — and without this the page pitches a
		// PURCHASE to someone who only has to renew.
		$acds_has_lapsed_license = $this->gate->has_lapsed_license();
		// EL PRECIO. La página de adquisición no lo decía nunca: quedaba a un clic, del otro
		// lado de un checkout externo. El número sale de `docs/feature-tier-matrix.md`, que es
		// la fuente de verdad del split, y se actualiza en el mismo commit que ella.
		$acds_price        = __( '$49/year for 1 site — or $149 once, lifetime.', 'australcode-points-rewards' );
		$acds_pro_features = array(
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
		// Kit 1.2.0 (H9 de la familia): con la lista Free el estado Free compara las dos columnas, y el
		// soporte vive acá porque el submenú ya no trae «Contact Us» ni «Support Forum» del SDK.
		// Sale de la columna Free de `docs/feature-tier-matrix.md`.
		$acds_free_features = array(
			__( 'Points on every purchase, with per-product and per-category overrides', 'australcode-points-rewards' ),
			__( 'Redeem points in the cart and at checkout, classic or blocks, with a minimum and a cap', 'australcode-points-rewards' ),
			__( 'Points taken back fairly on partial and full refunds', 'australcode-points-rewards' ),
			__( 'Rewards tab in My Account, floating widget and the points line in order emails', 'australcode-points-rewards' ),
			__( 'Shortcodes, blocks and Bricks elements to place it anywhere', 'australcode-points-rewards' ),
			__( 'Customer list with CSV export, and import from YITH', 'australcode-points-rewards' ),
		);
		$acds_paid          = $acds_is_pro || $acds_needs_premium_build || $acds_has_lapsed_license;
		$acds_contact       = $acds_paid ? $this->gate->contact_url() : '';
		$acds_support_url   = '' !== $acds_contact ? $acds_contact : 'https://wordpress.org/support/plugin/australcode-points-rewards/';
		$acds_support_label = '' !== $acds_contact
			? __( 'Contact support', 'australcode-points-rewards' )
			: __( 'Ask in the support forum', 'australcode-points-rewards' );
		echo '<div class="wrap acds-root acrwd-page"><div class="acds-wrap">';
		$this->render_page_header(
			( $acds_is_pro || $acds_needs_premium_build || $acds_has_lapsed_license )
				? __( 'License', 'australcode-points-rewards' )
				: __( 'Upgrade', 'australcode-points-rewards' ),
			$this->header_sub( $acds_is_pro, $acds_needs_premium_build, $acds_has_lapsed_license ),
			$this->dashboard_back_action()
		);
		require ACRWD_PATH . 'assets/acds/upgrade-page.php';
		$this->render_license_activation();
		echo '</div></div>';
	}

	/**
	 * El quinto estado: el build premium instalado SIN licencia de ninguna clase.
	 *
	 * Hasta acá esta pantalla no tenía forma de activar una clave, y el SDK
	 * tampoco: pone «Activate License» como *row action* de la lista de Plugins
	 * y en ningún lugar del plugin (class-freemius.php:13245). Quien compró,
	 * bajó el ZIP Pro y lo instaló se quedaba mirando un pitch de compra con su
	 * clave en la mano.
	 *
	 * El diálogo se imprime acá porque el SDK lo engancha a `admin_footer` sólo
	 * en la lista de Plugins: sin esto el disparador no abriría nada.
	 */
	private function render_license_activation(): void {
		if ( ! $this->gate->needs_license_activation() ) {
			return;
		}

		$button = UpgradeCta::license_activation_button( $this->gate );
		if ( '' === $button ) {
			return;
		}

		echo '<div class="acds-savebar">';
		echo '<span class="acds-savebar__hint">'
			. esc_html__( 'Bought Pro already? Activate the key from your purchase email.', 'australcode-points-rewards' )
			. '</span>';
		echo '<div class="acds-savebar__actions">' . wp_kses_post( $button ) . '</div>';
		echo '</div>';

		add_action( 'admin_footer', array( $this->gate, 'print_license_activation_dialog' ) );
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

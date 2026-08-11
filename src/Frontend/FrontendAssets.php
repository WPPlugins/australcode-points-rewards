<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\SettingsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues the frontend stylesheet and injects the configured accent color as a
 * CSS variable. When dark mode is enabled it also overrides the surface/ink
 * variables so the Australcode Rewards surfaces (widget, messages, rewards) render dark.
 *
 * Both declarations are scoped to `.acfk.acrwd-scope` — the Frontend Kit marker
 * this plugin puts on every fragment it injects. They used to target `:root`,
 * which is the storefront equivalent of shouting: a guest plugin declaring at
 * document root cannot be scoped per fragment, and the dark-mode override in
 * particular applied to the whole page instead of to our own surfaces.
 * Canon: wp-plugin-design/references/frontend-kit.md
 */
final class FrontendAssets {

	/**
	 * Accent shipped by the Settings VO when the merchant never picked one.
	 *
	 * Kept in sync with Settings::$accent_color; lowercase because the VO allows
	 * either case and this is compared, not rendered.
	 */
	private const DEFAULT_ACCENT = '#0e7a5f';

	public function __construct( private readonly SettingsRepository $settings ) {
	}

	public function register(): void {
		// Priority 5: the kit offer goes BEFORE the arbitration (6) and before
		// our own enqueue (10), which declares the dependency on the handle.
		add_action( 'wp_enqueue_scripts', array( $this, 'offer_kit' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Offers this plugin's copy of the Frontend Kit for arbitration.
	 *
	 * Does not enqueue: the winner is the highest version among every Australcode
	 * plugin present on the page, which is safe because the kit contract is
	 * additive within a major.
	 */
	public function offer_kit(): void {
		if ( ! $this->should_enqueue() ) {
			return;
		}
		Kit::offer();
	}

	public function enqueue(): void {
		if ( ! $this->should_enqueue() ) {
			return;
		}

		wp_register_style( 'acrwd-frontend', ACRWD_URL . 'assets/frontend.css', array( ACFK_HANDLE ), ACRWD_VERSION );

		$settings = $this->settings->get();
		$css      = '';

		// Only emit the accent when the merchant actually picked one. Emitting
		// the default unconditionally would pin the accent to our own premium
		// green and the kit would never reach its theme.json chain — the store's
		// brand would lose to ours on every install that never opened Settings.
		// accent_color is validated as a 6-digit hex in the Settings VO.
		if ( self::DEFAULT_ACCENT !== strtolower( $settings->accent_color ) ) {
			$css .= sprintf( '.acfk.acrwd-scope{--acrwd-accent:%s;}', $settings->accent_color );
		}

		// Dark mode maps the public vars AND the kit tokens they stand for. The
		// kit already derives its neutrals from currentColor, so this is mostly
		// redundant on a dark theme — it stays because it is a published
		// contract and because it also covers a dark surface on a light theme.
		if ( $settings->dark_mode_default ) {
			$css .= '.acfk.acrwd-scope{'
				. '--acrwd-fg:#e2e8f0;--acrwd-muted:#94a3b8;--acrwd-border:#334155;--acrwd-surface:#0f172a;'
				. '--acfk-muted:#94a3b8;--acfk-hairline:#334155;--acfk-field-line:#475569;'
				. '--acfk-wash:#0f172a;--acfk-wash-2:#1e293b;'
				. '}';
		}

		if ( '' !== $css ) {
			wp_add_inline_style( 'acrwd-frontend', $css );
		}

		wp_enqueue_style( 'acrwd-frontend' );
	}

	/**
	 * Only ship CSS where a rewards surface can render: the floating widget
	 * (any page, logged-in), WC surfaces (account/cart/checkout/product) or a
	 * page embedding one of the shortcodes. Builders rendering the shortcode
	 * outside post_content can force it via the acrwd_enqueue_frontend filter.
	 */
	private function should_enqueue(): bool {
		$should = false;

		if ( $this->settings->get()->show_floating_widget && is_user_logged_in() ) {
			$should = true;
		} elseif ( function_exists( 'is_account_page' ) && ( is_account_page() || is_cart() || is_checkout() || is_product() ) ) {
			$should = true;
		} else {
			$post   = get_post();
			$should = $post instanceof \WP_Post && (
				has_shortcode( (string) $post->post_content, 'acrwd_balance' )
				|| has_shortcode( (string) $post->post_content, 'acrwd_history' )
				|| has_shortcode( (string) $post->post_content, 'acrwd_earn_message' )
				|| has_shortcode( (string) $post->post_content, 'acrwd_redeem' )
				|| has_block( 'acrwd/balance', $post )
				|| has_block( 'acrwd/history', $post )
				|| has_block( 'acrwd/earn-message', $post )
				|| has_block( 'acrwd/redeem', $post )
			);
		}

		/**
		 * Force-load the storefront CSS where the automatic detection above cannot
		 * see the plugin's output — typically a page builder that renders the
		 * shortcode from its own storage instead of `post_content`.
		 *
		 * @hook acrwd_enqueue_frontend filter ( bool $should )
		 *
		 * @param bool $should Whether the detection decided to enqueue.
		 */
		return (bool) apply_filters( 'acrwd_enqueue_frontend', $should );
	}
}

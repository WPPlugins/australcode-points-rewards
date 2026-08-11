<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Hooks\RedemptionCartHook;
use Australcode\Rewards\Service\RedemptionService;
use Australcode\Rewards\Service\WalletService;

defined( 'ABSPATH' ) || exit;

/**
 * Shows logged-in customers their points balance on the CLASSIC cart page
 * together with an apply/update/remove form that redeems points as a wallet
 * discount (negative fee, no coupon). The amount is re-validated server-side by
 * RedemptionCartHook on every cart calculation.
 *
 * The Blocks cart is {@see CartRedeemBlock}, which renders a real control in Cart
 * totals. Until it existed this class also pushed a store notice there naming the
 * My Account page; that notice is gone rather than kept alongside, because two
 * surfaces offering the same redemption on one page is how a shopper ends up
 * applying points twice and reading two different maximums.
 *
 * Both paths share redeemable_summary() (the eligibility decision) and
 * handle_apply() (the write).
 */
final class CartPointsNotice {

	public function __construct(
		private readonly WalletService $wallet,
		private readonly RedemptionService $redemption,
		private readonly SettingsRepository $settings,
		private readonly RedemptionCartHook $cart_hook,
	) {
	}

	public function register(): void {
		add_action( 'woocommerce_before_cart_totals', array( $this, 'render_cart_notice' ) );
		// Front-end POST handler (NOT admin-post.php: that runs in admin context,
		// where WC never boots its session handler — WC()->session is null and the
		// apply would silently no-op). On wp_loaded the WC session is live.
		// Shared with the Blocks control (CartRedeemBlock), which posts the same
		// three fields: one apply path, one nonce, one place to get it wrong.
		add_action( 'wp_loaded', array( $this, 'handle_apply' ), 20 );
	}

	/**
	 * PAGE-level eligibility: could this customer redeem on this page at all?
	 *
	 * The cart-level question is redeemable_summary(); this one deliberately omits the
	 * cart, because the cart mutates without a page load and the enqueue decision
	 * cannot (FU-201). It lives next to redeemable_summary() so both surfaces keep
	 * reading ONE source for eligibility.
	 */
	public function could_redeem_here(): bool {
		$settings = $this->settings->get();
		if ( ! $settings->redemption_enabled || ! is_user_logged_in() ) {
			return false;
		}

		// Same rule as redeemable_summary(), applied to the ENQUEUE: persistent state
		// beats the entry precondition. Without this the two fixes fight each other —
		// FU-204 makes the stranded summary render `Remove` when the merchant turns the
		// surface off mid-session, but if the script is never enqueued that way out
		// exists only in the classic cart, and the Blocks shopper stays stuck.
		if ( $this->cart_hook->session_points() > 0 ) {
			return true;
		}

		if ( ! $settings->show_cart_notice ) {
			return false;
		}

		// Balance, not cart cap: the balance cannot change without a page load, the cap
		// can and does (add from the empty-cart cross-sell, bump a quantity).
		return $this->wallet->get_balance( get_current_user_id() )->points_balance > 0;
	}

	/**
	 * Balance / redeemable max / discount amount / label for the current user,
	 * or null when nothing is redeemable.
	 *
	 * Public because CartRedeemBlock feeds it to the Store API cart response: the
	 * eligibility rules (redemption on, notice on, logged in, balance > 0, cap > 0)
	 * have to be ONE decision, or classic and Blocks drift into offering different
	 * maximums for the same cart.
	 *
	 * @return array{balance:int,max:int,amount:float,label:string,stranded:bool,stranded_points:int,min_points:int}|null
	 */
	public function redeemable_summary(): ?array {
		$settings = $this->settings->get();
		if ( ! $settings->redemption_enabled || ! is_user_logged_in() ) {
			return null;
		}

		// `show_cart_notice` is an ENTRY precondition, exactly like the store minimum
		// below — and the same rule applies: a control that can leave persistent state
		// is not hidden while that state exists. Turning the surface off mid-session
		// used to strand a live redemption: the fee kept applying (apply_cart_fee only
		// asks quote(), which does not know about this setting), Remove disappeared from
		// BOTH surfaces, and process_order_redemption() debited the points anyway.
		// Measured on the sandbox: -$126.80 on a cart with no control on screen (FU-204).
		//
		// `redemption_enabled` above does NOT need this: quote() evaluates it, so the fee
		// falls away on its own and there is nothing left to undo.
		if ( ! $settings->show_cart_notice && $this->cart_hook->session_points() <= 0 ) {
			return null;
		}

		$user_id = get_current_user_id();
		$balance = $this->wallet->get_balance( $user_id )->points_balance;
		if ( $balance <= 0 ) {
			return null;
		}

		$cart     = WC()->cart;
		$subtotal = null !== $cart ? (float) $cart->get_subtotal() : 0.0;
		$max      = $this->redemption->max_redeemable_points( $user_id, $subtotal );
		if ( $max <= 0 ) {
			return null;
		}

		// This cart's cap can land BELOW the store minimum (small balance, small
		// cart, or both). Offering it anyway builds a button the server will always
		// reject: the shopper applies, the page reloads and nothing changes.
		// max_redeemable_points() deliberately does not know about the minimum — it
		// answers "how much fits", not "is this allowed" — so the comparison lives
		// here, where both surfaces read it.
		//
		// But a control that can leave persistent state is NOT hidden by its ENTRY
		// precondition while that state exists: Update and Remove live inside it, so
		// hiding it takes away the shopper's only way out of a redemption they already
		// made (FU-102 — measured: an order completed with 662 pts debited under a
		// 5,000 minimum). Correct condition = (can start) OR (has something to undo).
		//
		// session_points() and NOT applied_points(): the latter clamps through quote(),
		// which after FU-101 returns invalid('below_minimum') in exactly this scenario —
		// reading it here would zero out the very state we are trying to let the shopper
		// clear, and Remove would never render. The raw session IS the state to undo.
		if ( $max < $settings->min_points_to_redeem && $this->cart_hook->session_points() <= 0 ) {
			return null;
		}

		return array(
			'balance'         => $balance,
			'max'             => $max,
			'amount'          => $this->redemption->points_to_amount( $max ),
			'label'           => 1 === $balance ? $settings->points_label_singular : $settings->points_label_plural,
			// True only in the FU-102 escape hatch: the entry precondition no longer holds
			// but there is applied state to undo. The renderer must offer Remove ONLY —
			// showing Apply/Update here would build the button the server now rejects.
			// The two companions travel here so every surface (classic cart, Blocks cart)
			// reads one source instead of each recomputing the state it must explain.
			// Dos formas de quedar con estado y sin entrada: el tope del carrito cayó
			// bajo el mínimo de la tienda, o el comerciante apagó la superficie. Las dos
			// tienen que dibujar SOLO la salida, o una de las superficies ofrece un Apply
			// que el servidor va a rechazar.
			'stranded'        => $max < $settings->min_points_to_redeem || ! $settings->show_cart_notice,
			'stranded_points' => $this->cart_hook->session_points(),
			'min_points'      => $settings->min_points_to_redeem,
		);
	}

	/**
	 * Points currently applied to the cart, clamped by the same quote the money
	 * path runs — a crafted POST can carry more points than the balance, and a
	 * surface that reads the raw session would overstate the discount.
	 */
	public function applied_points(): int {
		$applied = $this->cart_hook->session_points();
		if ( $applied <= 0 ) {
			return 0;
		}

		$subtotal = ( function_exists( 'WC' ) && null !== WC()->cart ) ? (float) WC()->cart->get_subtotal() : 0.0;
		$quote    = $this->redemption->quote( get_current_user_id(), $applied, $subtotal );

		return $quote->valid ? $quote->points : 0;
	}

	public function render_cart_notice(): void {
		$summary = $this->redeemable_summary();
		if ( null === $summary ) {
			return;
		}

		$balance = $summary['balance'];
		$max     = $summary['max'];
		$amount  = $summary['amount'];
		$label   = $summary['label'];
		$applied = $this->cart_hook->session_points();

		// FU-102 escape hatch: the store minimum moved above what this cart can redeem
		// while a redemption was already applied. Offer the way out and nothing else —
		// the input and Apply/Update would post a value quote() now rejects.
		if ( ! empty( $summary['stranded'] ) ) {
			echo '<div class="acfk acrwd-scope acfk-msg acrwd-points-message">';
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: minimum number of points required to redeem, already formatted. */
						__( 'This redemption no longer meets the store minimum of %s. Remove it to continue.', 'australcode-points-rewards' ),
						number_format_i18n( $summary['min_points'] )
					)
				)
			);
			echo '<form method="post" class="acfk-row acrwd-redeem-form">';
			wp_nonce_field( 'acrwd_apply_redemption' );
			echo '<input type="hidden" name="acrwd_action" value="apply_redemption" />';
			echo '<button type="submit" name="acrwd_points" value="0" class="button acfk-btn">' . esc_html__( 'Remove', 'australcode-points-rewards' ) . '</button>';
			echo '</form></div>';
			return;
		}

		/* translators: keep the {points}, {points_label} and {max_discount} placeholders. */
		$default  = __( 'You have <strong>{points} {points_label}</strong> — redeem up to {max_discount} off this order.', 'australcode-points-rewards' );
		$template = '' !== $this->settings->get()->msg_cart ? $this->settings->get()->msg_cart : $default;
		$message  = MessageTemplate::render(
			$template,
			array(
				'{points}'       => esc_html( number_format_i18n( $balance ) ),
				'{points_label}' => esc_html( $label ),
				'{max_discount}' => wc_price( $amount ),
			)
		);

		// `acfk acrwd-scope` = Frontend Kit marker (frontend-kit.md).
		echo '<div class="acfk acrwd-scope acfk-msg acrwd-points-message">';
		echo wp_kses_post( $message );
		echo '<form method="post" class="acfk-row acrwd-redeem-form">';
		wp_nonce_field( 'acrwd_apply_redemption' );
		echo '<input type="hidden" name="acrwd_action" value="apply_redemption" />';
		echo '<input type="number" name="acrwd_points" min="0" max="' . esc_attr( (string) $max ) . '" step="1" value="' . esc_attr( (string) ( $applied > 0 ? $applied : $max ) ) . '" aria-label="' . esc_attr__( 'Points to redeem', 'australcode-points-rewards' ) . '" /> ';
		echo '<button type="submit" class="button acfk-btn">' . ( $applied > 0 ? esc_html__( 'Update', 'australcode-points-rewards' ) : esc_html__( 'Apply points', 'australcode-points-rewards' ) ) . '</button>';
		if ( $applied > 0 ) {
			echo ' <button type="submit" name="acrwd_points" value="0" class="button acfk-btn">' . esc_html__( 'Remove', 'australcode-points-rewards' ) . '</button>';
		}
		echo '</form></div>';
	}

	/**
	 * POST-redirect-GET handler for the redeem forms (cart page + My Account
	 * Rewards). The form posts back to the page it lives on; this fires on
	 * wp_loaded for any front-end request carrying the marker.
	 */
	public function handle_apply(): void {
		if ( is_admin() || ! isset( $_POST['acrwd_action'] ) || 'apply_redemption' !== $_POST['acrwd_action'] ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			return;
		}
		check_admin_referer( 'acrwd_apply_redemption' );
		$points = isset( $_POST['acrwd_points'] ) ? absint( wp_unslash( $_POST['acrwd_points'] ) ) : 0;

		// A rejected redemption has to SAY SO. Without this the POST-redirect-GET
		// hands the shopper back a cart identical to the one they submitted: no
		// discount, no notice, no way to tell whether it failed or the store is
		// broken. quote() already computes the reason and nobody was reading it.
		// Zero is the Remove action, never a rejection, so it is excluded.
		if ( $points > 0 ) {
			$subtotal = ( function_exists( 'WC' ) && null !== WC()->cart ) ? (float) WC()->cart->get_subtotal() : 0.0;
			$quote    = $this->redemption->quote( get_current_user_id(), $points, $subtotal );
			if ( ! $quote->valid && function_exists( 'wc_add_notice' ) ) {
				wc_add_notice( $this->rejection_message( $quote->reason ), 'error' );
			}
		}

		$this->cart_hook->set_session_points( $points );

		$referer = wp_get_referer();
		wp_safe_redirect( false !== $referer ? $referer : ( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url() ) );
		exit;
	}

	/**
	 * Turns a quote rejection reason into something the shopper can act on. The
	 * raw reason is an internal machine code ({@see RedemptionQuote::invalid()});
	 * printing it would be the same silent failure with extra steps.
	 */
	private function rejection_message( string $reason ): string {
		switch ( $reason ) {
			case 'below_minimum':
				return sprintf(
					/* translators: %s: minimum number of points the store requires per redemption. */
					esc_html__( 'You need at least %s points before you can redeem on this store.', 'australcode-points-rewards' ),
					esc_html( number_format_i18n( $this->settings->get()->min_points_to_redeem ) )
				);
			case 'user_blocked':
				return esc_html__( 'Point redemption is unavailable on your account. Please contact us.', 'australcode-points-rewards' );
			case 'redemption_disabled':
				return esc_html__( 'Point redemption is currently switched off in this store.', 'australcode-points-rewards' );
			case 'nothing_to_redeem':
				return esc_html__( 'There is nothing to redeem on this cart right now.', 'australcode-points-rewards' );
			case 'zero_amount':
				return esc_html__( 'That many points is not worth a discount yet — try a larger amount.', 'australcode-points-rewards' );
			default:
				return esc_html__( 'We could not apply your points to this order. Please try again.', 'australcode-points-rewards' );
		}
	}
}

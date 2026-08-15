<?php

declare(strict_types=1);

namespace Australcode\Rewards\Hooks;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Domain\Wallet\CustomerBlock;
use Australcode\Rewards\Domain\Wallet\TransactionType;
use Australcode\Rewards\Service\EarningCalculator;
use Australcode\Rewards\Service\PointsExpiry;
use Australcode\Rewards\Service\RoleEarningResolver;
use Australcode\Rewards\Service\WalletService;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Grants points when an order reaches any configured trigger status
 * (completed by default; processing optional, both selectable) and reverts them
 * on cancel/refund/failed. Both operations are idempotent via order meta.
 *
 * Guest orders (no customer id) are skipped in Phase 1 — guest tracking is
 * Phase 7. HPOS-safe: uses the WC_Order CRUD API for meta.
 */
final class OrderEarningHook {

	private const AWARDED_META  = '_acrwd_points_awarded';
	private const REVERTED_META = '_acrwd_points_reverted';

	public function __construct(
		private readonly WalletService $wallet,
		private readonly EarningCalculator $calculator,
		private readonly SettingsRepository $settings,
		private readonly RoleEarningResolver $roles,
		private readonly CustomerBlock $blocks,
	) {
	}

	public function register(): void {
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		add_action( 'woocommerce_order_partially_refunded', array( $this, 'on_partially_refunded' ), 10, 2 );
		add_filter( 'acrwd_order_earned_points', array( $this, 'filter_earned_points' ), 10, 2 );
	}

	/**
	 * Public read API (the `acrwd_order_earned_points` filter) for the points an
	 * order earned: the authoritative ledger amount once awarded, otherwise a
	 * preview of what it will earn. Lets a theme show the real figure on the
	 * thank-you page instead of guessing. The incoming default is ignored
	 * whenever the plugin can answer.
	 *
	 * @hook acrwd_order_earned_points filter ( int $fallback, WC_Order $order )
	 */
	public function filter_earned_points( int $fallback, WC_Order $order ): int {
		unset( $fallback );

		$awarded = $this->wallet->points_earned_for_order( $order->get_id() );
		if ( $awarded > 0 ) {
			return $awarded;
		}

		return $this->points_for_order_preview( $order );
	}

	/**
	 * The points an order would earn: base per-line earning with the per-role
	 * multiplier (Free) applied, then any additional multipliers stacked on via the
	 * `acrwd_earning_multiplier` filter (the Pro VIP-tier and campaign services hook
	 * it; 1.0x / passthrough when none). Pure read — no ledger write, no meta.
	 * Shared by maybe_award() and the preview path of filter_earned_points().
	 */
	public function points_for_order_preview( WC_Order $order ): int {
		$base = $this->calculator->points_for_order( $order );
		if ( $base <= 0 ) {
			return 0;
		}

		$user_id = $order->get_customer_id();
		$points  = $base;
		if ( $user_id > 0 ) {
			$points = $this->roles->apply_multiplier( $user_id, $points );
		}

		/**
		 * Stack additional earning multipliers on top of the base + per-role amount.
		 * The Pro VIP-tier (priority 10) and campaign (priority 20) services hook
		 * this; in the free WP.org build they are stripped, so no listener runs and
		 * the amount passes through unchanged. Decoupling via a filter (instead of
		 * typed constructor deps) is what lets the free build drop the Pro code
		 * without fataling. Also a public extension point for third parties.
		 *
		 * @hook acrwd_earning_multiplier filter ( int $points, int $user_id, WC_Order $order )
		 *
		 * @param int       $points  Points after base + per-role multiplier.
		 * @param int       $user_id Customer id (0 for guests).
		 * @param \WC_Order $order   The order being evaluated.
		 */
		$points = (int) apply_filters( 'acrwd_earning_multiplier', $points, $user_id, $order );

		/**
		 * Flat bonus points added on top of the multiplied amount (B1 points-effect
		 * earning rules). The Pro rule engine is the only listener; the free WP.org
		 * build is stripped, so 0 passes through. Also a public extension point.
		 *
		 * @hook acrwd_earning_bonus_points filter ( int $bonus, int $user_id, WC_Order $order )
		 *
		 * @param int       $bonus   Always 0 by default.
		 * @param int       $user_id Customer id (0 for guests).
		 * @param \WC_Order $order   The order being evaluated.
		 */
		$bonus = (int) apply_filters( 'acrwd_earning_bonus_points', 0, $user_id, $order );

		return max( 0, $points + $bonus );
	}

	public function on_status_changed( int $order_id, string $status_from, string $status_to, WC_Order $order ): void {
		unset( $order_id, $status_from );

		if ( $this->settings->get()->triggers_on( $status_to ) ) {
			$this->maybe_award( $order );
			return;
		}

		if ( in_array( $status_to, array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			$this->maybe_revert( $order );
		}
	}

	private function maybe_award( WC_Order $order ): void {
		$user_id = $order->get_customer_id();
		if ( $user_id <= 0 ) {
			return;
		}
		// A blocked customer earns nothing on their orders (B6). The order is left
		// un-flagged, so points are awarded normally if they are later unblocked and
		// the order transitions through a trigger status again.
		if ( $this->blocks->is_blocked( $user_id ) ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::AWARDED_META ) ) {
			return;
		}

		// Base per-line earning with the role (Free), VIP tier and active campaign
		// multipliers stacked on top (the last two are 1.0x when Free / none
		// active). Shared with the public preview so award and preview never drift.
		$points = $this->points_for_order_preview( $order );
		if ( $points <= 0 ) {
			return;
		}

		$expires_at = PointsExpiry::expires_at( $this->settings->get()->points_expiration_months );

		$this->wallet->credit(
			$user_id,
			$points,
			TransactionType::Earn,
			/* translators: %d: order number. */
			sprintf( 'Earned from order #%d', $order->get_id() ),
			$order->get_id(),
			$expires_at
		);

		$order->update_meta_data( self::AWARDED_META, current_time( 'mysql', true ) );
		$order->save();

		// An order can reach its awarding status ALREADY partly refunded: the
		// merchant refunds an out-of-stock line while it sits in `processing` and
		// only then completes it. `on_partially_refunded()` could do nothing that
		// day — there was no award yet to trim — and it never fires again on its
		// own, so the customer kept 100% of the points for a fraction of the sale
		// (FU-301: 100 points for $60 paid).
		//
		// The award above is deliberately the FULL entitlement and the trim goes
		// through the ordinary reversal path instead of being folded into
		// `$points`. That is what keeps the maths from compounding: every later
		// refund anchors on `points_earned_for_order()`, which sums only `Earn`
		// entries, so it must stay the original base. Awarding a pre-trimmed amount
		// would make the next partial refund compute P*(1-r0)*(1-r1) instead of
		// P*(1-r1) — a second discount on money that was only refunded once.
		//
		// On an intact order `get_total_refunded()` is 0 and this is a no-op.
		if ( (float) $order->get_total_refunded() > 0.0 ) {
			$this->reconcile_partial_refund( $order );
		}

		/**
		 * Fires after an order's points are awarded. The Pro VIP-tier service hooks
		 * this to promote the customer if the new lifetime total crossed a tier
		 * threshold; stripped (no listener) in the free WP.org build.
		 *
		 * @hook acrwd_points_earned action ( int $user_id, WC_Order $order )
		 *
		 * @param int       $user_id Customer id.
		 * @param \WC_Order $order   The order just awarded.
		 */
		do_action( 'acrwd_points_earned', $user_id, $order );
	}

	/**
	 * Takes back a proportional share of an order's points when it is partially
	 * refunded. Until now only a FULL refund reverted anything, so refunding half
	 * an order left the customer holding 100% of the points for 50% of the sale.
	 *
	 * The share is recomputed from the CUMULATIVE refunded amount every time
	 * rather than accumulated per refund. That makes it self-correcting **while the
	 * refunded amount grows**: rounding cannot drift across several partial refunds,
	 * N refunds that add up to the whole order take back exactly the whole award,
	 * and re-firing on a refund that was already processed yields a delta of 0 — so
	 * the handler is idempotent without any bookkeeping meta of its own.
	 *
	 * ⚠️ It does NOT correct downwards, and the qualifier above is the whole of it
	 * (FU-302). Deleting a refund in WooCommerce lowers `get_total_refunded()`, which
	 * raises the share the customer keeps and makes `$delta` negative — and the
	 * `$delta > 0` guard below drops it. The points already clawed back are not given
	 * back, and because every later refund is measured against that same clawback, the
	 * order stays out of step for good: no future refund brings it into line. Measured
	 * on an order 25% refunded with a clawback of 50.
	 *
	 * Crediting points from a refund-deletion handler is a **product decision, not a
	 * bug fix** — someone deleting a refund by mistake would hand a customer points
	 * they never earned — so this is documented rather than silently corrected. If it
	 * is ever decided, `wp acrwd recalc` is not the answer either: the ledger is the
	 * authority and the ledger says those points were taken back.
	 *
	 * @param int $order_id  Order being refunded.
	 * @param int $refund_id The refund just created (unused — the cumulative
	 *                       amount on the order is what drives the maths).
	 */
	public function on_partially_refunded( int $order_id, int $refund_id ): void {
		unset( $refund_id );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$this->reconcile_partial_refund( $order );
	}

	/**
	 * The reconciliation itself, on an order object the caller already holds.
	 *
	 * Split out of `on_partially_refunded()` so the award path can reuse it WITHOUT
	 * a round-trip through `wc_get_order()`. That round-trip was the one part of the
	 * FU-301 fix whose behaviour depended on which order datastore is active: re-reading
	 * an order immediately after `save()` goes through the CPT store or HPOS depending
	 * on the site, and an object that came back without `_acrwd_points_awarded` would
	 * make this method return at the guard **in silence** — no error, no log, and the
	 * exact symptom of the bug it fixes (100 points for $60 paid). Passing the object
	 * already in hand removes the question instead of answering it per datastore.
	 */
	private function reconcile_partial_refund( WC_Order $order ): void {
		$order_id = $order->get_id();

		$user_id = $order->get_customer_id();
		if ( $user_id <= 0 ) {
			return;
		}
		// Nothing was ever awarded, or the order was already reverted in full.
		if ( '' === (string) $order->get_meta( self::AWARDED_META ) ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::REVERTED_META ) ) {
			return;
		}

		$awarded = $this->wallet->points_earned_for_order( $order_id );
		if ( $awarded <= 0 ) {
			return;
		}

		$delta = $awarded - $this->wallet->points_clawed_back_for_order( $order_id )
			- $this->share_not_refunded( $order, $awarded );
		if ( $delta > 0 ) {
			$this->wallet->revert_order_partial( $order_id, $user_id, $delta );
		}
	}

	/**
	 * The part of an award the customer still gets to keep: the share of the order
	 * that has NOT been refunded, rounded to the nearest point.
	 *
	 * `get_total()` is the original order total — WooCommerce keeps it intact and
	 * records refunds as separate objects — so the ratio stays stable no matter
	 * how many partial refunds land.
	 */
	private function share_not_refunded( WC_Order $order, int $awarded ): int {
		$total = (float) $order->get_total();
		if ( $total <= 0.0 ) {
			return 0;
		}

		$refunded = (float) $order->get_total_refunded();
		$kept     = ( $total - $refunded ) / $total;

		return max( 0, min( $awarded, (int) round( $awarded * $kept ) ) );
	}

	private function maybe_revert( WC_Order $order ): void {
		$user_id = $order->get_customer_id();
		if ( $user_id <= 0 ) {
			return;
		}
		if ( '' === (string) $order->get_meta( self::AWARDED_META ) ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::REVERTED_META ) ) {
			return;
		}

		$reverted = $this->wallet->revert_order( $order->get_id(), $user_id );
		if ( $reverted > 0 ) {
			$order->update_meta_data( self::REVERTED_META, current_time( 'mysql', true ) );
			$order->save();
		}
	}
}

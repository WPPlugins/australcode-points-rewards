<?php

declare(strict_types=1);

namespace Australcode\Rewards\Hooks;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Domain\Wallet\CustomerBlock;
use Australcode\Rewards\Domain\Wallet\LedgerReason;
use Australcode\Rewards\Domain\Wallet\TransactionType;
use Australcode\Rewards\Infrastructure\Wallet\OrderLock;
use Australcode\Rewards\Service\EarningCalculator;
use Australcode\Rewards\Service\RefundMeasure;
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

	/**
	 * Hasta cuántos días atrás se premia un pedido de invitado que WooCommerce asocia a una cuenta
	 * (`award_past_order()`). WooCommerce asocia TODOS los pedidos de invitado con ese correo, sin
	 * tope: sin esta ventana, un comprador de años que verifica su correo recibiría de golpe los
	 * puntos de compras anteriores al programa. El operador la salta con `wp acrwd award-order`.
	 */
	private const PAST_ORDER_MAX_AGE_DAYS = 90;

	private RefundMeasure $measure;

	/**
	 * `$measure` es opcional por los tests que construyen el hook con cinco argumentos; el
	 * contenedor la autocablea.
	 */
	public function __construct(
		private readonly WalletService $wallet,
		private readonly EarningCalculator $calculator,
		private readonly SettingsRepository $settings,
		private readonly RoleEarningResolver $roles,
		private readonly CustomerBlock $blocks,
		?RefundMeasure $measure = null,
	) {
		$this->measure = $measure ?? new RefundMeasure( $settings );
	}

	public function register(): void {
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		// 🔴 wp-auditor/A-18. El premio tiene que existir ANTES del correo de la transición:
		// WooCommerce lo manda en `woocommerce_order_status_{to}` (WC_Emails, prioridad 10), y
		// `status_changed` corre después. Sin esto el correo del pedido que gana salía sin la
		// línea de puntos, siempre. `maybe_award()` es idempotente por AWARDED_META, así que la
		// pasada de `status_changed` corta sola.
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_status_reached' ), 5, 2 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_status_reached' ), 5, 2 );
		add_action( 'woocommerce_order_partially_refunded', array( $this, 'on_partially_refunded' ), 10, 2 );
		add_action( 'woocommerce_refund_deleted', array( $this, 'on_refund_deleted' ), 10, 2 );
		// WooCommerce asocia los pedidos de invitado a la cuenta cuando el cliente verifica su correo
		// (11.0+) o el admin pulsa «Link previous orders»: ahí se premia lo que no se pudo premiar. Sólo
		// ahí: otro llamador de la misma función (un snippet al registrarse) no prueba el correo (A-02).
		add_action( 'woocommerce_update_new_customer_past_order', array( $this, 'on_past_order_linked' ), 10, 2 );
		add_filter( 'acrwd_order_earned_points', array( $this, 'filter_earned_points' ), 10, 2 );
	}

	/**
	 * Public read API (the `acrwd_order_earned_points` filter) for the points an
	 * order earned: the authoritative ledger amount once awarded, otherwise a
	 * preview of what it will earn. Lets a theme show the real figure on the
	 * thank-you page instead of guessing. The incoming default is ignored
	 * whenever the plugin can answer.
	 *
	 * 🔴 dinero/D-21. Aceptaba sólo un `WC_Order` tipado y un tema que le pasara el id —lo común en
	 * `woocommerce_thankyou`, que recibe `$order_id`— tiraba `TypeError`. Y en un pedido revertido,
	 * de invitado o de un cliente bloqueado devolvía el PREVIEW, o sea puntos que nunca se van a
	 * acreditar. Ahora: con premio, lo neto (ganado − lo recuperado por reembolsos); revertido,
	 * invitado sin vínculo o bloqueado, 0; si todavía no se premió, el preview.
	 *
	 * @hook acrwd_order_earned_points filter ( int $fallback, WC_Order|int $order )
	 *
	 * @param mixed $fallback Lo que trae el filtro; se devuelve si el pedido no existe.
	 * @param mixed $order    El pedido o su id.
	 */
	public function filter_earned_points( $fallback, $order ): int {
		if ( ! $order instanceof WC_Order ) {
			$order = is_numeric( $order ) && function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order ) : null;
		}
		if ( ! $order instanceof WC_Order ) {
			return is_numeric( $fallback ) ? (int) $fallback : 0;
		}

		if ( '' !== (string) $order->get_meta( self::REVERTED_META ) ) {
			return 0;
		}
		$owner = self::owner_id( $order );
		if ( $owner <= 0 || $this->blocks->is_blocked( $owner ) || ! $this->wallet->role_can_earn( $owner ) ) {
			return 0;
		}

		$awarded = $this->wallet->points_earned_for_order( $order->get_id() );
		if ( $awarded > 0 ) {
			return max( 0, $awarded - $this->wallet->points_clawed_back_for_order( $order->get_id() ) );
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

	/**
	 * Premia al llegar a un estado de disparo, antes de que WooCommerce mande el correo (A-18).
	 *
	 * @param int      $order_id Pedido.
	 * @param WC_Order $order    El mismo pedido.
	 */
	public function on_status_reached( int $order_id, $order ): void {
		unset( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( $this->settings->get()->triggers_on( $order->get_status() ) ) {
			OrderLock::run( $order, fn ( WC_Order $o ) => $this->maybe_award( $o ) );
		}
	}

	public function on_status_changed( int $order_id, string $status_from, string $status_to, WC_Order $order ): void {
		unset( $order_id, $status_from );
		// dinero/D-12: un handler por pedido a la vez, con sus metas releídas de la base.
		OrderLock::run( $order, fn ( WC_Order $o ) => $this->handle_status( $status_to, $o ) );
	}

	private function handle_status( string $status_to, WC_Order $order ): void {
		if ( $this->settings->get()->triggers_on( $status_to ) ) {
			$this->maybe_award( $order );
			$this->release_guest_orders( $order );
			return;
		}

		if ( 'refunded' === $status_to ) {
			// «Reembolsado» = la PLATA está devuelta, que con canje pasa reembolsando un solo
			// producto (D-02). Se revierte entero sólo si la medida de líneas dice que no queda
			// nada que conservar; si no, se recorta como un reembolso parcial.
			if ( $this->measure->earning_kept_share( $order ) <= 0.0 ) {
				$this->maybe_revert( $order );
			} else {
				$this->reconcile_partial_refund( $order );
			}
			return;
		}

		if ( in_array( $status_to, array( 'cancelled', 'failed' ), true ) ) {
			$this->maybe_revert( $order );
		}
	}

	/**
	 * Reabre para ganar un pedido que se había revertido y volvió a un estado de disparo.
	 *
	 * 🔴 QUÉ DEFECTO CIERRA. Un `failed` revierte el premio; si después el pago prospera
	 * —el link «Pagar», un reintento de tarjeta, un webhook tardío— `maybe_award()` se
	 * frena en la guarda de `AWARDED_META` y el cliente paga el pedido entero sin ganar un
	 * punto. En silencio: sin error, sin log y sin una fila en el ledger que lo explique. Y
	 * como el pedido conserva el descuento del canje, que `RedemptionCartHook` sí vuelve a
	 * cobrar, el mismo evento le cobra lo gastado y no le paga lo ganado.
	 *
	 * Es el gemelo de `RedemptionCartHook::maybe_recharge_redemption()`, que cierra la otra
	 * mitad de este evento desde el 1.3.1. La diferencia deliberada está en QUÉ dispara: el
	 * canje se recobra en cuanto el pedido vuelve a estar pagado (`wc_get_is_paid_statuses`,
	 * porque el descuento existe desde que hay plata), mientras que el premio se reabre en
	 * el estado que el comerciante configuró como disparo — reabrir antes dejaría el pedido
	 * sin premio Y sin marca de revertido hasta que llegue el disparo real.
	 *
	 * Se borran LAS DOS metas: dejando `AWARDED_META` puesta, `maybe_award()` corta igual.
	 * Y se cierran antes las Refund del ciclo anterior, o el clawback viejo contamina tanto
	 * el prorrateo del reembolso parcial siguiente como la reversión de la caída siguiente
	 * — el porqué está en `WalletService::close_reversal_refunds_for_order()`.
	 */
	private function maybe_reopen( WC_Order $order ): void {
		if ( '' === (string) $order->get_meta( self::REVERTED_META ) ) {
			return; // nunca se revirtió: no hay nada que reabrir.
		}

		$this->wallet->close_reversal_refunds_for_order( $order->get_id() );
		$order->delete_meta_data( self::REVERTED_META );
		$order->delete_meta_data( self::AWARDED_META );
		$order->save();
	}

	private function maybe_award( WC_Order $order ): void {
		$user_id = $order->get_customer_id();
		if ( $user_id <= 0 ) {
			$user_id = $this->guest_email_owner( $order );
		}
		if ( $user_id <= 0 ) {
			return;
		}
		// A blocked customer earns nothing on their orders (B6). The order is left
		// un-flagged, so points are awarded normally if they are later unblocked and
		// the order transitions through a trigger status again.
		if ( $this->blocks->is_blocked( $user_id ) ) {
			return;
		}
		// Un rol fuera del programa (`earning_roles`) tampoco gana, con la misma semántica: el
		// pedido queda sin marca y se premia si el rol entra después y vuelve a pasar por un gatillo.
		if ( ! $this->wallet->role_can_earn( $user_id ) ) {
			return;
		}
		// Va DESPUÉS de las dos guardas de arriba y ANTES de la de AWARDED_META, que es
		// justo la que hay que levantar. Reabrir antes del chequeo de bloqueo le borraría
		// las metas y le cerraría las entradas del ledger a un pedido que enseguida no se
		// premia, dejándolo sin premio y sin marca de revertido.
		$this->maybe_reopen( $order );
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

		$expires_at = self::lot_expiry( $order );

		$this->wallet->credit( $user_id, $points, TransactionType::Earn, '', $order->get_id(), $expires_at, LedgerReason::ORDER_EARNED, array( 'order' => $order->get_id() ) );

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

		OrderLock::run( $order, fn ( WC_Order $o ) => $this->reconcile_partial_refund( $o ) );
	}

	/**
	 * Borrar un reembolso significa que no ocurrió: se recalcula el recorte con la fórmula
	 * acumulada y, si ya se había quitado de más, se DEVUELVE (dinero/D-20 ≡ wp-auditor/A-33,
	 * DS-05). Antes la guarda `$delta > 0` lo descartaba y el pedido quedaba descuadrado para
	 * siempre, mientras del lado del canje los puntos devueltos se quedaban con el cliente: la
	 * misma acción perjudicaba de un lado y favorecía del otro.
	 *
	 * Un pedido revertido entero no se toca acá: si el comerciante lo vuelve a un estado de
	 * disparo, `maybe_reopen()` lo re-premia y el recorte se re-deriva desde cero.
	 *
	 * @param int $refund_id El reembolso borrado (ya no existe).
	 * @param int $order_id  Su pedido.
	 */
	public function on_refund_deleted( int $refund_id, int $order_id ): void {
		unset( $refund_id );
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		OrderLock::run( $order, fn ( WC_Order $o ) => $this->reconcile_partial_refund( $o, true ) );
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
	private function reconcile_partial_refund( WC_Order $order, bool $may_restore = false ): void {
		$order_id = $order->get_id();

		$user_id = $this->recipient( $order );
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
		} elseif ( $may_restore && $delta < 0 ) {
			$this->wallet->restore_order_partial( $order_id, $user_id, -$delta );
		}
	}

	/**
	 * The part of an award the customer still gets to keep, rounded to the nearest point.
	 *
	 * Medida por la MERCADERÍA reembolsada, no por la plata (`RefundMeasure`, ADR-021): la
	 * proporción de plata contaba el envío (reembolsar el despacho quitaba puntos, D-16) y, en un
	 * pedido con canje, tenía sólo la plata en el denominador (D-02). Se recalcula desde los
	 * reembolsos ACUMULADOS, así que sigue sin arrastrar redondeo entre reembolsos.
	 */
	private function share_not_refunded( WC_Order $order, int $awarded ): int {
		$kept = $this->measure->earning_kept_share( $order );

		return max( 0, min( $awarded, (int) round( $awarded * $kept ) ) );
	}

	/**
	 * El cliente registrado dueño del correo de un pedido de INVITADO, cuando la tienda acredita
	 * esos pedidos a la cuenta (`earning_guest_email_match`): quien compra sin iniciar sesión con el
	 * correo de su cuenta gana igual. Deja el pedido vinculado (`LINKED_USER_META`), que es lo que
	 * lee `owner_id()` para las reversas.
	 *
	 * No es el vínculo al REGISTRARSE (`GuestOrderLinkHook`, ADR-013): ése mira hacia atrás y retiene
	 * los puntos porque WordPress no verifica el correo de una cuenta nueva. Acá la cuenta ya existía
	 * antes del pedido, y el premio va a su dueño, no a quien compró: el peor caso es que alguien le
	 * regale puntos a otro comprando con su correo. Un pedido que ese vínculo ya retuvo no se toca.
	 */
	private function guest_email_owner( WC_Order $order ): int {
		$settings = $this->settings->get();
		if ( ! $settings->earning_guest_email_match || '' !== (string) $order->get_meta( GuestOrderLinkHook::HELD_META ) ) {
			return 0;
		}
		$linked = (int) $order->get_meta( GuestOrderLinkHook::LINKED_USER_META );
		if ( $linked > 0 ) {
			return $linked;
		}
		$correo = strtolower( trim( (string) $order->get_billing_email() ) );
		$user   = '' !== $correo ? get_user_by( 'email', $correo ) : false;
		if ( false === $user ) {
			return 0;
		}
		$order->update_meta_data( GuestOrderLinkHook::LINKED_USER_META, (string) $user->ID );
		$order->save();
		return (int) $user->ID;
	}

	/**
	 * El dueño de los puntos de un pedido: su cliente, o el usuario al que se vinculó el pedido
	 * de invitado (`GuestOrderLinkHook`).
	 *
	 * 🔴 wp-auditor/A-23. El pedido vinculado sigue siendo de invitado (`customer_id` 0), así que
	 * la reversa y el recorte por reembolso salían en la guarda de `customer_id`: sus puntos
	 * sobrevivían a la cancelación y al reembolso. Un único resolutor para revertir y recortar;
	 * `maybe_award()` sigue con `get_customer_id()`, así que un pedido de invitado sólo se premia
	 * si la tienda acredita el correo de la cuenta (`guest_email_owner()`).
	 */
	public static function owner_id( WC_Order $order ): int {
		$id = $order->get_customer_id();
		if ( $id > 0 ) {
			return $id;
		}
		return (int) $order->get_meta( GuestOrderLinkHook::LINKED_USER_META );
	}

	/**
	 * Libera lo retenido de los pedidos de invitado vinculados a este cliente, en su primera
	 * compra AUTENTICADA que llega a un estado de disparo con el mismo correo (D1, ADR-013).
	 *
	 * Se acredita el premio COMPLETO y el recorte por reembolsos va por la reversa de siempre
	 * —el mismo ancla que un premio normal—; un pedido vinculado que ya se canceló, falló o se
	 * reembolsó entero no libera nada. Un cliente bloqueado no libera (queda retenido).
	 */
	private function release_guest_orders( WC_Order $authenticated ): void {
		$user_id = $authenticated->get_customer_id();
		if ( $user_id <= 0 || $this->blocks->is_blocked( $user_id ) || ! $this->wallet->role_can_earn( $user_id ) || ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$correo = strtolower( trim( (string) $authenticated->get_billing_email() ) );
		if ( '' === $correo ) {
			return;
		}

		$orders = wc_get_orders(
			array(
				'billing_email' => $correo,
				'limit'         => 50,
			)
		);
		if ( ! is_array( $orders ) ) {
			return;
		}

		foreach ( $orders as $guest ) {
			if ( ! $guest instanceof WC_Order || $guest->get_customer_id() > 0 ) {
				continue;
			}
			if ( (int) $guest->get_meta( GuestOrderLinkHook::LINKED_USER_META ) !== $user_id ) {
				continue;
			}
			$held = (int) $guest->get_meta( GuestOrderLinkHook::HELD_META );
			if ( $held <= 0 || '' !== (string) $guest->get_meta( self::AWARDED_META ) ) {
				continue;
			}
			if ( strtolower( trim( (string) $guest->get_billing_email() ) ) !== $correo ) {
				continue;
			}

			$this->release_held( $guest, $user_id, $held );
		}
	}

	/**
	 * Acredita lo retenido de UN pedido vinculado (ADR-013): el premio completo, y el recorte por
	 * reembolsos por la reversa de siempre. Un pedido devuelto o caído antes de liberarse sólo
	 * pierde la retención. Lo comparten la primera compra autenticada y la asociación de WooCommerce
	 * (`award_past_order()`).
	 */
	private function release_held( WC_Order $guest, int $user_id, int $held ): void {
		$guest->delete_meta_data( GuestOrderLinkHook::HELD_META );
		if ( in_array( $guest->get_status(), array( 'cancelled', 'failed', 'refunded' ), true ) ) {
			$guest->save();
			return; // devuelto o caído antes de liberarse: no hay premio.
		}

		$this->wallet->credit( $user_id, $held, TransactionType::Earn, '', $guest->get_id(), self::lot_expiry( $guest ), LedgerReason::GUEST_ORDER_EARNED, array( 'order' => $guest->get_id() ) );
		$guest->update_meta_data( self::AWARDED_META, current_time( 'mysql', true ) );
		$guest->save();

		if ( (float) $guest->get_total_refunded() > 0.0 ) {
			$this->reconcile_partial_refund( $guest );
		}
	}

	/**
	 * WooCommerce acaba de asociar un pedido de invitado a una cuenta (`wc_update_new_customer_past_orders()`,
	 * que dispara esta acción por cada pedido ya guardado con su `customer_id`).
	 *
	 * @param int|string $order_id El pedido asociado.
	 * @param mixed      $customer El `WP_User` de la cuenta (no se usa: manda el `customer_id` guardado).
	 */
	public function on_past_order_linked( $order_id, $customer = null ): void {
		unset( $customer );
		if ( ! function_exists( 'wc_get_order' ) || ! self::linked_with_proof() ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		OrderLock::run(
			$order,
			function ( WC_Order $o ): void {
				$this->award_past_order( $o );
			}
		);
	}

	/**
	 * Si la asociación que está corriendo la decidió alguien que probó el correo: el cliente al
	 * verificarlo (`woocommerce_customer_email_verified`, WooCommerce 11.0+) o un admin desde «Link
	 * previous orders» del informe de clientes (su enlace lleva el nonce `link_orders`).
	 *
	 * 🔴 wp-auditor/A-02 (1.6.0). `woocommerce_update_new_customer_past_order` no dice quién llamó a
	 * `wc_update_new_customer_past_orders()`, y ADR-030 suponía que eran sólo esos dos. Un snippet común
	 * la llama en `woocommerce_created_customer`, al registrarse y sin verificar nada: premiaba lo que
	 * ADR-013 cerró en `user_register`. Fuera de esos dos contextos la asociación no premia ni libera lo
	 * retenido; `wp acrwd award-order` sigue siendo la vía del operador.
	 */
	private static function linked_with_proof(): bool {
		if ( doing_action( 'woocommerce_customer_email_verified' ) ) {
			return true;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- el nonce se verifica acá mismo; sólo se lee.
		$link  = ! empty( $_GET['link_orders'] );
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return $link && '' !== $nonce && is_admin() && current_user_can( 'manage_woocommerce' ) && false !== wp_verify_nonce( $nonce, 'link_orders' );
	}

	/**
	 * Premia, una sola vez, un pedido de invitado que quedó asociado a una cuenta DESPUÉS de llegar a su
	 * estado de disparo — el caso que ni `maybe_award()` (no había cliente) ni `guest_email_owner()` (no
	 * había cuenta con ese correo) podían cubrir. Medido en una tienda real el 2026-10-13: el cliente
	 * pagó como invitado, se registró dos minutos después y el pedido quedó sin puntos.
	 *
	 * POR QUÉ ACÁ SÍ SE ACREDITA (ADR-030, sobre ADR-013). WooCommerce 11.x asocia los pedidos pasados
	 * cuando el cliente VERIFICA su correo (enlace de verificación o restablecer la contraseña,
	 * `woocommerce_customer_email_verified`) o cuando un admin los vincula a mano. Es la prueba de
	 * dueño del correo que ADR-013 no tenía en `user_register`, así que no se retiene: se premia. Esa
	 * prueba la exige `on_past_order_linked()` (`linked_with_proof()`): cualquier otro llamador de
	 * `wc_update_new_customer_past_orders()` asocia sin premiar (A-02).
	 *
	 * Las reglas son las del premio normal: estado de disparo vigente (un pedido cancelado, fallido o
	 * reembolsado no gana), cliente no bloqueado, rol que gana, y el cálculo de `points_for_order_preview()`
	 * (ganar apagado, impuesto, sin ganar sobre lo canjeado, multiplicadores). El premio pasa por
	 * `maybe_award()`, así que es idempotente por `_acrwd_points_awarded` y recorta solo si el pedido ya
	 * tenía reembolsos. El lote nace AHORA, como todo premio de pedido (incluido lo retenido que se
	 * libera): el vencimiento corre desde que los puntos entran a la billetera.
	 *
	 * Sin operador lo gobierna `earning_guest_email_match` (la misma intención: el pedido de invitado
	 * con el correo de la cuenta es de esa cuenta) y la ventana de PAST_ORDER_MAX_AGE_DAYS. Lo que el
	 * vínculo al registrarse ya retuvo para esta misma cuenta se LIBERA tal cual, sin mirar ese ajuste
	 * (la retención ya la decidió `earning_link_guest_orders`): sin esto quedaba retenido para siempre,
	 * porque la liberación por compra autenticada salta los pedidos con `customer_id`.
	 *
	 * `$by_operator` (`wp acrwd award-order`) salta el ajuste y la ventana; el resto de las reglas, no.
	 *
	 * @return array{result:string,points:int} `result`: awarded · released · would_award · would_release ·
	 *                                         already_awarded · guest · status · blocked · role ·
	 *                                         setting_off · too_old · no_points.
	 */
	public function award_past_order( WC_Order $order, bool $dry_run = false, bool $by_operator = false ): array {
		$user_id = $order->get_customer_id();
		if ( $user_id <= 0 ) {
			return array(
				'result' => 'guest',
				'points' => 0,
			);
		}
		if ( '' !== (string) $order->get_meta( self::AWARDED_META ) && '' === (string) $order->get_meta( self::REVERTED_META ) ) {
			return array(
				'result' => 'already_awarded',
				'points' => $this->wallet->points_earned_for_order( $order->get_id() ),
			);
		}
		if ( ! $this->settings->get()->triggers_on( $order->get_status() ) ) {
			return array(
				'result' => 'status',
				'points' => 0,
			);
		}
		if ( $this->blocks->is_blocked( $user_id ) ) {
			return array(
				'result' => 'blocked',
				'points' => 0,
			);
		}
		if ( ! $this->wallet->role_can_earn( $user_id ) ) {
			return array(
				'result' => 'role',
				'points' => 0,
			);
		}

		$held = (int) $order->get_meta( GuestOrderLinkHook::HELD_META );
		if ( $held > 0 && (int) $order->get_meta( GuestOrderLinkHook::LINKED_USER_META ) === $user_id ) {
			if ( ! $dry_run ) {
				$this->release_held( $order, $user_id, $held );
			}
			return array(
				'result' => $dry_run ? 'would_release' : 'released',
				'points' => $held,
			);
		}

		if ( ! $by_operator ) {
			if ( ! $this->settings->get()->earning_guest_email_match ) {
				return array(
					'result' => 'setting_off',
					'points' => 0,
				);
			}
			if ( self::older_than( $order, self::PAST_ORDER_MAX_AGE_DAYS ) ) {
				return array(
					'result' => 'too_old',
					'points' => 0,
				);
			}
		}

		$points = $this->points_for_order_preview( $order );
		if ( $points <= 0 ) {
			return array(
				'result' => 'no_points',
				'points' => 0,
			);
		}
		if ( $dry_run ) {
			return array(
				'result' => 'would_award',
				'points' => $points,
			);
		}

		if ( $held > 0 ) {
			// Retenido para OTRA cuenta (la que se registró con ese correo antes): quien verificó el
			// correo es el dueño, y esa retención ya no tiene a quién liberarse.
			$order->delete_meta_data( GuestOrderLinkHook::HELD_META );
			$order->delete_meta_data( GuestOrderLinkHook::LINKED_USER_META );
			$order->save();
		}

		$this->maybe_award( $order );

		return array(
			'result' => 'awarded',
			'points' => $this->wallet->points_earned_for_order( $order->get_id() ),
		);
	}

	/** Si el pedido se pagó (o, sin pago, se creó) hace más de `$days` días. */
	private static function older_than( WC_Order $order, int $days ): bool {
		$date = $order->get_date_paid() ?? $order->get_date_created();
		if ( null === $date ) {
			return false;
		}
		return $date->getTimestamp() < time() - $days * 86400;
	}

	/**
	 * El vencimiento del lote que abre un premio: null (no vence) salvo que un listener lo fije.
	 *
	 * POR QUÉ UN FILTRO (DS-12, wp-auditor/A-26). El motor de vencimiento es Pro y se strippea
	 * del free; un archivo core que lo llamara directo sería código Pro dentro del ZIP de
	 * WordPress.org (Guideline 5). Así el core sólo pregunta, y el único que contesta es
	 * `PointsExpiryService` (Pro), con la política de la tienda. En el free nadie contesta y los
	 * puntos no vencen, que es lo que el free promete.
	 *
	 * Público desde 1.4.0 (catálogo del Help y readme): en el free nadie lo contesta y los puntos no
	 * vencen; un tercero PUEDE contestarlo, y entonces es su política.
	 *
	 * EL TERCER ARGUMENTO (1.5.0, ADR-028). `$earned_at` es la fecha UTC desde la que corre el
	 * vencimiento: null para un lote que nace ahora (un pedido, un bono) y la fecha ORIGINAL para un
	 * lote que se importa con su historia (el importador fiel de YITH). Un listener de dos argumentos
	 * sigue funcionando y cuenta desde hoy, que es lo que hacía antes.
	 *
	 * @hook acrwd_earn_expires_at filter ( ?string $expires_at, ?WC_Order $order, ?string $earned_at )
	 *
	 * @param WC_Order|null $order     El pedido que gana, o null cuando el lote no viene de un pedido
	 *                                 (el importador YITH).
	 * @param string|null   $earned_at Desde cuándo corre el vencimiento (UTC, `Y-m-d H:i:s`), o null
	 *                                 para «ahora».
	 */
	public static function lot_expiry( ?WC_Order $order, ?string $earned_at = null ): ?string {
		$expires_at = apply_filters( 'acrwd_earn_expires_at', null, $order, $earned_at );
		return is_string( $expires_at ) && '' !== $expires_at ? $expires_at : null;
	}

	/**
	 * A quién se le revierte o recorta el premio de un pedido: a quien lo RECIBIÓ (sus filas Earn), no al
	 * cliente actual del pedido, que un admin puede haber cambiado (wp-auditor/A-12). Sin premio en el
	 * ledger, el dueño de siempre (`owner_id()`), que es a quien se le premiaría.
	 */
	private function recipient( WC_Order $order ): int {
		$earner = $this->wallet->earner_for_order( $order->get_id() );
		return $earner > 0 ? $earner : self::owner_id( $order );
	}

	private function maybe_revert( WC_Order $order ): void {
		$user_id = $this->recipient( $order );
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

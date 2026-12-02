<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service;

use Australcode\Rewards\Domain\Redemption\RedemptionQuote;
use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Domain\Wallet\CustomerBlock;
use Australcode\Rewards\Domain\Wallet\LedgerReason;
use Australcode\Rewards\Domain\Wallet\TransactionType;

defined( 'ABSPATH' ) || exit;

/**
 * Redemption rules + ledger operations.
 *
 * Conversion: redemption_rate points buy 1 currency unit of discount
 * (amount = points / rate). A quote clamps the requested points to the balance,
 * the cart subtotal and the max_redemption_percent cap. The actual debit/refund
 * goes through WalletService so the ledger stays the single source of truth.
 */
final class RedemptionService {

	public function __construct(
		private readonly WalletService $wallet,
		private readonly SettingsRepository $settings,
		private readonly CustomerBlock $blocks,
		private readonly ?RoleGate $roles = null,
	) {
	}

	/**
	 * El repositorio de ajustes con que se armó el servicio. Existe para que un hook construido
	 * a mano en un test arme su `RefundMeasure` con los MISMOS ajustes, no con otros.
	 */
	public function settings_repository(): SettingsRepository {
		return $this->settings;
	}

	public function points_to_amount( int $points ): float {
		$rate = $this->settings->get()->redemption_rate;
		if ( $rate < 1 || $points <= 0 ) {
			return 0.0;
		}
		// Floor to the STORE's precision so the discount never exceeds the points'
		// value — y los dos decibles fijos que había acá no eran la precisión de la
		// tienda, eran una suposición. En una moneda de cero decimales (CLP, JPY, KRW,
		// ISK) WooCommerce redondea después el fee a la unidad con media-arriba, así que
		// un canje calculado en 1.234,56 se aplicaba como −1.235: hasta media unidad de
		// descuento que el cliente NO pagó con puntos, y el ledger diciendo una cifra
		// mientras el total dice otra. `wp-auditor/A-11`.
		//
		// `wc_get_price_decimals()` es el discriminador correcto y no una lista de
		// monedas — la razón completa está escrita en `SettingsPage::muestra_de_pedido()`,
		// que ya usaba esta misma pieza. El `function_exists` es por los contextos donde
		// WooCommerce no está cargado; ahí los 2 decimales siguen siendo el default sano.
		$decimales = RedemptionBase::store_decimals();
		$factor    = 10 ** max( 0, $decimales );

		return floor( $points / $rate * $factor ) / $factor;
	}

	/**
	 * @param float      $cart_subtotal La base canjeable (`RedemptionBase`): el tope es un porcentaje de ella.
	 * @param float|null $ceiling       El techo duro del descuento, si lo hay (el fee: ver `RedemptionBase`).
	 */
	public function max_redeemable_points( int $user_id, float $cart_subtotal, ?float $ceiling = null ): int {
		return $this->role_can_redeem( $user_id ) ? $this->cap_points( $user_id, $cart_subtotal, $ceiling ) : 0;
	}

	/** El tope sin la pregunta del rol (`quote()` ya la hizo). */
	private function cap_points( int $user_id, float $cart_subtotal, ?float $ceiling ): int {
		$settings = $this->settings->get();
		$balance  = $this->wallet->get_balance( $user_id )->points_balance;
		if ( $balance <= 0 || $cart_subtotal <= 0 ) {
			return 0;
		}
		$max_discount = $cart_subtotal * ( (float) $settings->max_redemption_percent / 100.0 );
		if ( null !== $ceiling ) {
			$max_discount = min( $max_discount, max( 0.0, $ceiling ) );
		}
		$max_by_cart = (int) floor( $max_discount * $settings->redemption_rate );
		return max( 0, min( $balance, $max_by_cart ) );
	}

	/**
	 * La base y el techo del canje para un carrito, según el modo y los ajustes (`RedemptionBase`).
	 *
	 * @return array{base:float,ceiling:float|null}
	 */
	public function cart_limits( \WC_Cart $cart ): array {
		$settings = $this->settings->get();
		return RedemptionBase::for_cart( $cart, $settings, RedemptionCoupon::code( $settings ) );
	}

	/** El quote sobre un carrito, con su base y su techo (`RedemptionBase`). */
	public function quote_cart( int $user_id, int $points, \WC_Cart $cart ): RedemptionQuote {
		$limits = $this->cart_limits( $cart );
		return $this->quote( $user_id, $points, $limits['base'], $limits['ceiling'] );
	}

	/** El máximo canjeable de un carrito, con su base y su techo. */
	public function max_points_cart( int $user_id, \WC_Cart $cart ): int {
		$limits = $this->cart_limits( $cart );
		return $this->max_redeemable_points( $user_id, $limits['base'], $limits['ceiling'] );
	}

	/**
	 * Lo mismo sobre un pedido ya creado.
	 *
	 * @return array{base:float,ceiling:float|null}
	 */
	public function order_limits( \WC_Order $order ): array {
		$settings = $this->settings->get();
		return RedemptionBase::for_order( $order, $settings, RedemptionCoupon::code( $settings ) );
	}

	/** Si el usuario puede canjear por los roles del programa (vacío = todos). */
	public function role_can_redeem( int $user_id ): bool {
		return null === $this->roles || $this->roles->can_redeem( $user_id );
	}

	/**
	 * Si el cliente podría canjear hoy, sin mirar un carrito: para avisos fuera del carrito («canjea tus
	 * puntos en el carrito»). Es `quote()` sobre todo el saldo, con una base que no pone tope (el saldo en
	 * unidades de moneda × 100: como `redemption_rate` ≥ 1, cualquier porcentaje ≥ 1 deja pasar el saldo
	 * entero), así que ofrecer y aceptar comparten la regla: bloqueo, rol, mínimo y redondeo (A-37).
	 */
	public function can_redeem( int $user_id ): bool {
		if ( $user_id <= 0 || ! $this->settings->get()->redemption_enabled ) {
			return false;
		}
		$balance = $this->wallet->get_balance( $user_id )->points_balance;
		return $balance > 0 && $this->quote( $user_id, $balance, (float) $balance * 100 )->valid;
	}

	public function quote( int $user_id, int $points, float $cart_subtotal, ?float $ceiling = null ): RedemptionQuote {
		$settings = $this->settings->get();
		if ( ! $settings->redemption_enabled ) {
			return RedemptionQuote::invalid( 'redemption_disabled' );
		}
		// A blocked customer cannot redeem (B6). Checked before any clamping so the
		// reason is unambiguous to the caller (REST / cart).
		if ( $this->blocks->is_blocked( $user_id ) ) {
			return RedemptionQuote::invalid( 'user_blocked' );
		}
		if ( ! $this->role_can_redeem( $user_id ) ) {
			return RedemptionQuote::invalid( 'role_not_allowed' );
		}
		$points = min( $points, $this->cap_points( $user_id, $cart_subtotal, $ceiling ) );
		if ( $points <= 0 ) {
			return RedemptionQuote::invalid( 'nothing_to_redeem' );
		}

		// El mínimo se evalúa sobre los puntos EFECTIVOS, nunca sobre los pedidos: si se
		// evaluara antes del clamp, pedir por encima del mínimo y dejar que el servidor
		// recorte hasta el saldo sería un bypass trivial de la regla del comerciante
		// (medido FU-101: min=5000 + saldo 800 + pedido 6000 => canjeaba 800). Este es
		// además el mismo predicado que usa CartPointsNotice para decidir si OFRECER el
		// control, con lo que ofrecer y aceptar vuelven a compartir criterio.
		if ( $points < $settings->min_points_to_redeem ) {
			return RedemptionQuote::invalid( 'below_minimum' );
		}

		$amount = $this->points_to_amount( $points );
		if ( $amount <= 0.0 ) {
			return RedemptionQuote::invalid( 'zero_amount' );
		}

		// 🔴 wp-auditor/A-37. El monto se redondea hacia abajo a la precisión de la tienda, y se
		// debitaban igual TODOS los puntos pedidos: en CLP a rate 100, pedir 150 debitaba 150 por
		// un descuento de $1. Se debitan los puntos que valen exactamente el descuento que llega.
		$points = (int) round( $amount * $settings->redemption_rate );
		if ( $points < $settings->min_points_to_redeem ) {
			return RedemptionQuote::invalid( 'below_minimum' );
		}

		return RedemptionQuote::valid( $points, $amount );
	}

	/**
	 * Debits points for a redemption (negative ledger entry of type Redeem) — SÓLO si el saldo
	 * alcanza, en una escritura atómica (wp-auditor/A-30, DS-18). El que pierde una carrera de dos
	 * checkouts recibe `false` y no sobregira.
	 *
	 * @return bool true si se debitó; false si el saldo ya no alcanzaba (no se movió nada).
	 */
	public function redeem( int $user_id, int $points, ?int $order_id, string $reason = '' ): bool {
		if ( $points <= 0 ) {
			return false;
		}
		$entry = $this->wallet->debit_if_available(
			$user_id,
			$points,
			TransactionType::Redeem,
			'' !== $reason ? '' : LedgerReason::ORDER_REDEEMED,
			array( 'order' => (int) $order_id ),
			$order_id,
			$reason
		);
		return null !== $entry;
	}

	/**
	 * Returns previously redeemed points to the customer (e.g. on order
	 * cancel/refund). Recorded as a positive Adjust entry — por `WalletService::return_redemption()`,
	 * la única vía que reabre los lotes que el canje consumió (A-12).
	 *
	 * @param string $reason_code `REDEMPTION_RETURNED` (cancelación, reembolso) o
	 *                            `REDEMPTION_RELEASED` (pedido impago, A-24).
	 */
	public function refund_redemption( int $user_id, int $points, ?int $order_id, string $reason_code = LedgerReason::REDEMPTION_RETURNED ): void {
		if ( $points <= 0 ) {
			return;
		}
		$this->wallet->return_redemption( $user_id, $points, $order_id, $reason_code );
	}

	/**
	 * Deshace canje devuelto de más porque el reembolso se borró (D-20).
	 */
	public function unreturn_redemption( int $user_id, int $points, ?int $order_id ): void {
		if ( $points <= 0 || null === $order_id ) {
			return;
		}
		$this->wallet->unreturn_redemption( $order_id, $user_id, $points );
	}

	/**
	 * Vuelve a debitar un canje que se había devuelto, porque el pedido volvió a estar
	 * pagado.
	 *
	 * 🔴 QUÉ DEFECTO CIERRA. Un pedido que cae a `failed` devuelve los puntos, y si después
	 * el pago prospera —el link «Pagar», un reintento de tarjeta, un webhook tardío— el
	 * pedido queda pagado, CONSERVA el descuento del canje en sus totales, y el cliente se
	 * queda además con los puntos. No es un borde: es el camino normal de cualquier
	 * reintento.
	 *
	 * El monto NO se recuerda en una meta: se DERIVA cerrando las entradas de devolución
	 * del pedido, que es la misma fuente que consulta la reversión. Cerrarlas —en vez de
	 * netear por signo— deja el contador en cero para el ciclo siguiente sin volverlo
	 * ambiguo frente a un ajuste administrativo contra el mismo pedido.
	 *
	 * El saldo PUEDE quedar negativo, y es correcto: el cliente ya recibió el descuento. Si
	 * gastó esos puntos en otra parte, quedó sobregirado.
	 *
	 * @param int $still_owed Lo que los reembolsos vigentes del pedido le siguen debiendo al
	 *                        cliente (por la medida de mercadería, `RefundMeasure`): no se re-cobra.
	 * @return int Lo re-cobrado neto.
	 */
	public function recharge_redemption( int $user_id, ?int $order_id, int $still_owed = 0 ): int {
		$devuelto = $this->wallet->close_redemption_returns_for_order( (int) $order_id );
		if ( $devuelto <= 0 ) {
			return 0;
		}
		$this->wallet->credit( $user_id, -$devuelto, TransactionType::Redeem, '', $order_id, null, LedgerReason::REDEMPTION_RECHARGED, array( 'order' => (int) $order_id ) );

		// 🔴 dinero/D-13. Lo que los reembolsos QUE SIGUEN VIGENTES le deben al cliente vuelve a
		// quedar devuelto, como una devolución nueva: así el neto es exactamente «canjeado − lo que
		// la plata reembolsada no cubrió», y el contador de devoluciones del pedido (que el ciclo
		// siguiente lee) dice lo mismo. Antes se re-cobraba el 100 % aunque la mitad de la plata
		// siguiera reembolsada.
		$still_owed = max( 0, min( $devuelto, $still_owed ) );
		if ( $still_owed > 0 ) {
			$this->refund_redemption( $user_id, $still_owed, $order_id );
		}
		return $devuelto - $still_owed;
	}

	/**
	 * Returns the share of a redemption the customer is owed back and has not yet
	 * received, given how much of the order has been refunded so far.
	 *
	 * Kept symmetric with the earning claw-back: if half the order is refunded the
	 * customer gets half the points they spent back, instead of waiting for a full
	 * refund to see anything. `$kept_ratio` is the part of the order NOT refunded.
	 *
	 * Like its earning counterpart this is computed from the CUMULATIVE refunded
	 * amount, so several partial refunds cannot drift and re-running on an already
	 * processed refund returns 0.
	 *
	 * @param int   $redeemed   Points originally spent on the order.
	 * @param float $kept_ratio Share of the order still not refunded, 0.0-1.0.
	 * @return int Points to return now (0 if the customer is already square).
	 */
	/**
	 * Lo mismo que `pending_redemption_refund()`, pero CON SIGNO: negativo cuando ya se devolvió de
	 * más, porque el reembolso que lo justificaba se borró (dinero/D-20).
	 */
	public function redemption_refund_delta( int $order_id, int $redeemed, float $kept_ratio ): int {
		if ( $redeemed <= 0 ) {
			return 0;
		}
		$owed = max( 0, min( $redeemed, (int) round( $redeemed * ( 1.0 - $kept_ratio ) ) ) );
		return $owed - $this->wallet->redemption_returned_for_order( $order_id );
	}

	/** Who spent the points of an order's redemption (see WalletService::redeemer_for_order()). */
	public function redeemer_for_order( int $order_id ): int {
		return $this->wallet->redeemer_for_order( $order_id );
	}

	public function pending_redemption_refund( int $order_id, int $redeemed, float $kept_ratio ): int {
		if ( $redeemed <= 0 ) {
			return 0;
		}

		$owed     = max( 0, min( $redeemed, (int) round( $redeemed * ( 1.0 - $kept_ratio ) ) ) );
		$returned = $this->wallet->redemption_returned_for_order( $order_id );

		return max( 0, $owed - $returned );
	}
}

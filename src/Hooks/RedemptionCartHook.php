<?php

declare(strict_types=1);

namespace Australcode\Rewards\Hooks;

use Australcode\Rewards\Domain\Redemption\RedemptionQuote;
use Australcode\Rewards\Domain\Wallet\LedgerReason;
use Australcode\Rewards\Infrastructure\Wallet\OrderLock;
use Australcode\Rewards\Service\RedemptionBase;
use Australcode\Rewards\Service\RedemptionCoupon;
use Australcode\Rewards\Service\RedemptionService;
use Australcode\Rewards\Service\RefundMeasure;
use WC_Cart;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Applies a wallet redemption as a negative cart fee (the default) or, in coupon mode, leaves
 * it to `RedemptionCoupon`; debits the points when the order is placed, and refunds them on
 * cancel/refund/failed.
 *
 * The chosen points live in the WC session until checkout; the debit happens
 * once the order exists (so abandoned carts never lose points). Re-validates the
 * quote against the order subtotal at debit time. Supports classic and Blocks
 * (Store API) checkout. HPOS-safe via the WC_Order CRUD API.
 */
final class RedemptionCartHook {

	private const SESSION_KEY = 'acrwd_redeem_points';
	private const ORDER_META  = '_acrwd_points_redeemed';
	private const REVERT_META = '_acrwd_redemption_reverted';
	/**
	 * El id del fee de canje. PÚBLICO porque es contrato observable, no detalle: el propio
	 * plugin lo matchea en `untax_redemption_fee()`, queda visible en `WC_Cart::get_fees()`
	 * y es por donde un test mide el efecto real en vez de re-derivar la fórmula.
	 */
	public const FEE_ID = 'acrwd-points-redemption';

	/**
	 * La marca del fee de canje en el PEDIDO (itemmeta). Es por donde `untax_order_fee()` lo
	 * reconoce sin depender del nombre traducido. Estado persistente: el Uninstaller la borra.
	 */
	public const FEE_ITEM_META = '_acrwd_redemption_fee';

	/**
	 * El evento único que libera el canje de un pedido que nunca se pagó (A-24, ADR-022).
	 *
	 * @internal acrwd_release_unpaid_redemption — evento de WP-Cron propio, no un punto de extensión.
	 */
	public const RELEASE_HOOK = 'acrwd_release_unpaid_redemption';

	/**
	 * Marca de «el canje se devolvió porque el pedido impago fue a la papelera» (D-27): es lo que
	 * autoriza a re-cobrarlo al sacarlo de la papelera. Estado persistente (meta de pedido).
	 */
	public const TRASHED_META = '_acrwd_redemption_trashed';

	/** Piso del plazo de liberación, en minutos (DS-04). */
	private const RELEASE_MIN_MINUTES = 60;

	private RefundMeasure $measure;

	/**
	 * `$measure` es opcional por los tests que construyen el hook con un solo argumento; el
	 * contenedor la pasa siempre.
	 */
	public function __construct(
		private readonly RedemptionService $redemption,
		?RefundMeasure $measure = null,
	) {
		$this->measure = $measure ?? new RefundMeasure( $redemption->settings_repository() );
	}

	/**
	 * A quién se le devuelven (o se le vuelven a cobrar) los puntos del canje de un pedido: a
	 * quien los gastó, según el ledger; el cliente actual del pedido sólo si no hay débito escrito
	 * (wp-auditor/A-12, mitad del canje: el admin puede reasignar el pedido después del pago).
	 */
	private function redeemer( WC_Order $order ): int {
		$who = $this->redemption->redeemer_for_order( $order->get_id() );
		return $who > 0 ? $who : (int) $order->get_customer_id();
	}

	public function register(): void {
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'apply_cart_fee' ) );
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', array( $this, 'untax_redemption_fee' ), 10, 2 );
		// La otra mitad del mismo defecto (wp-auditor/A-17): el pedido. Ver `untax_order_fee()`.
		add_action( 'woocommerce_checkout_create_order_fee_item', array( $this, 'mark_order_fee' ), 10, 2 );
		add_action( 'woocommerce_order_item_fee_after_calculate_taxes', array( $this, 'untax_order_fee' ), 10, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_classic_checkout' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_blocks_checkout' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_refund_redemption' ), 10, 4 );
		add_action( 'woocommerce_order_partially_refunded', array( $this, 'on_partially_refunded' ), 10, 2 );
		add_action( self::RELEASE_HOOK, array( $this, 'release_unpaid_redemption' ), 10, 1 );
		add_action( 'woocommerce_refund_deleted', array( $this, 'on_refund_deleted' ), 10, 2 );
		// dinero/D-27 ≡ wp-auditor/A-44 (DS-06): papelera, borrado y restauración de un pedido.
		add_action( 'woocommerce_before_trash_order', array( $this, 'on_trash_or_delete' ), 10, 2 );
		add_action( 'woocommerce_before_delete_order', array( $this, 'on_trash_or_delete' ), 10, 2 );
		// Restaurar: con HPOS WooCommerce dispara `woocommerce_untrash_order` ANTES de restaurar
		// (medido: `wc_get_order()` da false ahí) y después la transición trash → estado previo,
		// que atiende `maybe_refund_redemption()`; con posts, `untrashed_post` llega ya restaurado.
		add_action( 'untrashed_post', array( $this, 'on_untrash' ), 10, 1 );
	}

	public function set_session_points( int $points ): void {
		$session = WC()->session;
		if ( null !== $session ) {
			$session->set( self::SESSION_KEY, max( 0, $points ) );
		}
	}

	public function clear_session(): void {
		$session = WC()->session;
		if ( null !== $session ) {
			$session->__unset( self::SESSION_KEY );
		}
	}

	public function session_points(): int {
		$session = WC()->session;
		if ( null === $session ) {
			return 0;
		}
		return (int) $session->get( self::SESSION_KEY, 0 );
	}

	public function apply_cart_fee( WC_Cart $cart ): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		// En modo cupón el descuento lo pone `RedemptionCoupon`; acá no se agrega nada.
		if ( $this->redemption->settings_repository()->get()->redeems_as_coupon() ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}
		$points = $this->session_points();
		if ( $points <= 0 ) {
			return;
		}

		$quote = $this->redemption->quote_cart( $user_id, $points, $cart );
		if ( ! $quote->valid ) {
			return;
		}

		// Registered through the fees API (not the legacy add_fee) so the fee carries a
		// stable, locale-independent id we can match in untax_redemption_fee(). The legacy
		// WC_Cart::add_fee() derives the id from sanitize_title() of the translated name.
		$cart->fees_api()->add_fee(
			array(
				'id'      => self::FEE_ID,
				'name'    => $this->redemption_label(),
				'amount'  => -$quote->amount,
				'taxable' => false,
			)
		);
	}

	/**
	 * El nombre del fee de canje con la etiqueta propia de los puntos (tienda/T-17, parte W1): una
	 * tienda que los llama «estrellas» veía «Points redemption» en el carrito, el pedido y la boleta.
	 *
	 * Pasa por `acrwd_text` con la clave `redemption_fee_name`: el filtro de textos del contrato de
	 * W3 (§2.3), cuyas claves registra y documenta W4.
	 *
	 * `acrwd_text` es API pública desde 1.4.0 (catálogo del Help y readme).
	 */
	public function redemption_label(): string {
		$label = $this->redemption->settings_repository()->get()->plural_label();
		$label = '' !== trim( $label ) ? $label : __( 'points', 'australcode-points-rewards' );
		/* translators: %s: the store's plural label for points, capitalised (e.g. "Points"). */
		$texto = sprintf( __( '%s redemption', 'australcode-points-rewards' ), ucfirst( $label ) );
		return (string) apply_filters( 'acrwd_text', $texto, 'redemption_fee_name', array( 'points_label' => $label ) );
	}

	/**
	 * Forces zero tax on the redemption fee.
	 *
	 * WooCommerce splits tax proportionally across all taxable items for ANY negative
	 * fee, ignoring the fee's `taxable` flag (WC_Cart_Totals::get_fees_from_cart() only
	 * honours that flag for positive fees). In a tax-inclusive store that turns a $N
	 * redemption into an $N×(1+tax) discount. We zero the tax on our own fee (matched by
	 * id) so the discount is the exact points value: the points settle part of the
	 * tax-inclusive total like a payment, without reducing the products' taxable base —
	 * which is also the correct fiscal treatment for loyalty redemption. Other plugins'
	 * fees are left untouched.
	 *
	 * @param array<int|string,float> $taxes Tax amounts WooCommerce computed for this fee, keyed by tax rate id.
	 * @param object                  $fee   Normalised fee line; `$fee->object` is the WC_Cart_Fee.
	 * @return array<int|string,float>
	 */
	public function untax_redemption_fee( array $taxes, object $fee ): array {
		if ( isset( $fee->object->id ) && self::FEE_ID === $fee->object->id ) {
			return array();
		}
		return $taxes;
	}

	/**
	 * Marca el fee de canje al copiarlo del carrito al pedido (checkout clásico y Store API
	 * pasan los dos por `WC_Checkout::create_order_fee_lines()`, que dispara esta acción con la
	 * clave del fee en el carrito, que es su id).
	 *
	 * @param WC_Order_Item_Fee $item    La línea de fee que se va a guardar.
	 * @param int|string        $fee_key La clave del fee en el carrito.
	 */
	public function mark_order_fee( WC_Order_Item_Fee $item, $fee_key ): void {
		if ( self::FEE_ID === (string) $fee_key ) {
			$item->add_meta_data( self::FEE_ITEM_META, '1', true );
		}
	}

	/**
	 * Deja sin IVA el fee de canje del PEDIDO cada vez que WooCommerce le recalcula impuestos.
	 *
	 * 🔴 QUÉ DEFECTO CIERRA (wp-auditor/A-17, P0). `untax_redemption_fee()` lo resolvía sólo en
	 * el carrito. La Store API copia el fee al pedido y enseguida llama `calculate_totals()`, y
	 * `WC_Order_Item_Fee::calculate_taxes()` reparte IVA proporcional a TODO fee negativo e ignora
	 * su `taxable`. Medido con 10.000 + IVA y un canje de 5.000: el checkout mostraba 6.900 y la
	 * pasarela cobraba 5.950 — el 19 % del canje de menos, y el IVA declarado del pedido también
	 * bajaba. Lo mismo en cualquier pedido al que el comerciante le aprieta «Recalcular».
	 *
	 * Corre en `woocommerce_order_item_fee_after_calculate_taxes`, que WooCommerce dispara sólo
	 * para fees negativos, después de asignar los impuestos: se pisan con «sin impuesto».
	 */
	public function untax_order_fee( WC_Order_Item_Fee $item ): void {
		if ( self::is_redemption_fee( $item ) ) {
			$item->set_taxes( array( 'total' => array() ) );
		}
	}

	/**
	 * Si una línea de fee del pedido es el canje de este plugin.
	 *
	 * La marca es lo autoritativo. El respaldo es para los pedidos anteriores al fix, que no la
	 * llevan: un fee negativo con el nombre del canje (en el idioma de hoy o en inglés) en un
	 * pedido que registró puntos canjeados.
	 *
	 * Pública: `RefundMeasure` la usa para saber cuánto se pagó con puntos (D-02).
	 *
	 * @param WC_Order_Item_Fee $item  La línea de fee.
	 * @param WC_Order|null     $order Su pedido, si quien llama ya lo tiene.
	 */
	public static function is_redemption_fee( WC_Order_Item_Fee $item, ?WC_Order $order = null ): bool {
		if ( '1' === (string) $item->get_meta( self::FEE_ITEM_META ) ) {
			return true;
		}
		if ( (float) $item->get_total() >= 0 ) {
			return false;
		}
		$order ??= $item->get_order();
		if ( ! $order instanceof WC_Order || (int) $order->get_meta( self::ORDER_META ) <= 0 ) {
			return false;
		}
		// Los nombres que tuvo el fee: el literal de siempre y su traducción de hoy. Con la etiqueta
		// propia (T-17) el nombre varía, pero esos pedidos ya llevan la marca.
		$nombre = $item->get_name();
		return 'Points redemption' === $nombre || __( 'Points redemption', 'australcode-points-rewards' ) === $nombre;
	}

	/**
	 * @param array<string,mixed> $posted_data
	 */
	public function on_classic_checkout( int $order_id, array $posted_data, WC_Order $order ): void {
		unset( $order_id, $posted_data );
		// dinero/D-12: el doble envío del mismo pedido debita una vez (lock + metas releídas).
		OrderLock::run( $order, fn ( WC_Order $o ) => $this->process_order_redemption( $o ) );
	}

	public function on_blocks_checkout( WC_Order $order ): void {
		OrderLock::run( $order, fn ( WC_Order $o ) => $this->process_order_redemption( $o ) );
	}

	private function process_order_redemption( WC_Order $order ): void {
		$user_id = $order->get_customer_id();
		if ( $user_id <= 0 ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::ORDER_META ) ) {
			return;
		}

		$points = $this->session_points();
		if ( $points <= 0 ) {
			return;
		}

		// 🔴 wp-auditor/A-30 ≡ dinero/D-12 (b). El pedido puede traer el descuento del canje y el
		// saldo ya no alcanzar: otro checkout concurrente del mismo cliente, o un gasto en otra
		// superficie entre el carrito y el pago. Antes esto salía en silencio (quote inválido) o
		// debitaba incondicional y dejaba el saldo negativo. Ahora el débito es condicional, y si
		// falla con el descuento ya en el pedido se ABORTA el checkout (DS-18): nunca se cobra
		// más de lo que el comprador vio, y nunca queda saldo negativo por carrera.
		$limits = $this->redemption->order_limits( $order );
		$quote  = $this->redemption->quote( $user_id, $points, $limits['base'], $limits['ceiling'] );
		$debit  = $quote->valid ? $this->points_to_debit( $order, $quote ) : 0;
		if ( $debit <= 0 || ! $this->redemption->redeem( $user_id, $debit, $order->get_id() ) ) {
			$this->clear_session();
			if ( RefundMeasure::redemption_paid( $order ) > 0.0 ) {
				$this->strip_redemption_fee( $order );
				$this->abort_checkout();
			}
			return;
		}
		$order->update_meta_data( self::ORDER_META, (string) $debit );
		$order->save();
		$this->clear_session();

		// 🔴 wp-auditor/A-24 ≡ dinero/D-18. El débito es PROVISIONAL (DS-04, ADR-022): se agenda su
		// liberación para cuando WooCommerce da por abandonado un pedido impago
		// (`woocommerce_hold_stock_minutes`, con piso de 60). Sin esto, un pedido que la pasarela
		// dejaba `pending` retenía los puntos para siempre —`wc_cancel_unpaid_orders()` no corre si
		// la tienda no gestiona stock— y el reintento creaba un pedido nuevo SIN descuento.
		// PARCHE rotulado: el arreglo de raíz es separar reserva y débito en el ledger (1.5).
		$minutos = max( self::RELEASE_MIN_MINUTES, (int) get_option( 'woocommerce_hold_stock_minutes', self::RELEASE_MIN_MINUTES ) );
		wp_schedule_single_event( time() + $minutos * MINUTE_IN_SECONDS, self::RELEASE_HOOK, array( $order->get_id() ) );
	}

	/**
	 * Cuántos puntos se debitan por el canje de un pedido.
	 *
	 * Con fee, los del quote (el fee se armó con ese mismo quote). Con cupón, los que valen el
	 * descuento que WooCommerce DE VERDAD aplicó: si recortó el cupón (otro cupón se comió parte de
	 * las líneas, un producto en oferta quedó afuera), se cobra sólo lo que llegó. Nunca más que el
	 * quote. Sin cupón en el pedido, 0: no hubo descuento que cobrar.
	 *
	 * 🔴 wp-auditor/A-01 (1.6.0). Si el re-cotizado ya NO cubre el descuento que el pedido trae, 0: el
	 * checkout se aborta. `quote()` recorta al saldo vigente, así que con 8.000 de saldo y dos sesiones
	 * que aplican 5.000 cada una, el pedido B se quedaba con el fee de −5.000 y se le debitaban 3.000.
	 * La tolerancia es una unidad mínima de la moneda: el cupón reparte el descuento por línea e IVA y
	 * la suma puede pasarse un centavo de lo cotizado (por eso el `min()` de abajo).
	 */
	private function points_to_debit( WC_Order $order, RedemptionQuote $quote ): int {
		$settings = $this->redemption->settings_repository()->get();
		$quoted   = $quote->points;
		if ( $quote->amount + 10 ** -RedemptionBase::store_decimals() < RefundMeasure::redemption_paid( $order ) ) {
			return 0;
		}
		if ( ! $settings->redeems_as_coupon() ) {
			return $quoted;
		}
		$applied = RedemptionCoupon::amount_on_order( $order );
		if ( $applied <= 0.0 ) {
			return 0;
		}
		return min( $quoted, (int) round( $applied * $settings->redemption_rate ) );
	}

	/**
	 * Vuelve a agendar la liberación del canje de los pedidos impagos que siguen debitados y sin
	 * liberar (e2e-ciclo/N-03). La desactivación desagenda todos los eventos del plugin (C-13), así que
	 * sin esto un pedido que quedó `pending` mientras el plugin estaba apagado retenía sus puntos para
	 * siempre. Lo llama el Activator; es idempotente (no duplica un evento que ya está).
	 *
	 * @return int Cuántas liberaciones agendó.
	 */
	public static function reschedule_pending_releases(): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$minutos = max( self::RELEASE_MIN_MINUTES, (int) get_option( 'woocommerce_hold_stock_minutes', self::RELEASE_MIN_MINUTES ) );
		$n       = 0;
		for ( $page = 1; $page <= 50; $page++ ) {
			$pedidos = wc_get_orders(
				array(
					'status'       => array( 'pending', 'failed' ),
					'limit'        => 100,
					'page'         => $page,
					// `meta_key`/`meta_compare` y no `meta_query`: el datastore CPT (HPOS apagado) no soporta
					// `meta_query` en wc_get_orders (medido: _doing_it_wrong desde WC 9.2). La marca de
					// revertido se filtra abajo, en PHP.
					'meta_key'     => self::ORDER_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_compare' => 'EXISTS',
				)
			);
			if ( ! is_array( $pedidos ) || array() === $pedidos ) {
				break;
			}
			foreach ( $pedidos as $order ) {
				if ( ! $order instanceof WC_Order || '' !== (string) $order->get_meta( self::REVERT_META ) ) {
					continue;
				}
				$id = $order->get_id();
				if ( false !== wp_next_scheduled( self::RELEASE_HOOK, array( $id ) ) ) {
					continue;
				}
				$creado = null !== $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
				$cuando = max( time() + MINUTE_IN_SECONDS, $creado + $minutos * MINUTE_IN_SECONDS );
				wp_schedule_single_event( $cuando, self::RELEASE_HOOK, array( $id ) );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Un pedido NO PAGADO que va a la papelera o se borra devuelve su canje, como al cancelarlo
	 * (dinero/D-27 ≡ wp-auditor/A-44, DS-06). Idempotente por `REVERT_META`.
	 *
	 * Un pedido pagado no se toca: borrar un registro no es un reembolso, y hay tiendas que limpian
	 * pedidos viejos. Para revertir un pedido pagado, primero se cancela o se reembolsa.
	 *
	 * @param int|string $order_id El pedido.
	 * @param mixed      $order    El pedido (WooCommerce lo pasa en las dos acciones).
	 */
	public function on_trash_or_delete( int|string $order_id, $order = null ): void {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( (int) $order_id );
		}
		if ( ! $order instanceof WC_Order || ! in_array( $order->get_status(), array( 'pending', 'failed', 'on-hold' ), true ) ) {
			return;
		}
		OrderLock::run(
			$order,
			function ( WC_Order $o ): void {
				if ( '' !== (string) $o->get_meta( self::REVERT_META ) || (int) $o->get_meta( self::ORDER_META ) <= 0 ) {
					return;
				}
				$this->handle_status( 'cancelled', $o );
				$o->update_meta_data( self::TRASHED_META, '1' );
				$o->save();
			}
		);
	}

	/**
	 * Sacar de la papelera un pedido cuyo canje se devolvió al tirarlo lo vuelve a cobrar (DS-06).
	 *
	 * Sólo si la devolución la hizo la papelera (`TRASHED_META`): un pedido que ya estaba cancelado
	 * antes de tirarlo sigue cancelado al volver, y no se le cobra nada.
	 *
	 * @param int|string $order_id El pedido (o el post, en `untrashed_post`).
	 */
	public function on_untrash( int|string $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		OrderLock::run( $order, fn ( WC_Order $o ) => $this->restore_from_trash( $o ) );
	}

	private function restore_from_trash( WC_Order $order ): void {
		if ( '1' !== (string) $order->get_meta( self::TRASHED_META ) ) {
			return;
		}
		$order->delete_meta_data( self::TRASHED_META );
		$this->maybe_recharge_redemption( $order );
	}

	/**
	 * Saca el descuento del canje de un pedido cuyo débito no se pudo hacer, y recalcula su total.
	 *
	 * Medido en el E2E con dos checkouts de verdad (F-wp-auditor-A-30): abortar no alcanzaba. El
	 * pedido que perdió la carrera quedaba `pending` con el fee, y desde «Pagar» se podía pagar con
	 * el descuento y sin puntos.
	 */
	private function strip_redemption_fee( WC_Order $order ): void {
		$quitado = RedemptionCoupon::strip_from_order( $order );
		foreach ( $order->get_fees() as $item_id => $fee ) {
			if ( $fee instanceof WC_Order_Item_Fee && self::is_redemption_fee( $fee, $order ) ) {
				$order->remove_item( $item_id );
				$quitado = true;
			}
		}
		if ( $quitado ) {
			$order->calculate_totals();
			$order->save();
		}
	}

	/**
	 * Corta el checkout con un aviso que el comprador entiende: la Store API responde con su
	 * error (`RouteException`) y el checkout clásico lo muestra como aviso (WC atrapa la excepción
	 * en `process_checkout()` antes del pago).
	 *
	 * @throws \Exception Siempre.
	 */
	private function abort_checkout(): void {
		$mensaje = __( 'Your points balance changed while you were checking out, so the points discount could not be applied. Please review your cart and try again.', 'australcode-points-rewards' );
		if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) && doing_action( 'woocommerce_store_api_checkout_order_processed' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'acrwd_redemption_unavailable', esc_html( $mensaje ), 409 );
		}
		throw new \Exception( esc_html( $mensaje ) );
	}

	/**
	 * Devuelve el canje de un pedido que sigue sin pagarse cuando vence su plazo (A-24).
	 *
	 * Idempotente por `REVERT_META`, la misma marca que la cancelación: si después el pedido se
	 * paga, `maybe_recharge_redemption()` vuelve a cobrar desde el ledger, una vez. Un pedido
	 * pagado, en espera (`on-hold`, transferencia) o ya revertido no se toca.
	 *
	 * @param int|string $order_id El id que WP-Cron trae en los argumentos del evento.
	 */
	public function release_unpaid_redemption( int|string $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		OrderLock::run( $order, fn ( WC_Order $o ) => $this->release_if_unpaid( $o ) );
	}

	private function release_if_unpaid( WC_Order $order ): void {
		if ( ! $order->needs_payment() ) {
			return;
		}
		$user_id = $this->redeemer( $order );
		$points  = (int) $order->get_meta( self::ORDER_META );
		if ( $user_id <= 0 || $points <= 0 || '' !== (string) $order->get_meta( self::REVERT_META ) ) {
			return;
		}

		$owed = $this->redemption->pending_redemption_refund( $order->get_id(), $points, 0.0 );
		if ( $owed > 0 ) {
			$this->redemption->refund_redemption( $user_id, $owed, $order->get_id(), LedgerReason::REDEMPTION_RELEASED );
		}
		$order->update_meta_data( self::REVERT_META, current_time( 'mysql', true ) );
		$order->save();
	}

	public function maybe_refund_redemption( int $order_id, string $status_from, string $status_to, WC_Order $order ): void {
		unset( $order_id );
		if ( 'trash' === $status_from ) {
			OrderLock::run( $order, fn ( WC_Order $o ) => $this->restore_from_trash( $o ) );
		}
		OrderLock::run( $order, fn ( WC_Order $o ) => $this->handle_status( $status_to, $o ) );
	}

	private function handle_status( string $status_to, WC_Order $order ): void {
		// 🔴 EL PEDIDO PUEDE VOLVER. Un `failed` devuelve los puntos; si después el pago
		// prospera —el link «Pagar», un reintento de tarjeta, un webhook tardío— el pedido
		// queda pagado, CONSERVA el descuento del canje en sus totales, y el cliente se
		// queda además con los puntos. No es un borde: es el camino normal de un reintento.
		if ( function_exists( 'wc_get_is_paid_statuses' ) && in_array( $status_to, wc_get_is_paid_statuses(), true ) ) {
			$this->maybe_recharge_redemption( $order );
			return;
		}

		if ( ! in_array( $status_to, array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			return;
		}

		$user_id = $this->redeemer( $order );
		if ( $user_id <= 0 ) {
			return;
		}

		$points = (int) $order->get_meta( self::ORDER_META );
		if ( $points <= 0 ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::REVERT_META ) ) {
			return;
		}

		// Whatever earlier partial refunds already returned is netted off, so a
		// partial-then-full sequence gives the redemption back exactly once.
		//
		// Cancelar o fallar devuelve TODO (el pedido no ocurrió). «Reembolsado» NO: WooCommerce
		// lo pone en cuanto la PLATA está devuelta, y con canje eso pasa reembolsando un solo
		// producto (D-02). Ahí se devuelve lo que la plata no cubrió, por la medida de líneas.
		$kept = 'refunded' === $status_to ? 1.0 - $this->measure->redemption_return_share( $order ) : 0.0;
		$owed = $this->redemption->pending_redemption_refund( $order->get_id(), $points, $kept );
		if ( $owed > 0 ) {
			$this->redemption->refund_redemption( $user_id, $owed, $order->get_id() );
		}
		$order->update_meta_data( self::REVERT_META, current_time( 'mysql', true ) );
		$order->save();
	}

	/**
	 * Vuelve a cobrar el canje de un pedido que se había revertido y volvió a estar pagado.
	 *
	 * El monto NO se recuerda en una meta: lo deriva `recharge_redemption()` de las propias
	 * entradas de devolución del pedido. Una meta con el monto sería una segunda fuente de
	 * verdad y divergiría el día que una devolución parcial se meta en el medio.
	 *
	 * Al limpiar `REVERT_META` el pedido queda otra vez sujeto a reversión, así que un
	 * segundo ciclo failed → pagado → failed funciona igual que el primero.
	 */
	private function maybe_recharge_redemption( WC_Order $order ): void {
		if ( '' === (string) $order->get_meta( self::REVERT_META ) ) {
			return; // nunca se revirtió: no hay nada que volver a cobrar.
		}
		$user_id = $this->redeemer( $order );
		if ( $user_id <= 0 ) {
			return;
		}
		if ( (int) $order->get_meta( self::ORDER_META ) <= 0 ) {
			return;
		}

		$redeemed   = (int) $order->get_meta( self::ORDER_META );
		$still_owed = (int) round( $redeemed * $this->measure->redemption_return_share( $order ) );
		$this->redemption->recharge_redemption( $user_id, $order->get_id(), $still_owed );
		$order->delete_meta_data( self::REVERT_META );
		$order->save();
	}

	/**
	 * Gives back the share of the points spent on an order that the refunded money did not
	 * cover — the mirror of the earning claw-back in OrderEarningHook. Without it a partial refund was asymmetric: the customer
	 * lost their earned points pro-rata but got none of the spent ones back until
	 * someone refunded the order in full.
	 *
	 * @param int $order_id  Order being refunded.
	 * @param int $refund_id The refund just created (unused — the cumulative
	 *                       refunded amount on the order drives the maths).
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
	 * Borrar un reembolso: lo que devolvió de canje se vuelve a cobrar (D-20, DS-05). El espejo de
	 * `OrderEarningHook::on_refund_deleted()`, con la misma fórmula acumulada y delta negativo.
	 *
	 * @param int $refund_id El reembolso borrado.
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

	private function reconcile_partial_refund( WC_Order $order, bool $may_unreturn = false ): void {
		$user_id = $this->redeemer( $order );
		if ( $user_id <= 0 ) {
			return;
		}

		$points = (int) $order->get_meta( self::ORDER_META );
		if ( $points <= 0 ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::REVERT_META ) ) {
			return;
		}

		// Por la MERCADERÍA reembolsada, no por la plata (D-02/D-16, ADR-021): se devuelve en
		// puntos lo que la plata reembolsada no cubrió, y el envío no cuenta.
		$kept = 1.0 - $this->measure->redemption_return_share( $order );

		$delta = $this->redemption->redemption_refund_delta( $order->get_id(), $points, $kept );
		if ( $delta > 0 ) {
			$this->redemption->refund_redemption( $user_id, $delta, $order->get_id() );
		} elseif ( $may_unreturn && $delta < 0 ) {
			$this->redemption->unreturn_redemption( $user_id, -$delta, $order->get_id() );
		}
	}
}

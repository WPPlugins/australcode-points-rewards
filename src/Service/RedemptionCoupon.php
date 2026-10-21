<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service;

use Australcode\Rewards\Domain\Settings\Settings;
use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Hooks\RedemptionCartHook;
use WC_Cart;
use WC_Coupon;
use WC_Order;
use WC_Order_Item_Coupon;

defined( 'ABSPATH' ) || exit;

/**
 * El canje como CUPÓN (`redemption_mode = coupon`) y la política con los demás cupones.
 *
 * POR QUÉ HAY DOS MODOS. El fee negativo (el default) trata los puntos como un medio de pago: el
 * descuento no toca la base imponible y no depende de cupones. Pero muchas tiendas tienen
 * integraciones que sólo entienden cupones —facturación electrónica que reparte un descuento de
 * nivel pedido sobre todas las líneas (despacho incluido), barras de «ahorraste», umbrales de envío
 * gratis medidos sobre las líneas— y vienen de plugins que canjeaban así. En modo cupón el canje es
 * un cupón `fixed_cart` VIRTUAL (no se crea ningún post): WooCommerce lo reparte en las líneas de
 * producto, y todo lo que lee cupones lo ve como siempre.
 *
 * LO QUE NO CAMBIA. Los puntos elegidos siguen en la sesión (`RedemptionCartHook`), el débito sigue
 * al crear el pedido con las mismas guardas, y las devoluciones siguen por el ledger. Lo único que
 * cambia es cómo llega el descuento al carrito, y que el débito se mide sobre el descuento que
 * WooCommerce DE VERDAD aplicó (`amount_on_order()`), no sobre lo cotizado: así un recorte de
 * WooCommerce nunca cobra puntos por un descuento que no llegó.
 *
 * LA POLÍTICA (`redemption_coupon_policy`, vale para los dos modos). `combine`: conviven.
 * `exclusive`: canjear quita los demás cupones (con aviso), y con canje activo no se acepta otro.
 */
final class RedemptionCoupon {

	/**
	 * La marca del cupón de canje en el PEDIDO (itemmeta): lo reconoce aunque después cambie la
	 * etiqueta de los puntos (y con ella el código). Estado persistente: el Uninstaller la borra.
	 */
	public const ITEM_META = '_acrwd_redemption_coupon';

	/** El código por defecto cuando la etiqueta no da un slug. */
	private const FALLBACK_CODE = 'points-redemption';

	/**
	 * El monto del canje del último cálculo del carrito, con los puntos de sesión con que se cotizó:
	 * `sync_cart()` lo recalcula al empezar cada `calculate_totals()`, y `coupon_data()` —que
	 * WooCommerce dispara en cada `new WC_Coupon`— lo lee en vez de volver a cotizar.
	 *
	 * @var array{points:int,amount:float}|null
	 */
	private ?array $memo = null;

	/**
	 * El código por etiqueta, para no re-sanear ni re-filtrar en cada filtro de cupón.
	 *
	 * @var array<string,string>
	 */
	private static array $codes = array();

	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly RedemptionService $redemption,
		private readonly RedemptionCartHook $cart_hook,
	) {
	}

	public function register(): void {
		add_filter( 'woocommerce_get_shop_coupon_data', array( $this, 'coupon_data' ), 10, 2 );
		add_filter( 'woocommerce_cart_totals_coupon_label', array( $this, 'coupon_label' ), 10, 2 );
		add_filter( 'woocommerce_coupon_get_items_to_apply', array( $this, 'eligible_items' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid', array( $this, 'enforce_policy' ), 10, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'sync_cart' ), 5 );
		add_action( 'woocommerce_removed_coupon', array( $this, 'on_removed_coupon' ) );
		add_action( 'woocommerce_checkout_create_order_coupon_item', array( $this, 'mark_order_coupon' ), 10, 2 );
	}

	/**
	 * El código del cupón de canje: el slug de la etiqueta plural de los puntos («Tigo Puntos» →
	 * `tigo-puntos`), para que lo que muestren el pedido, la boleta o un tema que imprime el código
	 * diga algo legible. Filtrable con `acrwd_redemption_coupon_code`.
	 */
	public static function code( Settings $settings ): string {
		if ( isset( self::$codes[ $settings->points_label_plural ] ) ) {
			return self::$codes[ $settings->points_label_plural ];
		}
		$slug = function_exists( 'sanitize_title' ) ? sanitize_title( $settings->points_label_plural ) : '';
		$code = '' !== $slug ? $slug : self::FALLBACK_CODE;
		/**
		 * El código del cupón virtual del canje (modo cupón).
		 *
		 * @hook acrwd_redemption_coupon_code filter ( string $code )
		 *
		 * @param string $code El código derivado de la etiqueta de los puntos.
		 */
		$code = (string) apply_filters( 'acrwd_redemption_coupon_code', $code );
		$code = function_exists( 'wc_format_coupon_code' ) ? wc_format_coupon_code( $code ) : strtolower( $code );
		// Sólo se recuerda si el filtro no depende del momento: los tests lo cambian entre casos.
		if ( ! has_filter( 'acrwd_redemption_coupon_code' ) ) {
			self::$codes[ $settings->points_label_plural ] = $code;
		}
		return $code;
	}

	private function own_code(): string {
		return self::code( $this->settings->get() );
	}

	/**
	 * Los datos del cupón virtual, sólo con canje activo en modo cupón. En cualquier otro caso
	 * `false` (no existe), así nadie lo aplica tipeándolo y un pedido viejo se recalcula con lo que
	 * guardó.
	 *
	 * @param mixed      $data Lo que traiga el filtro (false si nadie lo resolvió).
	 * @param mixed      $code El código pedido.
	 * @return mixed
	 */
	public function coupon_data( $data, $code ) {
		if ( ! is_string( $code ) || wc_format_coupon_code( $code ) !== $this->own_code() ) {
			return $data;
		}
		$amount = $this->cart_amount();
		if ( $amount <= 0.0 ) {
			return $data;
		}
		return array(
			'discount_type'  => 'fixed_cart',
			'amount'         => $amount,
			'individual_use' => false,
			'virtual'        => true,
		);
	}

	/**
	 * Con «no canjear sobre ofertas», el cupón de canje se reparte sólo en las líneas sin oferta.
	 *
	 * No va por `exclude_sale_items` del cupón a propósito: en un cupón de carrito, WooCommerce lo
	 * invalida ENTERO si hay una sola línea en oferta (`WC_Discounts::validate_coupon_sale_items`,
	 * medido en 11.1). Sacar esas líneas de las que reciben el descuento deja el resto canjeable.
	 *
	 * @param mixed $items  Las líneas a las que WooCommerce aplicaría el cupón.
	 * @param mixed $coupon El cupón.
	 * @return mixed
	 */
	public function eligible_items( $items, $coupon ) {
		if ( ! is_array( $items ) || ! $coupon instanceof WC_Coupon || $coupon->get_code() !== $this->own_code() || ! $this->settings->get()->redemption_exclude_sale ) {
			return $items;
		}
		$settings = $this->settings->get();
		return array_values(
			array_filter(
				$items,
				static fn ( $item ): bool => ! ( is_object( $item ) && isset( $item->product ) && $item->product instanceof \WC_Product && ! RedemptionBase::eligible( $item->product, $settings ) )
			)
		);
	}

	/**
	 * Lo que vale el canje del carrito actual, o 0 si no hay canje que aplicar como cupón.
	 */
	private function cart_amount( bool $fresh = false ): float {
		$settings = $this->settings->get();
		if ( ! $settings->redeems_as_coupon() || ! function_exists( 'WC' ) || null === WC()->cart || null === WC()->session ) {
			return 0.0;
		}
		$user_id = get_current_user_id();
		$points  = $this->cart_hook->session_points();
		if ( $user_id <= 0 || $points <= 0 ) {
			return 0.0;
		}
		if ( ! $fresh && null !== $this->memo && $this->memo['points'] === $points ) {
			return $this->memo['amount'];
		}
		$quote      = $this->redemption->quote_cart( $user_id, $points, WC()->cart );
		$this->memo = array(
			'points' => $points,
			'amount' => $quote->valid ? $quote->amount : 0.0,
		);
		return $this->memo['amount'];
	}

	/**
	 * La etiqueta del cupón de canje en los totales: el mismo nombre que el fee («Canje de puntos»).
	 *
	 * @param mixed $label  La etiqueta de WooCommerce.
	 * @param mixed $coupon El cupón.
	 * @return mixed
	 */
	public function coupon_label( $label, $coupon ) {
		if ( $coupon instanceof WC_Coupon && $coupon->get_code() === $this->own_code() ) {
			return $this->cart_hook->redemption_label();
		}
		return $label;
	}

	/**
	 * Con canje activo y política exclusiva, ningún otro cupón es válido. El mensaje lo muestra
	 * WooCommerce como el error del cupón.
	 *
	 * @param mixed $valid  Lo que decidió WooCommerce.
	 * @param mixed $coupon El cupón.
	 * @return mixed
	 * @throws \Exception Cuando el cupón no se puede combinar con el canje.
	 */
	public function enforce_policy( $valid, $coupon ) {
		if ( ! $valid || ! $coupon instanceof WC_Coupon || $coupon->get_code() === $this->own_code() ) {
			return $valid;
		}
		if ( $this->settings->get()->redemption_excludes_coupons() && $this->cart_hook->session_points() > 0 ) {
			throw new \Exception( esc_html( $this->conflict_message() ) );
		}
		return $valid;
	}

	/**
	 * Deja el carrito de acuerdo con la sesión antes de cada cálculo: el cupón propio está si y
	 * sólo si hay canje en modo cupón, y con política exclusiva los demás cupones salen.
	 *
	 * Corre en `woocommerce_before_calculate_totals`, que cubre todos los caminos que cambian la
	 * sesión (el formulario, el REST, el carrito de Bloques) sin que cada uno lo repita.
	 */
	public function sync_cart( WC_Cart $cart ): void {
		if ( null === WC()->session ) {
			return;
		}
		$settings = $this->settings->get();
		$own      = $this->own_code();

		if ( $settings->redemption_excludes_coupons() && get_current_user_id() > 0 && $this->cart_hook->session_points() > 0 ) {
			foreach ( array_diff( $cart->get_applied_coupons(), array( $own ) ) as $code ) {
				// Por `remove_coupon()` y no a mano: dispara `woocommerce_removed_coupon` para quien
				// lleve estado atado a ese cupón.
				$cart->remove_coupon( $code );
				wc_add_notice(
					sprintf(
						/* translators: 1: coupon code, 2: points label (plural). */
						__( 'The coupon "%1$s" was removed: it cannot be combined with redeeming %2$s.', 'australcode-points-rewards' ),
						$code,
						$settings->points_label_plural
					),
					'notice'
				);
			}
		}

		$applied = $cart->get_applied_coupons();
		$wanted  = array_values( array_diff( $applied, array( $own ) ) );
		if ( $this->cart_amount( true ) > 0.0 ) {
			$wanted[] = $own;
		}
		if ( $wanted !== $applied ) {
			$cart->set_applied_coupons( $wanted );
		}
	}

	/**
	 * Lo que descontó el cupón de canje en el último cálculo del carrito, con o sin su impuesto.
	 */
	public static function amount_in_cart( WC_Cart $cart, Settings $settings, bool $with_tax ): float {
		$code   = self::code( $settings );
		$amount = (float) ( $cart->get_coupon_discount_totals()[ $code ] ?? 0 );
		return $with_tax ? $amount + (float) ( $cart->get_coupon_discount_tax_totals()[ $code ] ?? 0 ) : $amount;
	}

	/**
	 * Quitar el cupón de canje desde los totales («[Quitar]») es quitar el canje.
	 *
	 * @param mixed $code El código quitado.
	 */
	public function on_removed_coupon( $code ): void {
		if ( is_string( $code ) && wc_format_coupon_code( $code ) === $this->own_code() ) {
			$this->cart_hook->clear_session();
		}
	}

	/**
	 * Marca el cupón de canje al copiarlo al pedido.
	 *
	 * @param WC_Order_Item_Coupon $item La línea de cupón que se va a guardar.
	 * @param mixed                $code Su código.
	 */
	public function mark_order_coupon( WC_Order_Item_Coupon $item, $code ): void {
		if ( is_string( $code ) && wc_format_coupon_code( $code ) === $this->own_code() ) {
			$item->add_meta_data( self::ITEM_META, '1', true );
		}
	}

	/**
	 * Lo que de verdad descontó el cupón de canje en un pedido, en la moneda de la tienda y con el
	 * criterio de sus precios: con IVA si la tienda carga los precios con IVA (el cupón de $N baja
	 * el total $N), sin IVA si no. 0 si el pedido no lo trae.
	 */
	public static function amount_on_order( WC_Order $order, ?bool $with_tax = null ): float {
		$with_tax ??= function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax();
		$total      = 0.0;
		foreach ( self::order_items( $order ) as $item ) {
			$total += (float) $item->get_discount() + ( $with_tax ? (float) $item->get_discount_tax() : 0.0 );
		}
		return $total;
	}

	/**
	 * Las líneas de cupón de canje de un pedido (por la marca).
	 *
	 * @return array<int,WC_Order_Item_Coupon>
	 */
	public static function order_items( WC_Order $order ): array {
		$items = array();
		foreach ( $order->get_items( 'coupon' ) as $id => $item ) {
			if ( $item instanceof WC_Order_Item_Coupon && '1' === (string) $item->get_meta( self::ITEM_META ) ) {
				$items[ (int) $id ] = $item;
			}
		}
		return $items;
	}

	/** Saca el cupón de canje de un pedido (el débito falló) y recalcula. */
	public static function strip_from_order( WC_Order $order ): bool {
		$items = self::order_items( $order );
		if ( array() === $items ) {
			return false;
		}
		foreach ( $items as $item ) {
			$order->remove_coupon( $item->get_code() );
		}
		return true;
	}

	private function conflict_message(): string {
		return sprintf(
			/* translators: %s: points label (plural). */
			__( 'Coupons cannot be combined with redeeming %s. Remove the points discount to use a coupon.', 'australcode-points-rewards' ),
			$this->settings->get()->points_label_plural
		);
	}
}

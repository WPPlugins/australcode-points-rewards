<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service;

use Australcode\Rewards\Domain\Settings\Settings;
use WC_Cart;
use WC_Order;
use WC_Order_Item_Coupon;
use WC_Order_Item_Product;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Sobre qué monto se calcula el tope del canje, y cuál es el techo duro que no se puede pasar.
 *
 * Una sola fuente para el carrito y el pedido, para el fee y para el cupón: el tope que ve el
 * cliente, el que aplica el carrito y el que se debita tienen que ser el mismo. Hasta 1.4.0 vivía
 * en `RedemptionCartHook::base_canjeable_carrito()`; su historia: el tope se medía PRE-cupón y
 * WooCommerce recortaba el fee en silencio (el cliente pagaba puntos por un descuento que no
 * llegaba), y mientras la base fue privada las superficies de display anunciaban otro máximo que
 * el dinero.
 *
 * LA BASE. Las líneas de producto canjeables —todas, o sólo las que no están en oferta si
 * `redemption_exclude_sale`—, con o sin impuesto según `redemption_cap_include_tax` (en modo cupón,
 * con impuesto sólo si la tienda carga los precios con impuesto: `coupon_base_with_tax()`), después
 * de los cupones AJENOS. El tope es `max_redemption_percent` de esa base.
 *
 * EL TECHO, sólo en modo fee. WooCommerce recorta un fee negativo para que el total sin impuesto de
 * las líneas no quede bajo cero (medido: con $15,97 sin IVA, un fee de −19 se recorta a −15,97).
 * Si el tope pasara ese techo, el cliente pagaría puntos por un descuento que no llega: por eso el
 * fee nunca autoriza más que `get_cart_contents_total()`. En modo cupón no hay techo que vigilar:
 * el débito sale del descuento que de verdad aplicó WooCommerce (`RedemptionCoupon`).
 *
 * Con los ajustes por defecto (fee, sin excluir ofertas, sin impuesto) base y techo son los dos
 * `get_cart_contents_total()`: exactamente lo de 1.4.0.
 */
final class RedemptionBase {

	/**
	 * @param string $own_coupon El código del cupón de canje, cuyo descuento NO reduce la base.
	 * @return array{base:float,ceiling:float|null}
	 */
	public static function for_cart( WC_Cart $cart, Settings $settings, string $own_coupon = '' ): array {
		$coupon_mode = $settings->redeems_as_coupon();
		$coupon_tax  = self::coupon_base_with_tax( $settings );
		$base        = 0.0;
		foreach ( $cart->get_cart() as $line ) {
			$product = $line['data'] ?? null;
			if ( ! $product instanceof WC_Product || ! self::eligible( $product, $settings ) ) {
				continue;
			}
			if ( $coupon_mode ) {
				// El cupón propio ya está aplicado en `line_total`: la base sale del precio, no de la
				// línea, para no medir el tope sobre lo que el propio canje ya descontó.
				$qty   = (float) ( $line['quantity'] ?? 1 );
				$base += $coupon_tax
					? (float) wc_get_price_including_tax( $product, array( 'qty' => $qty ) )
					: (float) wc_get_price_excluding_tax( $product, array( 'qty' => $qty ) );
				continue;
			}
			$base += (float) ( $line['line_total'] ?? 0 );
			if ( $settings->redemption_cap_include_tax ) {
				$base += (float) ( $line['line_tax'] ?? 0 );
			}
		}

		if ( $coupon_mode ) {
			// Lo que ya descontaron los cupones ajenos (del último cálculo) sale de la base.
			$taxes = $cart->get_coupon_discount_tax_totals();
			foreach ( $cart->get_coupon_discount_totals() as $code => $amount ) {
				if ( (string) $code === $own_coupon ) {
					continue;
				}
				$base -= (float) $amount;
				if ( $coupon_tax ) {
					$base -= (float) ( $taxes[ $code ] ?? 0 );
				}
			}
			return array(
				'base'    => max( 0.0, $base ),
				'ceiling' => null,
			);
		}

		// Las líneas guardan totales sin redondear (15,966…) y `get_cart_contents_total()` ya viene a la
		// precisión de la tienda (15,97): sin redondear la base, el tope quedaba un centavo bajo el de
		// 1.4.0 (medido en `RedencionConIvaIntegrationTest`).
		$ceiling = (float) $cart->get_cart_contents_total();
		return array(
			'base'    => max( 0.0, round( $base, self::store_decimals() ) ),
			'ceiling' => $ceiling,
		);
	}

	/**
	 * La precisión de la tienda (2 si WooCommerce no está cargado). Una sola copia para el canje, el
	 * débito y la base de earning.
	 */
	public static function store_decimals(): int {
		return function_exists( 'wc_get_price_decimals' ) ? max( 0, (int) wc_get_price_decimals() ) : 2;
	}

	/**
	 * La misma base sobre el pedido ya creado (el débito re-cotiza contra el pedido).
	 *
	 * @return array{base:float,ceiling:float|null}
	 */
	public static function for_order( WC_Order $order, Settings $settings, string $own_coupon = '' ): array {
		$coupon_mode = $settings->redeems_as_coupon();
		$coupon_tax  = self::coupon_base_with_tax( $settings );
		$base        = 0.0;
		$ceiling     = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			// El techo del fee son TODAS las líneas sin impuesto, como en el carrito.
			$ceiling += (float) $item->get_total();
			$product  = $item->get_product();
			if ( $product instanceof WC_Product && ! self::eligible( $product, $settings ) ) {
				continue;
			}
			if ( $coupon_mode ) {
				$base += (float) $item->get_subtotal() + ( $coupon_tax ? (float) $item->get_subtotal_tax() : 0.0 );
				continue;
			}
			$base += (float) $item->get_total() + ( $settings->redemption_cap_include_tax ? (float) $item->get_total_tax() : 0.0 );
		}

		if ( $coupon_mode ) {
			foreach ( $order->get_items( 'coupon' ) as $coupon ) {
				if ( $coupon instanceof WC_Order_Item_Coupon && $coupon->get_code() !== $own_coupon ) {
					$base -= (float) $coupon->get_discount() + ( $coupon_tax ? (float) $coupon->get_discount_tax() : 0.0 );
				}
			}
			return array(
				'base'    => max( 0.0, $base ),
				'ceiling' => null,
			);
		}

		// Redondeadas como las del carrito: si no, el débito re-cotiza un centavo bajo el fee que vio
		// el cliente y el ledger cobra un punto menos que el descuento.
		return array(
			'base'    => max( 0.0, round( $base, self::store_decimals() ) ),
			'ceiling' => round( $ceiling, self::store_decimals() ),
		);
	}

	/**
	 * Si la base del tope del CUPÓN va con impuesto: sólo con «tope con impuesto» Y una tienda que carga
	 * los precios con impuesto.
	 *
	 * 🔴 wp-auditor/A-03 (1.6.0). El cupón `fixed_cart` de $N se aplica sobre lo que la tienda carga: con
	 * precios SIN impuesto, sobre el neto, y el impuesto baja en proporción, así que el total baja
	 * N×(1+t). Medir el tope sobre el precio con impuesto en esa tienda dejaba pasar un descuento (1+t)
	 * veces el tope: 50 % de $119 = $59,50 de cupón, que baja el total $70,81. Como el cupón recorta
	 * neto e impuesto en la misma proporción, el % del neto ES el % con impuesto: la base es el neto. Con
	 * precios con impuesto el cupón de $N baja el total $N, y la base con impuesto es la correcta.
	 */
	private static function coupon_base_with_tax( Settings $settings ): bool {
		return $settings->redemption_cap_include_tax && function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax();
	}

	/** Si un producto entra en lo canjeable. */
	public static function eligible( WC_Product $product, Settings $settings ): bool {
		return ! ( $settings->redemption_exclude_sale && $product->is_on_sale() );
	}
}

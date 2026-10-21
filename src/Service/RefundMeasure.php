<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Hooks\RedemptionCartHook;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Order_Refund;

defined( 'ABSPATH' ) || exit;

/**
 * Qué parte de un pedido se reembolsó, medida por la MERCADERÍA y no por la plata. → ADR-021.
 *
 * 🔴 QUÉ DEFECTO CIERRA (dinero/D-02, P0, y dinero/D-16). El canje es un fee negativo a nivel
 * pedido y las líneas conservan su total. Tanto el earning como el canje medían lo reembolsado
 * como `get_total_refunded() / get_total()`, y `get_total()` YA descontó el canje: el
 * denominador era sólo la plata. Medido con 2 × $59.500, $59.500 en puntos y $59.500 en plata:
 * reembolsar UN producto con el flujo por defecto de WooCommerce (autollena $59.500 = todo lo
 * reembolsable) se leía como el 100 %, y el plugin devolvía los 5.950.000 puntos ADEMÁS de la
 * plata. El otro producto salía gratis. Y como `get_total()` incluye el envío, reembolsar sólo
 * el despacho quitaba puntos y devolvía canje (D-16).
 *
 * LA MEDIDA (DS-08 b + DS-10). Por las LÍNEAS de producto de los reembolsos:
 *
 *  · canje: se devuelve en puntos lo que la plata reembolsada NO cubrió de la mercadería
 *    reembolsada — `max(0, mercadería − plata para mercadería)`, sobre lo pagado en puntos.
 *    El cliente recupera exactamente lo que le falta, sin tocar el trato «el punto paga como
 *    un medio de pago» ni el IVA del pedido.
 *  · earning: el premio sale de lo pagado en plata por la mercadería si «sin puntos sobre
 *    puntos» está activo, o de la mercadería si no; se conserva la parte no reembolsada de esa
 *    misma base.
 *  · el envío y otros fees reembolsados quedan fuera: no son mercadería.
 *
 * RESPALDO PARA UN REEMBOLSO SIN LÍNEAS (sólo monto). No dice qué se devolvió, así que se
 * reparte en proporción al pedido BRUTO (plata + puntos). Y si TODOS los reembolsos son sólo
 * monto y cubren toda la plata —«marcar como reembolsado» a mano, que WooCommerce convierte en
 * un reembolso por el restante—, el pedido entero se dio por devuelto: se devuelve todo el canje
 * y se revierte todo el premio, como antes.
 *
 * PÚBLICA para la otra ola: el cupón de canje de un pedido reembolsado (pro/P-13, W2) usa la
 * misma medida en vez de inventar la suya.
 */
final class RefundMeasure {

	/** Tolerancia de redondeo en plata, en unidades de la moneda. */
	private const EPSILON = 0.005;

	public function __construct(
		private readonly SettingsRepository $settings,
	) {
	}

	/**
	 * Fracción [0, 1] de lo canjeado en el pedido que corresponde devolver HOY en puntos, por
	 * todos sus reembolsos acumulados. 0 si el pedido no tiene canje.
	 */
	public function redemption_return_share( WC_Order $order ): float {
		$m = $this->snapshot( $order );
		if ( $m['points'] <= 0.0 ) {
			return RedemptionCoupon::amount_on_order( $order ) > 0.0 ? $this->coupon_return_share( $m ) : 0.0;
		}
		if ( $this->fully_refunded_without_lines( $m ) ) {
			return 1.0;
		}

		$plata_para_mercaderia = max( 0.0, $m['lines_money'] - $m['lines_other'] );
		$valor                 = max( 0.0, $m['lines_goods'] - $plata_para_mercaderia );
		$bruto                 = $m['money'] + $m['points'];
		if ( $bruto > 0.0 ) {
			$valor += $m['points'] * $m['free_money'] / $bruto;
		}

		return max( 0.0, min( 1.0, $valor / $m['points'] ) );
	}

	/**
	 * La misma fracción cuando el canje fue un CUPÓN (`redemption_mode = coupon`).
	 *
	 * Ahí el descuento de los puntos ya vive DENTRO de las líneas de producto, repartido por
	 * WooCommerce en proporción a su precio, igual que la plata. Reembolsar una línea devuelve su
	 * parte de plata (lo que WooCommerce autollena) y se le debe la misma parte de los puntos: la
	 * fracción es la mercadería reembolsada sobre la mercadería del pedido, medidas las dos después
	 * del cupón. Un reembolso sólo de monto devuelve su proporción de lo pagado en plata.
	 *
	 * @param array{goods:float,money:float,points:float,lines_goods:float,lines_other:float,lines_money:float,free_money:float,has_lines:bool,refunds:int} $m
	 */
	private function coupon_return_share( array $m ): float {
		if ( $this->fully_refunded_without_lines( $m ) ) {
			return 1.0;
		}
		$share = 0.0;
		if ( $m['goods'] > self::EPSILON ) {
			$share += $m['lines_goods'] / $m['goods'];
		}
		if ( $m['money'] > self::EPSILON ) {
			$share += $m['free_money'] / $m['money'];
		}
		return max( 0.0, min( 1.0, $share ) );
	}

	/**
	 * Fracción [0, 1] del premio del pedido que el cliente CONSERVA tras sus reembolsos.
	 */
	public function earning_kept_share( WC_Order $order ): float {
		$m = $this->snapshot( $order );
		if ( $m['refunds'] <= 0 ) {
			return 1.0;
		}
		if ( $this->fully_refunded_without_lines( $m ) ) {
			return 0.0;
		}

		if ( $m['points'] > 0.0 && $this->settings->get()->earning_exclude_redeemed ) {
			// El premio salió de lo pagado en PLATA por la mercadería.
			$base = $m['goods'] - $m['points'];
			if ( $base <= self::EPSILON ) {
				return 1.0; // todo se pagó con puntos: no hubo premio que conservar ni quitar.
			}
			$reembolsado = max( 0.0, $m['lines_money'] - $m['lines_other'] );
			if ( $m['money'] > 0.0 ) {
				$reembolsado += $m['free_money'] * $base / $m['money'];
			}
		} else {
			// El premio salió de la mercadería completa.
			$base = $m['goods'];
			if ( $base <= self::EPSILON ) {
				return 1.0;
			}
			$reembolsado = $m['lines_goods'];
			$bruto       = $m['money'] + $m['points'];
			if ( $bruto > 0.0 ) {
				$reembolsado += $m['free_money'] * $base / $bruto;
			}
		}

		return max( 0.0, min( 1.0, ( $base - $reembolsado ) / $base ) );
	}

	/**
	 * Lo pagado con puntos por FEE: el total del fee de canje del pedido, en positivo. El cupón de
	 * canje no entra acá a propósito: su descuento ya está dentro de las líneas (ver
	 * `coupon_return_share()`), y sumarlo a `points` lo contaría dos veces en las medidas.
	 */
	public static function points_paid( WC_Order $order ): float {
		$pagado = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			if ( $fee instanceof WC_Order_Item_Fee && RedemptionCartHook::is_redemption_fee( $fee, $order ) ) {
				$pagado += abs( (float) $fee->get_total() );
			}
		}
		return $pagado;
	}

	/**
	 * Lo pagado con puntos por cualquiera de los dos caminos: el fee o el cupón de canje.
	 */
	public static function redemption_paid( WC_Order $order ): float {
		return self::points_paid( $order ) + RedemptionCoupon::amount_on_order( $order );
	}

	/**
	 * @param array{goods:float,money:float,points:float,lines_goods:float,lines_other:float,lines_money:float,free_money:float,has_lines:bool,refunds:int} $m
	 */
	private function fully_refunded_without_lines( array $m ): bool {
		return ! $m['has_lines']
			&& $m['free_money'] > 0.0
			&& $m['free_money'] >= $m['money'] - self::EPSILON;
	}

	/**
	 * Las cifras del pedido y de TODOS sus reembolsos, acumuladas.
	 *
	 * `goods` es la mercadería bruta (líneas de producto con su impuesto, ya con cupones y
	 * antes del canje); `money` lo pagado en plata (`get_total()`, con envío); `points` lo
	 * pagado en puntos. De los reembolsos: `lines_goods` y `lines_other` son las líneas de
	 * producto y de envío/fees reembolsadas, `lines_money` la plata de los reembolsos que traen
	 * líneas, y `free_money` la de los que son sólo monto.
	 *
	 * @return array{goods:float,money:float,points:float,lines_goods:float,lines_other:float,lines_money:float,free_money:float,has_lines:bool,refunds:int}
	 */
	private function snapshot( WC_Order $order ): array {
		$goods = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$goods += (float) $item->get_total() + (float) $item->get_total_tax();
			}
		}

		$m = array(
			'goods'       => $goods,
			'money'       => (float) $order->get_total(),
			'points'      => self::points_paid( $order ),
			'lines_goods' => 0.0,
			'lines_other' => 0.0,
			'lines_money' => 0.0,
			'free_money'  => 0.0,
			'has_lines'   => false,
			'refunds'     => 0,
		);

		foreach ( $order->get_refunds() as $refund ) {
			if ( ! $refund instanceof WC_Order_Refund ) {
				continue;
			}
			++$m['refunds'];
			$bienes = 0.0;
			foreach ( $refund->get_items( 'line_item' ) as $linea ) {
				if ( $linea instanceof WC_Order_Item_Product ) {
					$bienes += abs( (float) $linea->get_total() ) + abs( (float) $linea->get_total_tax() );
				}
			}
			$otros = 0.0;
			foreach ( $refund->get_items( array( 'shipping', 'fee' ) ) as $linea ) {
				if ( $linea instanceof WC_Order_Item_Shipping || $linea instanceof WC_Order_Item_Fee ) {
					$otros += abs( (float) $linea->get_total() ) + abs( (float) $linea->get_total_tax() );
				}
			}
			$plata = abs( (float) $refund->get_amount() );

			if ( $bienes + $otros > 0.0 ) {
				$m['has_lines']    = true;
				$m['lines_goods'] += $bienes;
				$m['lines_other'] += $otros;
				$m['lines_money'] += $plata;
			} else {
				$m['free_money'] += $plata;
			}
		}

		return $m;
	}
}

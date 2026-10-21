<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service;

use Australcode\Rewards\Domain\Earning\EarningOverrideResolver;
use Australcode\Rewards\Domain\Settings\Settings;
use Australcode\Rewards\Domain\Settings\SettingsRepository;
use WC_Cart;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Computes how many points an order (or an arbitrary amount) earns.
 *
 * Phase 1.b: a global rate (points_per_currency_unit) applied per line item,
 * each multiplied by its product/category override (FREE). Resolution lives in
 * the EarningOverrideResolver; a multiplier of 0.0 excludes the line. Earning is
 * floored per line and summed. points_for_amount() powers the PDP estimate and
 * accepts an optional product id so the estimate reflects that product's
 * override.
 *
 * The tier and campaign multipliers (Pro) are applied on top of this result by
 * OrderEarningHook, so product/category overrides stack with them.
 *
 * Earning-fairness controls (B8, all FREE): the per-line rounding mode
 * (floor/round/ceil), whether on-sale lines earn, whether the eligible base is the
 * price before or after coupon discounts, and whether the amount paid with redeemed
 * points is excluded from earning ("no points on points").
 */
final class EarningCalculator {

	/**
	 * `$roles` es opcional por los ~15 tests que construyen la calculadora con dos argumentos;
	 * el contenedor la autocablea con él. Sólo lo usan las estimaciones (`points_for_product()`,
	 * `points_for_cart()`): el premio del pedido aplica el multiplicador por rol en
	 * `OrderEarningHook`, como siempre.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly EarningOverrideResolver $overrides,
		private readonly ?RoleEarningResolver $roles = null,
	) {
	}

	public function points_for_order( WC_Order $order ): int {
		$settings = $this->settings->get();
		if ( ! $settings->earning_enabled ) {
			return 0;
		}

		$total = 0;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$eligible = $this->eligible_line_amount( $item, $settings );
			if ( $eligible <= 0 ) {
				continue;
			}

			$multiplier = $this->overrides->multiplier_for_product( $item->get_product_id() );
			$total     += $this->apply_rounding( $eligible * $settings->points_per_currency_unit * $multiplier, $settings->earning_rounding );
		}

		if ( $settings->earning_exclude_redeemed ) {
			$total -= $this->redeemed_base_points( $order, $settings );
		} elseif ( 'before_discounts' !== $settings->earning_base ) {
			// Canje como cupón y «sí ganar sobre lo canjeado»: el cupón ya rebajó las líneas, así que lo
			// pagado con puntos se devuelve a la base.
			$total += $this->coupon_base_points( $order, $settings );
		}

		return max( 0, $total );
	}

	/**
	 * La BASE de una línea del pedido: el monto que gana puntos, antes de multiplicadores.
	 *
	 * Es la misma regla que usa `points_for_order()` —oferta excluida, antes o después de
	 * cupones, con o sin impuesto—, publicada para quien necesita la base por línea: una regla
	 * «por categoría» multiplica SÓLO las líneas que calzan (pro/P-02, DS-13), y para eso
	 * necesita esta base, no el total del pedido.
	 *
	 * @param Settings|null $settings Los ajustes ya leídos, o null para leerlos.
	 * @return float 0.0 si la línea no gana (en oferta y excluida, o sin monto).
	 */
	public function eligible_line_amount( WC_Order_Item_Product $item, ?Settings $settings = null ): float {
		$settings ??= $this->settings->get();

		if ( $settings->earning_exclude_sale ) {
			$product = $item->get_product();
			if ( $product instanceof WC_Product && $product->is_on_sale() ) {
				return 0.0;
			}
		}

		$before   = ( 'before_discounts' === $settings->earning_base );
		$eligible = $before ? (float) $item->get_subtotal() : (float) $item->get_total();
		if ( $settings->earning_include_tax ) {
			$eligible += $before ? (float) $item->get_subtotal_tax() : (float) $item->get_total_tax();
		}
		return max( 0.0, $eligible );
	}

	/**
	 * Cuánto promete la ficha de un producto: la MISMA regla que acredita el pedido.
	 *
	 * 🔴 QUÉ DEFECTO CIERRA (tienda/T-02 ≡ wp-auditor/A-19, T-24, T-36: la pieza de cálculo). La
	 * ficha calculaba con el precio CON impuesto y sin mirar la oferta, así que en una tienda con
	 * IVA incluido prometía 19 % más de lo que el pedido acreditaba. Acá la base sale igual que
	 * en `eligible_line_amount()`: sin impuesto salvo que la tienda lo incluya, 0 en oferta si
	 * la oferta no gana, con el multiplicador del producto y el del rol del cliente.
	 *
	 * Un producto variable estima con su precio actual: el de la variación cuando se pasa la
	 * variación, el mínimo («desde») cuando se pasa el padre. Los multiplicadores Pro de tier y
	 * campaña viven en el filtro `acrwd_earning_multiplier`, que necesita un pedido: no entran
	 * en una estimación de ficha. Qué hacer con un invitado (`$user_id` 0, que no gana) lo
	 * decide quien muestra: esto devuelve lo que ganaría con cuenta.
	 */
	public function points_for_product( WC_Product $product, int $user_id = 0 ): int {
		$settings = $this->settings->get();
		if ( ! $settings->earning_enabled ) {
			return 0;
		}
		if ( $settings->earning_exclude_sale && $product->is_on_sale() ) {
			return 0;
		}

		$amount = $settings->earning_include_tax
			? (float) wc_get_price_including_tax( $product )
			: (float) wc_get_price_excluding_tax( $product );
		if ( $amount <= 0 ) {
			return 0;
		}

		$product_id = $product->get_parent_id() > 0 ? $product->get_parent_id() : $product->get_id();
		$points     = $this->apply_rounding(
			$amount * $settings->points_per_currency_unit * $this->overrides->multiplier_for_product( $product_id ),
			$settings->earning_rounding
		);

		return $this->with_role( $user_id, $points );
	}

	/**
	 * Cuánto ganaría el carrito actual: la regla del pedido sobre las líneas del carrito.
	 *
	 * Para la línea «ganarás X» del carrito y el checkout (tienda/T-04). Descuenta lo que se
	 * paga con puntos cuando «sin puntos sobre puntos» está activo, con la misma conversión que
	 * el pedido (`redeemed_base_points()`).
	 */
	public function points_for_cart( WC_Cart $cart, int $user_id = 0 ): int {
		$settings = $this->settings->get();
		if ( ! $settings->earning_enabled ) {
			return 0;
		}

		$before = ( 'before_discounts' === $settings->earning_base );
		$total  = 0;
		$net    = 0.0;
		$gross  = 0.0;
		foreach ( $cart->get_cart() as $line ) {
			$product = $line['data'] ?? null;
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$net   += (float) ( $line['line_total'] ?? 0 );
			$gross += (float) ( $line['line_total'] ?? 0 ) + (float) ( $line['line_tax'] ?? 0 );
			if ( $settings->earning_exclude_sale && $product->is_on_sale() ) {
				continue;
			}
			$eligible = $before ? (float) ( $line['line_subtotal'] ?? 0 ) : (float) ( $line['line_total'] ?? 0 );
			if ( $settings->earning_include_tax ) {
				$eligible += $before ? (float) ( $line['line_subtotal_tax'] ?? 0 ) : (float) ( $line['line_tax'] ?? 0 );
			}
			if ( $eligible <= 0 ) {
				continue;
			}
			$product_id = (int) ( $line['product_id'] ?? $product->get_id() );
			$total     += $this->apply_rounding(
				$eligible * $settings->points_per_currency_unit * $this->overrides->multiplier_for_product( $product_id ),
				$settings->earning_rounding
			);
		}

		if ( $settings->earning_exclude_redeemed ) {
			$redeemed = 0.0;
			foreach ( $cart->get_fees() as $fee ) {
				if ( is_object( $fee ) && isset( $fee->id, $fee->amount ) && 'acrwd-points-redemption' === $fee->id ) {
					$redeemed += abs( (float) $fee->amount );
				}
			}
			// El cupón de canje ya bajó `line_total`: sólo hay que restarlo si la base es la de ANTES
			// de los descuentos (`line_subtotal`), que no lo ve.
			if ( $before ) {
				$redeemed += RedemptionCoupon::amount_in_cart( $cart, $settings, true );
			}
			if ( $redeemed > 0 ) {
				$total -= $this->amount_to_base_points( $redeemed, $net, $gross, $settings );
			}
		} elseif ( ! $before ) {
			// El espejo del pedido: con «sí ganar sobre lo canjeado», el cupón de canje vuelve a la base.
			$monto = RedemptionCoupon::amount_in_cart( $cart, $settings, $settings->earning_include_tax );
			if ( $monto > 0 ) {
				$total += $this->apply_rounding( $monto * $settings->points_per_currency_unit, $settings->earning_rounding );
			}
		}

		return $this->with_role( $user_id, max( 0, $total ) );
	}

	/** El multiplicador por rol (Free), cuando hay cliente y resolvedor. */
	private function with_role( int $user_id, int $points ): int {
		if ( $user_id <= 0 || $points <= 0 || null === $this->roles ) {
			return $points;
		}
		return $this->roles->apply_multiplier( $user_id, $points );
	}

	/**
	 * Convierte plata pagada con puntos (con impuesto incluido: el fee de canje va sin IVA
	 * contra el total) a los puntos base que habría ganado, en la MISMA base que el earning.
	 */
	private function amount_to_base_points( float $amount, float $net, float $gross, Settings $settings ): int {
		if ( ! $settings->earning_include_tax && $gross > 0 ) {
			$amount *= $net / $gross;
		}
		return $this->apply_rounding( $amount * $settings->points_per_currency_unit, $settings->earning_rounding );
	}

	/**
	 * Points for an arbitrary amount (e.g. a product price on the PDP). An
	 * estimate; the authoritative value is computed from the order at earn time.
	 * Pass a product id to fold in that product's earning override.
	 */
	public function points_for_amount( float $amount, int $product_id = 0 ): int {
		$settings = $this->settings->get();
		if ( ! $settings->earning_enabled || $amount <= 0 ) {
			return 0;
		}

		$multiplier = $product_id > 0 ? $this->overrides->multiplier_for_product( $product_id ) : 1.0;
		return $this->apply_rounding( $amount * $settings->points_per_currency_unit * $multiplier, $settings->earning_rounding );
	}

	/**
	 * Base points the customer would otherwise earn on the amount they paid with
	 * redeemed points (the wallet redemption fee), so earning_exclude_redeemed can
	 * remove it — points are not earned on points. Reads the redeemed-points meta
	 * written by RedemptionCartHook and converts it back to a currency amount at the
	 * redemption rate, then to base points at the earning rate.
	 */
	private function redeemed_base_points( WC_Order $order, Settings $settings ): int {
		$redeemed_points = (int) $order->get_meta( '_acrwd_points_redeemed' );
		if ( $redeemed_points <= 0 || $settings->redemption_rate < 1 ) {
			return 0;
		}
		// Canje como CUPÓN: su descuento ya está dentro de `get_total()` de las líneas. Con la base
		// de después de los descuentos no hay nada que restar; con la de antes, se resta lo que el
		// cupón de verdad descontó, en la misma base que el earning.
		if ( array() !== RedemptionCoupon::order_items( $order ) ) {
			if ( 'before_discounts' !== $settings->earning_base ) {
				return 0;
			}
			return $this->coupon_base_points( $order, $settings );
		}

		// 🔴 dinero/D-22. El monto con la precisión de la TIENDA, el mismo floor que
		// `RedemptionService::points_to_amount()` (A-11): los 2 decimales fijos que había acá
		// restaban fracciones de peso que el fee real nunca descontó.
		$decimales = RedemptionBase::store_decimals();
		$factor    = 10 ** max( 0, $decimales );
		$amount    = floor( $redeemed_points / $settings->redemption_rate * $factor ) / $factor;

		// 🔴 dinero/D-03. Lo canjeado es plata CON IVA (el fee va sin impuesto contra el total con
		// IVA), y la base de earning por defecto es SIN IVA: restarlo tal cual quitaba ~19 % de
		// más sobre lo canjeado. Se lleva a la misma base con la proporción neto/bruto de las
		// líneas, que es la misma conversión que usa la estimación del carrito.
		$net   = 0.0;
		$gross = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$net   += (float) $item->get_total();
				$gross += (float) $item->get_total() + (float) $item->get_total_tax();
			}
		}

		return $this->amount_to_base_points( $amount, $net, $gross, $settings );
	}

	/**
	 * Los puntos base que valdría lo que descontó el cupón de canje del pedido (0 sin cupón), con o
	 * sin impuesto según la base de earning.
	 */
	private function coupon_base_points( WC_Order $order, Settings $settings ): int {
		$monto = RedemptionCoupon::amount_on_order( $order, $settings->earning_include_tax );
		return $monto > 0.0 ? $this->apply_rounding( $monto * $settings->points_per_currency_unit, $settings->earning_rounding ) : 0;
	}

	/**
	 * Convert a fractional points amount to a whole number using the configured
	 * rounding mode. floor (the default) never awards more than the rate implies.
	 */
	private function apply_rounding( float $value, string $mode ): int {
		return match ( $mode ) {
			'round' => (int) round( $value ),
			'ceil'  => (int) ceil( $value ),
			default => (int) floor( $value ),
		};
	}
}

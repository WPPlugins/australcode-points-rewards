<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Hooks\RedemptionCartHook;
use Australcode\Rewards\Service\RedemptionService;

defined( 'ABSPATH' ) || exit;

/**
 * «Descuenta en tu carrito actual»: el formulario de canje de Mi cuenta → Rewards y de
 * `[acrwd_redeem]` / bloque `acrwd/redeem` (plantilla `redeem-form.php`). Postea al mismo handler
 * que el carrito clásico (CartPointsNotice::handle_apply()) y escribe por la sesión única del canje
 * (RedemptionSession, ADR-017).
 *
 * 🔴 QUÉ DEFECTOS CIERRA (traspaso de W3).
 * - tienda/T-10-b: el input se sembraba con la sesión CRUDA y «Quitar» no llevaba `formnovalidate`:
 *   con la sesión sobre el tope (bajó la cantidad), el form entero es `:invalid` y el navegador
 *   bloquea la salida. Ahora el valor es lo aplicado recortado por el quote (`applied_points()`).
 * - tienda/T-11: «N points applied» con un canje que el quote rechazó (lee lo aplicado de verdad).
 * - ui/U-14: la oferta era una tercera frase; ahora es `redeem_offer` (la del carrito), salvo que el
 *   comerciante haya escrito `msg_redeem` para esta superficie.
 * - ui/U-09 (parte W4): el título «Use your points» era el mismo verbo que el cupón irreversible de
 *   la lista de canjes; dice que es para el carrito actual.
 * - tienda/T-17, T-33, T-28: la etiqueta propia, label VISIBLE, h2 configurable, y sin redeclarar
 *   el kit cuando va dentro de la pestaña.
 */
final class RedeemFormRenderer {

	private readonly RedemptionSession $session;

	public function __construct(
		private readonly RedemptionService $redemption,
		RedemptionCartHook $cart_hook,
		private readonly SettingsRepository $settings,
		private readonly ?CartPointsNotice $notice = null,
		private readonly SurfaceRenderer $surface = new SurfaceRenderer(),
	) {
		$this->session = null !== $notice ? $notice->session() : new RedemptionSession( $redemption, $cart_hook );
	}

	/**
	 * Echoes the redeem-form card for $user_id (legacy entry point, top-level root).
	 */
	public function render( int $user_id ): void {
		echo $this->html( $user_id, array(), false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- la plantilla escapa; SurfaceRenderer re-escapa lo filtrado.
	}

	/**
	 * The redeem card, or '' when redemption is disabled, the cart is empty or nothing is
	 * redeemable.
	 *
	 * @param array<string,mixed> $atts   `heading_level` (2–4), `title`, `button_text`, `layout`
	 *                                    (`row`/`stacked`) y los comunes de SurfaceRenderer.
	 * @param bool                $nested Dentro de la pestaña Rewards: sin `acfk acrwd-scope`, hereda los
	 *                                    tokens de la raíz de la pestaña (tienda/T-28).
	 */
	public function html( int $user_id, array $atts = array(), bool $nested = false ): string {
		$base = $nested
			? array( 'acfk-card', 'acfk-stack', 'acrwd-redeem-card' )
			: array( 'acfk', 'acrwd-scope', 'acfk-card', 'acfk-stack', 'acrwd-redeem-card' );

		return $this->surface->render(
			'redeem',
			$atts + array(
				'heading_level' => 2,
				'class'         => '',
			),
			fn ( array $a ): ?array => $this->data( $user_id, $a ),
			$base,
			'redeem-form.php'
		);
	}

	/**
	 * `[acrwd_redeem]`, su bloque y su elemento de Bricks: el control que corresponde a la página
	 * (1.6.0, fase 2b). En el checkout, el de «junto al pago» SIN `<form>` (el checkout ya es uno, y
	 * Bricks v2 no dispara los hooks donde el plugin lo pone solo: lo pone el comerciante); en el
	 * carrito, el del carrito; en el resto, la tarjeta de html(). Los tres escriben por la misma
	 * sesión y el mismo handler (CartPointsNotice).
	 *
	 * @param array<string,mixed> $atts Los del shortcode.
	 */
	public function contextual_html( int $user_id, array $atts ): string {
		$context = CartPointsNotice::redeem_context();
		if ( '' !== $context && null !== $this->notice ) {
			return $this->notice->surface_html( $context, $atts );
		}
		return $this->html( $user_id, $atts, false );
	}

	/**
	 * @param array<string,mixed> $atts
	 * @return array<string,mixed>|null
	 */
	private function data( int $user_id, array $atts ): ?array {
		$settings = $this->settings->get();
		if ( ! $settings->redemption_enabled ) {
			return null;
		}

		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( null === $cart || $cart->is_empty() ) {
			return null;
		}

		$max = $this->redemption->max_points_cart( $user_id, $cart );
		if ( $max <= 0 ) {
			return null;
		}

		// Lo APLICADO de verdad (recortado por el mismo quote del fee), no la sesión cruda.
		$applied = $this->session->applied_points();
		$raw     = $this->session->session_points();
		$label   = $settings->plural_label();

		if ( $applied > 0 && null !== $this->notice ) {
			$message = $this->notice->applied_html( $applied );
		} elseif ( '' !== $settings->msg_redeem ) {
			// La plantilla que el comerciante escribió PARA ESTA superficie (1.3.x) sigue mandando.
			$message = MessageTemplate::render(
				$settings->msg_redeem,
				array(
					'{points}'       => esc_html( number_format_i18n( $max ) ),
					'{points_label}' => esc_html( $label ),
					'{max_discount}' => wc_price( $this->redemption->points_to_amount( $max ) ),
				)
			);
		} elseif ( null !== $this->notice ) {
			// El saldo sale del mismo resumen del carrito; si la superficie del carrito está apagada
			// el resumen es null, y la oferta nombra el tope (lo que se puede usar acá).
			$summary = $this->notice->redeemable_summary();
			$message = $this->notice->offer_html(
				array(
					'balance' => null !== $summary ? $summary['balance'] : $max,
					'max'     => $max,
					'amount'  => $this->redemption->points_to_amount( $max ),
					'label'   => $label,
				)
			);
		} else {
			$message = '';
		}

		$level  = max( 2, min( 4, absint( $atts['heading_level'] ?? 2 ) ) );
		$title  = SurfaceRenderer::plain( $atts['title'] ?? '' );
		$button = SurfaceRenderer::plain( $atts['button_text'] ?? '' );

		/* translators: %s: points label (plural), e.g. "points". The sentence is capitalized after the substitution. */
		$input_label = HistoryPresenter::capitalize( sprintf( __( '%s to use', 'australcode-points-rewards' ), $label ) );
		/* translators: %s: points label (plural), e.g. "points". */
		$apply = '' !== $button ? $button : sprintf( __( 'Apply %s', 'australcode-points-rewards' ), $label );
		if ( $applied > 0 ) {
			// Con puntos ya aplicados el botón actualiza: `button_text` es el texto de aplicar.
			$apply = __( 'Update', 'australcode-points-rewards' );
		}

		return array(
			'heading'      => '' !== $title ? $title : __( 'Discount your current cart', 'australcode-points-rewards' ),
			'heading_tag'  => 'h' . $level,
			'message'      => $message,
			'input_id'     => wp_unique_id( 'acrwd-redeem-points-' ),
			'input_label'  => $input_label,
			'max'          => $max,
			'value'        => $applied > 0 ? min( $applied, $max ) : $max,
			'apply'        => $apply,
			'remove'       => $raw > 0 ? __( 'Remove', 'australcode-points-rewards' ) : '',
			'button_class' => self::button_class(),
			'layout'       => 'stacked' === SurfaceRenderer::enum( $atts['layout'] ?? 'row', array( 'stacked' ) ) ? 'stacked' : 'row',
		);
	}

	/**
	 * Las clases de TODO botón del plugin en la tienda: las que el ecosistema ya viste (ADR-008,
	 * tienda/T-20) —`button` para los temas clásicos y `wp-element-button` si el tema de bloques la
	 * declara— más el piso propio `acrwd-btn`.
	 *
	 * wp-ui-auditor/U-19 (W6): en Bricks el botón salía como el del navegador (relleno 0, alto 20 px)
	 * en el carrito y el checkout de Bloques, `[acrwd_redeem]` y referidos: Bricks no viste `.button`
	 * fuera de un ancestro `.woocommerce`, y su reset de `button` (padding 0, sin borde) vive en una
	 * capa de cascada (`@layer bricks`). El piso es de especificidad 0 (`:where()` en frontend.css):
	 * cualquier regla del tema que vista el botón le gana, así que en TT5, Astra, Storefront y las
	 * páginas clásicas de Bricks manda la piel del tema; donde no hay ninguna, el piso se ve.
	 * U-20: «Get coupon» y referidos usan estas mismas clases, no las del kit.
	 *
	 * @param string $own La clase propia del botón (`acrwd-apply`, `acrwd-redeem-btn`, …).
	 */
	public static function button_class( string $own = 'acrwd-apply' ): string {
		$extra = function_exists( 'wc_wp_theme_get_element_class_name' ) ? (string) wc_wp_theme_get_element_class_name( 'button' ) : '';
		return (string) preg_replace( '/\s+/', ' ', trim( 'button ' . $extra . ' acrwd-btn ' . $own ) );
	}
}

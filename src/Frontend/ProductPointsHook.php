<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\Settings;
use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Service\EarningCalculator;
use Australcode\Rewards\Service\RedemptionService;
use Australcode\Rewards\Service\WalletService;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * «Gana X puntos con esta compra» en la ficha de producto, y la MISMA frase para
 * `[acrwd_earn_message]` y su bloque (un solo render: `message_data()` + plantilla
 * `earn-message.php`).
 *
 * 🔴 QUÉ DEFECTOS CIERRA.
 * - tienda/T-02 ≡ wp-auditor/A-19: la cifra salía de `wc_get_price_to_display()` (con IVA en una
 *   tienda que muestra precios con IVA) y de una tasa sin oferta ni multiplicadores: prometía 11.900
 *   por un producto que acredita 10.000. Ahora sale de `EarningCalculator::points_for_product()`
 *   (W1), la misma regla que acredita el pedido.
 * - tienda/T-36: al invitado se le prometía «Gana X» y el invitado no gana (D1): se le dice que
 *   necesita una cuenta (clave `acrwd_text` `earn_guest`).
 * - tienda/T-24: en un producto variable la cifra no seguía a la variación; cada variación viaja con
 *   la suya (`woocommerce_available_variation`) y un script de 0,5 KB la actualiza.
 * - tienda/T-13: el shortcode ignoraba `msg_product`.
 * - ui/U-12: sin su valor en dinero.
 * - wp-ui-auditor/U-24 (W6): el valor iba DESPUÉS del punto de la frase («…with this purchase.
 *   (worth $1,417)») y a 375 se cortaba en dos líneas. Ahora entra por el marcador `{value}` de la
 *   frase, o —sin el marcador, como el default y toda plantilla de 1.3.x— pegado a la cifra en negrita.
 * - wp-ui-auditor/U-22 (W6): la cifra incluye el tier y la campaña, y no se decía: la línea
 *   `parts` los nombra («Includes Silver 1.25× · Loyalty month 1.5×»).
 */
final class ProductPointsHook {

	public const VARIATION_HANDLE = 'acrwd-variation-points';

	public function __construct(
		private readonly EarningCalculator $calculator,
		private readonly SettingsRepository $settings,
		private readonly ?RedemptionService $redemption = null,
		private readonly SurfaceRenderer $surface = new SurfaceRenderer(),
		private readonly ?WalletService $wallet = null,
	) {
	}

	public function register(): void {
		$position = self::position_hook( $this->settings->get()->product_message_position );
		add_action( $position['hook'], array( $this, 'render_product_message' ), $position['priority'] );
		add_filter( 'woocommerce_available_variation', array( $this, 'variation_data' ), 10, 3 );
	}

	/**
	 * Maps a friendly position choice to the WooCommerce hook + priority that
	 * places the earn message there. Keeps raw hook names out of the admin UI
	 * (a non-dev picks "After the Add to cart button", not a hook string). Public
	 * + static so it can be unit-tested and reused.
	 *
	 * @return array{hook:string,priority:int}
	 */
	public static function position_hook( string $position ): array {
		switch ( $position ) {
			case 'before_cart':
				return array(
					'hook'     => 'woocommerce_before_add_to_cart_button',
					'priority' => 10,
				);
			case 'after_cart':
				return array(
					'hook'     => 'woocommerce_after_add_to_cart_button',
					'priority' => 10,
				);
			case 'after_meta':
				return array(
					'hook'     => 'woocommerce_product_meta_end',
					'priority' => 10,
				);
			case 'summary':
			default:
				return array(
					'hook'     => 'woocommerce_single_product_summary',
					'priority' => 25,
				);
		}
	}

	public function render_product_message(): void {
		$settings = $this->settings->get();
		if ( ! $settings->show_product_message ) {
			return;
		}

		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$html = $this->render( $product, array( 'class' => '' ) );
		if ( '' !== $html && $product->is_type( 'variable' ) ) {
			$this->enqueue_variation_script();
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- la plantilla escapa cada pieza; SurfaceRenderer re-escapa lo filtrado.
	}

	/**
	 * La superficie `earn-message` para un producto (la ficha y el shortcode la comparten).
	 *
	 * @param array<string,mixed> $atts Atributos ya resueltos (`text` y los comunes de SurfaceRenderer).
	 */
	public function render( WC_Product $product, array $atts ): string {
		return $this->surface->render(
			'earn-message',
			$atts + array( 'product_id' => $product->get_id() ),
			fn ( array $a ): ?array => $this->message_data( $product, is_string( $a['text'] ?? null ) ? $a['text'] : '' ),
			array( 'acfk', 'acrwd-scope', 'acfk-msg', 'acrwd-points-message' ),
			'earn-message.php'
		);
	}

	/**
	 * Los datos de la frase, o null cuando no corresponde prometer nada (earning apagado, producto
	 * que no gana —p. ej. en oferta con «sin puntos sobre ofertas»—, cliente bloqueado o rol que no gana).
	 *
	 * @param string $text El atributo `text` (1.6.0): la frase de ESTA instancia para el cliente con
	 *                     cuenta, con `{points}`, `{points_label}` y `{value}` (el monto pelado, sin
	 *                     «(worth …)»: el conector lo escribe quien escribe la frase). '' = el wording
	 *                     de siempre (`earn_product` / `msg_product`). El invitado sigue viendo
	 *                     `earn_guest`: no gana (D1) y no se le promete.
	 * @return array{message:string,value_html:string,points:int,parts:string}|null
	 */
	public function message_data( WC_Product $product, string $text = '' ): ?array {
		$settings = $this->settings->get();
		if ( ! $settings->earning_enabled ) {
			return null;
		}

		$user_id = get_current_user_id();
		// A-07 (1.6.0): bloqueado o con un rol que no gana, recibe 0 al pagar: ninguna promesa. Al
		// invitado se le sigue invitando a crear cuenta.
		if ( $user_id > 0 && null !== $this->wallet && ( $this->wallet->is_blocked( $user_id ) || ! $this->wallet->role_can_earn( $user_id ) ) ) {
			return null;
		}
		// La regla del pedido (W1) más los multiplicadores que se pueden estimar sin un pedido: el
		// tier del cliente y la campaña vigente (listeners Pro de `acrwd_estimate_multiplier`).
		$points = CartPointsNotice::estimate_multiplier( $this->calculator->points_for_product( $product, $user_id ), $user_id );
		if ( $points <= 0 ) {
			return null;
		}

		$label = 1 === $points ? $settings->singular_label() : $settings->plural_label();
		if ( $user_id > 0 && '' !== trim( $text ) ) {
			return array(
				'message'    => SurfaceRenderer::message(
					$text,
					array(
						'{points}'       => esc_html( number_format_i18n( $points ) ),
						'{points_label}' => esc_html( $label ),
						'{value}'        => $this->money_html( $points ),
					)
				),
				'value_html' => $this->value_html( $points ),
				'points'     => $points,
				'parts'      => CartPointsNotice::multipliers_text( $user_id, array( $product->get_id() ) ),
			);
		}
		if ( $user_id > 0 ) {
			// La plantilla del comerciante (`msg_product`) la aplica TextRegistry por esta clave.
			/* translators: keep the {points} and {points_label} placeholders. */
			$template = (string) apply_filters( 'acrwd_text', __( 'Earn <strong>{points} {points_label}</strong> with this purchase.', 'australcode-points-rewards' ), 'earn_product', array( 'points' => $points ) );
		} else {
			/* translators: keep the {points} and {points_label} placeholders. */
			$template = (string) apply_filters( 'acrwd_text', __( 'Create an account to earn <strong>{points} {points_label}</strong> with this purchase.', 'australcode-points-rewards' ), 'earn_guest', array( 'points' => $points ) );
		}

		$value_html = $this->value_html( $points );
		$value      = '' !== $value_html ? ' <span class="acrwd-points-value">' . $value_html . '</span>' : '';
		if ( '' !== $value && false === strpos( $template, '{value}' ) ) {
			// Sin el marcador (el default traducido y toda plantilla de 1.3.x), el valor va pegado a la
			// cifra: después de la primera negrita, o antes del punto final si no hay negrita (U-24). Así
			// el literal del default no cambia y sigue siendo el MISMO que muestra el panel de Wording.
			$template = self::place_value( $template );
		}

		return array(
			'message'    => MessageTemplate::render(
				$template,
				array(
					'{points}'       => esc_html( number_format_i18n( $points ) ),
					'{points_label}' => esc_html( $label ),
					'{value}'        => $value,
				)
			),
			'value_html' => $value_html,
			'points'     => $points,
			// Sólo a quien tiene cuenta: el invitado no tiene tier (y no gana, D1).
			'parts'      => $user_id > 0 ? CartPointsNotice::multipliers_text( $user_id, array( $product->get_id() ) ) : '',
		);
	}

	/**
	 * Dónde va `{value}` en una frase que no lo trae: justo después de la primera negrita (la cifra,
	 * «Earn **141,789 points** (worth $1,417) with this purchase.»), o antes del punto —o el signo de
	 * exclamación— final, o al final. El valor en dinero es parte de la frase, no un agregado después
	 * de su punto (wp-ui-auditor/U-24).
	 */
	public static function place_value( string $template ): string {
		$pos = stripos( $template, '</strong>' );
		if ( false !== $pos ) {
			return substr_replace( $template, '</strong>{value}', $pos, strlen( '</strong>' ) );
		}
		$con = preg_replace( '/([.!])(\s*)$/u', '{value}$1$2', $template, 1, $n );
		return ( null !== $con && $n > 0 ) ? $con : $template . '{value}';
	}

	/**
	 * Lo que valen esos puntos cuando se canjean («(worth $9)»), con la tasa de canje de la tienda y
	 * sólo si el canje está encendido y la tienda quiere mostrar el valor (ui/U-12).
	 */
	public function value_html( int $points ): string {
		$money = $this->money_html( $points );
		if ( '' === $money ) {
			return '';
		}
		// U-24 (W6): el conector no se corta del monto («(worth / $1,417)» medido en Bricks a 375): los
		// espacios del texto traducido pasan a no separables. El monto se inserta después, intacto.
		/* translators: %s: money value of the points, already formatted (e.g. $9.00). */
		$conector = str_replace( ' ', "\u{00A0}", esc_html__( '(worth %s)', 'australcode-points-rewards' ) );
		return sprintf( $conector, wp_kses_post( $money ) );
	}

	/**
	 * El monto pelado (`wc_price()`) de esos puntos, con las mismas condiciones que value_html():
	 * canje encendido y la tienda mostrando el valor. Es el `{value}` del atributo `text`.
	 */
	public function money_html( int $points ): string {
		return self::money( $this->settings->get(), $this->redemption, $points );
	}

	/**
	 * Lo mismo para quien no tiene un ProductPointsHook a mano (la línea «ganarás X», los puntos del
	 * pedido): una sola regla de cuándo se muestra lo que valen unos puntos.
	 */
	public static function money( Settings $settings, ?RedemptionService $redemption, int $points ): string {
		if ( null === $redemption || ! $settings->redemption_enabled || ! $settings->show_points_value || $points <= 0 ) {
			return '';
		}
		$amount = $redemption->points_to_amount( $points );
		return $amount > 0 ? (string) wc_price( $amount ) : '';
	}

	/**
	 * Cada variación viaja con su cifra y su frase ya compuestas (tienda/T-24): el script sólo
	 * reemplaza el mensaje, no recalcula nada en JS.
	 *
	 * @param array<string,mixed> $data
	 * @param mixed               $parent_product El producto variable (no se usa: manda la variación).
	 * @param mixed               $variation
	 * @return array<string,mixed>
	 */
	public function variation_data( $data, $parent_product, $variation ): array {
		unset( $parent_product );
		$data = is_array( $data ) ? $data : array();
		if ( ! $variation instanceof WC_Product ) {
			return $data;
		}
		$msg = $this->message_data( $variation );
		if ( null === $msg ) {
			$data['acrwd_points']      = 0;
			$data['acrwd_points_html'] = '';
			return $data;
		}
		$data['acrwd_points']      = $msg['points'];
		$data['acrwd_points_html'] = wp_kses_post( $msg['message'] ) . ( '' !== $msg['parts'] ? '<br><span class="acrwd-points-parts">' . esc_html( $msg['parts'] ) . '</span>' : '' );
		return $data;
	}

	/** El script que cambia la frase al elegir una variación (0,5 KB, inline: sin archivo que cachear). */
	private function enqueue_variation_script(): void {
		if ( wp_script_is( self::VARIATION_HANDLE, 'enqueued' ) ) {
			return;
		}
		wp_register_script( self::VARIATION_HANDLE, false, array( 'jquery', 'wc-add-to-cart-variation' ), ACRWD_VERSION, true );
		wp_enqueue_script( self::VARIATION_HANDLE );
		wp_add_inline_script(
			self::VARIATION_HANDLE,
			'jQuery(function($){var $m=$(".acrwd-points-message").first(),o=$m.html(),i=$m.children(".acrwd-icon").prop("outerHTML")||"";'
			. '$("form.variations_form").on("found_variation",function(e,v){if(v&&typeof v.acrwd_points_html==="string"&&v.acrwd_points_html){$m.html(i+v.acrwd_points_html).attr("data-acrwd-points",v.acrwd_points).show();}else if(v){$m.hide();}})'
			. '.on("reset_data",function(){$m.html(o).show();});});'
		);
	}
}

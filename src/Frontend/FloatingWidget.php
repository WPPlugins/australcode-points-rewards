<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\Settings;
use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Service\RedemptionService;
use Australcode\Rewards\Service\WalletService;

defined( 'ABSPATH' ) || exit;

/**
 * Optional floating points badge (FREE, opt-in via show_floating_widget): the logged-in customer's
 * balance at a corner of the storefront, linking to the Rewards tab (plantilla `floating-widget.php`).
 *
 * 🔴 QUÉ DEFECTOS CIERRA.
 * - tienda/T-26 ≡ ui/U-01 (P1): en ≤ 600 px se volvía una barra de ancho completo, fija sobre
 *   «Place order» y los campos del checkout, sin cierre ni safe-area, y en Storefront quedaba bajo
 *   su barra inferior. Ahora es una pastilla compacta, con `env(safe-area-inset-bottom)` y la var
 *   pública `--acrwd-widget-offset`, cerrable (se recuerda en la sesión del navegador), y NO se
 *   pinta en el checkout, el carrito ni la pestaña Rewards (que ya muestra el saldo).
 * - tienda/T-07: el `aria-label` tapaba el texto visible; el nombre accesible es el saldo más un
 *   texto para lector de pantalla.
 * - tienda/T-05 · T-25: texto sobre el relleno con su par de contraste y aro propio (frontend.css).
 *   Desde 1.6.0 las reglas del widget viven en `frontend-widget.css`, autosuficiente (sin kit ni
 *   frontend.css: peso) y encolada sólo donde se pinta.
 * - ui/U-12: el valor en dinero del saldo.
 * - wp-ui-auditor/U-23 (W6): «1,940 points $19» — el monto suelto se leía como un precio; ahora
 *   lleva el mismo conector que la ficha: «1,940 points (worth $19)».
 * - wp-ui-auditor/U-26 (W6): a ≤ 600 px, en la ficha, tapaba el mensaje de puntos o el título del
 *   primer pantallazo. En la ficha lleva `acrwd-widget--pdp`, y `frontend-widget.css` lo esconde a ≤ 600 px
 *   (el viewport no se conoce en el servidor); el mensaje de puntos de la ficha ya dice lo suyo.
 */
final class FloatingWidget {

	public const SCRIPT_HANDLE = 'acrwd-widget';

	public function __construct(
		private readonly WalletService $wallet,
		private readonly SettingsRepository $settings,
		private readonly ?RedemptionService $redemption = null,
		private readonly SurfaceRenderer $surface = new SurfaceRenderer(),
	) {
	}

	public function register(): void {
		add_action( 'wp_footer', array( $this, 'render' ) );
	}

	/**
	 * Si el widget se pinta en esta request. Público y estático porque FrontendAssets decide con lo
	 * mismo si encola el CSS en el `<head>`.
	 */
	public static function visible_here( Settings $settings ): bool {
		if ( ! $settings->show_floating_widget || ! is_user_logged_in() ) {
			return false;
		}
		if ( function_exists( 'is_checkout' ) && ( is_checkout() || is_cart() ) ) {
			return false;
		}
		return ! MyAccountRewards::is_current();
	}

	public function render(): void {
		$settings = $this->settings->get();
		if ( ! self::visible_here( $settings ) ) {
			return;
		}

		$html = $this->surface->render(
			'widget',
			array( 'position' => $settings->floating_widget_position ),
			fn (): array => $this->data( $settings ),
			array_merge(
				array( 'acfk', 'acrwd-scope', 'acrwd-widget', 'bottom-left' === $settings->floating_widget_position ? 'acrwd-widget--left' : 'acrwd-widget--right' ),
				function_exists( 'is_product' ) && is_product() ? array( 'acrwd-widget--pdp' ) : array()
			),
			'floating-widget.php'
		);
		if ( '' === $html ) {
			return;
		}
		FrontendAssets::ensure_widget();
		$this->enqueue_script();
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plantilla escapada; SurfaceRenderer re-escapa lo filtrado.
	}

	/**
	 * @return array<string,string>
	 */
	private function data( Settings $settings ): array {
		$balance = $this->wallet->get_balance( get_current_user_id() )->points_balance;
		$label   = 1 === $balance ? $settings->singular_label() : $settings->plural_label();
		// Deep-link to the Rewards tab (same filterable slug as MyAccountRewards).
		$endpoint = (string) apply_filters( 'acrwd_account_endpoint', MyAccountRewards::ENDPOINT );
		$url      = function_exists( 'wc_get_account_endpoint_url' )
			? (string) wc_get_account_endpoint_url( '' !== $endpoint ? $endpoint : MyAccountRewards::ENDPOINT )
			: '#';

		$value_html = '';
		if ( null !== $this->redemption && $settings->redemption_enabled && $settings->show_points_value ) {
			$amount = $this->redemption->points_to_amount( $balance );
			if ( $amount > 0 ) {
				/* translators: %s: money value of the points, already formatted (e.g. $9.00). */
				$value_html = sprintf( esc_html__( '(worth %s)', 'australcode-points-rewards' ), wp_kses_post( wc_price( $amount ) ) );
			}
		}

		return array(
			'url'        => $url,
			'points'     => number_format_i18n( $balance ),
			'label'      => $label,
			'value_html' => $value_html,
			'sr'         => __( 'View your rewards', 'australcode-points-rewards' ),
			'close'      => __( 'Hide the rewards badge', 'australcode-points-rewards' ),
		);
	}

	/**
	 * El cierre (0,4 KB, inline): muestra el botón —sin JS no hay cómo cerrarlo, así que sin JS no
	 * se ofrece— y recuerda el cierre en `sessionStorage`, con try/catch porque puede no existir.
	 */
	private function enqueue_script(): void {
		if ( wp_script_is( self::SCRIPT_HANDLE, 'enqueued' ) ) {
			return;
		}
		wp_register_script( self::SCRIPT_HANDLE, false, array(), ACRWD_VERSION, true );
		wp_enqueue_script( self::SCRIPT_HANDLE );
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'(function(){var w=document.querySelector("[data-acrwd-widget]");if(!w)return;var k="acrwd-widget-hidden";'
			. 'try{if(sessionStorage.getItem(k)){w.hidden=true;return;}}catch(e){}'
			. 'var b=w.querySelector("[data-acrwd-widget-close]");if(!b)return;b.hidden=false;'
			. 'b.addEventListener("click",function(){w.hidden=true;try{sessionStorage.setItem(k,"1");}catch(e){}});})();'
		);
	}
}

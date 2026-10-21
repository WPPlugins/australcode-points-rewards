<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Service\EarningCalculator;
use Australcode\Rewards\Service\RedemptionService;
use Australcode\Rewards\Service\WalletService;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Customer-facing shortcodes (also exposed as Gutenberg blocks via Blocks, with the SAME attribute
 * names and the same render):
 *  - [acrwd_balance]       current points balance        (atts: label, value, class)
 *  - [acrwd_history]       recent points activity table  (atts: limit, class)
 *  - [acrwd_earn_message]  "earn X points" for a product (atts: product_id, class)
 *  - [acrwd_redeem]        "discount your cart" form     (atts: heading_level, class)
 *  - [acrwd_if_can_redeem]…[/acrwd_if_can_redeem]  shows its content only to a customer who could
 *    redeem now (`RedemptionService::can_redeem()`): for "redeem your points in the cart" notes in a
 *    header or a side cart built with a page builder. Not a block.
 *
 * Every one renders through SurfaceRenderer (D7/ADR-019): the §1 hooks, the §3 template override
 * and the CSS enqueued when it paints (tienda/T-03). The balance/history/redeem shortcodes render
 * nothing for logged-out visitors.
 */
final class Shortcodes {

	private readonly HistoryPresenter $history;

	/**
	 * `$calculator` queda en la firma por compatibilidad con el contenedor y los tests; la cifra de
	 * «gana X» la calcula ProductPointsHook (una sola regla para la ficha y el shortcode).
	 */
	public function __construct(
		private readonly WalletService $wallet,
		private readonly SettingsRepository $settings,
		EarningCalculator $calculator,
		private readonly RedeemFormRenderer $redeem_form,
		private readonly RedemptionService $redemption,
		private readonly ?ProductPointsHook $product_points = null,
		private readonly SurfaceRenderer $surface = new SurfaceRenderer(),
	) {
		unset( $calculator );
		$this->history = new HistoryPresenter( $wallet, $settings );
	}

	public function register(): void {
		add_shortcode( 'acrwd_balance', array( $this, 'render_balance' ) );
		add_shortcode( 'acrwd_history', array( $this, 'render_history' ) );
		add_shortcode( 'acrwd_earn_message', array( $this, 'render_earn_message' ) );
		add_shortcode( 'acrwd_redeem', array( $this, 'render_redeem' ) );
		add_shortcode( 'acrwd_if_can_redeem', array( $this, 'render_if_can_redeem' ) );
	}

	/**
	 * El contenido, sólo si el cliente podría canjear hoy. Invitados, bloqueados, roles que no canjean y
	 * saldos bajo el mínimo no lo ven (medido en Tigo, 2026-10-13: la nota fija del minicarrito la veían
	 * todos).
	 *
	 * @param array<string,mixed>|string $atts
	 */
	public function render_if_can_redeem( $atts, ?string $content = null ): string {
		unset( $atts );
		$content = (string) $content;
		if ( '' === trim( $content ) || ! $this->redemption->can_redeem( get_current_user_id() ) ) {
			return '';
		}
		return do_shortcode( $content );
	}

	/**
	 * @param array<string,mixed>|string $atts
	 */
	public function render_balance( $atts ): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}

		$atts = shortcode_atts(
			array(
				'label' => 'yes',
				'value' => 'no',
				'class' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'acrwd_balance'
		);

		return $this->surface->render(
			'balance',
			$atts,
			function ( array $a ): array {
				$balance  = $this->wallet->get_balance( get_current_user_id() );
				$settings = $this->settings->get();
				$label    = 1 === $balance->points_balance ? $settings->points_label_singular : $settings->points_label_plural;

				// Opt-in money value (value="yes"): what the balance is worth, at the redemption rate.
				$value_html = '';
				if ( self::truthy( $a['value'] ?? 'no' ) && $settings->redemption_enabled ) {
					$amount = $this->redemption->points_to_amount( $balance->points_balance );
					if ( $amount > 0 ) {
						$value_html = wc_price( $amount );
					}
				}
				return array(
					'points'     => number_format_i18n( $balance->points_balance ),
					'label'      => self::truthy( $a['label'] ?? 'yes' ) ? $label : '',
					'value_html' => $value_html,
				);
			},
			array( 'acfk', 'acrwd-scope', 'acrwd-balance' ),
			'balance.php'
		);
	}

	/**
	 * @param array<string,mixed>|string $atts
	 */
	public function render_history( $atts ): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}

		$atts = shortcode_atts(
			array(
				'limit' => 20,
				'class' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'acrwd_history'
		);
		// Clamp: un `limit=99999` de un builder no puede matar la consulta.
		$atts['limit'] = max( 1, min( 100, (int) $atts['limit'] ) );

		return $this->surface->render(
			'history',
			$atts,
			function ( array $a ): array {
				$rows = $this->history->rows( get_current_user_id(), (int) $a['limit'] );
				return array(
					'title'      => '',
					'headers'    => $this->history->headers(),
					'rows'       => $rows,
					'empty'      => array() === $rows ? $this->history->empty_state() : null,
					'pagination' => null,
				);
			},
			array( 'acfk', 'acrwd-scope' ),
			'history.php'
		);
	}

	/**
	 * "Earn X points with this purchase" for a product. Defaults to the current product (single
	 * product page / loop); pass product_id to target another. Same render as the product page:
	 * the merchant's `msg_product` applies here too (tienda/T-13).
	 *
	 * @param array<string,mixed>|string $atts
	 */
	public function render_earn_message( $atts ): string {
		$atts = shortcode_atts(
			array(
				'product_id' => 0,
				'class'      => '',
			),
			is_array( $atts ) ? $atts : array(),
			'acrwd_earn_message'
		);

		$product = $this->resolve_product( absint( $atts['product_id'] ) );
		if ( ! $product instanceof WC_Product || null === $this->product_points ) {
			return '';
		}

		return $this->product_points->render( $product, array( 'class' => (string) $atts['class'] ) );
	}

	/**
	 * "Discount your current cart" redeem form (shared renderer with My Account).
	 *
	 * @param array<string,mixed>|string $atts
	 */
	public function render_redeem( $atts ): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$atts = shortcode_atts(
			array(
				'heading_level' => 2,
				'class'         => '',
			),
			is_array( $atts ) ? $atts : array(),
			'acrwd_redeem'
		);
		return $this->redeem_form->html( get_current_user_id(), $atts, false );
	}

	/**
	 * Resolves a product from an explicit id, falling back to the current global
	 * product (single product page or loop).
	 */
	private function resolve_product( int $product_id ): ?WC_Product {
		if ( $product_id > 0 ) {
			$product = wc_get_product( $product_id );
			return $product instanceof WC_Product ? $product : null;
		}

		global $product;
		return $product instanceof WC_Product ? $product : null;
	}

	/** Treats "no"/"false"/"0"/"" as off, everything else as on. */
	public static function truthy( mixed $value ): bool {
		return ! in_array( strtolower( (string) $value ), array( 'no', 'false', '0', '' ), true );
	}
}

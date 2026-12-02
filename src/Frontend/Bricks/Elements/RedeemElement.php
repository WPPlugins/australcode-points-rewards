<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend\Bricks\Elements;

use Australcode\Rewards\Frontend\Bricks\SurfaceElement;

defined( 'ABSPATH' ) || exit;

/**
 * Bricks: el canje (`[acrwd_redeem]`). Como el shortcode, pinta el control de la página: en el
 * checkout de Bricks v2 (que ya es un `<form>`) el de «junto al pago» sin `<form>`, en el carrito el
 * del carrito, y en el resto la tarjeta (RedeemFormRenderer::contextual_html()).
 */
final class RedeemElement extends SurfaceElement {

	/** @var string */
	public $name = 'acrwd-redeem';

	/** @var string */
	public $icon = 'ti-gift';

	/** @return string */
	public function get_label() {
		return esc_html__( 'Redeem Points', 'australcode-points-rewards' );
	}

	public function tag(): string {
		return 'acrwd_redeem';
	}

	protected function surface_controls(): array {
		return array(
			'heading_level' => self::heading_level_control(),
			'title'         => self::text_control(
				esc_html__( 'Title', 'australcode-points-rewards' ),
				esc_html__( 'Empty = “Discount your current cart”.', 'australcode-points-rewards' )
			),
			'button_text'   => self::text_control(
				esc_html__( 'Button text', 'australcode-points-rewards' ),
				esc_html__( 'Empty = “Apply points”.', 'australcode-points-rewards' )
			),
			'layout'        => self::select_control(
				esc_html__( 'Layout', 'australcode-points-rewards' ),
				array(
					'row'     => esc_html__( 'Field and button in a row', 'australcode-points-rewards' ),
					'stacked' => esc_html__( 'Stacked', 'australcode-points-rewards' ),
				)
			),
		);
	}

	protected function placeholder(): string {
		return esc_html__( 'Redeem points — shows the “use your points” cart form here.', 'australcode-points-rewards' );
	}
}

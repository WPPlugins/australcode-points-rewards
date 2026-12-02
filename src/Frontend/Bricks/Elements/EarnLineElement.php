<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend\Bricks\Elements;

use Australcode\Rewards\Frontend\Bricks\SurfaceElement;

defined( 'ABSPATH' ) || exit;

/**
 * Bricks: «Ganarás X puntos con este pedido» del carrito actual (`[acrwd_earn_line]`), para los
 * carritos y checkouts de Bricks v2, que no disparan las filas de totales de WooCommerce.
 */
final class EarnLineElement extends SurfaceElement {

	/** @var string */
	public $name = 'acrwd-earn-line';

	/** @var string */
	public $icon = 'ti-star';

	/** @return string */
	public function get_label() {
		return esc_html__( 'Points You’ll Earn', 'australcode-points-rewards' );
	}

	public function tag(): string {
		return 'acrwd_earn_line';
	}

	protected function surface_controls(): array {
		return array(
			'text' => self::text_control(
				esc_html__( 'Message', 'australcode-points-rewards' ),
				esc_html__( 'Placeholders: {points}, {points_label}, {value}. Empty = the store’s wording.', 'australcode-points-rewards' ),
				'textarea'
			),
		);
	}

	protected function placeholder(): string {
		return esc_html__( 'Points you’ll earn — shows “You’ll earn X points with this order” for the current cart here.', 'australcode-points-rewards' );
	}
}

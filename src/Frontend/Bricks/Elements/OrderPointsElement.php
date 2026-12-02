<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend\Bricks\Elements;

use Australcode\Rewards\Frontend\Bricks\SurfaceElement;

defined( 'ABSPATH' ) || exit;

/**
 * Bricks: los puntos que ganó el pedido (`[acrwd_order_points]`). Sin `order_id`, el pedido es el de
 * la página de gracias (`order-received`), igual que el shortcode, con las mismas reglas de quién lo
 * ve (OrderPoints).
 */
final class OrderPointsElement extends SurfaceElement {

	/** @var string */
	public $name = 'acrwd-order-points';

	/** @var string */
	public $icon = 'ti-receipt';

	/** @return string */
	public function get_label() {
		return esc_html__( 'Points Earned by the Order', 'australcode-points-rewards' );
	}

	public function tag(): string {
		return 'acrwd_order_points';
	}

	protected function surface_controls(): array {
		return array(
			'order_id' => self::number_control( esc_html__( 'Order ID (0 = the thank-you page’s order)', 'australcode-points-rewards' ), 0, PHP_INT_MAX, '0' ),
			'format'   => self::select_control(
				esc_html__( 'Format', 'australcode-points-rewards' ),
				array(
					'text'   => esc_html__( 'Sentence', 'australcode-points-rewards' ),
					'number' => esc_html__( 'Number only', 'australcode-points-rewards' ),
				)
			),
			'text'     => self::text_control(
				esc_html__( 'Message', 'australcode-points-rewards' ),
				esc_html__( 'Placeholders: {points}, {points_label}, {value}. Empty = the default sentence.', 'australcode-points-rewards' ),
				'textarea'
			),
		);
	}

	protected function placeholder(): string {
		return esc_html__( 'Points earned by the order — shows “You earned X points with this order” on the thank-you page here.', 'australcode-points-rewards' );
	}
}

<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend\Bricks\Elements;

use Australcode\Rewards\Frontend\Bricks\SurfaceElement;

defined( 'ABSPATH' ) || exit;

/**
 * Bricks: «Gana X puntos con esta compra» (`[acrwd_earn_message]`). Sin `product_id`, el producto es
 * el del contexto de Bricks: el post del loop (un query loop de productos) o el de la plantilla de
 * producto (`$this->post_id`, que Bricks fija antes de pintar).
 */
final class EarnMessageElement extends SurfaceElement {

	/** @var string */
	public $name = 'acrwd-earn-message';

	/** @var string */
	public $icon = 'ti-star';

	/** @return string */
	public function get_label() {
		return esc_html__( 'Earn Points Message', 'australcode-points-rewards' );
	}

	public function tag(): string {
		return 'acrwd_earn_message';
	}

	protected function surface_controls(): array {
		return array(
			'product_id' => self::number_control( esc_html__( 'Product ID (0 = current product)', 'australcode-points-rewards' ), 0, PHP_INT_MAX, '0' ),
			'text'       => self::text_control(
				esc_html__( 'Message', 'australcode-points-rewards' ),
				esc_html__( 'Placeholders: {points}, {points_label}, {value}. Empty = the store’s wording.', 'australcode-points-rewards' ),
				'textarea'
			),
		);
	}

	protected function render_atts(): array {
		$atts = $this->atts();
		if ( empty( $atts['product_id'] ) ) {
			$id = (int) $this->post_id;
			if ( $id > 0 && 'product' === get_post_type( $id ) ) {
				$atts['product_id'] = (string) $id;
			}
		}
		return $atts;
	}

	protected function placeholder(): string {
		return esc_html__( 'Earn points message — shows the points a product earns here.', 'australcode-points-rewards' );
	}
}

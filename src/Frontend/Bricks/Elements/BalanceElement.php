<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend\Bricks\Elements;

use Australcode\Rewards\Frontend\Bricks\SurfaceElement;

defined( 'ABSPATH' ) || exit;

/** Bricks: el saldo del cliente (`[acrwd_balance]`). */
final class BalanceElement extends SurfaceElement {

	/** @var string */
	public $name = 'acrwd-balance';

	/** @var string */
	public $icon = 'ti-wallet';

	/** @return string */
	public function get_label() {
		return esc_html__( 'Points Balance', 'australcode-points-rewards' );
	}

	public function tag(): string {
		return 'acrwd_balance';
	}

	protected function surface_controls(): array {
		return array(
			'label'  => self::text_control(
				esc_html__( 'Custom label', 'australcode-points-rewards' ),
				esc_html__( '“yes” or empty = the store’s points label, “no” = no label, or your own text.', 'australcode-points-rewards' )
			),
			'value'  => array(
				'label' => esc_html__( 'Show what the balance is worth', 'australcode-points-rewards' ),
				'type'  => 'checkbox',
			),
			'format' => self::select_control(
				esc_html__( 'Format', 'australcode-points-rewards' ),
				array(
					'points' => esc_html__( 'Points (with label)', 'australcode-points-rewards' ),
					'number' => esc_html__( 'Number only', 'australcode-points-rewards' ),
					'money'  => esc_html__( 'Money value', 'australcode-points-rewards' ),
				)
			),
		);
	}

	protected function placeholder(): string {
		return esc_html__( 'Points balance — shows the logged-in customer’s balance here.', 'australcode-points-rewards' );
	}
}

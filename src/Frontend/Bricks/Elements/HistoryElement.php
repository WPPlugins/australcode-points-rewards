<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend\Bricks\Elements;

use Australcode\Rewards\Frontend\Bricks\SurfaceElement;

defined( 'ABSPATH' ) || exit;

/** Bricks: los últimos movimientos de puntos del cliente (`[acrwd_history]`). */
final class HistoryElement extends SurfaceElement {

	/** @var string */
	public $name = 'acrwd-history';

	/** @var string */
	public $icon = 'ti-list';

	/** @return string */
	public function get_label() {
		return esc_html__( 'Points History', 'australcode-points-rewards' );
	}

	public function tag(): string {
		return 'acrwd_history';
	}

	protected function surface_controls(): array {
		return array(
			'limit'      => self::number_control( esc_html__( 'Rows to show', 'australcode-points-rewards' ), 1, 100, '20' ),
			'title'      => self::text_control(
				esc_html__( 'Title', 'australcode-points-rewards' ),
				esc_html__( 'Empty = no title.', 'australcode-points-rewards' )
			),
			'empty_text' => self::text_control(
				esc_html__( 'Text when there is no activity yet', 'australcode-points-rewards' ),
				esc_html__( 'Empty = how points are earned.', 'australcode-points-rewards' )
			),
			'layout'     => self::select_control(
				esc_html__( 'Layout', 'australcode-points-rewards' ),
				array(
					'table' => esc_html__( 'Table', 'australcode-points-rewards' ),
					'list'  => esc_html__( 'List', 'australcode-points-rewards' ),
				)
			),
		);
	}

	protected function placeholder(): string {
		return esc_html__( 'Points history — shows the logged-in customer’s recent activity here.', 'australcode-points-rewards' );
	}
}

<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend\Bricks;

use Australcode\Rewards\Frontend\FrontendAssets;

defined( 'ABSPATH' ) || exit;

/**
 * La base de los elementos de Bricks del plugin: una superficie, un shortcode.
 *
 * - Sus controles SON los atributos del shortcode que llama (mismos nombres, mismos valores): los
 *   propios de la superficie (surface_controls()) y los comunes de SurfaceRenderer (`class`,
 *   `variant`, `align`, `accent`, `icon`). Lo cruza BricksElementosParidadTest.
 * - render() convierte los controles en atributos (atts()) y llama al callback del shortcode: el
 *   mismo render, los mismos hooks y el mismo CSS que `[tag …]`. Bricks pone su raíz alrededor.
 * - enqueue_scripts() asegura el CSS de la tienda: Bricks lo llama antes de pintar el elemento (y,
 *   en el iframe del editor, al registrarlo).
 * - En el editor, si la superficie no tiene nada que mostrar (sin carrito, sin pedido, sin producto),
 *   pinta el aviso de Bricks con lo que el elemento muestra ahí; con un cliente y datos, el render real.
 *
 * Esta clase y los elementos sólo se cargan con Bricks activo (Integration::boot()).
 */
abstract class SurfaceElement extends \Bricks\Element {

	/** @var string */
	public $category = Integration::CATEGORY;

	/** @var string */
	public $icon = 'ti-medall';

	/** El shortcode que pinta este elemento. */
	abstract public function tag(): string;

	/**
	 * Los controles propios de la superficie, por atributo.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	abstract protected function surface_controls(): array;

	/** Lo que muestra el elemento, para el aviso del editor cuando no hay nada que pintar. */
	abstract protected function placeholder(): string;

	/** @return string[] */
	public function get_keywords() {
		return array( 'australcode', 'points', 'rewards', 'loyalty' );
	}

	/** @return void */
	public function set_control_groups() {
		$this->control_groups['acrwd_settings']   = array(
			'title' => esc_html__( 'Settings', 'australcode-points-rewards' ),
			'tab'   => 'content',
		);
		$this->control_groups['acrwd_appearance'] = array(
			'title' => esc_html__( 'Appearance', 'australcode-points-rewards' ),
			'tab'   => 'content',
		);
	}

	/** @return void */
	public function set_controls() {
		foreach ( $this->contract_controls() as $key => $control ) {
			$this->controls[ $key ] = $control;
		}
	}

	/**
	 * Todos los controles del contrato: los propios (grupo «Settings») y los comunes («Appearance»).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function contract_controls(): array {
		$out = array();
		foreach ( $this->surface_controls() as $key => $control ) {
			$out[ $key ] = $control + array( 'group' => 'acrwd_settings' );
		}
		foreach ( self::common_controls() as $key => $control ) {
			$out[ $key ] = $control + array( 'group' => 'acrwd_appearance' );
		}
		return $out;
	}

	/**
	 * Los atributos comunes de SurfaceRenderer::COMMON, con los textos de los controles del bloque.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function common_controls(): array {
		return array(
			'variant' => array(
				'label'       => esc_html__( 'Style', 'australcode-points-rewards' ),
				'type'        => 'select',
				'options'     => array(
					'card'   => esc_html__( 'Card', 'australcode-points-rewards' ),
					'plain'  => esc_html__( 'Plain (no card)', 'australcode-points-rewards' ),
					'inline' => esc_html__( 'Inline with the text', 'australcode-points-rewards' ),
					'pill'   => esc_html__( 'Pill', 'australcode-points-rewards' ),
				),
				'placeholder' => esc_html__( 'Default', 'australcode-points-rewards' ),
			),
			'align'   => array(
				'label'       => esc_html__( 'Alignment', 'australcode-points-rewards' ),
				'type'        => 'select',
				'options'     => array(
					'start'  => esc_html__( 'Start', 'australcode-points-rewards' ),
					'center' => esc_html__( 'Center', 'australcode-points-rewards' ),
					'end'    => esc_html__( 'End', 'australcode-points-rewards' ),
				),
				'placeholder' => esc_html__( 'Default', 'australcode-points-rewards' ),
			),
			'accent'  => array(
				'label'       => esc_html__( 'Accent color', 'australcode-points-rewards' ),
				'type'        => 'color',
				'description' => esc_html__( 'The text on it is picked by contrast. Empty = the store’s accent.', 'australcode-points-rewards' ),
			),
			'icon'    => array(
				'label'       => esc_html__( 'Icon', 'australcode-points-rewards' ),
				'type'        => 'select',
				'options'     => array(
					'none' => esc_html__( 'None', 'australcode-points-rewards' ),
					'star' => esc_html__( 'Star', 'australcode-points-rewards' ),
					'gift' => esc_html__( 'Gift', 'australcode-points-rewards' ),
					'coin' => esc_html__( 'Coin', 'australcode-points-rewards' ),
					'tag'  => esc_html__( 'Tag', 'australcode-points-rewards' ),
				),
				'placeholder' => esc_html__( 'None', 'australcode-points-rewards' ),
			),
			'class'   => array(
				'label'       => esc_html__( 'CSS classes', 'australcode-points-rewards' ),
				'type'        => 'text',
				'description' => esc_html__( 'Extra classes on the rewards surface, separated by spaces.', 'australcode-points-rewards' ),
			),
		);
	}

	/**
	 * Los controles de este elemento como atributos de su shortcode. Un control vacío no viaja: manda
	 * el default del shortcode. `color` sale como hex; `checkbox`, como `yes`/`no`; `number`, como
	 * entero.
	 *
	 * @return array<string,string>
	 */
	public function atts(): array {
		$settings = is_array( $this->settings ) ? $this->settings : array();
		$out      = array();
		foreach ( $this->contract_controls() as $key => $control ) {
			$value = $settings[ $key ] ?? null;
			$type  = (string) ( $control['type'] ?? 'text' );
			if ( 'checkbox' === $type ) {
				$out[ $key ] = empty( $value ) ? 'no' : 'yes';
				continue;
			}
			if ( 'color' === $type ) {
				$value = Integration::accent_hex( $value );
			} elseif ( 'number' === $type ) {
				$value = is_numeric( $value ) ? (string) (int) $value : '';
			} else {
				$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			}
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/** @return void */
	public function enqueue_scripts() {
		FrontendAssets::ensure();
	}

	/** @return void */
	public function render() {
		$html = Integration::shortcode( $this->tag(), $this->render_atts() );
		if ( '' === trim( $html ) ) {
			// En el editor, el aviso de Bricks (que no imprime nada en el frontend).
			if ( Integration::in_builder() ) {
				$this->render_element_placeholder( array( 'title' => $this->placeholder() ) );
			}
			return;
		}
		echo '<div ' . $this->render_attributes( '_root' ) . '>' . $html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- la raíz la escapa Bricks; el HTML es el del shortcode, que escapa su plantilla y re-escapa lo filtrado (SurfaceRenderer).
	}

	/**
	 * Los atributos con los que se pinta: atts() y, si un elemento lo necesita, lo que sale del
	 * contexto de Bricks (el producto del loop).
	 *
	 * @return array<string,string>
	 */
	protected function render_atts(): array {
		return $this->atts();
	}

	/**
	 * Un control de texto.
	 *
	 * @return array<string,mixed>
	 */
	protected static function text_control( string $label, string $description = '', string $type = 'text' ): array {
		$control = array(
			'label' => $label,
			'type'  => $type,
		);
		if ( '' !== $description ) {
			$control['description'] = $description;
		}
		return $control;
	}

	/**
	 * Un control numérico.
	 *
	 * @return array<string,mixed>
	 */
	protected static function number_control( string $label, int $min, int $max, string $placeholder ): array {
		return array(
			'label'       => $label,
			'type'        => 'number',
			'min'         => $min,
			'max'         => $max,
			'step'        => 1,
			'placeholder' => $placeholder,
		);
	}

	/**
	 * Un select con sus opciones (valor del atributo => texto; PHP vuelve entera una clave «2»); el
	 * primero es el default.
	 *
	 * @param array<int|string,string> $options
	 * @return array<string,mixed>
	 */
	protected static function select_control( string $label, array $options ): array {
		return array(
			'label'       => $label,
			'type'        => 'select',
			'options'     => $options,
			'placeholder' => (string) reset( $options ),
		);
	}

	/**
	 * El control `heading_level` (2–4), el de los bloques.
	 *
	 * @return array<string,mixed>
	 */
	protected static function heading_level_control(): array {
		return self::select_control(
			esc_html__( 'Heading level', 'australcode-points-rewards' ),
			array(
				'2' => 'H2',
				'3' => 'H3',
				'4' => 'H4',
			)
		);
	}
}

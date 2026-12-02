<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Gutenberg duals of the customer-facing shortcodes (theme-builder canon:
 * every frontend surface ships as shortcode + block so FSE themes and
 * builders that consume blocks can embed it natively). Rendering is shared
 * with the Shortcodes class — single source of markup, SAME attribute names.
 *
 * 🔴 tienda/T-14 · ui/U-06. El bloque botaba su `className` (el panel «Clase(s) CSS adicional(es)»
 * aparecía y no hacía nada), `earn-message` no leía el producto del contexto (Query Loop), y el
 * saldo —un `<span>` suelto como hijo directo del contenido— se salía de la columna de un tema de
 * bloques, porque el layout «constrained» limita a los hijos de BLOQUE. Ahora cada bloque pasa las
 * clases de `get_block_wrapper_attributes()` a la raíz de su superficie, y el saldo va envuelto en
 * un `<p class="wp-block-acrwd-balance">` (el shortcode sigue inline: su uso es dentro de un párrafo).
 *
 * 1.6.0 (fase 2a): paridad completa con los shortcodes. Cada bloque declara en su block.json los
 * MISMOS atributos que su shortcode (`class` llega por `className`) más los comunes de
 * SurfaceRenderer, con sus controles en el inspector (assets/blocks/common/controls.js, compartido;
 * sin build). Bloques nuevos: `acrwd/earn-line`, `acrwd/order-points` y `acrwd/if-can-redeem` (un
 * contenedor con InnerBlocks, con el mismo criterio que el shortcode envolvente).
 * TiendaAtributosParidadTest cruza block.json, el código, Ayuda y docs/tienda-frontend.md.
 */
final class Blocks {

	/** El script compartido de los controles del inspector (dependencia de cada editor.js). */
	public const CONTROLS_HANDLE = 'acrwd-block-controls';

	public function __construct(
		private readonly Shortcodes $shortcodes,
		private readonly ?CartPointsNotice $notice = null,
		private readonly ?OrderPoints $order_points = null,
	) {
	}

	public function register(): void {
		add_action( 'init', array( $this, 'register_blocks' ) );
	}

	public function register_blocks(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return; // el shortcode sigue funcionando: nunca un fatal en un WP sin bloques.
		}
		self::register_controls_script();
		register_block_type( ACRWD_PATH . 'assets/blocks/balance', array( 'render_callback' => array( $this, 'render_balance' ) ) );
		register_block_type( ACRWD_PATH . 'assets/blocks/history', array( 'render_callback' => array( $this, 'render_history' ) ) );
		register_block_type( ACRWD_PATH . 'assets/blocks/earn-message', array( 'render_callback' => array( $this, 'render_earn_message' ) ) );
		register_block_type( ACRWD_PATH . 'assets/blocks/redeem', array( 'render_callback' => array( $this, 'render_redeem' ) ) );
		register_block_type( ACRWD_PATH . 'assets/blocks/earn-line', array( 'render_callback' => array( $this, 'render_earn_line' ) ) );
		register_block_type( ACRWD_PATH . 'assets/blocks/order-points', array( 'render_callback' => array( $this, 'render_order_points' ) ) );
		register_block_type( ACRWD_PATH . 'assets/blocks/if-can-redeem', array( 'render_callback' => array( $this, 'render_if_can_redeem' ) ) );
	}

	/**
	 * Registra (no encola) el script compartido del inspector: lo piden como dependencia los editor.js
	 * de todos los bloques, también los Pro. Versión = hash del archivo, como los editor.asset.php.
	 */
	public static function register_controls_script(): void {
		if ( wp_script_is( self::CONTROLS_HANDLE, 'registered' ) ) {
			return;
		}
		$asset = require ACRWD_PATH . 'assets/blocks/common/controls.asset.php';
		wp_register_script( self::CONTROLS_HANDLE, ACRWD_URL . 'assets/blocks/common/controls.js', (array) $asset['dependencies'], (string) $asset['version'], true );
		wp_set_script_translations( self::CONTROLS_HANDLE, 'australcode-points-rewards', ACRWD_PATH . 'languages' );
	}

	/**
	 * @param array<string,mixed> $attributes
	 */
	public function render_balance( array $attributes ): string {
		$clases = self::without_block_class( SurfaceRenderer::block_classes(), 'wp-block-acrwd-balance' );
		$html   = $this->shortcodes->render_balance( self::atts( $attributes, $clases ) );
		if ( '' === $html ) {
			return '';
		}
		// El saldo es inline: la alineación del bloque va en su párrafo (sin `align`, el de 1.5.7).
		$align = SurfaceRenderer::enum( $attributes['align'] ?? '', SurfaceRenderer::ALIGNS );
		return '<p class="wp-block-acrwd-balance' . ( '' !== $align ? ' acrwd-align-' . esc_attr( $align ) : '' ) . '">' . $html . '</p>';
	}

	/**
	 * @param array<string,mixed> $attributes
	 */
	public function render_earn_line( array $attributes ): string {
		return null === $this->notice ? '' : $this->notice->earn_line_shortcode( self::atts( $attributes, SurfaceRenderer::block_classes() ) );
	}

	/**
	 * @param array<string,mixed> $attributes
	 */
	public function render_order_points( array $attributes ): string {
		return null === $this->order_points ? '' : $this->order_points->shortcode( self::atts( $attributes, SurfaceRenderer::block_classes() ) );
	}

	/**
	 * El contenedor condicional: sus bloques internos, sólo para quien podría canjear hoy (el MISMO
	 * criterio que `[acrwd_if_can_redeem]`), envueltos en la raíz del bloque.
	 *
	 * @param array<string,mixed> $attributes
	 * @param string              $content    Los bloques internos ya pintados.
	 */
	public function render_if_can_redeem( array $attributes, $content = '' ): string {
		unset( $attributes );
		$inner = $this->shortcodes->render_if_can_redeem( array(), is_string( $content ) ? $content : '' );
		if ( '' === $inner ) {
			return '';
		}
		$wrapper = function_exists( 'get_block_wrapper_attributes' ) ? (string) get_block_wrapper_attributes() : 'class="wp-block-acrwd-if-can-redeem"';
		return '<div ' . $wrapper . '>' . $inner . '</div>';
	}

	/**
	 * @param array<string,mixed> $attributes
	 */
	public function render_history( array $attributes ): string {
		return $this->shortcodes->render_history( self::atts( $attributes, SurfaceRenderer::block_classes() ) );
	}

	/**
	 * Dentro de un Query Loop (o de la plantilla de producto) el producto es el del CONTEXTO, no el
	 * `global $product` del request.
	 *
	 * @param array<string,mixed> $attributes
	 * @param string              $content
	 * @param \WP_Block|null      $block
	 */
	public function render_earn_message( array $attributes, $content = '', $block = null ): string {
		unset( $content );
		$atts = self::atts( $attributes, SurfaceRenderer::block_classes() );
		if ( empty( $atts['product_id'] ) && $block instanceof \WP_Block && isset( $block->context['postId'] ) ) {
			$id = absint( $block->context['postId'] );
			if ( $id > 0 && 'product' === get_post_type( $id ) ) {
				$atts['product_id'] = $id;
			}
		}
		return $this->shortcodes->render_earn_message( $atts );
	}

	/**
	 * @param array<string,mixed> $attributes
	 */
	public function render_redeem( array $attributes ): string {
		return $this->shortcodes->render_redeem( self::atts( $attributes, SurfaceRenderer::block_classes() ) );
	}

	/**
	 * Los atributos del bloque con sus clases en `class`, el mismo nombre del shortcode.
	 *
	 * @param array<string,mixed> $attributes
	 * @return array<string,mixed>
	 */
	public static function atts( array $attributes, string $classes ): array {
		unset( $attributes['className'] );
		$attributes['class'] = trim( ( is_string( $attributes['class'] ?? null ) ? $attributes['class'] : '' ) . ' ' . $classes );
		return $attributes;
	}

	/** Quita una clase de una lista de clases. */
	private static function without_block_class( string $classes, string $drop ): string {
		$lista = preg_split( '/\s+/', $classes );
		return trim( implode( ' ', array_diff( false === $lista ? array() : $lista, array( $drop ) ) ) );
	}
}

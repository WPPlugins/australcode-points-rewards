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
 */
final class Blocks {

	public function __construct( private readonly Shortcodes $shortcodes ) {
	}

	public function register(): void {
		add_action( 'init', array( $this, 'register_blocks' ) );
	}

	public function register_blocks(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return; // el shortcode sigue funcionando: nunca un fatal en un WP sin bloques.
		}
		register_block_type( ACRWD_PATH . 'assets/blocks/balance', array( 'render_callback' => array( $this, 'render_balance' ) ) );
		register_block_type( ACRWD_PATH . 'assets/blocks/history', array( 'render_callback' => array( $this, 'render_history' ) ) );
		register_block_type( ACRWD_PATH . 'assets/blocks/earn-message', array( 'render_callback' => array( $this, 'render_earn_message' ) ) );
		register_block_type( ACRWD_PATH . 'assets/blocks/redeem', array( 'render_callback' => array( $this, 'render_redeem' ) ) );
	}

	/**
	 * @param array<string,mixed> $attributes
	 */
	public function render_balance( array $attributes ): string {
		$clases = self::without_block_class( SurfaceRenderer::block_classes(), 'wp-block-acrwd-balance' );
		$html   = $this->shortcodes->render_balance( self::atts( $attributes, $clases ) );
		return '' === $html ? '' : '<p class="wp-block-acrwd-balance">' . $html . '</p>';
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

<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend\Bricks;

use Australcode\Rewards\Frontend\Appearance;
use Australcode\Rewards\Frontend\Bricks\Elements\BalanceElement;
use Australcode\Rewards\Frontend\Bricks\Elements\EarnLineElement;
use Australcode\Rewards\Frontend\Bricks\Elements\EarnMessageElement;
use Australcode\Rewards\Frontend\Bricks\Elements\HistoryElement;
use Australcode\Rewards\Frontend\Bricks\Elements\OrderPointsElement;
use Australcode\Rewards\Frontend\Bricks\Elements\RedeemElement;
use Australcode\Rewards\Frontend\Bricks\Elements\ReferralElement;
use Australcode\Rewards\Frontend\Bricks\Elements\TierElement;

defined( 'ABSPATH' ) || exit;

/**
 * Bricks Builder (1.6.0, fase 2b): un elemento nativo por superficie, en la categoría «Australcode
 * Rewards», y las etiquetas dinámicas del plugin (DynamicTags).
 *
 * SÓLO CON BRICKS. Bricks es un tema: carga después de `plugins_loaded`, así que acá sólo se cuelga
 * `init` (prioridad 11, la que Bricks pide para registrar elementos: los suyos van en la 10) y ahí se
 * mira `BRICKS_VERSION` y `\Bricks\Elements`. Sin Bricks no se carga ningún archivo de elementos (sus
 * clases extienden `\Bricks\Element`: cargarlas sin Bricks sería un fatal) ni se cuelga nada más.
 *
 * Los elementos NO tienen markup propio: cada uno llama al callback de SU shortcode con sus controles
 * convertidos en atributos (mismos nombres y mismos valores; BricksElementosParidadTest cruza
 * controles y `shortcode_atts()`), y Bricks pone su raíz (`#brxe-…`) alrededor.
 *
 * Los de Tier y Referidos son Pro: sus archivos van en la cabecera `@fs_premium_only` y acá sólo se
 * registran si el archivo está (el free no los trae). Ningún código Pro en este archivo.
 */
final class Integration {

	/** La categoría del panel de elementos de Bricks. */
	public const CATEGORY = 'australcode-rewards';

	public function __construct( private readonly DynamicTags $tags ) {
	}

	public function register(): void {
		add_action( 'init', array( $this, 'boot' ), 11 );
	}

	/** Bricks está activo (el tema cargó su API). */
	public static function active(): bool {
		return defined( 'BRICKS_VERSION' ) && class_exists( '\\Bricks\\Elements' );
	}

	public function boot(): void {
		if ( ! self::active() ) {
			return;
		}
		$this->register_elements();
		$this->tags->register();
		add_filter( 'bricks/builder/i18n', array( $this, 'i18n' ) );
	}

	/**
	 * Nombre del elemento => clase. Los Pro, al final: su archivo puede no estar (el free).
	 *
	 * @return array<string,class-string>
	 */
	public static function elements(): array {
		return array(
			'acrwd-balance'      => BalanceElement::class,
			'acrwd-earn-message' => EarnMessageElement::class,
			'acrwd-earn-line'    => EarnLineElement::class,
			'acrwd-redeem'       => RedeemElement::class,
			'acrwd-history'      => HistoryElement::class,
			'acrwd-order-points' => OrderPointsElement::class,
			'acrwd-tier'         => TierElement::class,
			'acrwd-referral'     => ReferralElement::class,
		);
	}

	/** El archivo de un elemento (`Elements/<Clase>.php`). */
	public static function file( string $class ): string {
		$pos = strrpos( $class, '\\' );
		return __DIR__ . '/Elements/' . ( false === $pos ? $class : substr( $class, $pos + 1 ) ) . '.php';
	}

	public function register_elements(): void {
		foreach ( self::elements() as $name => $class ) {
			$file = self::file( $class );
			if ( is_readable( $file ) ) {
				\Bricks\Elements::register_element( $file, $name, $class );
			}
		}
	}

	/**
	 * El nombre de la categoría en el panel de elementos.
	 *
	 * @param mixed $i18n
	 * @return array<string,mixed>
	 */
	public function i18n( $i18n ): array {
		$i18n                   = is_array( $i18n ) ? $i18n : array();
		$i18n[ self::CATEGORY ] = esc_html__( 'Australcode Rewards', 'australcode-points-rewards' );
		return $i18n;
	}

	/** El editor de Bricks (la ventana del builder, su iframe o una llamada de render del builder). */
	public static function in_builder(): bool {
		return ( function_exists( 'bricks_is_builder' ) && bricks_is_builder() )
			|| ( function_exists( 'bricks_is_builder_call' ) && bricks_is_builder_call() );
	}

	/**
	 * El HTML de un shortcode del plugin, llamando a SU callback (el mismo render que `[tag …]`), o ''
	 * si el shortcode no está registrado (p. ej. uno Pro en el free).
	 *
	 * @param array<string,string> $atts
	 */
	public static function shortcode( string $tag, array $atts ): string {
		global $shortcode_tags;
		if ( ! is_array( $shortcode_tags ) || ! isset( $shortcode_tags[ $tag ] ) || ! is_callable( $shortcode_tags[ $tag ] ) ) {
			return '';
		}
		return (string) call_user_func( $shortcode_tags[ $tag ], $atts, '', $tag );
	}

	/**
	 * El valor del control de color de Bricks como hex `#rrggbb` (el atributo `accent`), o ''.
	 *
	 * Bricks guarda `{hex, rgb, raw, id}`; un color de la paleta puede venir sólo con su `id` y un
	 * `raw` que es una variable CSS: se busca su valor en la paleta. Lo que no es un color fijo
	 * (una variable sin valor en la paleta, `currentColor`) no tiene contraste que calcular: ''.
	 *
	 * @param mixed $value
	 */
	public static function accent_hex( $value ): string {
		if ( is_string( $value ) ) {
			return self::color_hex( $value );
		}
		if ( ! is_array( $value ) ) {
			return '';
		}
		foreach ( array( 'hex', 'rgb', 'raw', 'light' ) as $key ) {
			$hex = is_string( $value[ $key ] ?? null ) ? self::color_hex( $value[ $key ] ) : '';
			if ( '' !== $hex ) {
				return $hex;
			}
		}
		$id = is_string( $value['id'] ?? null ) ? $value['id'] : '';
		return '' !== $id ? self::palette_hex( $id ) : '';
	}

	/** Un hex (`#rgb`, `#rrggbb`) o un `rgb()`/`rgba()` como `#rrggbb`, o ''. */
	private static function color_hex( string $color ): string {
		$color = trim( $color );
		if ( 1 === preg_match( '/^rgba?\(\s*(\d{1,3})[\s,]+(\d{1,3})[\s,]+(\d{1,3})/i', $color, $m ) ) {
			return sprintf( '#%02x%02x%02x', min( 255, (int) $m[1] ), min( 255, (int) $m[2] ), min( 255, (int) $m[3] ) );
		}
		return (string) Appearance::hex( $color );
	}

	/** El color de la paleta de Bricks con ese id (su valor claro, su hex o su rgb), o ''. */
	private static function palette_hex( string $id ): string {
		$palettes = get_option( 'bricks_color_palette', array() );
		foreach ( is_array( $palettes ) ? $palettes : array() as $palette ) {
			foreach ( is_array( $palette['colors'] ?? null ) ? $palette['colors'] : array() as $color ) {
				if ( is_array( $color ) && ( $color['id'] ?? null ) === $id ) {
					unset( $color['id'] );
					return self::accent_hex( $color );
				}
			}
		}
		return '';
	}
}

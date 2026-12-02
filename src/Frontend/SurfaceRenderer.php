<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * El render compartido de TODA superficie de la tienda (canon §1 y §3, D7/ADR-019): shortcode,
 * bloque, Mi cuenta y widget pasan por acá, así que el cliente customiza una vez y aplica en todas
 * las vías.
 *
 * Los seis puntos de extensión, con `$surface` como primer discriminador (`balance`, `history`,
 * `earn-message`, `earn-line`, `order-points`, `redeem`, `rewards`, `rewards-summary`, `widget`,
 * `tier`, `referral`):
 *
 * - `acrwd_widget_atts`     (filter) los atributos resueltos, antes de buscar los datos;
 * - `acrwd_widget_data`     (filter) los datos resueltos, antes de pintar;
 * - `acrwd_wrapper_classes` (filter) las clases de la raíz;
 * - `acrwd_before_render` / `acrwd_after_render` (actions) markup antes y después de la raíz;
 * - `acrwd_widget_html`     (filter) el HTML final — escape hatch: si lo cambia, se re-escapa.
 *
 * Y asegura el CSS (FrontendAssets::ensure()) en el momento en que la superficie se pinta, venga de
 * donde venga (tienda/T-03, T-32).
 *
 * Los seis son API pública (§1): están en HelpPage::hooks_catalog() y en el readme desde 1.4.0.
 *
 * EL CONTRATO DE ATRIBUTOS (1.6.0). Todo shortcode y bloque que pinta una superficie acepta los
 * atributos COMUNES (`class`, `variant`, `align`, `accent`, `icon`) además de los suyos, y los
 * resuelve acá, igual en las tres vías (shortcode, bloque y, después, el elemento de Bricks):
 *
 * - `variant` (card · plain · inline · pill) y `align` (start · center · end) son clases de la raíz
 *   (`acrwd-v-*`, `acrwd-align-*`); `card` y `pill` suman además la pieza del kit.
 * - `accent` es un hex: sale como variables inline en la raíz (`--acrwd-accent`, y el texto encima
 *   DERIVADO por contraste con Appearance::accent_vars(), el mismo cálculo del panel).
 * - `icon` es un SVG propio de una lista cerrada, `aria-hidden`, a 1em y en `currentColor`.
 *
 * Todo se valida contra una lista blanca DESPUÉS del filtro `acrwd_widget_atts` (lo que se emite es
 * lo que se validó) y un valor inválido se ignora. Sin estos atributos el HTML es el de 1.5.7, byte a
 * byte (TiendaInstantaneaTest): ninguna tienda que actualiza ve diferencia.
 */
final class SurfaceRenderer {

	/** Los atributos comunes a toda superficie, con su default: el aspecto de 1.5.7. */
	public const COMMON = array(
		'class'   => '',
		'variant' => '',
		'align'   => '',
		'accent'  => '',
		'icon'    => '',
	);

	/** `variant` → las clases que suma a la raíz (la propia y, si existe, la pieza del kit). */
	public const VARIANTS = array(
		'card'   => array( 'acrwd-v-card', 'acfk-card' ),
		'plain'  => array( 'acrwd-v-plain' ),
		'inline' => array( 'acrwd-v-inline' ),
		'pill'   => array( 'acrwd-v-pill', 'acfk-pill' ),
	);

	public const ALIGNS = array( 'start', 'center', 'end' );

	/**
	 * Los iconos (24×24, un solo trazo con `evenodd`). Propios: sin fuentes ni dependencias. `none`
	 * y '' no pintan nada. Motivo real: Tigo Vape pintaba una estrella en `.acrwd-points-message` con
	 * un `::before` y una máscara en su CSS.
	 */
	public const ICONS = array(
		'star' => 'M12 2.5l2.9 6.1 6.6.8-4.9 4.6 1.3 6.6L12 17.3l-5.9 3.3 1.3-6.6-4.9-4.6 6.6-.8z',
		'gift' => 'M3 8h8v4H3zm10 0h8v4h-8zM4 13h7v8H4zm9 0h7v8h-7zM11 8C9.5 4.5 6 4.6 6.6 7.2 6.9 8 9 8 11 8zm2 0c1.5-3.5 5-3.4 4.4-.8C17.1 8 15 8 13 8z',
		'coin' => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 3a7 7 0 1 1 0 14 7 7 0 0 1 0-14zm-1 3h2v8h-2z',
		'tag'  => 'M3 3h8l10 10-8 8L3 11zm4.5 2.5a2 2 0 1 0 0 4 2 2 0 0 0 0-4z',
	);

	public function __construct( private readonly TemplateLoader $templates = new TemplateLoader() ) {
	}

	/**
	 * @param string                                             $surface La superficie.
	 * @param array<string,mixed>                                $atts    Atributos ya resueltos.
	 * @param callable(array<string,mixed>):?array<string,mixed> $data    Arma los datos (null = no pintar).
	 * @param string[]                                           $classes Clases base de la raíz.
	 * @param string|callable(array<string,mixed>):void          $view    Plantilla (`balance.php`) o un callable que imprime.
	 */
	public function render( string $surface, array $atts, callable $data, array $classes, string|callable $view ): string {
		/**
		 * Los atributos de una superficie, resueltos y saneados, antes de buscar sus datos.
		 *
		 * @hook acrwd_widget_atts filter ( array $atts, string $surface )
		 */
		$atts = self::sanitize_common( (array) apply_filters( 'acrwd_widget_atts', $atts, $surface ) );

		$datos = $data( $atts );
		if ( null === $datos ) {
			return '';
		}
		/**
		 * Los datos de una superficie, antes de pintarlos (ordenar, filtrar, agregar).
		 *
		 * @hook acrwd_widget_data filter ( array $data, string $surface, array $atts )
		 */
		$datos = (array) apply_filters( 'acrwd_widget_data', $datos, $surface, $atts );

		$extra = isset( $atts['class'] ) && is_string( $atts['class'] ) ? explode( ' ', $atts['class'] ) : array();
		/**
		 * Las clases de la raíz de una superficie.
		 *
		 * @hook acrwd_wrapper_classes filter ( string[] $classes, string $surface, array $atts )
		 */
		$lista = (array) apply_filters( 'acrwd_wrapper_classes', array_merge( $classes, self::common_classes( $atts ), $extra ), $surface, $atts );
		$clase = implode( ' ', array_unique( array_filter( array_map( static fn ( $c ): string => sanitize_html_class( (string) $c ), $lista ) ) ) );

		ob_start();
		/**
		 * Antes de la raíz de una superficie (markup propio del tema o del comerciante).
		 *
		 * @hook acrwd_before_render action ( string $surface, array $atts, array $data )
		 */
		do_action( 'acrwd_before_render', $surface, $atts, $datos );
		$vars = array(
			'surface' => $surface,
			'classes' => $clase,
			'atts'    => $atts,
			'data'    => $datos,
			'style'   => self::style( $atts ),
			'icon'    => self::icon_svg( (string) ( $atts['icon'] ?? '' ) ),
		);
		if ( is_string( $view ) ) {
			$this->templates->render( $view, $vars );
		} else {
			$view( $vars );
		}
		/**
		 * Después de la raíz de una superficie.
		 *
		 * @hook acrwd_after_render action ( string $surface, array $atts, array $data )
		 */
		do_action( 'acrwd_after_render', $surface, $atts, $datos );
		$html = (string) ob_get_clean();

		/**
		 * El HTML final de una superficie. Escape hatch: lo que devuelva se RE-ESCAPA con la lista
		 * de SurfaceRenderer::allowed_html() (formularios, ARIA de la barra y data-*).
		 *
		 * @hook acrwd_widget_html filter ( string $html, string $surface, array $atts, array $data )
		 */
		$filtrado = (string) apply_filters( 'acrwd_widget_html', $html, $surface, $atts, $datos );
		if ( $filtrado !== $html ) {
			$html = wp_kses( $filtrado, self::allowed_html() );
		}

		// El widget flotante trae su propia hoja, autosuficiente (FrontendAssets::ensure_widget()): no
		// arrastra el kit ni frontend.css a una página donde es lo único del plugin (peso, 1.6.0).
		if ( '' !== trim( $html ) && 'widget' !== $surface ) {
			FrontendAssets::ensure();
		}
		return $html;
	}

	/**
	 * Los atributos comunes validados contra su lista blanca: un valor fuera de la lista queda en ''
	 * (se ignora). Sólo toca las claves presentes: sin atributos, los hooks ven los de siempre.
	 *
	 * @param array<string,mixed> $atts
	 * @return array<string,mixed>
	 */
	public static function sanitize_common( array $atts ): array {
		if ( array_key_exists( 'variant', $atts ) ) {
			$atts['variant'] = self::enum( $atts['variant'], array_keys( self::VARIANTS ) );
		}
		if ( array_key_exists( 'align', $atts ) ) {
			$atts['align'] = self::enum( $atts['align'], self::ALIGNS );
		}
		if ( array_key_exists( 'icon', $atts ) ) {
			$atts['icon'] = self::enum( $atts['icon'], array_keys( self::ICONS ) );
		}
		if ( array_key_exists( 'accent', $atts ) ) {
			$atts['accent'] = is_string( $atts['accent'] ) ? (string) Appearance::hex( $atts['accent'] ) : '';
		}
		return $atts;
	}

	/**
	 * Un valor de una lista cerrada, o '' (minúsculas y sin espacios: `Card` vale `card`).
	 *
	 * @param mixed    $value
	 * @param string[] $allowed
	 */
	public static function enum( $value, array $allowed ): string {
		$value = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
		return in_array( $value, $allowed, true ) ? $value : '';
	}

	/**
	 * Las clases de `variant` y `align` (ya validados).
	 *
	 * @param array<string,mixed> $atts
	 * @return string[]
	 */
	public static function common_classes( array $atts ): array {
		$out     = array();
		$variant = (string) ( $atts['variant'] ?? '' );
		if ( isset( self::VARIANTS[ $variant ] ) ) {
			$out = self::VARIANTS[ $variant ];
		}
		$align = (string) ( $atts['align'] ?? '' );
		if ( in_array( $align, self::ALIGNS, true ) ) {
			$out[] = 'acrwd-align-' . $align;
		}
		return $out;
	}

	/**
	 * El `style` inline de la raíz: las variables del acento (Appearance::accent_vars(), re-validadas
	 * por Appearance::declarations()), o '' sin acento o con uno inválido.
	 *
	 * @param array<string,mixed> $atts
	 */
	public static function style( array $atts ): string {
		$accent = is_string( $atts['accent'] ?? null ) ? $atts['accent'] : '';
		return '' === $accent ? '' : rtrim( Appearance::declarations( Appearance::accent_vars( $accent ) ), ';' );
	}

	/** El SVG de un icono de la lista (`star`, `gift`, `coin`, `tag`), o '' (`none`, vacío o desconocido). */
	public static function icon_svg( string $icon ): string {
		if ( ! isset( self::ICONS[ $icon ] ) ) {
			return '';
		}
		return '<svg class="acrwd-icon" width="1em" height="1em" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path fill-rule="evenodd" d="' . self::ICONS[ $icon ] . '"/></svg>';
	}

	/**
	 * Un texto por instancia sin HTML (`title`, `empty_text`, `button_text`, una etiqueta): la
	 * política de las claves SIN HTML de `acrwd_text` (`sanitize_text_field`); la plantilla lo
	 * escapa además con `esc_html`.
	 *
	 * @param mixed $value
	 */
	public static function plain( $value ): string {
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	/**
	 * Un texto por instancia con marcadores (`text` de un shortcode o bloque): el valor del atributo
	 * se escapa PRIMERO con la política de las claves con HTML de `acrwd_text`
	 * (TextRegistry::sanitize_html()) y los marcadores se reemplazan DESPUÉS, con valores que el
	 * llamador ya escapó.
	 *
	 * @param array<string,string> $values `{marcador}` => fragmento ya escapado.
	 */
	public static function message( string $text, array $values ): string {
		return MessageTemplate::render( TextRegistry::sanitize_html( $text ), $values );
	}

	/**
	 * La raíz de una superficie que no tiene plantilla (`earn-line`, `order-points`): un párrafo con
	 * sus clases, su `style` y su icono, y el mensaje con el HTML de un post.
	 *
	 * @param array<string,mixed> $vars Lo que recibe una vista de render().
	 */
	public static function print_paragraph( array $vars ): void {
		$style = (string) ( $vars['style'] ?? '' );
		echo '<p class="' . esc_attr( (string) $vars['classes'] ) . '"' . ( '' !== $style ? ' style="' . esc_attr( $style ) . '"' : '' ) . '>'
			. (string) ( $vars['icon'] ?? '' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG fijo de icon_svg(), sin datos de nadie.
			. wp_kses_post( (string) ( $vars['data']['message'] ?? '' ) ) . '</p>';
	}

	/**
	 * El HTML que puede salir de una superficie: el de un post, más los formularios del canje, el
	 * ARIA de la barra de progreso (kses los borra: tienda/T-09), los `data-*` y el icono.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function allowed_html(): array {
		$tags = wp_kses_allowed_html( 'post' );
		$aria = array(
			'role'             => true,
			'aria-label'       => true,
			'aria-live'        => true,
			'aria-hidden'      => true,
			'aria-valuenow'    => true,
			'aria-valuemin'    => true,
			'aria-valuemax'    => true,
			'aria-describedby' => true,
			'hidden'           => true,
			'data-*'           => true,
			'class'            => true,
			'id'               => true,
			'style'            => true,
		);
		foreach ( array( 'div', 'span', 'p', 'a', 'section', 'nav', 'ul', 'li', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'h2', 'h3', 'h4', 'strong', 'label' ) as $tag ) {
			$tags[ $tag ] = array_merge( $tags[ $tag ] ?? array(), $aria );
		}
		$tags['a']      = array_merge( $tags['a'], array( 'href' => true ) );
		$tags['label']  = array_merge( $tags['label'], array( 'for' => true ) );
		$tags['td']     = array_merge( $tags['td'], array( 'data-label' => true ) );
		$tags['form']   = array_merge(
			$aria,
			array(
				'method' => true,
				'action' => true,
			)
		);
		$tags['input']  = array_merge(
			$aria,
			array(
				'type'     => true,
				'name'     => true,
				'value'    => true,
				'min'      => true,
				'max'      => true,
				'step'     => true,
				'readonly' => true,
			)
		);
		$tags['svg']    = array(
			'class'       => true,
			'width'       => true,
			'height'      => true,
			'viewbox'     => true,
			'fill'        => true,
			'aria-hidden' => true,
			'focusable'   => true,
		);
		$tags['path']   = array(
			'd'         => true,
			'fill-rule' => true,
		);
		$tags['button'] = array_merge(
			$aria,
			array(
				'type'           => true,
				'name'           => true,
				'value'          => true,
				'formnovalidate' => true,
			)
		);
		return $tags;
	}

	/** Los atributos de un bloque de este plugin: su `className` y los estilos de soporte, como clases. */
	public static function block_classes(): string {
		if ( ! function_exists( 'get_block_wrapper_attributes' ) ) {
			return '';
		}
		return 1 === preg_match( '/class="([^"]*)"/', (string) get_block_wrapper_attributes(), $m ) ? $m[1] : '';
	}
}

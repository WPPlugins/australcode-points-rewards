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
 * `earn-message`, `redeem`, `rewards`, `widget`, `tier`, `referral`):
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
 */
final class SurfaceRenderer {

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
		$atts = (array) apply_filters( 'acrwd_widget_atts', $atts, $surface );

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
		$lista = (array) apply_filters( 'acrwd_wrapper_classes', array_merge( $classes, $extra ), $surface, $atts );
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

		if ( '' !== trim( $html ) ) {
			FrontendAssets::ensure();
		}
		return $html;
	}

	/**
	 * El HTML que puede salir de una superficie: el de un post, más los formularios del canje, el
	 * ARIA de la barra de progreso (kses los borra: tienda/T-09) y los `data-*`.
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

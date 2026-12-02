<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * El override de plantillas de la tienda (canon §3, D7/ADR-019).
 *
 * Búsqueda: `<tema hijo>/acrwd/<plantilla>` → `<tema padre>/acrwd/<plantilla>` →
 * `plugin/templates/frontend/<plantilla>`, y el filtro `acrwd_locate_template` sobre la ruta
 * resuelta. Sólo plantillas PRESENTACIONALES: los datos llegan resueltos en `$acrwd` (sin queries
 * ni reglas de negocio adentro), así que la copia de un tema no puede romper el cálculo. Nunca se
 * hace override de plantillas de WooCommerce: esto es sólo el markup propio del plugin.
 *
 * Cada plantilla declara `@version X.Y.Z`. Si la copia del tema quedó atrás de ESA plantilla del
 * plugin, `outdated_overrides()` lo reporta y el admin avisa (Ajustes), en vez de romper en silencio
 * con el próximo update. Se compara plantilla por plantilla (1.6.0): con una sola versión para todas,
 * subir `balance.php` marcaba como vieja una copia intacta de `floating-widget.php`.
 *
 * `acrwd_locate_template` es API pública (§3): catalogado en HelpPage y en el readme desde 1.4.0.
 */
final class TemplateLoader {

	/**
	 * La versión más nueva entre las plantillas de este build (la de una plantilla se sube cuando
	 * cambia su contrato de datos). Es el respaldo de template_version().
	 */
	public const VERSION = '1.6.0';

	/** Subcarpeta del tema donde se buscan los overrides. */
	public const THEME_DIR = 'acrwd';

	/** Las plantillas que se pueden sobreescribir. */
	public const TEMPLATES = array( 'balance.php', 'history.php', 'earn-message.php', 'redeem-form.php', 'floating-widget.php', 'rewards-summary.php' );

	/** La ruta de la plantilla que manda (la del tema si existe), o '' si el nombre no es válido. */
	public function locate( string $name ): string {
		if ( ! in_array( $name, self::TEMPLATES, true ) ) {
			return '';
		}
		$path = self::plugin_path( $name );
		foreach ( $this->theme_dirs() as $dir ) {
			$candidate = $dir . '/' . self::THEME_DIR . '/' . $name;
			if ( is_readable( $candidate ) ) {
				$path = $candidate;
				break;
			}
		}

		/**
		 * La ruta de una plantilla de la tienda, después de buscarla en el tema.
		 *
		 * @hook acrwd_locate_template filter ( string $path, string $name )
		 *
		 * @param string $path Ruta absoluta resuelta.
		 * @param string $name Nombre de la plantilla (p. ej. `balance.php`).
		 */
		$filtered = (string) apply_filters( 'acrwd_locate_template', $path, $name );
		return is_readable( $filtered ) ? $filtered : self::plugin_path( $name );
	}

	/**
	 * Imprime una plantilla con sus datos. La plantilla recibe una sola variable, `$acrwd`.
	 *
	 * @param array<string,mixed> $acrwd Datos resueltos (`classes`, `data`, `atts`).
	 */
	public function render( string $name, array $acrwd ): void {
		$path = $this->locate( $name );
		if ( '' === $path ) {
			return;
		}
		( static function ( string $acrwd_template, array $acrwd ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- `$acrwd` es la variable que lee la plantilla incluida.
			include $acrwd_template;
		} )( $path, $acrwd );
	}

	/**
	 * Las copias del tema que quedaron atrás de la versión del plugin.
	 *
	 * @return array<string,array{theme:string,plugin:string,path:string}>
	 */
	public function outdated_overrides(): array {
		$out = array();
		foreach ( self::TEMPLATES as $name ) {
			foreach ( $this->theme_dirs() as $dir ) {
				$candidate = $dir . '/' . self::THEME_DIR . '/' . $name;
				if ( ! is_readable( $candidate ) ) {
					continue;
				}
				$theme  = self::version_of( $candidate );
				$plugin = self::template_version( $name );
				if ( '' === $theme || version_compare( $theme, $plugin, '<' ) ) {
					$out[ $name ] = array(
						'theme'  => '' === $theme ? '?' : $theme,
						'plugin' => $plugin,
						'path'   => $candidate,
					);
				}
				break; // la del tema hijo tapa a la del padre: es la única que se usa.
			}
		}
		return $out;
	}

	/** La `@version` de la plantilla que trae el plugin (VERSION si no la declara). */
	public static function template_version( string $name ): string {
		$version = is_readable( self::plugin_path( $name ) ) ? self::version_of( self::plugin_path( $name ) ) : '';
		return '' !== $version ? $version : self::VERSION;
	}

	/** Ruta de la plantilla que trae el plugin. */
	public static function plugin_path( string $name ): string {
		return ACRWD_PATH . 'templates/frontend/' . $name;
	}

	/** @return string[] Directorios del tema hijo y del padre, sin duplicar. */
	private function theme_dirs(): array {
		$dirs = array();
		if ( function_exists( 'get_stylesheet_directory' ) ) {
			$dirs[] = (string) get_stylesheet_directory();
			$dirs[] = (string) get_template_directory();
		}
		return array_values( array_unique( array_filter( $dirs ) ) );
	}

	/** La `@version` que declara una plantilla, o ''. */
	private static function version_of( string $path ): string {
		$head = (string) file_get_contents( $path, false, null, 0, 2048 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del tema.
		return 1 === preg_match( '/@version\s+([0-9][0-9.]*)/', $head, $m ) ? $m[1] : '';
	}
}

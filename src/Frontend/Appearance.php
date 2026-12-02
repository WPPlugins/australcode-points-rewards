<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Lo que el panel «Apariencia» (canon §5, ADR-019) y el esquema de color (D6, ADR-018) escriben en
 * el storefront: variables CSS inline, scopeadas a los fragmentos del plugin y colgadas del handle
 * de `frontend.css`. Nunca CSS regenerado a disco.
 *
 * Tres reglas que este archivo existe para cumplir:
 *
 * 1. **Sanitizar al emitir, además de al guardar.** Cada valor sale de una lista cerrada (enum) o
 *    de un hex de 6 dígitos que el VO ya validó, y se vuelve a validar acá antes de concatenarlo.
 *    Concatenar una opción cruda a un `<style>` es un XSS vía option.
 * 2. **El acento son DOS tokens, y el texto encima se DERIVA.** El comerciante (o el tema) elige un
 *    relleno; el color del texto sobre ese relleno no se elige: se calcula por contraste WCAG entre
 *    blanco y casi-negro. El amarillo `#FFEE58` de Twenty Twenty-Five con texto blanco da ~1,5:1;
 *    con este cálculo da ~15:1. Un color que hereda del tema nunca es el único responsable de un
 *    mínimo de contraste (canon frontend.md).
 * 3. **Especificidad (0,1,0)** (`.acrwd-scope`), la misma que el puente de `frontend.css`: el
 *    panel pisa los defaults del CSS por orden, y cualquier override del comerciante en su tema
 *    (`.acfk.acrwd-scope{…}`, (0,2,0), o una regla igual cargada después) pisa al panel.
 */
final class Appearance {

	/** Texto sobre un relleno claro. No es negro puro: es el mismo «casi negro» del kit de admin. */
	public const INK_DARK = '#1e1e1e';

	/** Texto sobre un relleno oscuro. */
	public const INK_LIGHT = '#ffffff';

	/** Separación (canon §5): Compacta / Normal / Cómoda. */
	private const GAP = array(
		'compact'     => '12px',
		'normal'      => '16px',
		'comfortable' => '24px',
	);

	/** Radio (canon §5): Recto / Suave / Redondeado. «Suave» es el del kit (10 px). */
	private const RADIUS = array(
		'square' => '0px',
		'soft'   => '10px',
		'round'  => '16px',
	);

	/**
	 * Las superficies de tarjeta en los esquemas forzados. Sólo tarjetas: un fragmento inline (el
	 * saldo dentro de un párrafo) o embebido en un panel ajeno (el control del carrito de Bloques)
	 * nunca recibe fondo propio (tienda/T-21).
	 */
	private const SCHEME = array(
		'light' => array(
			'bg' => '#ffffff',
			'fg' => '#1e1e1e',
		),
		'dark'  => array(
			'bg' => '#0f172a',
			'fg' => '#e2e8f0',
		),
	);

	/**
	 * El CSS inline completo para estos ajustes, o '' si no hay nada que decir (todo por defecto:
	 * el storefront hereda del tema y el acento es el del plugin, que ya está en `frontend.css`).
	 *
	 * @param string|null $theme_accent El color de marca que publica el tema (theme_accent()), o null.
	 */
	public static function inline_css( Settings $settings, ?string $theme_accent = null ): string {
		$vars = array();

		$accent = self::accent( $settings, $theme_accent );
		if ( null !== $accent ) {
			$vars = self::accent_vars( $accent );
		}

		$gap = self::GAP[ $settings->appearance_density ] ?? null;
		if ( null !== $gap && 'normal' !== $settings->appearance_density ) {
			$vars['--acrwd-gap'] = $gap;
		}
		$radius = self::RADIUS[ $settings->appearance_radius ] ?? null;
		if ( null !== $radius && 'soft' !== $settings->appearance_radius ) {
			$vars['--acrwd-radius'] = $radius;
		}

		$css = self::rule( $vars );
		return $css . self::scheme_css( $settings->scheme() );
	}

	/**
	 * Las variables de un esquema forzado (`light`/`dark`), o '' para `auto`.
	 *
	 * Público y estático porque `ui-pages.json` lo DECLARA (`oscuro_storefront.css`): la auditoría
	 * de UI mide la pasada oscura inyectando esta cadena, sin tocar la base del entorno. Dos copias
	 * divergen, así que un test afirma que la declarada y ésta son la misma.
	 */
	public static function scheme_css( string $scheme ): string {
		if ( ! isset( self::SCHEME[ $scheme ] ) ) {
			return '';
		}
		return self::rule(
			array(
				'--acrwd-_scheme-bg' => self::SCHEME[ $scheme ]['bg'],
				'--acrwd-_scheme-fg' => self::SCHEME[ $scheme ]['fg'],
			)
		);
	}

	/**
	 * El acento efectivo (hex en minúsculas), o null para dejar el del plugin.
	 *
	 * @param string|null $theme_accent El color de marca del tema, si lo publica.
	 */
	public static function accent( Settings $settings, ?string $theme_accent ): ?string {
		if ( 'theme' === $settings->appearance_accent ) {
			return null !== $theme_accent ? self::hex( $theme_accent ) : null;
		}
		if ( 'custom' === $settings->appearance_accent ) {
			$hex = self::hex( $settings->accent_color );
			return ( null !== $hex && Settings::DEFAULT_ACCENT !== $hex ) ? $hex : null;
		}
		return null;
	}

	/**
	 * El color de marca que publica el tema en theme.json, con la misma cadena de slugs que el kit
	 * (`primary` → `accent` → `accent-1`, medida en TT3/TT4/TT5), o null si no publica ninguno
	 * (Storefront y Astra clásico no publican presets de marca).
	 */
	public static function theme_accent(): ?string {
		if ( ! function_exists( 'wp_get_global_settings' ) ) {
			return null;
		}
		$palette = wp_get_global_settings( array( 'color', 'palette', 'theme' ) );
		if ( ! is_array( $palette ) ) {
			return null;
		}
		$by_slug = array();
		foreach ( $palette as $entry ) {
			if ( is_array( $entry ) && isset( $entry['slug'], $entry['color'] ) && is_string( $entry['color'] ) ) {
				$by_slug[ (string) $entry['slug'] ] = $entry['color'];
			}
		}
		foreach ( array( 'primary', 'accent', 'accent-1' ) as $slug ) {
			if ( isset( $by_slug[ $slug ] ) ) {
				$hex = self::hex( $by_slug[ $slug ] );
				if ( null !== $hex ) {
					return $hex;
				}
			}
		}
		return null;
	}

	/**
	 * Las variables de un acento: el relleno, el texto DERIVADO por contraste (regla 2) y, si el
	 * relleno es tan claro que no llega a 3:1 contra una pista clara, el de la barra de progreso.
	 * Vacío si el valor no es un hex. Lo usan el panel (inline_css()) y el atributo `accent` de cada
	 * superficie (SurfaceRenderer): un solo cálculo para las dos vías.
	 *
	 * @return array<string,string>
	 */
	public static function accent_vars( string $value ): array {
		$accent = self::hex( $value );
		if ( null === $accent ) {
			return array();
		}
		$vars = array(
			'--acrwd-accent'    => $accent,
			'--acrwd-on-accent' => self::on_color( $accent ),
		);
		// La barra de progreso NO lleva texto encima, pero su relleno tiene que contrastar 3:1
		// con su pista (casi blanca en un tema claro). Un acento claro no llega: la barra usa
		// entonces el color de texto derivado, que por construcción contrasta con el acento y
		// con la pista clara.
		if ( self::contrast( $accent, '#ffffff' ) < 3.0 ) {
			$vars['--acrwd-meter'] = self::on_color( $accent );
		}
		return $vars;
	}

	/**
	 * Las declaraciones `nombre:valor;` de unas variables, re-validadas al emitir (regla 1): un
	 * nombre que no sea `--acrwd-…` o un valor que no sea hex o px no sale.
	 *
	 * @param array<string,string> $vars
	 */
	public static function declarations( array $vars ): string {
		$decl = '';
		foreach ( $vars as $name => $value ) {
			if ( 1 !== preg_match( '/^--acrwd-_?[a-z][a-z0-9-]*$/', $name ) ) {
				continue;
			}
			if ( 1 !== preg_match( '/^(#[0-9a-f]{6}|\d{1,2}px)$/', $value ) ) {
				continue;
			}
			$decl .= $name . ':' . $value . ';';
		}
		return $decl;
	}

	/** El color de texto que más contrasta sobre $fill: casi-negro o blanco. */
	public static function on_color( string $fill ): string {
		return self::contrast( $fill, self::INK_LIGHT ) >= self::contrast( $fill, self::INK_DARK ) ? self::INK_LIGHT : self::INK_DARK;
	}

	/** Contraste WCAG 2.x entre dos hex de 6 dígitos (1 si alguno no es válido). */
	public static function contrast( string $a, string $b ): float {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		if ( null === $la || null === $lb ) {
			return 1.0;
		}
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/** Hex de 6 dígitos en minúsculas, o null. Acepta el corto de 3 que emite theme.json a veces. */
	public static function hex( string $value ): ?string {
		$value = strtolower( trim( $value ) );
		if ( 1 === preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $m ) ) {
			$value = '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}
		return 1 === preg_match( '/^#[0-9a-f]{6}$/', $value ) ? $value : null;
	}

	private static function luminance( string $hex ): ?float {
		$hex = self::hex( $hex );
		if ( null === $hex ) {
			return null;
		}
		$channel = static function ( string $pair ): float {
			$c = hexdec( $pair ) / 255;
			return $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
		};
		return 0.2126 * $channel( substr( $hex, 1, 2 ) ) + 0.7152 * $channel( substr( $hex, 3, 2 ) ) + 0.0722 * $channel( substr( $hex, 5, 2 ) );
	}

	/**
	 * Una regla `.acrwd-scope{…}` con las variables dadas, o '' si no hay ninguna. Cada nombre y
	 * cada valor se re-validan acá (regla 1): un valor que no sea hex, px o una clave conocida no
	 * se emite.
	 *
	 * @param array<string,string> $vars
	 */
	private static function rule( array $vars ): string {
		$decl = self::declarations( $vars );
		return '' === $decl ? '' : '.acrwd-scope{' . $decl . '}';
	}
}

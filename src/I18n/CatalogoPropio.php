<?php

declare(strict_types=1);

namespace Australcode\Rewards\I18n;

defined( 'ABSPATH' ) || exit;

/**
 * UN SOLO CATÁLOGO DE ESPAÑOL, y cualquier variante cae en él.
 *
 * Hasta 1.3.0 se empaquetaban es_ES y es_CL. Medido: 667 msgid cada uno y sólo DOS cadenas
 * realmente distintas («acá» vs «aquí»), o sea 190 KB de duplicado por dos palabras. Y el reparto
 * era peor que el tamaño: sólo esas dos variantes recibían el catálogo completo, mientras es_MX,
 * es_AR, es_CO y las otras ~17 locales de español caían al pack de la comunidad, que está medido
 * como incompleto. Ahora viaja es_ES —la variante neutra— y TODA locale `es_*` la usa.
 *
 * 🔴 El fallback NO es opcional al borrar es_CL. Sin él, una tienda en es_CL deja de encontrar su
 * .mo y cae al `$mofile` que resolvió el core — el pack incompleto, o inglés.
 *
 * POR QUÉ UNA CLASE Y NO UNA FUNCIÓN DEL MAIN FILE (ciclo/C-01). Vivía como
 * `function acrwd_catalogo_propio()` a nivel de archivo, y el free y el premium son el mismo main
 * file en dos carpetas: al comprar Pro con el free activo (o al borrar el free sobrante) WordPress
 * incluye la segunda copia con la primera cargada, y PHP enlaza una función de archivo AL COMPILAR,
 * antes de cualquier `return`: «Cannot redeclare function acrwd_catalogo_propio()». El comprador
 * pagaba y no podía activar. Una clase autoloadeada se carga una sola vez aunque haya dos copias,
 * y la próxima función global que alguien agregue al main file no vuelve a abrir el agujero porque
 * ya no hay ninguna (W5DobleCopiaMainFileTest).
 */
final class CatalogoPropio {

	private const DOMINIO = 'australcode-points-rewards';

	/**
	 * Engancha los dos resolvedores: el `.mo` del PHP y el JSON de las cadenas de JS.
	 */
	public static function register(): void {
		add_filter(
			'load_textdomain_mofile',
			static function ( string $mofile, string $domain ): string {
				return self::resolver( $mofile, $domain, 'mo' );
			},
			10,
			2
		);
		add_filter( 'load_script_translation_file', array( self::class, 'script_file' ), 10, 3 );
	}

	/**
	 * El catálogo propio de la locale si viaja; si no y la locale es un español, el neutro.
	 */
	public static function resolver( string $archivo, string $dominio, string $ext ): string {
		if ( self::DOMINIO !== $dominio ) {
			return $archivo;
		}

		$locale = determine_locale();
		$propio = ACRWD_PATH . 'languages/' . $dominio . '-' . $locale . '.' . $ext;
		if ( is_readable( $propio ) ) {
			return $propio;
		}

		// Cualquier español que no traiga catálogo propio usa el neutro.
		if ( 'es' === $locale || str_starts_with( $locale, 'es_' ) ) {
			$neutro = ACRWD_PATH . 'languages/' . $dominio . '-es_ES.' . $ext;
			if ( is_readable( $neutro ) ) {
				return $neutro;
			}
		}

		return $archivo;
	}

	/**
	 * Lo mismo para las cadenas de JS.
	 *
	 * `wp_set_script_translations()` resuelve por su PROPIO filtro y por nombre de archivo
	 * `-{locale}-{md5}.json`, así que el fallback del .mo no lo cubre: sin esta rama el bloque del
	 * carrito quedaría en inglés en toda locale de español sin catálogo propio, con el resto de la
	 * pantalla traducida. El md5 es del path del archivo fuente, no del locale, así que el JSON de
	 * es_ES sirve tal cual.
	 *
	 * @param mixed $file   Ruta que resolvió el core (string), o false.
	 * @param mixed $handle Handle del script.
	 * @param mixed $domain Text domain.
	 * @return mixed
	 */
	public static function script_file( $file, $handle, $domain ) {
		unset( $handle );
		if ( ! is_string( $file ) || ! is_string( $domain ) || self::DOMINIO !== $domain ) {
			return $file;
		}

		$locale = determine_locale();
		if ( 'es' !== $locale && ! str_starts_with( $locale, 'es_' ) ) {
			return $file;
		}
		if ( is_readable( $file ) ) {
			return $file;
		}

		$neutro = str_replace( '-' . $locale . '-', '-es_ES-', $file );

		return ( $neutro !== $file && is_readable( $neutro ) ) ? $neutro : $file;
	}
}

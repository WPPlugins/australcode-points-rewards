<?php
/**
 * Australcode Frontend Kit — loader con arbitraje de versión entre hermanos.
 *
 * EL PROBLEMA QUE RESUELVE (P0). Cada plugin shipea su propia copia del kit en
 * `assets/acfk/frontend-kit.css` y todos la encolan bajo un handle compartido,
 * para que tres plugins Australcode en una misma PDP no sirvan tres copias de
 * card/button/field. Pero `wp_enqueue_style()` sobre un handle YA REGISTRADO es
 * un **no-op silencioso**: gana el que llegó primero. Si el plugin A trae el kit
 * v1.0.3 y el B v1.2.0 y A carga antes, B renderiza sin los primitivos que
 * v1.2.0 agregó — sin error, sin warning, sin log, en el sitio del cliente.
 *
 * El Admin Kit nunca necesitó esto: su README prohíbe encolarlo fuera de las
 * pantallas del propio plugin, así que los hermanos no co-ocurren. En el
 * storefront co-ocurren POR DISEÑO.
 *
 * CÓMO. Cada plugin OFRECE su copia (prioridad 5) y el loader registra la más
 * alta (prioridad 6). Highest-wins es seguro porque el contrato del kit es
 * ADITIVO dentro de un major: los primitivos no se quitan ni cambian de
 * contrato, así que la versión más nueva satisface a todos los oferentes.
 *
 * POR QUÉ LAS OFERTAS VAN EN UN GLOBAL Y NO EN UN STATIC. La copia del loader
 * que gana es la del plugin que cargue primero, que no es necesariamente la más
 * nueva — o sea el mismo problema un nivel más arriba. Con un global, no
 * importa qué copia del loader definió las funciones: TODAS las ofertas
 * aterrizan en el mismo lugar y el arbitraje ve el conjunto completo. Por eso
 * esta lógica debe mantenerse simple y estable entre versiones.
 *
 * USO desde el plugin:
 *
 *     add_action( 'wp_enqueue_scripts', function () {
 *         if ( ! mi_plugin_tiene_superficie_en_esta_pagina() ) {
 *             return; // enqueue condicional: theme-builder-compatibility.md §1.4
 *         }
 *         acfk_offer( '1.0.0', plugins_url( 'assets/acfk/frontend-kit.css', MI_PLUGIN_FILE ) );
 *     }, 5 );
 *
 *     // Y el CSS de dominio del plugin declara la dependencia:
 *     wp_enqueue_style( 'acprv', $url, array( 'acfk-kit' ), $ver );
 *
 * @package Australcode\FrontKit
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'ACFK_HANDLE' ) ) {
	define( 'ACFK_HANDLE', 'acfk-kit' );
}

if ( ! function_exists( 'acfk_offer' ) ) {
	/**
	 * Ofrece una copia del Frontend Kit para el arbitraje.
	 *
	 * Llamar en `wp_enqueue_scripts` con prioridad 5, y SOLO cuando el plugin
	 * va a renderizar algo en esta página.
	 *
	 * @param string $version Versión del kit que shipea este plugin (ej. '1.0.0').
	 * @param string $url     URL absoluta a su copia de frontend-kit.css.
	 * @return void
	 */
	function acfk_offer( $version, $url ) {
		if ( ! is_string( $version ) || '' === $version || ! is_string( $url ) || '' === $url ) {
			return;
		}
		if ( ! isset( $GLOBALS['acfk_offers'] ) || ! is_array( $GLOBALS['acfk_offers'] ) ) {
			$GLOBALS['acfk_offers'] = array();
		}
		$GLOBALS['acfk_offers'][] = array(
			'version' => $version,
			'url'     => $url,
		);
	}
}

if ( ! function_exists( 'acfk_ensure' ) ) {
	/**
	 * Asegura el kit cuando ya pasó el arbitraje.
	 *
	 * Los shortcodes y los bloques se renderizan DURANTE el contenido, mucho
	 * después de `wp_enqueue_scripts`, así que no pueden participar del
	 * arbitraje: para entonces el ganador ya se decidió. WordPress admite
	 * encolar tarde (lo imprime en el footer), y esta función es la vía
	 * soportada para ese caso.
	 *
	 * Si el handle YA está registrado no se pisa: significa que el arbitraje
	 * corrió y eligió, y esa elección vale más que la copia de quien llega
	 * tarde. Si no está, se registra esta copia — no hay con quién competir.
	 *
	 * @param string $version Versión del kit que shipea este plugin.
	 * @param string $url     URL absoluta a su copia de frontend-kit.css.
	 * @return void
	 */
	function acfk_ensure( $version, $url ) {
		if ( ! wp_style_is( ACFK_HANDLE, 'registered' ) ) {
			wp_register_style( ACFK_HANDLE, $url, array(), $version );
		}
		if ( ! wp_style_is( ACFK_HANDLE, 'enqueued' ) ) {
			wp_enqueue_style( ACFK_HANDLE );
		}
	}
}

if ( ! function_exists( 'acfk_register_winner' ) ) {
	/**
	 * Registra y encola la copia más nueva de las ofrecidas.
	 *
	 * Corre en prioridad 6: después de las ofertas (5) y antes de que los
	 * plugins encolen su CSS de dominio con dependencia de `acfk-kit` (10).
	 *
	 * @return void
	 */
	function acfk_register_winner() {
		$offers = isset( $GLOBALS['acfk_offers'] ) ? $GLOBALS['acfk_offers'] : array();
		if ( empty( $offers ) ) {
			return; // Ningún plugin tiene superficie en esta página: no se sirve nada.
		}

		$best = null;
		foreach ( $offers as $offer ) {
			if ( null === $best || version_compare( $offer['version'], $best['version'], '>' ) ) {
				$best = $offer;
			}
		}

		// Ya registrado por otra vía (o por una corrida previa en la misma
		// request): no se pisa. `wp_style_is` distingue registrado de encolado.
		if ( ! wp_style_is( ACFK_HANDLE, 'registered' ) ) {
			wp_register_style( ACFK_HANDLE, $best['url'], array(), $best['version'] );
		}
		wp_enqueue_style( ACFK_HANDLE );

		/**
		 * Permite al comerciante o a un dev inspeccionar el arbitraje.
		 *
		 * Útil para diagnosticar «por qué mi widget se ve viejo»: expone qué
		 * copia ganó y contra cuántas competía.
		 *
		 * @param array $best   Oferta ganadora (version, url).
		 * @param array $offers Todas las ofertas de esta request.
		 */
		do_action( 'acfk_kit_registered', $best, $offers );
	}

	add_action( 'wp_enqueue_scripts', 'acfk_register_winner', 6 );
}

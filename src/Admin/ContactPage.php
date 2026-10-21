<?php

declare(strict_types=1);

namespace Australcode\Rewards\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * «Contact Us» — la única pantalla del menú que no era nuestra.
 *
 * QUÉ DEFECTO CIERRA. `wp-ui-auditor/A-9`, medido el 2026-08-30: la página se servía como
 * el iframe pelado del SDK de Freemius —`hasAcds: false`, cero `h1`/`h2` en
 * `#wpbody-content`, sin el «← Dashboard» que llevan las otras doce—. Es la pantalla a la
 * que llega quien tiene un problema, o sea el peor momento para que el plugin parezca otro.
 *
 * NADA DE NUESTRO CÓDIGO LA REGISTRA: `grep` sobre `plugin/src/` no encuentra una sola
 * línea. La monta el SDK, y por eso el enganche es un filtro suyo —`templates/contact.php`,
 * `class-freemius.php:23613`— al que se llega por `add_filter()` de la propia instancia,
 * que le antepone el afijo del módulo. Se antepone la cabecera al HTML del SDK y el iframe
 * NO se toca: el formulario sigue siendo el suyo, con su sesión y su nonce.
 *
 * El CSS del kit ya se encolaba acá sin que nadie lo notara: `AssetLoader::enqueue()` abre
 * con `str_contains( $hook, 'acrwd' )` y el hook de esta pantalla es
 * `…_page_acrwd-contact`. Lo que faltaba era el marcado, no la hoja de estilos — por eso
 * `hasAcds` medía `false` sobre el DOM y no sobre la red.
 *
 * Free: la pantalla existe en los dos builds, así que esta clase también.
 */
final class ContactPage {

	use RendersPageHeader;

	public function register(): void {
		// La instancia es un global del SDK y puede ser null: el propio bootstrap degrada a
		// null cuando la SDK no se eligió a sí misma (`australcode-points-rewards.php:168`).
		// Sin ella no hay pantalla que envolver, y tampoco hay error que reportar.
		if ( ! function_exists( 'acrwd_fs' ) ) {
			return;
		}
		$fs = acrwd_fs();
		if ( null === $fs ) {
			return;
		}

		$fs->add_filter( 'templates/contact.php', array( $this, 'prepend_header' ) );
	}

	/**
	 * Antepone la cabecera de la familia al template del SDK.
	 *
	 * @param string $html El template ya renderizado por el SDK. Se devuelve intacto detrás
	 *                     de la cabecera; esta función no lo parsea ni lo reescribe.
	 */
	public function prepend_header( string $html ): string {
		ob_start();
		// El wrapper se abre y se cierra acá: el template del SDK trae el suyo, y anidarlos
		// dejaría la cabecera dentro de la caja del iframe en vez de encima.
		echo '<div class="wrap acds-root acrwd-page"><div class="acds-wrap">';
		$this->render_page_header(
			__( 'Contact us', 'australcode-points-rewards' ),
			__( 'Questions about your licence, a bug, or something that does not add up? Write to us here and we answer by email.', 'australcode-points-rewards' ),
			$this->dashboard_back_action()
		);
		echo '</div></div>';

		return (string) ob_get_clean() . $html;
	}
}

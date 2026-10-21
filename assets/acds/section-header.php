<?php
/**
 * Australcode Admin Kit — section header (Opción 2 / app-bar, la app-bar (Opción 2)).
 *
 * Hermano de page-header.php. El page-header es la barra de identidad del
 * PLUGIN (icon-256 del producto + nombre EN constante + versión + tabs); este
 * parcial es el encabezado de la VISTA dentro del contenido: nombre de sección
 * (H2) + lede + acciones. Universal — funciona con o sin tabs (no depende del
 * tab activo, así que un plugin sin tabs lo usa igual).
 *
 * Va DESPUÉS del page-header + su <hr class="wp-header-end">.
 *
 * Espera (con defaults seguros):
 *   $acds_section_title   string  — nombre de la vista/sección (H2). Ya traducido por el caller.
 *   $acds_section_lede    string  — opcional: descripción 1 frase (ya traducida).
 *   $acds_section_actions string  — opcional: HTML de acciones (botones), ya escapado.
 *
 * SIN strings traducibles propios (recibe todo del caller ya traducido) → este
 * parcial NO lleva text domain, no toca el sentinel de build-kit.sh.
 *
 * Cuerpo en function-scope (IIFE + get_defined_vars): los locales del parcial
 * viven en el closure, NO en el scope global del include → 0
 * WordPress.NamingConventions.PrefixAllGlobals en el plugin consumidor,
 * igual que page-header.php. El host setea $acds_section_* y hace require;
 * get_defined_vars() se los pasa al closure como $acds_ctx.
 *
 * @package Australcode\AdminKit
 */

defined( 'ABSPATH' ) || exit;

( static function ( array $acds_ctx ): void {
	$acds_section_title   = isset( $acds_ctx['acds_section_title'] ) ? $acds_ctx['acds_section_title'] : '';
	$acds_section_lede    = isset( $acds_ctx['acds_section_lede'] ) ? $acds_ctx['acds_section_lede'] : '';
	$acds_section_actions = isset( $acds_ctx['acds_section_actions'] ) ? $acds_ctx['acds_section_actions'] : '';

	if ( '' === $acds_section_title && '' === $acds_section_actions ) {
		return; // Nada que renderear.
	}
	?>
	<div class="acds-section-head">
		<div class="acds-section-head__main">
			<?php if ( '' !== $acds_section_title ) : ?>
				<h2 class="acds-section-title"><?php echo esc_html( $acds_section_title ); ?></h2>
			<?php endif; ?>
			<?php if ( '' !== $acds_section_lede ) : ?>
				<p class="acds-section-lede"><?php echo esc_html( $acds_section_lede ); ?></p>
			<?php endif; ?>
		</div>
		<?php
		if ( '' !== $acds_section_actions ) :
			// WP.org §EscapeOutput: el caller arma el HTML de acciones (botones/links/
			// iconos SVG, con sus partes dinámicas ya escapadas), pero "confiar en el
			// caller" no es aceptable para el scanner — se filtra por wp_kses() con una
			// allowlist de acciones de admin (post tags + button + SVG inline).
			$acds_actions_allowed = array_merge(
				wp_kses_allowed_html( 'post' ),
				array(
					'button'   => array(
						'type'          => true,
						'class'         => true,
						'id'            => true,
						'title'         => true,
						'name'          => true,
						'value'         => true,
						'disabled'      => true,
						'tabindex'      => true,
						'style'         => true,
						'role'          => true,
						'data-target'   => true,
						'data-order-id' => true,
						'data-id'       => true,
						'data-action'   => true,
						'data-count'    => true,
						'aria-hidden'   => true,
						'aria-label'    => true,
						'aria-expanded' => true,
					),
					'svg'      => array(
						'class'           => true,
						'width'           => true,
						'height'          => true,
						'viewbox'         => true,
						'fill'            => true,
						'stroke'          => true,
						'stroke-width'    => true,
						'stroke-linecap'  => true,
						'stroke-linejoin' => true,
						'aria-hidden'     => true,
						'focusable'       => true,
						'role'            => true,
						'xmlns'           => true,
					),
					'path'     => array(
						'd'               => true,
						'fill'            => true,
						'stroke'          => true,
						'stroke-width'    => true,
						'stroke-linecap'  => true,
						'stroke-linejoin' => true,
					),
					'rect'     => array(
						'x'      => true,
						'y'      => true,
						'width'  => true,
						'height' => true,
						'rx'     => true,
						'ry'     => true,
						'fill'   => true,
					),
					'circle'   => array(
						'cx'           => true,
						'cy'           => true,
						'r'            => true,
						'fill'         => true,
						'stroke'       => true,
						'stroke-width' => true,
					),
					'line'     => array(
						'x1'             => true,
						'y1'             => true,
						'x2'             => true,
						'y2'             => true,
						'stroke'         => true,
						'stroke-width'   => true,
						'stroke-linecap' => true,
					),
					'polyline' => array(
						'points'          => true,
						'fill'            => true,
						'stroke'          => true,
						'stroke-width'    => true,
						'stroke-linecap'  => true,
						'stroke-linejoin' => true,
					),
					'polygon'  => array(
						'points' => true,
						'fill'   => true,
						'stroke' => true,
					),
					'g'        => array(
						'fill'   => true,
						'stroke' => true,
						'class'  => true,
					),
				)
			);
			?>
			<div class="acds-section-actions"><?php echo wp_kses( $acds_section_actions, $acds_actions_allowed ); ?></div>
		<?php endif; ?>
	</div>
	<?php
} )( get_defined_vars() );

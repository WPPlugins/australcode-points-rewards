<?php
/**
 * Australcode Admin Kit — page header canónico (el page header canonico + el cierre con `<hr class="wp-header-end">`).
 *
 * Template parcial copiable: el plugin lo incluye con sus variables o lo
 * adapta a su view layer. Estructura: app-icon del producto (icon-256, la app-bar (Opción 2)) +
 * título + versión + acciones + <hr class="wp-header-end"> (el cierre con `<hr class="wp-header-end">`: sin él, WP
 * inyecta los admin notices DENTRO del header flex y rompe el layout).
 *
 * Espera (con defaults seguros):
 *   $acds_title    string  — nombre display del plugin (ej. 'Australcode Uniform Images')
 *   $acds_version  string  — versión (ej. '1.2.0')
 *   $acds_lede     string  — opcional: descripción 1 frase (§7.quinquies: lede SIEMPRE presente, ≤2 líneas, ≤720px)
 *   $acds_mark_url string  — URL al app-icon del producto (assets/acds/icons/icon-256-<slug>.svg, la app-bar (Opción 2)); NO el mark de familia `>_`. La familia la carga la firma verde dentro del icono.
 *   $acds_actions  string  — HTML opcional de acciones (botones), ya escapado
 *   $acds_tabs     array   — opcional: [ ['label'=>..., 'url'=>..., 'active'=>bool], ... ]
 *
 * El wrapper de la página debe ser: <div class="acds-root"><div class="acds-wrap"> …
 *
 * Cuerpo en function-scope (IIFE + get_defined_vars): los locales del parcial
 * viven en el closure, NO en el scope global del include → elimina
 * WordPress.NamingConventions.PrefixAllGlobals (~25 warnings) en TODO plugin
 * consumidor, sin depender de su prefix-allowlist. El contrato NO
 * cambia: el host sigue seteando $acds_* y haciendo require; get_defined_vars()
 * se los pasa al closure como $acds_ctx.
 *
 * @package Australcode\AdminKit
 */

defined( 'ABSPATH' ) || exit;

( static function ( array $acds_ctx ): void {
	$acds_title    = isset( $acds_ctx['acds_title'] ) ? $acds_ctx['acds_title'] : '';
	$acds_version  = isset( $acds_ctx['acds_version'] ) ? $acds_ctx['acds_version'] : '';
	$acds_lede     = isset( $acds_ctx['acds_lede'] ) ? $acds_ctx['acds_lede'] : '';
	$acds_mark_url = isset( $acds_ctx['acds_mark_url'] ) ? $acds_ctx['acds_mark_url'] : '';
	$acds_actions  = isset( $acds_ctx['acds_actions'] ) ? $acds_ctx['acds_actions'] : '';
	$acds_tabs     = isset( $acds_ctx['acds_tabs'] ) && is_array( $acds_ctx['acds_tabs'] ) ? $acds_ctx['acds_tabs'] : array();
	?>
	<header class="acds-page-header">
		<?php if ( $acds_mark_url ) : ?>
			<img class="acds-page-header__mark" src="<?php echo esc_url( $acds_mark_url ); ?>" alt="" width="26" height="26" />
		<?php endif; ?>
		<h1 class="acds-page-header__title"><?php echo esc_html( $acds_title ); ?></h1>
		<?php if ( $acds_version ) : ?>
			<span class="acds-page-header__version acds-mono">v<?php echo esc_html( $acds_version ); ?></span>
		<?php endif; ?>
		<?php
		if ( $acds_actions ) :
			// WP.org §EscapeOutput: el caller arma el HTML de acciones (botones/links/
			// iconos SVG, con sus partes dinámicas ya escapadas), pero "confiar en el
			// caller" no es aceptable para el scanner — se filtra por wp_kses() con una
			// allowlist de acciones de admin (post tags + button + SVG inline). Espeja
			// section-header.php (mismo tipo de contenido: acciones de la barra).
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
			<div class="acds-page-header__actions"><?php echo wp_kses( $acds_actions, $acds_actions_allowed ); ?></div>
		<?php endif; ?>
		<?php if ( $acds_lede ) : ?>
			<p class="acds-page-header__lede"><?php echo esc_html( $acds_lede ); ?></p>
		<?php endif; ?>
	</header>
	<?php if ( $acds_tabs ) : ?>
		<nav class="acds-tabs">
			<?php foreach ( $acds_tabs as $acds_tab ) : ?>
				<a class="acds-tabs__tab"
					aria-selected="<?php echo ! empty( $acds_tab['active'] ) ? 'true' : 'false'; ?>"
					href="<?php echo esc_url( $acds_tab['url'] ); ?>"><?php echo esc_html( $acds_tab['label'] ); ?></a>
			<?php endforeach; ?>
		</nav>
	<?php endif; ?>
	<hr class="wp-header-end" /><?php // el cierre con `<hr class="wp-header-end">`: los admin notices de WP se reubican aquí, no dentro del header. ?>
	<?php
} )( get_defined_vars() );

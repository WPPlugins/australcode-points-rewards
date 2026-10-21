<?php

declare(strict_types=1);

namespace Australcode\Rewards\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * El primitivo de aviso del DS, en un solo lugar.
 *
 * 🔴 QUÉ DEFECTO CIERRA. `.acds-notice` trae 4 variantes semánticas, slot de icono,
 * título, cuerpo y acciones — y tenía UN consumidor real en todo el plugin, un banner
 * estático. Las 7 rutas de feedback transaccional usaban chrome de WP core con un `<p>`
 * pelado: `border-radius: 0px` dentro de un layout donde toda superficie usa el radio del
 * DS. El momento de mayor carga emocional —el instante después de actuar— era justo el que
 * se veía stock. Un primitivo que el producto no consume no es un primitivo: es CSS muerto
 * que igual viaja en el ZIP.
 *
 * Va aparte de `RendersFlash` porque hay DOS clientes: la pantalla que confirma por
 * transient y la que confirma por query flag. Fundirlos obligaba a la segunda a declarar un
 * `FLASH_PREFIX` que no usa.
 */
trait RendersNotice {

	/**
	 * Emite un aviso con el primitivo del DS.
	 *
	 * @param string $tipo    Una de las 4 variantes del primitivo: info|success|warning|error.
	 * @param string $mensaje Texto ya traducido; se escapa acá.
	 * @param string $id      Opcional. Id del nodo, para que un campo pueda apuntarle con
	 *                        `aria-describedby`. Vacío = sin id, que es el caso normal: un
	 *                        aviso al que nadie apunta no gana nada con tener uno.
	 */
	protected function render_notice( string $tipo, string $mensaje, string $id = '' ): void {
		if ( '' === $mensaje ) {
			return;
		}
		$variantes = array( 'info', 'success', 'warning', 'error' );
		$tipo      = in_array( $tipo, $variantes, true ) ? $tipo : 'info';

		// `role` según la urgencia: un error interrumpe al lector de pantalla, una
		// confirmación espera su turno. Sin esto el aviso o no se anuncia, o interrumpe de
		// más — las dos fallas son invisibles para quien no usa lector.
		$rol = 'error' === $tipo ? 'alert' : 'status';

		echo '<div class="acds-notice acds-notice--' . esc_attr( $tipo ) . '"'
			. ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' )
			. ' role="' . esc_attr( $rol ) . '"><div>';
		echo '<p class="acds-notice__title">' . esc_html( $mensaje ) . '</p>';
		echo '</div></div>';
	}
}

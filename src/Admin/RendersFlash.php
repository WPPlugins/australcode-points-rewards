<?php

declare(strict_types=1);

namespace Australcode\Rewards\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * El feedback transaccional de una pantalla, en un solo lugar.
 *
 * Este método estaba COPIADO SIETE VECES, cinco de ellas byte-idénticas, y las siete
 * emitían chrome de WP core en vez del primitivo del DS. → UI #4.
 *
 * SOBRE `is-dismissible`: no se conserva, y no es un olvido. El flash es de un solo uso —el
 * transient se borra al leerlo, así que desaparece en la siguiente carga— y un botón de
 * cerrar encima de algo que ya se va solo es chrome sin función. La clase `notice` de core
 * tampoco viaja: traerla de vuelta reintroduce el radio 0 y el borde de core, que es
 * exactamente lo que se está corrigiendo.
 */
trait RendersFlash {

	use RendersNotice;

	/**
	 * Id del aviso, para que el campo culpable pueda apuntarle con `aria-describedby`.
	 *
	 * ⚠️ ES UN MÉTODO Y NO UNA CONSTANTE A PROPÓSITO. Las constantes dentro de un trait
	 * son PHP **8.2+**, y este plugin declara piso **8.1** en sus tres fuentes
	 * (`composer.json`, la cabecera del main file y `readme.txt`). En 8.1 una constante
	 * acá es un fatal al parsear: el plugin no carga en su propio mínimo declarado. No lo
	 * caza ningún gate —phpstan y phpcs corren sobre el PHP local, hoy 8.5— y es la
	 * única de las cuatro traits del repo que lo habría intentado.
	 */
	protected static function flash_notice_id(): string {
		return 'acrwd-flash-notice';
	}

	/**
	 * Lo que se había enviado cuando el flash es un rechazo, para que el formulario que
	 * viene después pueda repoblarse.
	 *
	 * El transient se BORRA al leerlo, así que el dato tiene que sobrevivir en memoria
	 * hasta que se dibuje el formulario: `render_flash()` corre arriba de la pantalla y
	 * el formulario bastante más abajo.
	 *
	 * @var array<string,mixed>
	 */
	protected array $flash_data = array();

	/**
	 * Lee el flash de la pantalla —guardado como transient por usuario— y lo emite.
	 *
	 * La clase que usa el trait declara su propio `FLASH_PREFIX`, así que dos pantallas
	 * abiertas no se roban el mensaje.
	 */
	protected function render_flash(): void {
		$clave = static::FLASH_PREFIX . get_current_user_id();
		$flash = get_transient( $clave );
		if ( ! is_array( $flash ) ) {
			return;
		}
		delete_transient( $clave );

		$es_error = 'success' !== ( $flash['type'] ?? '' );

		// Sólo un rechazo deja datos: tras un éxito el formulario tiene que abrir limpio,
		// o el siguiente ajuste sale con el motivo del anterior ya escrito.
		$this->flash_data = $es_error && is_array( $flash['data'] ?? null )
			? (array) $flash['data']
			: array();

		$this->render_notice(
			$es_error ? 'error' : 'success',
			(string) ( $flash['message'] ?? '' ),
			$es_error ? static::flash_notice_id() : ''
		);
	}
}

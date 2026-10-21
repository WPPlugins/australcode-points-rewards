<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Redemption\RedemptionQuote;
use Australcode\Rewards\Hooks\RedemptionCartHook;
use Australcode\Rewards\Service\RedemptionService;
use WC_Cart;

defined( 'ABSPATH' ) || exit;

/**
 * La sesión ÚNICA del canje del carrito: la escriben el formulario del carrito clásico, el del
 * checkout clásico, Mi cuenta, el control de Bloques (carrito y checkout) y las rutas REST, y la
 * lee el fee y el débito del checkout (RedemptionCartHook).
 *
 * POR QUÉ EXISTE. Había dos caminos de escritura con reglas distintas para la misma acción: el
 * formulario guardaba en sesión lo PEDIDO, aunque el quote lo rechazara o lo recortara
 * (tienda/T-11, T-11-b), y el REST guardaba lo recortado pero nunca veía el carrito (api/R-04).
 * Dos caminos que pueden terminar debitando montos distintos por la misma acción. Acá vive la
 * única regla: se guarda lo que el quote deja canjear, un rechazo no toca la sesión y quitar es
 * poner 0.
 *
 * Contrato entre olas (docs/qa/hallazgos.md §2.3): `applied_points()` y `set_points()`. La
 * clave de sesión y el fee siguen siendo de RedemptionCartHook; esta clase no duplica ese
 * estado, lo gobierna.
 */
final class RedemptionSession {

	/** Aviso pendiente del último canje, para las superficies que no imprimen `wc_add_notice`. */
	private const NOTICE_KEY = 'acrwd_redeem_notice';

	/**
	 * El aviso ya retirado de la sesión en esta request, para que cada lectura de la misma
	 * request vea el mismo (la Store API puede pedir los datos del carrito más de una vez).
	 *
	 * @var array{type:string,text:string}|null
	 */
	private ?array $notice_taken = null;

	public function __construct(
		private readonly RedemptionService $redemption,
		private readonly RedemptionCartHook $cart_hook,
	) {
	}

	/**
	 * Carga la sesión y el carrito de WooCommerce cuando la request no los trae, como lo hace la
	 * Store API (`CartController::load_cart()`), y devuelve el carrito.
	 *
	 * Medido (docs/adr/016): en una request REST que llega por `wp-json/`, WC no los arma —
	 * `WooCommerce::is_request( 'frontend' )` excluye REST—, y por `?rest_route=` sí, porque esa
	 * URL no lleva el prefijo que WC busca. Colgar esto de `rest_api_init` no sirve: el contenido
	 * del carrito se lee de la sesión en `wp_loaded`, que en REST ya pasó; la carga tiene que ser
	 * perezosa y en el handler.
	 */
	public function ensure_cart(): ?WC_Cart {
		if ( ! function_exists( 'WC' ) || ! function_exists( 'wc_load_cart' ) ) {
			return null;
		}

		if ( null === WC()->cart || null === WC()->session ) {
			// Crea la sesión (la cookie del navegador o, sin cookie, la del usuario logueado) y
			// un WC_Cart vacío.
			wc_load_cart();
			if ( null === WC()->cart ) {
				return null;
			}
			// Si el hook de carga ya disparó en esta request (lo disparó OTRO carrito, el que
			// se descartó), get_cart() no vuelve a leer la sesión: se lee a mano. `WC_Cart::
			// $session` es protegido; un WC_Cart_Session sobre el mismo carrito hace lo mismo.
			if ( did_action( 'woocommerce_load_cart_from_session' ) > 0 ) {
				$cart = WC()->cart;
				( new \WC_Cart_Session( $cart ) )->get_cart_from_session();
			}
		}

		// Carga perezosa del contenido y los totales guardados, si nadie la hizo todavía.
		WC()->cart->get_cart();
		return WC()->cart;
	}

	/** True cuando hay una sesión de WooCommerce donde guardar el canje. */
	public function has_session(): bool {
		return function_exists( 'WC' ) && null !== WC()->session;
	}

	/** El quote de N puntos sobre el carrito actual (sin carrito, el de un carrito vacío). */
	public function quote( int $points ): RedemptionQuote {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		return null !== $cart
			? $this->redemption->quote_cart( get_current_user_id(), $points, $cart )
			: $this->redemption->quote( get_current_user_id(), $points, 0.0 );
	}

	/** El máximo canjeable del carrito actual para un usuario (0 sin carrito). */
	public function max_points( int $user_id ): int {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		return null !== $cart ? $this->redemption->max_points_cart( $user_id, $cart ) : 0;
	}

	/** Lo que la sesión guarda, crudo: el estado que un «Quitar» tiene que poder deshacer. */
	public function session_points(): int {
		return $this->cart_hook->session_points();
	}

	/**
	 * Los puntos aplicados al carrito, recortados por el MISMO quote que usa el fee: un POST
	 * armado a mano puede traer más puntos que el saldo, y el carrito puede haber bajado bajo lo
	 * aplicado. Una superficie que lee la sesión cruda promete un descuento que no existe.
	 */
	public function applied_points(): int {
		$raw = $this->session_points();
		if ( $raw <= 0 ) {
			return 0;
		}
		$quote = $this->quote( $raw );
		return $quote->valid ? $quote->points : 0;
	}

	/**
	 * La única escritura del canje.
	 *
	 * - `$requested <= 0` es «Quitar»: deja la sesión en 0 y devuelve null.
	 * - Si el quote lo acepta, se guarda `$quote->points` (lo recortado al saldo, al carrito y
	 *   al tope), no lo pedido: es lo que el fee va a descontar y el checkout a debitar.
	 * - Si el quote lo rechaza, la sesión NO se toca: un canje previo válido sigue aplicado y
	 *   uno rechazado no queda guardado para que Mi cuenta diga «N points applied» (T-11).
	 */
	public function set_points( int $requested ): ?RedemptionQuote {
		if ( $requested <= 0 ) {
			$this->clear();
			return null;
		}

		$quote = $this->quote( $requested );
		if ( $quote->valid ) {
			$this->cart_hook->set_session_points( $quote->points );
		}
		return $quote;
	}

	/**
	 * Saca el canje de la sesión. Devuelve true sólo si después de limpiar no queda nada
	 * aplicado: sin sesión no hay dónde limpiar, y decir que se limpió sería mentir (api/R-04,
	 * `cleared:true` sin efecto).
	 */
	public function clear(): bool {
		if ( ! $this->has_session() ) {
			return false;
		}
		$this->cart_hook->clear_session();
		return 0 === $this->session_points();
	}

	/**
	 * Deja un aviso para la próxima vez que la Store API arme el carrito. Lo usan las superficies
	 * donde el TEMA decide si imprime los avisos de sesión (el carrito de Bloques: Astra y Bricks
	 * no los imprimen, e2e-stf/N-02) y el checkout de Bloques, que actualiza sin recargar.
	 */
	public function flash_notice( string $type, string $text ): void {
		if ( $this->has_session() ) {
			WC()->session->set(
				self::NOTICE_KEY,
				array(
					'type' => 'error' === $type ? 'error' : 'success',
					'text' => $text,
				)
			);
		}
	}

	/**
	 * Retira el aviso pendiente (una sola vez por aviso, estable dentro de la misma request).
	 *
	 * @return array{type:string,text:string}|null
	 */
	public function take_notice(): ?array {
		if ( null !== $this->notice_taken || ! $this->has_session() ) {
			return $this->notice_taken;
		}
		$raw = WC()->session->get( self::NOTICE_KEY );
		if ( ! is_array( $raw ) || ! isset( $raw['text'] ) || '' === (string) $raw['text'] ) {
			return null;
		}
		WC()->session->__unset( self::NOTICE_KEY );
		$this->notice_taken = array(
			'type' => 'error' === ( $raw['type'] ?? '' ) ? 'error' : 'success',
			'text' => (string) $raw['text'],
		);
		return $this->notice_taken;
	}
}

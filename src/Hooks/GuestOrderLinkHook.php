<?php

declare(strict_types=1);

namespace Australcode\Rewards\Hooks;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Domain\Wallet\CustomerBlock;
use Australcode\Rewards\Service\EarningCalculator;
use Australcode\Rewards\Service\RoleEarningResolver;
use Australcode\Rewards\Service\WalletService;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Vincula los pedidos de invitado de un cliente cuando se registra con ese correo (B8, FREE —
 * opt-in por `earning_link_guest_orders`), y RETIENE sus puntos hasta que el cliente demuestre
 * ser el comprador. → ADR-013.
 *
 * 🔴 QUÉ DEFECTO CIERRA (wp-auditor/A-5 ≡ dinero/D-11, D1). Acreditaba en `user_register`, que
 * dispara ANTES de cualquier verificación del correo: registrar una cuenta con el correo de un
 * comprador frecuente daba los puntos de hasta 50 pedidos suyos. Ahora el vínculo sólo marca el
 * pedido (`_acrwd_guest_linked_user`) y guarda lo que ganaría (`_acrwd_guest_points_held`); los
 * libera `OrderEarningHook` en la primera compra AUTENTICADA completada con ese mismo correo, que
 * cuesta una compra real y la hace el dueño de la cuenta.
 *
 * Lo retenido es la base + el multiplicador por rol del Free (el pedido es anterior a la cuenta,
 * así que los multiplicadores vivos de tier y campaña no aplican). El pedido sigue siendo de
 * invitado: su dueño para las reversas lo resuelve `OrderEarningHook::owner_id()` por la meta
 * (wp-auditor/A-23). Idempotente por `_acrwd_guest_linked`.
 */
final class GuestOrderLinkHook {

	private const LINKED_META = '_acrwd_guest_linked';
	private const MAX_ORDERS  = 50;

	/** El usuario al que se vinculó el pedido de invitado. Estado persistente (meta de pedido). */
	public const LINKED_USER_META = '_acrwd_guest_linked_user';

	/** Los puntos retenidos hasta la primera compra autenticada. Estado persistente (meta de pedido). */
	public const HELD_META = '_acrwd_guest_points_held';

	public function __construct(
		private readonly WalletService $wallet,
		private readonly EarningCalculator $calculator,
		private readonly RoleEarningResolver $roles,
		private readonly SettingsRepository $settings,
		private readonly CustomerBlock $blocks,
	) {
	}

	public function register(): void {
		add_action( 'user_register', array( $this, 'on_register' ), 20, 1 );
	}

	public function on_register( int $user_id ): void {
		$settings = $this->settings->get();
		if ( ! $settings->earning_link_guest_orders || ! $settings->earning_enabled ) {
			return;
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		$user = get_userdata( $user_id );
		if ( false === $user || '' === $user->user_email ) {
			return;
		}
		// Don't link a blocked customer's guest orders (B6).
		if ( $this->wallet->is_blocked( $user_id ) || $this->blocks->is_blocked( $user_id ) || ! $this->wallet->role_can_earn( $user_id ) ) {
			return;
		}

		$orders = wc_get_orders(
			array(
				'customer' => $user->user_email,
				'status'   => $settings->earning_trigger_statuses,
				'limit'    => self::MAX_ORDERS,
			)
		);
		if ( ! is_array( $orders ) ) {
			return;
		}

		foreach ( $orders as $order ) {
			if ( $order instanceof WC_Order ) {
				$this->maybe_link( $order, $user_id );
			}
		}
	}

	private function maybe_link( WC_Order $order, int $user_id ): void {
		// Only unattributed guest orders, and only once.
		if ( $order->get_customer_id() > 0 ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::LINKED_META ) ) {
			return;
		}

		$points = $this->calculator->points_for_order( $order );
		if ( $points > 0 ) {
			$points = $this->roles->apply_multiplier( $user_id, $points );
		}

		// D1: se vincula y se RETIENE; no se acredita nada todavía.
		$order->update_meta_data( self::LINKED_META, current_time( 'mysql', true ) );
		$order->update_meta_data( self::LINKED_USER_META, (string) $user_id );
		if ( $points > 0 ) {
			$order->update_meta_data( self::HELD_META, (string) $points );
		}
		$order->save();
	}
}

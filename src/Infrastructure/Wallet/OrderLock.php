<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Wallet;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Serializa los handlers de UN pedido con un lock con nombre de MySQL, y relee sus metas adentro.
 *
 * 🔴 QUÉ DEFECTO CIERRA (dinero/D-12). Cada guarda de idempotencia del plugin es una meta del
 * pedido (`_acrwd_points_awarded`, `_acrwd_points_redeemed`, …) leída del objeto EN MEMORIA, que
 * cada request cargó al empezar. `WC_Order::payment_complete()` no toma ningún lock: dos webhooks
 * (IPN + retorno) con el pedido en `pending` disparan los dos la transición con su copia vieja, y
 * los dos premian (medido en la foto Antes con dos procesos: dos filas Earn del mismo pedido, en los
 * cuatro estados). El lock hace que el segundo espere al primero, y releer las metas adentro hace
 * que vea lo que el primero escribió.
 *
 * `GET_LOCK` es de la SESIÓN de MySQL, no de la transacción, y es reentrante (MySQL 5.7+,
 * MariaDB 10.0.2+): un handler que dispara otra transición del mismo pedido no se bloquea solo.
 * Si el lock no llega en `TIMEOUT` segundos se sigue igual, con las metas releídas: perder el
 * evento (un premio que nunca se da) es peor que la ventana que queda.
 */
final class OrderLock {

	/** Segundos que se espera el lock antes de seguir sin él. */
	private const TIMEOUT = 10;

	/**
	 * Corre `$fn( $order )` con el lock del pedido tomado y sus metas releídas de la base.
	 *
	 * Sin `$wpdb` (los tests unitarios) corre directo: no hay base que serializar.
	 *
	 * @param callable(WC_Order):void $accion
	 */
	public static function run( WC_Order $order, callable $accion ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			$accion( $order );
			return;
		}
		$nombre = self::nombre( $order->get_id() );
		$tomado = null !== $nombre && self::tomar( $nombre );
		try {
			if ( null !== $nombre ) {
				$order->read_meta_data( true );
			}
			$accion( $order );
		} finally {
			if ( $tomado && null !== $nombre ) {
				self::soltar( $nombre );
			}
		}
	}

	private static function nombre( int $order_id ): ?string {
		global $wpdb;
		if ( $order_id <= 0 || ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			return null;
		}
		// El prefijo separa dos instalaciones que comparten servidor (y los sitios de un multisite).
		return substr( 'acrwd_order_' . $wpdb->prefix . $order_id, 0, 64 );
	}

	private static function tomar( string $nombre ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- lock con nombre de MySQL, no una consulta de datos.
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $nombre, self::TIMEOUT ) );
	}

	private static function soltar( string $nombre ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- lock con nombre de MySQL, no una consulta de datos.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $nombre ) );
	}
}

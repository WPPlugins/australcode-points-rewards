<?php

declare(strict_types=1);

namespace Australcode\Rewards\Cli;

use Australcode\Rewards\Hooks\OrderEarningHook;
use Australcode\Rewards\Infrastructure\Wallet\OrderLock;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * `wp acrwd award-order <id>` — premia un pedido que quedó sin puntos, una vez.
 *
 * Existe para el caso que `OrderEarningHook::award_past_order()` cubre en adelante y que antes de
 * 1.5.4 quedaba sin premio: un pedido pagado como invitado que después WooCommerce asoció a una
 * cuenta. Lo corre el operador, así que salta el ajuste `earning_guest_email_match` y la ventana de
 * días; el resto de las reglas del premio normal se respeta (estado de disparo, bloqueo, rol, cálculo)
 * y es idempotente por la misma meta que el premio normal.
 *
 * Sin gettext a propósito, como `RecalcCommand`: la salida de WP-CLI no se traduce en este plugin.
 */
final class AwardOrderCommand {

	public function __construct(
		private readonly OrderEarningHook $earning,
	) {
	}

	/**
	 * Awards the points an order should have earned, once.
	 *
	 * For an order that reached its earning status without a customer account (a guest checkout)
	 * and was linked to an account afterwards. Applies the normal earning rules: the order must be
	 * in an earning status, the customer must not be blocked and their role must earn. An order that
	 * already earned is left alone. Points held for the account by "Credit past guest orders when a
	 * customer registers" are released as they were held.
	 *
	 * ## OPTIONS
	 *
	 * <order-id>
	 * : The order to award.
	 *
	 * [--dry-run]
	 * : Report what would be awarded without writing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     # See what an order would earn
	 *     wp acrwd award-order 311740 --dry-run
	 *
	 *     # Award it
	 *     wp acrwd award-order 311740
	 *
	 * @when after_wp_load
	 *
	 * @param array<int,string>    $args       Positional arguments.
	 * @param array<string,string> $assoc_args Associative arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$order_id = RecalcCommand::parse_customer( (string) ( $args[0] ?? '' ) );
		if ( null === $order_id ) {
			\WP_CLI::error( 'The order id must be a positive integer.' );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			\WP_CLI::error( sprintf( 'Order %d not found.', $order_id ) );
		}

		$dry_run = isset( $assoc_args['dry-run'] );
		$report  = array(
			'result' => 'guest',
			'points' => 0,
		);
		OrderLock::run(
			$order,
			function ( WC_Order $o ) use ( $dry_run, &$report ): void {
				$report = $this->earning->award_past_order( $o, $dry_run, true );
			}
		);

		$customer = $order->get_customer_id();
		$message  = self::message( $report['result'], $order_id, $customer, $report['points'], $order->get_status() );

		if ( in_array( $report['result'], array( 'awarded', 'released' ), true ) ) {
			\WP_CLI::success( $message );
			return;
		}
		if ( in_array( $report['result'], array( 'would_award', 'would_release' ), true ) ) {
			\WP_CLI::success( $message . ' Nothing was written (--dry-run).' );
			return;
		}
		\WP_CLI::warning( $message );
	}

	/** La línea que explica el resultado. Pura, para el test. */
	public static function message( string $result, int $order_id, int $customer, int $points, string $status ): string {
		switch ( $result ) {
			case 'awarded':
				return sprintf( 'Order %d: %d point(s) awarded to customer %d.', $order_id, $points, $customer );
			case 'released':
				return sprintf( 'Order %d: %d held point(s) released to customer %d.', $order_id, $points, $customer );
			case 'would_award':
				return sprintf( 'Order %d would award %d point(s) to customer %d.', $order_id, $points, $customer );
			case 'would_release':
				return sprintf( 'Order %d would release %d held point(s) to customer %d.', $order_id, $points, $customer );
			case 'already_awarded':
				return sprintf( 'Order %d already earned %d point(s). Nothing to do.', $order_id, $points );
			case 'guest':
				return sprintf( 'Order %d has no customer account. Link it to the customer first (WooCommerce links guest orders when the customer verifies their email).', $order_id );
			case 'status':
				return sprintf( 'Order %d is "%s", which is not an earning status. Nothing awarded.', $order_id, $status );
			case 'blocked':
				return sprintf( 'Customer %d is blocked. Nothing awarded.', $customer );
			case 'role':
				return sprintf( 'Customer %d has a role that does not earn points. Nothing awarded.', $customer );
			case 'no_points':
				return sprintf( 'Order %d earns 0 points under the current settings. Nothing awarded.', $order_id );
			default:
				return sprintf( 'Order %d: nothing awarded (%s).', $order_id, $result );
		}
	}
}

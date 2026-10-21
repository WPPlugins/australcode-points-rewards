<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Una fila de `{prefix}yith_ywpar_points_log`, tal como la dejó YITH WooCommerce Points and Rewards.
 *
 * Lo que se midió sobre una tienda real (59.398 filas, YITH 4.30) y que el importador respeta:
 *
 *  · `date_earning` está en la hora LOCAL de la tienda (`current_time( 'mysql' )`): coincide con el
 *    `date_paid_gmt` del pedido corrido por el desfase de la zona, con su horario de verano.
 *  · `amount` lleva signo. `order_refund` POSITIVO es un canje devuelto; `order_processing`,
 *    `order_pending` y `order_on-hold` NEGATIVOS son ese canje cobrado otra vez; `order_cancelled` y
 *    `order_failed` NEGATIVOS revierten lo ganado por el pedido.
 *  · `cancelled` NO es «anulada»: es la fecha en que el barrido de vencimiento de YITH ya procesó la
 *    fila. Toda fila ganada con más de ~270 días la tiene, se haya gastado o no; lo que de verdad
 *    venció está en las filas `expired_points`. Por eso no cambia cómo se importa la fila.
 */
final class YithLogRow {

	public function __construct(
		public readonly int $id,
		public readonly int $user_id,
		public readonly string $action,
		public readonly int $order_id,
		public readonly int $amount,
		public readonly string $date_earning,
		public readonly string $description = '',
	) {
	}

	/**
	 * @param array<string,mixed> $row Una fila cruda de la tabla de YITH.
	 */
	public static function from_db( array $row ): self {
		return new self(
			id: (int) ( $row['id'] ?? 0 ),
			user_id: (int) ( $row['user_id'] ?? 0 ),
			action: (string) ( $row['action'] ?? '' ),
			order_id: max( 0, (int) ( $row['order_id'] ?? 0 ) ),
			amount: (int) ( $row['amount'] ?? 0 ),
			date_earning: (string) ( $row['date_earning'] ?? '' ),
			description: trim( (string) ( $row['description'] ?? '' ) ),
		);
	}
}

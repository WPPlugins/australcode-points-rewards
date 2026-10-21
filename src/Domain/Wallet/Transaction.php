<?php

declare(strict_types=1);

namespace Australcode\Rewards\Domain\Wallet;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable ledger entry. One row in wp_acrwd_transactions.
 *
 * points_delta is signed: positive for Earn/positive Adjust, negative for
 * Redeem/Expire/Refund. balance_after is the running balance immediately after
 * this entry was applied (denormalized for fast history rendering).
 */
final class Transaction {

	public function __construct(
		public readonly ?int $id,
		public readonly int $user_id,
		public readonly TransactionType $type,
		public readonly int $points_delta,
		public readonly int $balance_after,
		public readonly ?int $order_id = null,
		public readonly ?int $rule_id = null,
		public readonly string $reason = '',
		public readonly ?string $expires_at = null,
		public readonly TransactionStatus $status = TransactionStatus::Active,
		public readonly ?string $created_at = null,
		/**
		 * Cuánto queda SIN GASTAR de este lote. Sólo tiene sentido en una entrada Earn:
		 * en el resto es 0 y se ignora.
		 *
		 * No es una copia de `points_delta`: un canje lo baja. Sin esta columna, `due()`
		 * devolvía los lotes ÍNTEGROS aunque estuvieran gastados, y la expiración cobraba
		 * el mismo lote dos veces. → A-3, ADR-007.
		 */
		public readonly int $points_remaining = 0,
		/**
		 * El motivo como código (`LedgerReason::*`), traducible al mostrarlo. Vacío en una
		 * fila anterior a M0012 que el backfill no reconoció, o en un texto libre.
		 */
		public readonly string $reason_code = '',
		/**
		 * Los argumentos del código (`order`, `coupon`, `product`, `streak`, `count`).
		 *
		 * @var array<string,int|string>
		 */
		public readonly array $reason_args = array(),
	) {
	}

	/**
	 * @param array<string,mixed> $row
	 */
	public static function from_row( array $row ): self {
		return new self(
			id: isset( $row['id'] ) ? (int) $row['id'] : null,
			user_id: (int) ( $row['user_id'] ?? 0 ),
			type: TransactionType::tryFrom( (string) ( $row['type'] ?? 'adjust' ) ) ?? TransactionType::Adjust,
			points_delta: (int) ( $row['points_delta'] ?? 0 ),
			balance_after: (int) ( $row['balance_after'] ?? 0 ),
			order_id: isset( $row['order_id'] ) ? (int) $row['order_id'] : null,
			rule_id: isset( $row['rule_id'] ) ? (int) $row['rule_id'] : null,
			reason: (string) ( $row['reason'] ?? '' ),
			expires_at: isset( $row['expires_at'] ) ? (string) $row['expires_at'] : null,
			status: TransactionStatus::tryFrom( (string) ( $row['status'] ?? 'active' ) ) ?? TransactionStatus::Active,
			created_at: isset( $row['created_at'] ) ? (string) $row['created_at'] : null,
			points_remaining: (int) ( $row['points_remaining'] ?? 0 ),
			reason_code: (string) ( $row['reason_code'] ?? '' ),
			reason_args: self::decode_args( $row['reason_args'] ?? null ),
		);
	}

	/**
	 * El JSON de los argumentos, o cadena vacía si no hay.
	 *
	 * `json_encode` y no `wp_json_encode` porque el objeto de dominio se usa también fuera
	 * de WordPress (los tests unitarios), y los valores son siempre enteros o texto ASCII de
	 * un código de cupón: no hay nada que sanear.
	 *
	 * @param array<string,int|string> $args
	 */
	private static function encode_args( array $args ): string {
		if ( array() === $args ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- dominio puro, sin WordPress en los tests unitarios.
		return (string) json_encode( $args );
	}

	/**
	 * @param mixed $raw JSON guardado en `reason_args`.
	 * @return array<string,int|string>
	 */
	private static function decode_args( $raw ): array {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$args = array();
		foreach ( $decoded as $key => $value ) {
			if ( is_string( $key ) && ( is_int( $value ) || is_string( $value ) ) ) {
				$args[ $key ] = $value;
			}
		}
		return $args;
	}

	/**
	 * Row for persistence (id and created_at are assigned by the DB layer).
	 *
	 * ⚠️ `points_remaining` NO viaja acá a propósito. Lo fija la implementación al insertar
	 * el lote y lo baja el consumo FIFO; si el objeto de dominio lo mandara en cada
	 * escritura, un `Transaction` reconstruido de una lectura vieja pisaría el remanente
	 * vivo — que es exactamente la clase de defecto que A-1 y A-3 tienen en común.
	 *
	 * @return array<string,mixed>
	 */
	public function to_row(): array {
		return array(
			'user_id'       => $this->user_id,
			'type'          => $this->type->value,
			'points_delta'  => $this->points_delta,
			'balance_after' => $this->balance_after,
			'order_id'      => $this->order_id,
			'rule_id'       => $this->rule_id,
			'reason'        => $this->reason,
			'expires_at'    => $this->expires_at,
			'status'        => $this->status->value,
			'reason_code'   => $this->reason_code,
			'reason_args'   => self::encode_args( $this->reason_args ),
		);
	}
}

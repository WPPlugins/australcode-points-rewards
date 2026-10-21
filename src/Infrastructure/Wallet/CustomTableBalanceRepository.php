<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Wallet;

use Australcode\Rewards\Domain\Wallet\Balance;
use Australcode\Rewards\Domain\Wallet\BalanceRepository;
use Australcode\Rewards\Domain\Wallet\ConditionalDebit;
use Australcode\Rewards\Domain\Wallet\LifetimeNetLedger;
use Australcode\Rewards\Infrastructure\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * wp_acrwd_balances-backed balance repository.
 * (INSERT ... ON DUPLICATE KEY UPDATE) so concurrent order completions for the
 * same user don't lose writes.
 */
final class CustomTableBalanceRepository implements BalanceRepository, LifetimeNetLedger, ConditionalDebit {

	public function find( int $user_id ): Balance {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_BALANCES );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from internal Schema constant.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE user_id = %d", $user_id ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $row ) ? Balance::from_row( $row ) : Balance::empty( $user_id );
	}

	public function save( Balance $balance ): void {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_BALANCES );
		$now   = current_time( 'mysql', true );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from internal Schema constant; values are bound.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `{$table}`
					(user_id, points_balance, lifetime_earned, lifetime_redeemed, lifetime_net, tier_id, updated_at)
				VALUES (%d, %d, %d, %d, %d, %s, %s)
				ON DUPLICATE KEY UPDATE
					points_balance = %d,
					lifetime_earned = %d,
					lifetime_redeemed = %d,
					lifetime_net = %d,
					tier_id = %s,
					updated_at = %s",
				$balance->user_id,
				$balance->points_balance,
				$balance->lifetime_earned,
				$balance->lifetime_redeemed,
				$balance->lifetime_net,
				$balance->tier_id,
				$now,
				$balance->points_balance,
				$balance->lifetime_earned,
				$balance->lifetime_redeemed,
				$balance->lifetime_net,
				$balance->tier_id,
				$now
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * El espejo de `apply_delta()`: escribe el tier y NADA más.
	 *
	 * `apply_delta()` deja `tier_id` fuera de su UPDATE porque lo gobierna TierService. Esta
	 * es la otra mitad de ese acuerdo, y faltaba: TierService escribía con `save()`, que
	 * manda un absoluto de las cuatro columnas y se lleva puesto cualquier crédito que haya
	 * aterrizado desde su lectura.
	 */
	public function set_tier( int $user_id, string $tier_id ): void {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_BALANCES );
		$now   = current_time( 'mysql', true );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from internal Schema constant; values are bound.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `{$table}`
					(user_id, points_balance, lifetime_earned, lifetime_redeemed, tier_id, updated_at)
				VALUES (%d, 0, 0, 0, %s, %s)
				ON DUPLICATE KEY UPDATE
					tier_id    = %s,
					updated_at = %s",
				$user_id,
				$tier_id,
				$now,
				$tier_id,
				$now
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * El upsert que de verdad es atómico: el delta lo aplica MySQL, no PHP.
	 *
	 * `save()` sigue existiendo para quien tiene que fijar un absoluto a propósito — el
	 * recalculador y el importador—, pero toda mutación derivada de una transacción pasa
	 * por acá. `tier_id` NO se toca en el UPDATE: lo gobierna TierService, y pisarlo desde
	 * un crédito lo devolvería al valor que tenía el que llegó primero.
	 */
	public function apply_delta( int $user_id, int $points_delta, int $earned_delta, int $redeemed_delta ): Balance {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_BALANCES );
		$now   = current_time( 'mysql', true );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from internal Schema constant; values are bound.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `{$table}`
					(user_id, points_balance, lifetime_earned, lifetime_redeemed, lifetime_net, tier_id, updated_at)
				VALUES (%d, %d, %d, %d, %d, '', %s)
				ON DUPLICATE KEY UPDATE
					points_balance    = points_balance + %d,
					lifetime_earned   = lifetime_earned + %d,
					lifetime_redeemed = lifetime_redeemed + %d,
					lifetime_net      = lifetime_net + %d,
					updated_at        = %s",
				$user_id,
				$points_delta,
				$earned_delta,
				$redeemed_delta,
				$earned_delta,
				$now,
				$points_delta,
				$earned_delta,
				$redeemed_delta,
				$earned_delta,
				$now
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Se RELEE: el valor autoritativo es el que quedó en la base, no el que este
		// proceso creía. Es la única forma de que `balance_after` del ledger sea cierto
		// cuando hubo concurrencia.
		return $this->find( $user_id );
	}

	/**
	 * Baja (o sube) sólo `lifetime_net`. Lo llama `WalletService::credit()` en una reversa:
	 * una Earn ya sube el neto dentro de `apply_delta()`, junto con el bruto. → DS-03.
	 */
	public function apply_net_delta( int $user_id, int $net_delta ): void {
		if ( 0 === $net_delta ) {
			return;
		}
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_BALANCES );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from internal Schema constant; values are bound.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET lifetime_net = lifetime_net + %d WHERE user_id = %d",
				$net_delta,
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * El débito condicional (A-30): el `WHERE points_balance >= %d` decide quién ganó la carrera,
	 * igual que `points_remaining >= %d` en el consumo por lote.
	 */
	public function debit_if_available( int $user_id, int $points, int $redeemed_delta ): ?Balance {
		if ( $points <= 0 ) {
			return null;
		}
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_BALANCES );
		$now   = current_time( 'mysql', true );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from internal Schema constant; values are bound.
		$afectadas = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}`
				 SET points_balance = points_balance - %d,
				     lifetime_redeemed = lifetime_redeemed + %d,
				     updated_at = %s
				 WHERE user_id = %d AND points_balance >= %d",
				$points,
				$redeemed_delta,
				$now,
				$user_id,
				$points
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return 1 === (int) $afectadas ? $this->find( $user_id ) : null;
	}
}

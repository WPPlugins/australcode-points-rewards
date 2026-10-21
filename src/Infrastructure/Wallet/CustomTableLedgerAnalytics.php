<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Wallet;

use Australcode\Rewards\Domain\Wallet\LedgerAnalytics;
use Australcode\Rewards\Domain\Wallet\LedgerTotals;
use Australcode\Rewards\Domain\Wallet\TransactionStatus;
use Australcode\Rewards\Domain\Wallet\TransactionType;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0014AddBalanceLifetimeNet;
use Australcode\Rewards\Infrastructure\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * wp_acrwd_transactions-backed analytics: per-day net series (sparkline / trend)
 * and top movers (most active customers) over a time window. Active entries only;
 * windows are half-open [$from, $to) on `created_at` (UTC).
 */
final class CustomTableLedgerAnalytics implements LedgerAnalytics {

	public function daily_series( string $from, string $to ): array {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from internal Schema constant; values bound.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(created_at) AS day, COALESCE(SUM(points_delta), 0) AS net
				 FROM `{$table}`
				 WHERE status = %s AND created_at >= %s AND created_at < %s
				 GROUP BY DATE(created_at)
				 ORDER BY day ASC",
				TransactionStatus::Active->value,
				$from,
				$to
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$series = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( is_array( $row ) && isset( $row['day'] ) ) {
					$series[ (string) $row['day'] ] = (int) $row['net'];
				}
			}
		}

		return $series;
	}

	public function top_movers( string $from, string $to, int $limit ): array {
		$limit = max( 1, $limit );

		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from internal Schema constant; values bound.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, SUM(ABS(points_delta)) AS volume, SUM(points_delta) AS net
				 FROM `{$table}`
				 WHERE status = %s AND created_at >= %s AND created_at < %s
				 GROUP BY user_id
				 HAVING volume > 0
				 ORDER BY volume DESC, user_id ASC
				 LIMIT %d",
				TransactionStatus::Active->value,
				$from,
				$to,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$movers = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( is_array( $row ) ) {
					$movers[] = array(
						'user_id' => (int) ( $row['user_id'] ?? 0 ),
						'volume'  => (int) ( $row['volume'] ?? 0 ),
						'net'     => (int) ( $row['net'] ?? 0 ),
					);
				}
			}
		}

		return $movers;
	}

	public function totals_by_user( ?int $user_id = null ): array {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		// El neto (DS-03) descuenta las reversas desde el corte de M0014, no desde siempre: el
		// neto no es retroactivo, y recalc no puede bajar de tier a nadie por la puerta de atrás.
		$since = M0014AddBalanceLifetimeNet::since();

		// No status filter and no window, on purpose — see the interface docblock.
		// A reversal is a compensating entry, so a reverted row still belongs in the
		// sum; skipping it would take the same points away a second time.
		//
		// The two branches spell the query out in full rather than concatenating a
		// shared fragment: `$wpdb->prepare()` only recognises placeholders in a
		// literal, and a variable there makes the SQL sniff unable to tell safe
		// interpolation from unsafe. Duplicated text is cheaper than a suppressed
		// rule about SQL injection.
		if ( null === $user_id ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from internal Schema constant; values bound.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id,
						COALESCE( SUM( points_delta ), 0 ) AS points_balance,
						COALESCE( SUM( CASE WHEN type = %s AND points_delta > 0 THEN points_delta ELSE 0 END ), 0 ) AS lifetime_earned,
						COALESCE( SUM( CASE WHEN type = %s AND points_delta < 0 THEN -points_delta ELSE 0 END ), 0 ) AS lifetime_redeemed,
						COALESCE( SUM( CASE WHEN type = %s AND created_at >= %s THEN -points_delta ELSE 0 END ), 0 ) AS reversed_since
					 FROM `{$table}`
					 GROUP BY user_id
					 ORDER BY user_id ASC",
					TransactionType::Earn->value,
					TransactionType::Redeem->value,
					TransactionType::Refund->value,
					$since
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from internal Schema constant; values bound.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id,
						COALESCE( SUM( points_delta ), 0 ) AS points_balance,
						COALESCE( SUM( CASE WHEN type = %s AND points_delta > 0 THEN points_delta ELSE 0 END ), 0 ) AS lifetime_earned,
						COALESCE( SUM( CASE WHEN type = %s AND points_delta < 0 THEN -points_delta ELSE 0 END ), 0 ) AS lifetime_redeemed,
						COALESCE( SUM( CASE WHEN type = %s AND created_at >= %s THEN -points_delta ELSE 0 END ), 0 ) AS reversed_since
					 FROM `{$table}`
					 WHERE user_id = %d
					 GROUP BY user_id",
					TransactionType::Earn->value,
					TransactionType::Redeem->value,
					TransactionType::Refund->value,
					$since,
					$user_id
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$totals = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || ! isset( $row['user_id'] ) ) {
					continue;
				}
				$totals[] = new LedgerTotals(
					user_id: (int) $row['user_id'],
					points_balance: (int) $row['points_balance'],
					lifetime_earned: (int) $row['lifetime_earned'],
					lifetime_redeemed: (int) $row['lifetime_redeemed'],
					lifetime_net: (int) $row['lifetime_earned'] - (int) $row['reversed_since'],
				);
			}
		}

		return $totals;
	}
}

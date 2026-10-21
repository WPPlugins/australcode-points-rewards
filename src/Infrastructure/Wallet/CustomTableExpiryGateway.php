<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Wallet;

use Australcode\Rewards\Domain\Wallet\ExpiryGateway;
use Australcode\Rewards\Domain\Wallet\LotReplay;
use Australcode\Rewards\Domain\Wallet\Transaction;
use Australcode\Rewards\Domain\Wallet\TransactionStatus;
use Australcode\Rewards\Domain\Wallet\TransactionType;
use Australcode\Rewards\Infrastructure\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * El lado CORE de la contabilidad por lote: la reproducción del ledger (`rebuild_lots()`, que usan
 * `wp acrwd recalc` y M0011) y el cierre de todos los lotes de un cliente.
 *
 * El barrido de vencimiento (`due()`, `upcoming()`, `expire_lots()`, `mark_expired()`) vive en
 * `CustomTableExpirySweep`, que es Pro: el motor de vencimiento no viaja en el free (pro/P-25,
 * DS-12, ADR-025).
 */
final class CustomTableExpiryGateway implements ExpiryGateway {

	public function close_all_for_user( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table from internal Schema constant; values bound.
		$afectadas = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, points_remaining = 0
				 WHERE user_id = %d AND type = %s AND status = %s AND points_remaining > 0",
				TransactionStatus::Expired->value,
				$user_id,
				TransactionType::Earn->value,
				TransactionStatus::Active->value
			)
		);
		// phpcs:enable

		return max( 0, (int) $afectadas );
	}

	/**
	 * Reconstruye los lotes de cada usuario REPRODUCIENDO su ledger en orden (`LotReplay`).
	 *
	 * 🔴 dinero/D-06. Hasta 1.3.1 esto restaba como «gastado» todo negativo de toda la historia y
	 * lo descontaba de los lotes vivos, así que lo que ya habían absorbido lotes vencidos o
	 * revertidos se restaba dos veces: el remanente quedaba bajo el real y el cliente con puntos
	 * que no vencían. La reproducción aplica las mismas reglas que el consumo en vivo, en el mismo
	 * orden, y escribe sólo los lotes que difieren: un ledger sano no reescribe nada.
	 *
	 * Escribe el remanente y, cuando cambia, el estado: un lote que la reproducción deja vivo y
	 * estaba `expired` vuelve a `active` (el barrido siguiente lo cierra si ya venció), y uno que
	 * cerró una Expire queda `expired`. Una Earn `reverted` no cambia de estado.
	 */
	public function rebuild_lots( ?int $user_id = null, bool $dry_run = false ): int {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( null === $user_id ) {
			/** @var int[] $usuarios */
			$usuarios = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT user_id FROM `{$table}`" ) );
		} else {
			$usuarios = array( $user_id );
		}

		$reescritos = 0;

		foreach ( $usuarios as $uid ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM `{$table}` WHERE user_id = %d ORDER BY id ASC", $uid ),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || array() === $rows ) {
				continue;
			}

			$filas  = array();
			$actual = array();
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$fila    = Transaction::from_row( $row );
				$filas[] = $fila;
				if ( null !== $fila->id ) {
					$actual[ $fila->id ] = $fila;
				}
			}

			foreach ( LotReplay::run( $filas ) as $lote_id => $estado ) {
				$fila = $actual[ $lote_id ] ?? null;
				if ( null === $fila ) {
					continue;
				}

				$cambios = array();
				if ( $estado['remaining'] !== $fila->points_remaining ) {
					$cambios['points_remaining'] = $estado['remaining'];
				}
				if ( TransactionStatus::Expired === $fila->status && $estado['remaining'] > 0 ) {
					$cambios['status'] = TransactionStatus::Active->value;
				} elseif ( TransactionStatus::Active === $fila->status && $estado['expired'] ) {
					$cambios['status'] = TransactionStatus::Expired->value;
				}
				if ( array() === $cambios ) {
					continue;
				}
				if ( $dry_run ) {
					++$reescritos;
					continue;
				}

				$wpdb->update(
					$table,
					$cambios,
					array( 'id' => $lote_id ),
					array_map( static fn ( $v ): string => is_int( $v ) ? '%d' : '%s', array_values( $cambios ) ),
					array( '%d' )
				);
				++$reescritos;
			}
		}
		// phpcs:enable

		return $reescritos;
	}
}

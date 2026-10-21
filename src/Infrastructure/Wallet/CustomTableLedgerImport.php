<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Wallet;

use Australcode\Rewards\Domain\Wallet\LedgerImport;
use Australcode\Rewards\Domain\Wallet\Transaction;
use Australcode\Rewards\Domain\Wallet\TransactionType;
use Australcode\Rewards\Infrastructure\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * `wp_acrwd_transactions` para el importador fiel: INSERT de varias filas por sentencia.
 *
 * Una sentencia por tanda de filas de un cliente (la tienda medida tiene a lo más 183 filas por
 * cliente, así que casi siempre es UNA): InnoDB la aplica entera o no la aplica, y lo que queda a
 * medias entre tandas lo retoma el importador contando las filas ya escritas (`imported_rows()`).
 */
final class CustomTableLedgerImport implements LedgerImport {

	/** Filas por sentencia: acota el tamaño del SQL sin partir a casi ningún cliente. */
	private const ROWS_PER_INSERT = 250;

	public function append( array $entries ): void {
		if ( array() === $entries ) {
			return;
		}
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		foreach ( array_chunk( $entries, self::ROWS_PER_INSERT ) as $tanda ) {
			$valores = array();
			$args    = array();
			foreach ( $tanda as $t ) {
				// La historia importada SIEMPRE trae su fecha: una fila sin ella es un error del
				// planificador, y estamparle la hora actual la fecharía mal en silencio.
				if ( null === $t->created_at || '' === $t->created_at ) {
					throw new \InvalidArgumentException( 'acrwd: an imported ledger entry has no created_at.' );
				}
				$row       = $t->to_row();
				$valores[] = '(%d, %s, %d, %d, ' . ( null === $row['order_id'] ? 'NULL' : '%d' ) . ', NULL, %s, '
					. ( null === $row['expires_at'] ? 'NULL' : '%s' ) . ', %s, %s, %s, %s, %d)';
				$args[]    = $row['user_id'];
				$args[]    = $row['type'];
				$args[]    = $row['points_delta'];
				$args[]    = $row['balance_after'];
				if ( null !== $row['order_id'] ) {
					$args[] = $row['order_id'];
				}
				$args[] = $row['reason'];
				if ( null !== $row['expires_at'] ) {
					$args[] = $row['expires_at'];
				}
				$args[] = $row['status'];
				$args[] = $row['reason_code'];
				$args[] = $row['reason_args'];
				$args[] = $t->created_at;
				$args[] = TransactionType::Earn === $t->type && $t->points_delta > 0 ? max( 0, $t->points_remaining ) : 0;
			}

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- tabla de una constante interna; los placeholders se arman por fila junto con sus argumentos, así que coinciden por construcción.
			$ok = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$table}`
					 (user_id, type, points_delta, balance_after, order_id, rule_id, reason, expires_at, status, reason_code, reason_args, created_at, points_remaining)
					 VALUES " . implode( ', ', $valores ),
					...$args
				)
			);
			// phpcs:enable

			// Igual que `insert()` (api/R-03): una fila que no se escribe no puede seguir en silencio.
			if ( false === $ok || count( $tanda ) !== (int) $ok ) {
				throw new \RuntimeException( 'acrwd: the imported ledger entries were not written.' );
			}
		}
	}

	public function imported_rows( array $user_ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $user_ids ), static fn ( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$table        = Schema::table_name( Schema::TABLE_TRANSACTIONS );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$like         = '%' . $wpdb->esc_like( '"yith_log":' ) . '%';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- tabla de una constante interna; el IN-list sale de array_fill() sobre los mismos ids.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, COUNT(*) AS n FROM `{$table}`
				 WHERE user_id IN ({$placeholders}) AND reason_args LIKE %s
				 GROUP BY user_id",
				...array_merge( $ids, array( $like ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$out[ (int) $row['user_id'] ] = (int) $row['n'];
			}
		}
		return $out;
	}
}

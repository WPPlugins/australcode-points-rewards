<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Database\Migrations;

use Australcode\Rewards\Domain\Wallet\LedgerReason;
use Australcode\Rewards\Infrastructure\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * El motivo del ledger como código traducible: columnas `reason_code` y `reason_args`.
 *
 * 🔴 QUÉ DEFECTO CIERRA (dinero/D-17, parte de datos). Los motivos se guardaban como texto en
 * inglés —o en el idioma de quien escribió— y se mostraban tal cual. Con el código, el texto se
 * traduce al MOSTRAR (`LedgerReason::label()`), y la reproducción del ledger reconoce una
 * devolución de canje sin depender del idioma (A-12).
 *
 * EL BACKFILL. Por lotes de `LOTE` filas, por id ascendente, sólo sobre las que tienen el código
 * vacío: una segunda corrida no reescribe nada, y una que se corte a la mitad sigue donde quedó.
 * Reconoce los literales conocidos con `LedgerReason::infer()` —la misma tabla de patrones que
 * usa la vista como respaldo, no una copia—; un texto libre del comerciante queda sin código y
 * se sigue mostrando tal cual.
 *
 * CORE — NOT @fs_premium_only: la tabla de transacciones existe en todos los builds y quien la
 * escribe, `WalletService::credit()`, es del núcleo.
 */
final class M0012AddLedgerReasonCode implements Migration {

	/** Filas por vuelta del backfill: acota la memoria, no lo que se recorre. */
	private const LOTE = 500;

	public function version(): int {
		return 12;
	}

	public function description(): string {
		return 'Add reason_code/reason_args to transactions (translatable ledger reasons)';
	}

	public function up(): void {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column existence probe; table name from internal Schema constant.
		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'reason_code' ) );
		if ( null === $exists ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- table/column/definition from internal constants, not user input.
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `reason_code` varchar(64) NOT NULL DEFAULT '', ADD COLUMN `reason_args` varchar(191) NOT NULL DEFAULT ''" );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}

		$this->backfill();
	}

	/**
	 * Rellena el código de las filas que todavía no lo tienen. Idempotente.
	 *
	 * @return int Filas actualizadas.
	 */
	public function backfill(): int {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		$actualizadas = 0;
		$desde        = 0;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table from internal Schema constant; values bound; one-shot backfill.
		while ( true ) {
			$filas = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, reason FROM `{$table}` WHERE id > %d AND reason_code = '' AND reason <> '' ORDER BY id ASC LIMIT %d",
					$desde,
					self::LOTE
				),
				ARRAY_A
			);
			if ( ! is_array( $filas ) || array() === $filas ) {
				break;
			}
			foreach ( $filas as $fila ) {
				$desde    = (int) $fila['id'];
				$inferido = LedgerReason::infer( (string) $fila['reason'] );
				if ( null === $inferido ) {
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- enteros y códigos ASCII.
				$args = array() === $inferido[1] ? '' : (string) json_encode( $inferido[1] );
				$wpdb->update(
					$table,
					array(
						'reason_code' => $inferido[0],
						'reason_args' => $args,
					),
					array(
						'id'          => $desde,
						'reason_code' => '',
					),
					array( '%s', '%s' ),
					array( '%d', '%s' )
				);
				++$actualizadas;
			}
			if ( count( $filas ) < self::LOTE ) {
				break;
			}
		}
		// phpcs:enable

		return $actualizadas;
	}
}

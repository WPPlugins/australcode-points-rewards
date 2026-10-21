<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Wallet;

use Australcode\Rewards\Domain\Wallet\Transaction;
use Australcode\Rewards\Domain\Wallet\TransactionRepository;
use Australcode\Rewards\Domain\Wallet\TransactionStatus;
use Australcode\Rewards\Domain\Wallet\TransactionType;
use Australcode\Rewards\Infrastructure\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * wp_acrwd_transactions-backed, append-only ledger repository.
 */
final class CustomTableTransactionRepository implements TransactionRepository {

	/**
	 * Cuántos lotes se traen por vuelta al consumir.
	 *
	 * No es un tope de cuántos se pueden consumir: el bucle relee hasta agotar los puntos,
	 * así que la cota sólo limita cuánto se carga a memoria de una vez. Existe porque el
	 * SELECT no tenía ninguna: un cliente con años de compras semanales acumula miles de
	 * filas Earn activas y las traía TODAS en cada débito.
	 */
	private const LOTES_POR_TANDA = 500;

	/**
	 * Cuántas vueltas seguidas sin consumir nada se toleran antes de rendirse.
	 *
	 * Perder una carrera es normal y se reintenta; perderlas todas seguidas es contención
	 * patológica, y ahí importa más que el checkout termine que consumir hasta el último
	 * punto. Lo que quede sin consumir lo repara `rebuild_lots()`, que ya existe.
	 */
	private const REINTENTOS_SIN_PROGRESO = 5;

	/**
	 * Inserta la entrada Y mantiene la contabilidad de lotes.
	 *
	 * 🔴 POR QUÉ EL EFECTO VIVE ACÁ Y NO EN `WalletService`. `points_remaining` es una
	 * propiedad de las FILAS del ledger, y esta clase es el único sitio donde se escriben.
	 * Ponerlo en el servicio obligaba a inyectarle una dependencia más — 37 sitios de
	 * construcción, 36 de ellos tests— para que el dominio cargue con un detalle de
	 * almacenamiento. Los fakes en memoria no llevan lotes porque no llevan tabla; el
	 * comportamiento se prueba en integración, contra la base de verdad.
	 *
	 * LAS DOS MITADES:
	 *
	 *  · Una Earn positiva ABRE un lote: nace con todo su monto disponible.
	 *  · Cualquier delta negativo CONSUME lotes, el que vence antes primero.
	 *
	 * El tipo Expire queda fuera del consumo: esa fila es la CONTRAPARTIDA contable de
	 * lotes que el barrido ya vació y marcó `expired`. Contarla acá descontaría dos veces
	 * lo mismo — que es, otra vez, el defecto que todo esto arregla.
	 */
	public function insert( Transaction $transaction ): int {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		$row               = $transaction->to_row();
		$row['created_at'] = current_time( 'mysql', true );
		// Una Earn positiva abre su lote con el monto completo disponible.
		$row['points_remaining'] = ( TransactionType::Earn === $transaction->type && $transaction->points_delta > 0 )
			? $transaction->points_delta
			: 0;

		$ok = $wpdb->insert(
			$table,
			$row,
			// El orden es el de `Transaction::to_row()` más `created_at` y `points_remaining`.
			array( '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
		);

		// 🔴 api/R-03. `wpdb::insert()` devuelve false —sin lanzar— cuando la fila no se escribe
		// (un valor que no cabe, un error de la base), y esto seguía como si nada: `insert_id` 0 y
		// lotes consumidos sin fila que los respalde. Lanzar es lo que deja a `WalletService`
		// deshacer el saldo en vez de dejar un movimiento sin registro.
		if ( false === $ok || (int) $wpdb->insert_id <= 0 ) {
			throw new \RuntimeException( 'acrwd: the ledger entry was not written.' );
		}

		$id = (int) $wpdb->insert_id;

		if ( $transaction->points_delta < 0 && TransactionType::Expire !== $transaction->type ) {
			// 🔴 dinero/D-05. Una Refund (la reversa de un pedido, parcial o total) consume
			// PRIMERO el lote de su propio pedido. Consumía el que vence antes —el de OTRO
			// pedido— y el lote propio quedaba revertido con remanente, fuera del barrido: esos
			// puntos no vencían nunca. `rebuild_lots()` reproduce la misma preferencia.
			$propio = TransactionType::Refund === $transaction->type ? $transaction->order_id : null;
			$this->consumir_lotes( $transaction->user_id, -$transaction->points_delta, $propio );
		}

		return $id;
	}

	/**
	 * Descuenta $puntos de los lotes activos del usuario, el que vence antes primero.
	 *
	 * Lo que sobra —gastar más de lo que hay en lotes— NO es un error: el saldo puede
	 * venir de un ajuste manual o de una Earn sin vencimiento, que no abren lote. Se
	 * consume lo que haya y se sigue.
	 *
	 * @return int Lo efectivamente consumido.
	 */
	private function consumir_lotes( int $user_id, int $puntos, ?int $pedido_propio = null ): int {
		if ( $puntos <= 0 ) {
			return 0;
		}

		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		$consumido = 0;

		// El SELECT va acotado y dentro del bucle. Sin `LIMIT`, un cliente con años de
		// compras semanales trae miles de filas Earn activas a memoria en CADA débito; y
		// como el bucle relee, la cota no pierde lotes: cuando se agotan los de esta
		// tanda, se pide la siguiente.
		//
		// Una vuelta que no consume nada NO termina el trabajo: significa que otro proceso
		// ganó la carrera y bajó el remanente, así que hay que releer y volver a intentar
		// con el valor real — es exactamente el reintento que hace correcto al algoritmo.
		// Cortar ahí fue el primer intento de este arreglo y dejaba los mismos 400 puntos
		// fantasma que venía a matar. Lo que sí se acota es cuántas veces se reintenta sin
		// progreso, para que una contención patológica termine en vez de colgar el
		// checkout: el trabajo que quede sin hacer lo repara `rebuild_lots()`.
		$sin_progreso = 0;
		while ( $puntos > 0 && $sin_progreso < self::REINTENTOS_SIN_PROGRESO ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			if ( null === $pedido_propio ) {
				$lotes = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, points_remaining FROM `{$table}`
						 WHERE user_id = %d AND type = %s AND status = %s AND points_remaining > 0
						 ORDER BY ( expires_at IS NULL ) ASC, expires_at ASC, id ASC
						 LIMIT %d",
						$user_id,
						TransactionType::Earn->value,
						TransactionStatus::Active->value,
						self::LOTES_POR_TANDA
					),
					ARRAY_A
				);
			} else {
				// El lote del propio pedido primero (`<=>` es la igualdad que no se rompe con NULL).
				$lotes = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, points_remaining FROM `{$table}`
						 WHERE user_id = %d AND type = %s AND status = %s AND points_remaining > 0
						 ORDER BY ( order_id <=> %d ) DESC, ( expires_at IS NULL ) ASC, expires_at ASC, id ASC
						 LIMIT %d",
						$user_id,
						TransactionType::Earn->value,
						TransactionStatus::Active->value,
						$pedido_propio,
						self::LOTES_POR_TANDA
					),
					ARRAY_A
				);
			}
			// phpcs:enable

			if ( array() === $lotes ) {
				break; // no quedan lotes: gastar más de lo que hay NO es un error.
			}

			$consumido_en_la_vuelta = 0;
			foreach ( $lotes as $lote ) {
				if ( $puntos <= 0 ) {
					break;
				}
				$toma = min( (int) $lote['points_remaining'], $puntos );
				if ( $toma <= 0 ) {
					continue;
				}

				// 🔴 EL DELTA LO APLICA MYSQL, Y EL `WHERE` DECIDE QUIÉN GANÓ.
				//
				// Escribir el absoluto `queda - toma` era leer-modificar-escribir: el mismo
				// patrón que `apply_delta()` vino a matar en el saldo, sobreviviendo una capa
				// más abajo. Dos débitos concurrentes leían el mismo lote de 1.000, cada uno
				// tomaba 600 y los dos escribían 400 — 1.200 gastados y el lote diciendo que
				// le sobran 400 que no existen. El saldo NO lo delata, porque ese camino sí
				// es atómico; lo delata la expiración, que suma REMANENTES y (a propósito,
				// desde 1.3.1) ya no topea contra el saldo: esos 400 fantasma se le debitan
				// al cliente el día que el lote vence.
				//
				// `points_remaining >= %d` hace la escritura condicional: el que llega
				// segundo afecta 0 filas, no consume nada, y la vuelta del `while` relee el
				// lote con el valor que quedó de verdad.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$afectadas = $wpdb->query(
					$wpdb->prepare(
						"UPDATE `{$table}` SET points_remaining = points_remaining - %d
						 WHERE id = %d AND points_remaining >= %d",
						$toma,
						(int) $lote['id'],
						$toma
					)
				);
				// phpcs:enable

				if ( 1 === (int) $afectadas ) {
					$puntos                 -= $toma;
					$consumido              += $toma;
					$consumido_en_la_vuelta += $toma;
				}
			}

			$sin_progreso = 0 === $consumido_en_la_vuelta ? $sin_progreso + 1 : 0;
		}

		return $consumido;
	}

	/**
	 * @return Transaction[]
	 */
	public function for_user( int $user_id, int $limit = 20, int $offset = 0 ): array {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- El conteo de %d lo genera array_fill() desde count($ids) y los mismos $ids van por spread, asi que placeholders y argumentos coinciden por construccion: ReplacementsWrongNumber es un falso positivo del analisis estatico, que no puede evaluar la longitud del IN-list. Ademas: table name from internal Schema constant.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE user_id = %d ORDER BY id DESC LIMIT %d OFFSET %d",
				$user_id,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return $this->map_rows( $rows );
	}

	public function count_for_user( int $user_id ): int {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name from internal Schema constant.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE user_id = %d", $user_id ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	}

	/**
	 * @return Transaction[]
	 */
	public function active_for_order( int $order_id ): array {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name from internal Schema constant.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE order_id = %d AND status = %s",
				$order_id,
				TransactionStatus::Active->value
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return $this->map_rows( $rows );
	}

	/**
	 * @param int[] $ids
	 */
	public function mark_reverted( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		global $wpdb;
		$table        = Schema::table_name( Schema::TABLE_TRANSACTIONS );
		$ids          = array_values( array_map( 'intval', $ids ) );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name from Schema constant; ids cast to int and bound.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s WHERE id IN ({$placeholders})",
				TransactionStatus::Reverted->value,
				...$ids
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	}

	/**
	 * @param mixed $rows
	 * @return Transaction[]
	 */
	private function map_rows( $rows ): array {
		if ( ! is_array( $rows ) ) {
			return array();
		}
		return array_map(
			static fn ( array $row ): Transaction => Transaction::from_row( $row ),
			$rows
		);
	}
}

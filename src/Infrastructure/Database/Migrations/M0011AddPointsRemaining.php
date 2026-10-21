<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Database\Migrations;

use Australcode\Rewards\Infrastructure\Database\Schema;
use Australcode\Rewards\Infrastructure\Wallet\CustomTableExpiryGateway;

defined( 'ABSPATH' ) || exit;

/**
 * Contabilidad FIFO por lote: cuánto queda sin gastar de cada entrada Earn.
 *
 * 🔴 QUÉ DEFECTO CIERRA (A-3). La expiración topeaba contra el SALDO:
 *
 *     $amount = min( $puntos_vencidos, $saldo );
 *
 * `due()` devuelve las entradas Earn ÍNTEGRAS, porque un canje escribe su propia fila
 * negativa y NO consume ningún lote. Así que el mismo lote se cobraba dos veces: una al
 * canjear y otra al expirar. Medido: un cliente gana 1.000 en enero (vencen hoy) y 1.000 en
 * junio (vencen el año que viene), canjea 1.000 en marzo. Su saldo es 1.000 y es TODO del
 * lote que no vence — pero el barrido ve 1.000 vencidos, `min(1000, 1000)` da 1.000, y lo
 * deja en 0. El cliente pierde 1.000 puntos que le corresponden.
 *
 * El tope contra el saldo evitaba el negativo. No evitaba cobrar dos veces.
 *
 * POR QUÉ UNA COLUMNA Y NO UNA TABLA DE CONSUMO. Las 27 llamadas que mueven puntos pasan
 * todas por `WalletService::credit()`, así que el consumo vive en UN punto y no necesita
 * enlazar consumidor con lote para ser correcto. Una tabla aparte sólo compraría
 * inmutabilidad literal del ledger, que ya no se cumple —`mark_expired()` muta `status`
 * desde siempre— y costaría un join en cada lectura más paridad nueva en el Uninstaller
 * (ADR-003). → ADR-007.
 *
 * EL BACKFILL NO ES `= points_delta`. Eso dejaría entero un lote ya canjeado, y volvería a
 * expirar puntos que el cliente gastó — o sea, instalaría el defecto en vez de arreglarlo.
 * Se reproduce el consumo pasado: por usuario, se suma lo ya gastado y se descuenta de los
 * lotes en orden de vencimiento.
 *
 * Se excluyen los negativos de tipo Expire: esos ya fueron pagados por lotes que quedaron
 * en `expired`, y esos lotes no están en el conjunto que se rellena. Contarlos sería
 * descontar dos veces, otra vez.
 *
 * CORE — NOT @fs_premium_only. La expiración es Pro, pero la columna vive en la tabla de
 * transacciones, que existe en todos los builds, y `WalletService::credit()` —que la
 * mantiene— es del núcleo. Una columna que sólo existe en Pro dejaría al free escribiendo
 * contra un esquema que no tiene.
 */
final class M0011AddPointsRemaining implements Migration {

	public function version(): int {
		return 11;
	}

	public function description(): string {
		return 'Add points_remaining to transactions (FIFO lot accounting)';
	}

	/**
	 * Tres pasos, cada uno con SU guarda (ciclo/C-04).
	 *
	 * Antes la única guarda era «¿existe la columna?» y devolvía temprano: si el primer request
	 * después de actualizar —el de un visitante, con `max_execution_time`— moría después del
	 * `ADD COLUMN`, el siguiente veía la columna, salía sin índice ni backfill, y M0011 quedaba
	 * registrada con los lotes en 0. «La columna existe» no significa «la migración terminó». Ahora
	 * la columna y el índice se agregan si faltan, y el backfill —que es idempotente: reproduce el
	 * ledger— corre SIEMPRE que M0011 corre. Como el Migrator ya no registra una migración que no
	 * terminó, un corte a la mitad se reintenta entero en el request siguiente.
	 */
	public function up(): void {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_TRANSACTIONS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column existence probe; table name from internal Schema constant.
		$columna = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'points_remaining' ) );
		if ( null === $columna ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table/column/definition from internal constants, not user input.
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `points_remaining` bigint(20) NOT NULL DEFAULT 0" );
		}

		// El barrido busca lotes de UN usuario, activos, por vencimiento. Sin este índice esa
		// consulta recorre la tabla entera del ledger, que es la que más crece.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- index existence probe; table name from internal Schema constant.
		$indice = $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", 'lote' ) );
		if ( null === $indice ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table/index from internal constants, not user input.
			$wpdb->query( "ALTER TABLE `{$table}` ADD KEY `lote` (`user_id`, `status`, `expires_at`)" );
		}

		// El backfill es la MISMA reproducción que usa `wp acrwd recalc`, no una copia:
		// dos versiones de una regla de contabilidad divergen y nadie se entera hasta que un
		// cliente reclama.
		( new CustomTableExpiryGateway() )->rebuild_lots();
	}
}

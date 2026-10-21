<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Database\Migrations;

use Australcode\Rewards\Infrastructure\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * `lifetime_net` en `wp_acrwd_balances`: lo ganado neto de reversas, la base del tier.
 *
 * 🔴 QUÉ DEFECTO CIERRA (dinero/D-10 ≡ pro/P-14 · wp-auditor/A-34, la parte de datos). El tier
 * salía de `lifetime_earned`, que es bruto: comprar, subir a VIP y reembolsar dejaba el VIP
 * para siempre. DS-03 decidió medir el tier sobre el neto; el servicio de tiers (W2) lee esta
 * columna, y `WalletService::credit()` la mantiene.
 *
 * NO ES RETROACTIVO (DS-03). El backfill arranca `lifetime_net = lifetime_earned`, así que
 * nadie baja de tier al actualizar. Y para que `wp acrwd recalc` no lo desarme por la puerta de
 * atrás —derivando el neto de TODAS las reversas del ledger—, se guarda el instante del corte
 * en `acrwd_lifetime_net_since`: el recálculo cuenta sólo las reversas desde ahí
 * (`LedgerTotals`). En una instalación nueva el corte es la instalación, y cuenta todo.
 *
 * CORE — NOT @fs_premium_only: la columna vive en la tabla de saldos, que existe en todos los
 * builds, y quien la escribe es el núcleo. Que el tier sea Pro no cambia dónde vive el dato.
 */
final class M0014AddBalanceLifetimeNet implements Migration {

	/** Option con el instante (UTC, `Y-m-d H:i:s`) desde el que el neto descuenta reversas. */
	public const SINCE_OPTION = 'acrwd_lifetime_net_since';

	public function version(): int {
		return 14;
	}

	public function description(): string {
		return 'Add lifetime_net to balances (tier base net of reversals)';
	}

	public function up(): void {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_BALANCES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column existence probe; table name from internal Schema constant.
		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'lifetime_net' ) );
		if ( null !== $exists ) {
			return;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table/column/definition from internal constants, not user input.
		$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `lifetime_net` bigint(20) NOT NULL DEFAULT 0" );
		$wpdb->query( "UPDATE `{$table}` SET `lifetime_net` = `lifetime_earned`" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		add_option( self::SINCE_OPTION, current_time( 'mysql', true ), '', false );
	}

	/**
	 * Desde cuándo el neto descuenta reversas. Sin corte registrado, desde siempre.
	 */
	public static function since(): string {
		$since = function_exists( 'get_option' ) ? get_option( self::SINCE_OPTION, '' ) : '';
		return is_string( $since ) && '' !== $since ? $since : '1970-01-01 00:00:00';
	}
}

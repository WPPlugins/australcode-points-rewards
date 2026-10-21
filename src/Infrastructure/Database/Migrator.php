<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Database;

use Australcode\Rewards\Infrastructure\Database\Migrations\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Versioned migration runner. Auto-bootstraps its own control table
 * (wp_acrwd_migrations) before running anything, then applies pending
 * migrations in ascending version order. Idempotent: already-applied versions
 * are skipped, so it is safe to call on every boot.
 *
 * 🔴 UNA MIGRACIÓN QUE FALLÓ NO SE REGISTRA (ciclo/C-04). `up()` no devuelve nada y `dbDelta` /
 * `ALTER` fallan en SILENCIO —dejan `$wpdb->last_error` y siguen—, y esto registraba la versión
 * igual: una migración rota quedaba «aplicada» para siempre y nadie la reintentaba. Ahora la
 * post-condición es la del propio wpdb: si `up()` tira o deja un error de base, la versión NO se
 * registra, las siguientes no corren sobre un esquema a medias, y `migrate()` devuelve false para
 * que el boot no selle el build (el request siguiente reintenta).
 */
final class Migrator {

	/** @var Migration[] */
	private array $migrations;

	private string $last_failure = '';

	/**
	 * @param Migration[] $migrations
	 */
	public function __construct( array $migrations ) {
		usort(
			$migrations,
			static fn ( Migration $a, Migration $b ): int => $a->version() <=> $b->version()
		);
		$this->migrations = $migrations;
	}

	/**
	 * Las versiones REGISTRADAS en este build, en orden: `1,2,3,…`.
	 *
	 * Es el sello que pide e2e-ciclo/N-02: dos builds de la misma versión pueden registrar
	 * migraciones distintas (el free no trae las Pro; un build de la tanda suma M0013 sin tocar la
	 * versión), y la guarda del boot tiene que ver esa diferencia. Legible a propósito: en un
	 * `wp option get` se ve qué registró el build que selló.
	 */
	public function fingerprint(): string {
		return implode( ',', array_map( static fn ( Migration $m ): string => (string) $m->version(), $this->migrations ) );
	}

	/**
	 * Aplica las pendientes. true si quedaron todas aplicadas; false si una falló (y ésa y las
	 * siguientes quedan pendientes).
	 */
	public function migrate(): bool {
		global $wpdb;

		$this->last_failure = '';
		$this->ensure_control_table();
		$applied = $this->applied_versions();

		foreach ( $this->migrations as $migration ) {
			if ( in_array( $migration->version(), $applied, true ) ) {
				continue;
			}

			$wpdb->last_error = '';
			try {
				$migration->up();
			} catch ( \Throwable $e ) {
				$this->last_failure = sprintf( 'M%04d: %s', $migration->version(), $e->getMessage() );
				return false;
			}
			if ( '' !== self::db_error() ) {
				$this->last_failure = sprintf( 'M%04d: %s', $migration->version(), self::db_error() );
				return false;
			}

			$this->record_applied( $migration );
			if ( '' !== self::db_error() ) {
				$this->last_failure = sprintf( 'M%04d (registro): %s', $migration->version(), self::db_error() );
				return false;
			}
		}

		return true;
	}

	/**
	 * El último error de la base. Una función aparte y no la propiedad leída en línea: después de
	 * `$wpdb->last_error = ''` el análisis estático da por hecho que sigue vacía, y la llamada a
	 * `up()` es justo lo que la cambia.
	 */
	private static function db_error(): string {
		global $wpdb;
		return (string) $wpdb->last_error;
	}

	/**
	 * Qué falló en la última corrida (`M0013: <error de la base>`), o '' si nada.
	 */
	public function last_failure(): string {
		return $this->last_failure;
	}

	private function ensure_control_table(): void {
		global $wpdb;

		$this->bootstrap_legacy_migrations_table_rename();

		$table   = Schema::table_name( Schema::TABLE_MIGRATIONS );
		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// dbDelta-strict format: single-space indent, lowercase sized types,
		// two spaces after PRIMARY KEY.
		$sql = "CREATE TABLE {$table} (
 version bigint(20) unsigned NOT NULL,
 description varchar(191) NOT NULL DEFAULT '',
 applied_at datetime NOT NULL,
 PRIMARY KEY  (version)
) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * Bootstrap step for the Australcode rebrand: a pre-rebrand install has its
	 * control table at `{prefix}pointly_migrations`. Rename it to the current
	 * name BEFORE reading applied versions, otherwise the runner would see an
	 * empty control table and re-run M0001..M0004 over data tables M0005 has not
	 * renamed yet — splitting the schema. Guarded (old exists && new absent), so
	 * it is idempotent and a no-op on fresh installs.
	 *
	 * `pointly_migrations` is one of the two intentional legacy references in the
	 * codebase (the other is M0005); a rename must name its source.
	 */
	private function bootstrap_legacy_migrations_table_rename(): void {
		global $wpdb;
		$old = $wpdb->prefix . 'pointly_migrations';
		$new = Schema::table_name( Schema::TABLE_MIGRATIONS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe for a one-off rename bootstrap.
		$old_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old ) ) === $old;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe for a one-off rename bootstrap.
		$new_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new ) ) === $new;

		if ( $old_exists && ! $new_exists ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from Schema + fixed legacy prefix, not user input.
			$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * @return int[]
	 */
	private function applied_versions(): array {
		global $wpdb;
		$table = Schema::table_name( Schema::TABLE_MIGRATIONS );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from internal Schema constant, not user input.
		$rows = $wpdb->get_col( "SELECT version FROM {$table}" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', is_array( $rows ) ? $rows : array() );
	}

	private function record_applied( Migration $migration ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table_name( Schema::TABLE_MIGRATIONS ),
			array(
				'version'     => $migration->version(),
				'description' => $migration->description(),
				'applied_at'  => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s' )
		);
	}
}

<?php
/**
 * Plugin uninstall cleanup.
 *
 * @package Australcode\Rewards
 */

declare(strict_types=1);

namespace Australcode\Rewards;

use Australcode\Rewards\Infrastructure\Cron\CronHooks;
use Australcode\Rewards\Infrastructure\Database\Schema;
use Australcode\Rewards\Infrastructure\Logging\FileLogger;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the plugin's data when the user uninstalls it from wp-admin.
 *
 * Wired to the Freemius SDK `after_uninstall` hook (registered in the main file),
 * NOT a root `uninstall.php`: with an `uninstall.php` present Freemius cannot
 * track the uninstall event (a WordPress limitation) and rejects the deploy with
 * HTTP 400. Freemius invokes Uninstaller::uninstall() during uninstall.
 *
 * Opt-in deletion: data is wiped only when the "Delete all plugin data on
 * uninstall" setting (acrwd_settings.delete_data_on_uninstall) is enabled. The
 * default (OFF) preserves balances and history so a reinstall keeps the loyalty
 * program intact. Deactivation never deletes data (see Deactivator). License state
 * is owned by Freemius (fs_accounts) — this cleanup never touches it.
 */
final class Uninstaller {

	/**
	 * Borra los cupones que acuñó el canje, y sólo esos.
	 *
	 * 🔴 QUÉ DEFECTO CIERRA. `RedemptionRuleService` acuña cupones `shop_coupon` REALES
	 * cuando un cliente gasta puntos: descuentos vivos, de un solo uso, con fecha de
	 * expiración. El desinstalador dropeaba las tablas y borraba la meta `_acrwd_*` de
	 * `postmeta`, pero nunca los posts — así que quedaban aplicando descuentos en pedidos
	 * futuros de un programa de puntos que ya no existe, y sin la meta ya no había forma
	 * de encontrarlos ni de saber a quién habían pertenecido. Es la misma promesa rota que
	 * 1.3.1 dice haber cerrado para las otras 23 familias de datos, con una suelta.
	 *
	 * Se consulta por `meta_key` y NO por el prefijo del código: un cupón llamado
	 * `acrwd-loquesea` lo puede escribir el comerciante a mano, y borrarle un cupón suyo
	 * al desinstalar sería peor que dejar el nuestro.
	 *
	 * Es público y devuelve la cuenta para poder medirlo: llamar a `uninstall()` entero
	 * desde un test dropea las ocho tablas del entorno.
	 *
	 * @return int Cuántos cupones se borraron.
	 */
	public static function delete_redemption_coupons(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s",
				'_acrwd_redemption_user'
			)
		);
		// phpcs:enable

		$borrados = 0;
		foreach ( (array) $ids as $id ) {
			$eliminado = wp_delete_post( (int) $id, true );
			if ( null !== $eliminado && false !== $eliminado ) {
				++$borrados;
			}
		}

		return $borrados;
	}

	/**
	 * `after_uninstall` callback for the Freemius SDK.
	 */
	public static function uninstall(): void {
		$settings = get_option( 'acrwd_settings', array() );
		$delete   = is_array( $settings ) && ! empty( $settings['delete_data_on_uninstall'] );

		if ( ! $delete ) {
			return;
		}

		global $wpdb;

		// Tablas propias. `Schema::all_tables()` es la fuente de verdad y por eso acá NO va
		// la lista: la versión anterior enumeraba SEIS cuando ya eran ocho, y una lista a
		// mano se desincroniza con la novena. Se deriva:
		//     grep -c '^   public const TABLE_' src/Infrastructure/Database/Schema.php
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		foreach ( Schema::all_tables() as $table ) {
			$name = Schema::table_name( $table );
			$wpdb->query( "DROP TABLE IF EXISTS {$name}" );
		}
		// phpcs:enable

		// 🔴 LOS CUPONES DE CANJE, Y ANTES DE LA META. Van acá arriba a propósito: el
		// bloque de abajo borra la meta `_acrwd_*` de `postmeta`, que es la ÚNICA marca
		// por la que estos cupones se pueden encontrar. Invertir el orden los deja vivos
		// y anónimos para siempre.
		self::delete_redemption_coupons();

		// Meta. El ajuste se llama «borrar TODOS los datos» y hasta 1.3.0 no borraba NINGUNA:
		// quedaban 23 familias de claves `_acrwd_*`. En una tienda con 50.000 pedidos, sólo
		// `_acrwd_points_awarded` + `_acrwd_points_redeemed` + `_acrwd_redemption_reverted`
		// dejan cientos de miles de filas después de un desinstalar que prometía llevarse
		// todo.
		//
		// La lista NO se enumera: el PREFIJO es el contrato (CLAUDE.md §Identidad), y una
		// lista literal se desincroniza el día que un hook nuevo suma la clave 24.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$like = $wpdb->esc_like( '_acrwd_' ) . '%';
		foreach ( array( $wpdb->usermeta, $wpdb->postmeta, $wpdb->termmeta ) as $meta_table ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$meta_table} WHERE meta_key LIKE %s", $like ) );
		}

		// 🔴 HPOS: con las tablas propias de pedidos activas, la meta de pedido NO vive en
		// postmeta. Borrar sólo postmeta deja intacta justo la que más filas tiene, y en
		// silencio. `wc_get_container()` no está disponible durante uninstall, así que la
		// existencia de la tabla se prueba directo.
		$orders_meta = $wpdb->prefix . 'wc_orders_meta';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orders_meta ) ) === $orders_meta ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$orders_meta} WHERE meta_key LIKE %s", $like ) );
		}

		// 🔴 La meta de las LÍNEAS del pedido (wp-auditor/A-40 con A-17): el fee de canje se marca
		// con `_acrwd_redemption_fee` (y el cupón de canje con `_acrwd_redemption_coupon`) en `woocommerce_order_itemmeta`, que no es ninguna de las
		// tablas de meta de arriba. Mismo contrato de prefijo.
		$itemmeta = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $itemmeta ) ) === $itemmeta ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$itemmeta} WHERE meta_key LIKE %s", $like ) );
		}
		// phpcs:enable

		self::delete_options();

		// Per-user admin flash notices stored as transients (acrwd_*_notice_*).
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			"DELETE FROM {$wpdb->options}
			 WHERE option_name LIKE '\\_transient\\_acrwd\\_%'
			    OR option_name LIKE '\\_transient\\_timeout\\_acrwd\\_%'"
		);
		// phpcs:enable

		// WP-Cron: todas las instancias de todos los eventos, también el único con argumentos que
		// libera un canje impago (ya se sacan al desactivar; se repite para un desinstalar que no
		// pasó por la desactivación).
		CronHooks::unschedule_all();

		self::delete_logs();

		// Lo que NO se borra, y por qué: la clave de sesión `acrwd_redeem_notice` (W3) vive
		// serializada dentro de `woocommerce_sessions` junto al carrito del cliente, y expira con la
		// sesión (48 h). Reescribir las sesiones de todos los clientes para sacar un aviso de un
		// solo uso cuesta más de lo que protege.
	}

	/**
	 * Las options del plugin, por PREFIJO (el contrato de CLAUDE.md §Identidad), más las dos que
	 * WooCommerce escribe con su propio prefijo al guardar los ajustes de los correos Pro.
	 *
	 * 🔴 QUÉ DEFECTO CIERRA (ciclo/C-07). La lista era literal —cuatro options— y la tanda 1.4.0 sumó
	 * cinco sin tocarla (`acrwd_lifetime_net_since`, `acrwd_csv_import_progress`,
	 * `acrwd_m0015_converted`, `acrwd_migrations_registered`, `acrwd_migrating`). Y los correos
	 * `acrwd_points_expiring` / `acrwd_points_adjusted` guardan `woocommerce_<id>_settings`, que no
	 * calza con ningún patrón nuestro. Se leen los nombres y se borran con `delete_option()`, no con
	 * un DELETE directo: así la caché de options se entera.
	 */
	private static function delete_options(): void {
		global $wpdb;

		$prefijos = array(
			$wpdb->esc_like( 'acrwd_' ) . '%',
			$wpdb->esc_like( 'woocommerce_acrwd_' ) . '%',
		);
		foreach ( $prefijos as $like ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall: una sola lectura de nombres, sin caché que valga.
			$nombres = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
			foreach ( $nombres as $nombre ) {
				delete_option( (string) $nombre );
			}
		}
	}

	/**
	 * `uploads/acrwd-logs/` (FileLogger), con su contenido. Sólo esa carpeta: el camino se arma
	 * desde la constante del logger, nunca desde algo que venga de afuera.
	 */
	private static function delete_logs(): void {
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return;
		}
		$dir = trailingslashit( wp_upload_dir()['basedir'] ) . FileLogger::DIR;
		if ( ! is_dir( $dir ) ) {
			return;
		}
		// `scandir` y no `glob( …, GLOB_BRACE )`: GLOB_BRACE no existe en musl (Alpine, la imagen
		// de wp-env), medido — daba «Undefined constant GLOB_BRACE» y el uninstall moría ahí.
		foreach ( (array) scandir( $dir ) as $nombre ) {
			$archivo = $dir . '/' . $nombre;
			if ( is_file( $archivo ) ) {
				wp_delete_file( $archivo );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- carpeta propia ya vaciada; WP_Filesystem puede pedir credenciales FTP durante el uninstall.
		rmdir( $dir );
	}
}

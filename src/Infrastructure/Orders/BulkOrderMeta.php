<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Orders;

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Metas de pedido EN BLOQUE para el importador de YITH (ADR-028): INSERT de varias filas directo en
 * la tabla de metas que corresponda, sin cargar ni guardar cada pedido.
 *
 * 🔴 POR QUÉ (medido en el clon, 2026-10-09). Marcar pedido por pedido (`wc_get_order()` +
 * `update_meta_data()` + guardar) llevaba ~12 minutos para 9.677 de 24.761 pedidos, con HPOS y la
 * sincronía a posts encendida: cada guardado se escribe dos veces y dispara los hooks del pedido.
 * Para la ventana de producción eso no sirve.
 *
 * QUÉ TABLAS. Con HPOS autoritativo, `wc_orders_meta`; con HPOS apagado, `postmeta`; y si la
 * sincronía está encendida, TAMBIÉN la otra, para que las dos copias digan lo mismo (si no, la
 * próxima sincronización de WooCommerce pisaría la autoritativa con la copia vieja, o al revés). En
 * cada tabla sólo se escribe en pedidos que existen ahí.
 *
 * IDEMPOTENTE. Se leen primero las metas que ya están (una consulta por tanda y tabla) y una meta que
 * existe no se vuelve a escribir. Las decisiones («este pedido ya lo premió el plugin») se toman sobre
 * la tabla AUTORITATIVA. Al final se limpia la caché de objetos de esos pedidos.
 *
 * NO es un camino de escritura de pedidos para el resto del plugin: salta los hooks de WooCommerce a
 * propósito, porque marcar un pedido histórico como premiado no es un evento de ese pedido.
 */
final class BulkOrderMeta {

	public const AWARDED             = '_acrwd_points_awarded';
	public const REVERTED            = '_acrwd_points_reverted';
	public const REDEEMED            = '_acrwd_points_redeemed';
	public const REDEMPTION_REVERTED = '_acrwd_redemption_reverted';

	/** Filas por INSERT. */
	private const ROWS_PER_INSERT = 500;

	/**
	 * Aplica las marcas de una tanda de pedidos.
	 *
	 * @param array<int,array{award?:bool,redeem?:array{points:int,reverted:bool}}> $marks Pedido → qué marcar:
	 *        `award` (true si además quedó revertido) y `redeem` (lo canjeado y si ya se devolvió).
	 * @param string                                                                $coupon_prefix Código de las líneas de
	 *        cupón que pasan a ser cupón de canje (las del pedido marcado como canjeado).
	 * @param string                                                                $coupon_meta   La meta de esas líneas.
	 * @param bool                                                                  $dry_run       Sólo cuenta: decide igual
	 *        que la corrida real y no escribe. Así el informe en seco y el real cuentan lo mismo (antes el seco
	 *        contaba cada pedido del log de YITH, también los que no existen o ya estaban marcados: 24.998 contra
	 *        13.178 en Tigo).
	 * @return int Pedidos a los que se les escribió algo (o se les escribiría).
	 */
	public function apply( array $marks, string $coupon_prefix, string $coupon_meta, bool $dry_run = false ): int {
		if ( array() === $marks ) {
			return 0;
		}
		$ids     = array_map( 'intval', array_keys( $marks ) );
		$tablas  = $this->tables();
		$ahora   = current_time( 'mysql', true );
		$claves  = array( self::AWARDED, self::REVERTED, self::REDEEMED, self::REDEMPTION_REVERTED );
		$tocados = array();
		$canjes  = array();

		// Las decisiones, sobre la autoritativa.
		$auth     = $tablas[0];
		$existen  = $this->existing_orders( $auth, $ids );
		$tiene    = $this->existing_meta( $auth, $existen, $claves );
		$escribir = array(); // pedido => [clave => valor].
		foreach ( $existen as $id ) {
			$mark = $marks[ $id ];
			if ( isset( $mark['award'] ) && ! isset( $tiene[ $id ][ self::AWARDED ] ) ) {
				$escribir[ $id ][ self::AWARDED ] = $ahora;
				if ( $mark['award'] ) {
					$escribir[ $id ][ self::REVERTED ] = $ahora;
				}
			}
			if ( isset( $mark['redeem'] ) && $mark['redeem']['points'] > 0 && ! isset( $tiene[ $id ][ self::REDEEMED ] ) ) {
				$escribir[ $id ][ self::REDEEMED ] = (string) $mark['redeem']['points'];
				if ( $mark['redeem']['reverted'] ) {
					$escribir[ $id ][ self::REDEMPTION_REVERTED ] = $ahora;
				}
				$canjes[] = $id;
			}
		}
		if ( array() === $escribir ) {
			return 0;
		}
		if ( $dry_run ) {
			// La autoritativa cubre todo `$escribir`: la real cuenta lo mismo (las demás son subconjunto).
			return count( $escribir );
		}

		foreach ( $tablas as $i => $tabla ) {
			$ids_tabla = 0 === $i ? array_keys( $escribir ) : $this->existing_orders( $tabla, array_keys( $escribir ) );
			$ya        = 0 === $i ? $tiene : $this->existing_meta( $tabla, $ids_tabla, $claves );
			$filas     = array();
			foreach ( $ids_tabla as $id ) {
				foreach ( $escribir[ $id ] as $clave => $valor ) {
					if ( ! isset( $ya[ $id ][ $clave ] ) ) {
						$filas[] = array( $id, $clave, $valor );
					}
				}
			}
			$this->insert_meta( $tabla, $filas );
			foreach ( $ids_tabla as $id ) {
				$tocados[ $id ] = true;
			}
		}

		if ( array() !== $canjes ) {
			$this->tag_coupon_items( $canjes, $coupon_prefix, $coupon_meta );
		}

		$this->flush_cache( array_keys( $tocados ) );
		return count( $tocados );
	}

	/**
	 * Las tablas a escribir: la autoritativa primero y, si la sincronía está encendida, la otra.
	 *
	 * @return list<array{table:string,id:string,orders:string,type_col:string}>
	 */
	private function tables(): array {
		global $wpdb;
		$posts    = array(
			'table'    => $wpdb->postmeta,
			'id'       => 'post_id',
			'orders'   => $wpdb->posts,
			'type_col' => 'post_type',
		);
		$hpos     = array(
			'table'    => $wpdb->prefix . 'wc_orders_meta',
			'id'       => 'order_id',
			'orders'   => $wpdb->prefix . 'wc_orders',
			'type_col' => 'type',
		);
		$usa_hpos = class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
		$sync     = 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled' );
		if ( $usa_hpos ) {
			return $sync ? array( $hpos, $posts ) : array( $hpos );
		}
		return ( $sync && $this->table_readable( $hpos['orders'] ) ) ? array( $posts, $hpos ) : array( $posts );
	}

	/** Si una tabla se puede leer (sirve también para las temporales de la suite). */
	private function table_readable( string $table ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nombre de tabla de WooCommerce con el prefijo del sitio.
		$wpdb->query( "SELECT 1 FROM `{$table}` LIMIT 1" );
		$ok = '' === $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		return $ok;
	}

	/**
	 * Los pedidos (`shop_order`) de la lista que existen en esa tabla.
	 *
	 * @param array{table:string,id:string,orders:string,type_col:string} $t
	 * @param int[]                                                        $ids
	 * @return list<int>
	 */
	private function existing_orders( array $t, array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$id_col       = $wpdb->posts === $t['orders'] ? 'ID' : 'id';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- tablas de WooCommerce con el prefijo del sitio; el IN-list sale de array_fill() sobre los mismos ids.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT {$id_col} FROM `{$t['orders']}` WHERE {$t['type_col']} = %s AND {$id_col} IN ({$placeholders})",
				...array_merge( array( 'shop_order' ), $ids )
			)
		);
		// phpcs:enable
		return array_values( array_map( 'intval', (array) $found ) );
	}

	/**
	 * Las metas que ya tienen esos pedidos en esa tabla.
	 *
	 * @param array{table:string,id:string,orders:string,type_col:string} $t
	 * @param int[]                                                        $ids
	 * @param string[]                                                     $keys
	 * @return array<int,array<string,bool>>
	 */
	private function existing_meta( array $t, array $ids, array $keys ): array {
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$ph_ids  = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$ph_keys = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- tablas de WooCommerce con el prefijo del sitio; los IN-list salen de array_fill().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$t['id']} AS oid, meta_key FROM `{$t['table']}`
				 WHERE {$t['id']} IN ({$ph_ids}) AND meta_key IN ({$ph_keys}) AND meta_value <> ''",
				...array_merge( $ids, $keys )
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$out[ (int) $row['oid'] ][ (string) $row['meta_key'] ] = true;
			}
		}
		return $out;
	}

	/**
	 * @param array{table:string,id:string,orders:string,type_col:string} $t
	 * @param list<array{0:int,1:string,2:string}>                         $filas
	 */
	private function insert_meta( array $t, array $filas ): void {
		global $wpdb;
		foreach ( array_chunk( $filas, self::ROWS_PER_INSERT ) as $tanda ) {
			$valores = array();
			$args    = array();
			foreach ( $tanda as $f ) {
				$valores[] = '(%d, %s, %s)';
				array_push( $args, $f[0], $f[1], $f[2] );
			}
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- tablas de WooCommerce con el prefijo del sitio; los placeholders se arman por fila junto con sus argumentos.
			$ok = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$t['table']}` ({$t['id']}, meta_key, meta_value) VALUES " . implode( ', ', $valores ),
					...$args
				)
			);
			// phpcs:enable
			if ( false === $ok ) {
				throw new \RuntimeException( 'acrwd: the order meta could not be written.' );
			}
		}
	}

	/**
	 * Marca como cupón de canje las líneas de cupón con ese prefijo de los pedidos dados, sin duplicar.
	 *
	 * @param int[] $order_ids
	 */
	private function tag_coupon_items( array $order_ids, string $prefix, string $meta ): void {
		global $wpdb;
		$items        = $wpdb->prefix . 'woocommerce_order_items';
		$itemmeta     = $wpdb->prefix . 'woocommerce_order_itemmeta';
		$placeholders = implode( ', ', array_fill( 0, count( $order_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- tablas de WooCommerce con el prefijo del sitio; el IN-list sale de array_fill().
		$ok       = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `{$itemmeta}` (order_item_id, meta_key, meta_value)
				 SELECT i.order_item_id, %s, '1' FROM `{$items}` i
				 WHERE i.order_id IN ({$placeholders}) AND i.order_item_type = 'coupon' AND i.order_item_name LIKE %s
				   AND NOT EXISTS ( SELECT 1 FROM `{$itemmeta}` m WHERE m.order_item_id = i.order_item_id AND m.meta_key = %s )",
				...array_merge( array( $meta ), $order_ids, array( $wpdb->esc_like( $prefix ) . '%', $meta ) )
			)
		);
		$item_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT order_item_id FROM `{$items}` WHERE order_id IN ({$placeholders}) AND order_item_type = 'coupon'",
				...$order_ids
			)
		);
		// phpcs:enable
		if ( false === $ok ) {
			throw new \RuntimeException( 'acrwd: the coupon line meta could not be written.' );
		}
		foreach ( (array) $item_ids as $item_id ) {
			wp_cache_delete( (int) $item_id, 'order_item_meta' );
		}
	}

	/**
	 * La caché de objetos de los pedidos tocados: el caché de pedidos de WooCommerce, el del almacén
	 * HPOS (pedido y metas, su API para quien escribe saltándose el CRUD) y el de posts.
	 *
	 * @param int[] $ids
	 */
	private function flush_cache( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		$container = function_exists( 'wc_get_container' ) ? wc_get_container() : null;
		if ( null !== $container && class_exists( OrdersTableDataStore::class ) ) {
			$almacen = $container->get( OrdersTableDataStore::class );
			if ( is_object( $almacen ) && method_exists( $almacen, 'clear_cached_data' ) ) {
				$almacen->clear_cached_data( $ids );
			}
		}
		$orden_cache = ( null !== $container && class_exists( OrderCache::class ) ) ? $container->get( OrderCache::class ) : null;
		foreach ( $ids as $id ) {
			if ( is_object( $orden_cache ) && method_exists( $orden_cache, 'remove' ) ) {
				$orden_cache->remove( $id );
			}
			wp_cache_delete( 'order-items-' . $id, 'orders' );
			clean_post_cache( $id );
		}
	}
}

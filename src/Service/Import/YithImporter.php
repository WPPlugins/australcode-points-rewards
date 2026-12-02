<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service\Import;

use Australcode\Rewards\Domain\Wallet\BalanceRepository;
use Australcode\Rewards\Domain\Wallet\CustomerBlock;
use Australcode\Rewards\Domain\Wallet\LedgerImport;
use Australcode\Rewards\Domain\Wallet\LedgerReason;
use Australcode\Rewards\Domain\Wallet\LifetimeNetLedger;
use Australcode\Rewards\Domain\Wallet\Transaction;
use Australcode\Rewards\Domain\Wallet\TransactionType;
use Australcode\Rewards\Hooks\OrderEarningHook;
use Australcode\Rewards\Service\BalanceRecalculator;
use Australcode\Rewards\Service\RedemptionCoupon;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0014AddBalanceLifetimeNet;
use Australcode\Rewards\Infrastructure\Orders\BulkOrderMeta;
use Australcode\Rewards\Service\WalletService;

defined( 'ABSPATH' ) || exit;

/**
 * Migra los puntos de YITH WooCommerce Points and Rewards. Dos modos:
 *
 * FULL (por defecto desde 1.5.0, ADR-028) — el historial fiel. Cada fila del log de YITH
 * (`{prefix}yith_ywpar_points_log`) entra al ledger con su fecha original, su pedido y un motivo
 * legible (`YithHistoryPlanner`); lo ganado abre lote con vencimiento contado desde esa fecha, y los
 * débitos consumen FIFO con la misma reproducción que el resto del plugin (`LotReplay`). La autoridad
 * sigue siendo el saldo de YITH (`_ywpar_user_total_points`): si el log no llega a él, la diferencia
 * entra como «Conciliación con YITH» y queda en el informe. Además: los clientes que YITH tenía
 * bloqueados quedan bloqueados, y cada pedido con puntos ganados en YITH queda marcado como premiado,
 * para que este plugin no lo premie otra vez al completarse y sí lo revierta si se reembolsa.
 *
 * BALANCES — el comportamiento de 1.4.x: tres asientos por cliente (ganado, usado y la diferencia),
 * fechados al importar y sin historial (ADR-026).
 *
 * Idempotente y reanudable en los dos: cada cliente queda marcado al terminar, y una corrida cortada
 * a mitad de un cliente se retoma desde la fila que faltaba. Los dos modos respetan la marca del otro:
 * un cliente importado por saldos no recibe además su historial (el ledger no se borra; ver ADR-028).
 */
final class YithImporter {

	public const MODE_FULL     = 'full';
	public const MODE_BALANCES = 'balances';

	/** YITH usermeta holding the current spendable balance (authoritative). */
	private const META_BALANCE = '_ywpar_user_total_points';

	/** YITH usermeta holding gross lifetime points collected. */
	private const META_COLLECTED = '_ywpar_points_collected';

	/** YITH usermeta holding gross lifetime points used (redeemed). */
	private const META_USED = '_ywpar_used_points';

	/** La marca del import de SALDOS (1.4.x y `--mode=balances`). */
	public const META_IMPORTED = '_acrwd_yith_imported';

	/** La marca del import FIEL (1.5.0). */
	public const META_HISTORY_IMPORTED = '_acrwd_yith_history_imported';

	/** El log de YITH, sin prefijo. */
	private const LOG_TABLE = 'yith_ywpar_points_log';

	/** El código con que YITH nombra sus cupones de canje (`ywpar_discount_<id>`). */
	private const YITH_COUPON_PREFIX = 'ywpar_discount';

	/** Cuántos casos de conciliación se listan en el informe. */
	private const CASES_MAX = 20;

	/** Si el log de YITH existe (se mide una vez por corrida). */
	private ?bool $has_log = null;

	public function __construct(
		private readonly WalletService $wallet,
		private readonly LedgerImport $ledger,
		private readonly BalanceRepository $balances,
		private readonly BalanceRecalculator $recalculator,
		private readonly CustomerBlock $blocks,
		private readonly BulkOrderMeta $orders,
	) {
	}

	/**
	 * Corre (o simula, con $dry_run) el import y devuelve el informe.
	 *
	 * @param callable(int,int):void|null $progress Se llama tras cada tanda con (procesados, total).
	 * @param float|null                  $deadline `microtime( true )` a partir del cual no se empieza
	 *                                              otra tanda (la pantalla de admin); null = sin límite.
	 */
	public function run( bool $dry_run = false, string $mode = self::MODE_FULL, int $batch = 200, ?callable $progress = null, ?float $deadline = null ): ImportReport {
		$mode          = self::MODE_BALANCES === $mode ? self::MODE_BALANCES : self::MODE_FULL;
		$this->has_log = null;
		$batch         = max( 1, $batch );
		$full          = self::MODE_FULL === $mode;
		$now           = current_time( 'mysql', true );

		$candidates = $this->candidate_user_ids( $full );
		$t          = array(
			'already'      => 0,
			'legacy'       => 0,
			'eligible'     => 0,
			'points'       => 0,
			'imported'     => 0,
			'rows'         => 0,
			'entries'      => 0,
			'skipped'      => 0,
			'snapshot'     => 0,
			'reconciled'   => 0,
			'recon_points' => 0,
			'lotless'      => 0,
			'lots'         => 0,
			'lot_points'   => 0,
			'past_lots'    => 0,
			'past_points'  => 0,
			'e30'          => 0,
			'e60'          => 0,
			'e90'          => 0,
			'orders'       => 0,
			'remaining'    => 0,
		);
		$cases      = array();
		$planner    = new YithHistoryPlanner(
			static fn ( string $local ): string => self::to_gmt( $local, $now ),
			static fn ( string $gmt ): ?string => OrderEarningHook::lot_expiry( null, $gmt )
		);
		$now_ts     = (int) strtotime( $now . ' UTC' );
		$has_log    = $full && $this->log_table_exists();
		$total      = count( $candidates );
		$processed  = 0;

		foreach ( array_chunk( $candidates, $batch ) as $chunk ) {
			if ( null !== $deadline && microtime( true ) >= $deadline ) {
				$t['remaining'] += count( $chunk );
				continue;
			}

			$marcas   = $this->markers( $chunk );
			$marks    = array();
			$totals   = $this->user_meta_ints( $chunk, self::META_BALANCE );
			$logs     = $has_log ? $this->log_rows( $chunk ) : array();
			$partials = ( $full && ! $dry_run ) ? $this->ledger->imported_rows( $chunk ) : array();

			foreach ( $chunk as $user_id ) {
				$mark = $marcas[ $user_id ] ?? array();
				if ( isset( $mark[ self::META_HISTORY_IMPORTED ] ) || isset( $mark[ self::META_IMPORTED ] ) ) {
					++$t['already'];
					if ( $full && ! isset( $mark[ self::META_HISTORY_IMPORTED ] ) ) {
						++$t['legacy'];
					}
					continue;
				}

				$balance = $totals[ $user_id ] ?? 0;

				if ( ! $full ) {
					$collected = (int) get_user_meta( $user_id, self::META_COLLECTED, true );
					$used      = (int) get_user_meta( $user_id, self::META_USED, true );
					if ( 0 === $balance && 0 === $collected && 0 === $used ) {
						continue;
					}
					++$t['eligible'];
					$t['points'] += $balance;
					if ( ! $dry_run ) {
						$this->import_balances( $user_id, $balance, $collected, $used );
						++$t['imported'];
					}
					continue;
				}

				$rows = $logs[ $user_id ] ?? array();
				if ( array() === $rows && 0 === $balance ) {
					continue;
				}

				++$t['eligible'];
				$t['points'] += $balance;

				// Reanudar no ajusta nada: el saldo NO incluye el prefijo que una corrida cortada alcanzó a
				// escribir (el delta se aplica una vez, con el plan entero, en `write_plan()`; A-08), así
				// que `balance_after` de la cola sigue desde el saldo actual más ese prefijo, como el plan.
				$start   = $dry_run ? 0 : $this->balances->find( $user_id )->points_balance;
				$already = $partials[ $user_id ] ?? 0;
				$plan    = $planner->plan( $user_id, $rows, $balance, $now, $start );

				$t['rows']    += $plan->log_rows;
				$t['entries'] += count( $plan->entries );
				$t['skipped'] += $plan->skipped_rows;
				$t['lotless'] += $plan->lotless;
				if ( $plan->is_snapshot() ) {
					++$t['snapshot'];
				}
				if ( 0 !== $plan->reconciliation ) {
					++$t['reconciled'];
					$t['recon_points'] += $plan->reconciliation;
					$cases[]            = array(
						'user_id' => $user_id,
						'replay'  => $plan->replay_sum,
						'yith'    => $plan->yith_total,
						'diff'    => $plan->reconciliation,
					);
				}
				foreach ( $plan->lots as $lot ) {
					++$t['lots'];
					$t['lot_points'] += $lot['remaining'];
					$vence            = null === $lot['expires_at'] ? null : (int) strtotime( $lot['expires_at'] . ' UTC' );
					if ( null === $vence ) {
						continue;
					}
					if ( $vence <= $now_ts ) {
						++$t['past_lots'];
						$t['past_points'] += $lot['remaining'];
						continue;
					}
					foreach ( array( 30, 60, 90 ) as $dias ) {
						if ( $vence <= $now_ts + $dias * DAY_IN_SECONDS ) {
							$t[ 'e' . $dias ] += $lot['remaining'];
						}
					}
				}

				$marks = self::order_marks( $plan, $marks );
				if ( $dry_run ) {
					continue;
				}

				$this->write_plan( $plan, $already );
				++$t['imported'];
			}

			// Los pedidos de la tanda, en bloque (unas pocas consultas por tanda, no un guardado por pedido). En
			// seco, `apply()` decide igual y sólo cuenta: el informe dice lo mismo en las dos corridas.
			$t['orders'] += $this->orders->apply( $marks, self::YITH_COUPON_PREFIX, RedemptionCoupon::ITEM_META, $dry_run );

			$processed += count( $chunk );
			if ( null !== $progress ) {
				$progress( $processed, $total );
			}
			// Una corrida de 12.000 clientes no puede ir llenando la caché del request.
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		}

		$blocked = $full ? $this->import_banned( $dry_run ) : 0;
		// Los cupones de YITH se retiran sólo cuando la corrida terminó: si quedan clientes, el canje
		// de YITH puede seguir vivo.
		$coupons = ( $full && 0 === $t['remaining'] ) ? $this->retire_coupons( $dry_run ) : 0;

		usort( $cases, static fn ( array $a, array $b ): int => abs( $b['diff'] ) <=> abs( $a['diff'] ) );

		return new ImportReport(
			candidates: count( $candidates ),
			already_imported: $t['already'],
			eligible: $t['eligible'],
			points: $t['points'],
			imported: $t['imported'],
			mode: $mode,
			dry_run: $dry_run,
			legacy_imported: $t['legacy'],
			log_rows: $t['rows'],
			ledger_entries: $t['entries'],
			skipped_rows: $t['skipped'],
			snapshot_users: $t['snapshot'],
			reconciled_users: $t['reconciled'],
			reconciliation_points: $t['recon_points'],
			reconciliation_cases: array_slice( $cases, 0, self::CASES_MAX ),
			lotless_points: $t['lotless'],
			live_lots: $t['lots'],
			live_lot_points: $t['lot_points'],
			past_due_lots: $t['past_lots'],
			past_due_points: $t['past_points'],
			expiring_30: $t['e30'],
			expiring_60: $t['e60'],
			expiring_90: $t['e90'],
			blocked: $blocked,
			coupons_retired: $coupons,
			orders_marked: $t['orders'],
			remaining: $t['remaining'],
		);
	}

	/**
	 * Escribe el plan de un cliente y lo deja cerrado: ledger, lotes, saldo, tier, pedidos y marca.
	 *
	 * @param int $already Filas de este cliente que una corrida anterior alcanzó a escribir.
	 */
	private function write_plan( YithHistoryPlan $plan, int $already ): void {
		$user_id = $plan->user_id;
		// Reanudar: el plan es determinista (mismo log, mismo orden), así que lo ya escrito es un
		// prefijo de él y se escribe sólo la cola.
		$this->ledger->append( array_slice( $plan->entries, min( $already, count( $plan->entries ) ) ) );

		// 🔴 wp-auditor/A-08 (1.6.0). El saldo se mueve por DELTA atómico, como `WalletService::credit()`.
		// Antes se recalculaba ABSOLUTO desde el ledger (`BalanceRecalculator::run()`: leer, calcular,
		// escribir) y un débito o crédito del mismo cliente que llegaba entre la lectura y la escritura
		// —un canje en la tienda que sigue abierta durante el import— se perdía en el saldo. El delta es
		// el del plan ENTERO: el saldo de este cliente sólo se toca acá, una vez y con todo el plan ya en
		// el ledger, así que una corrida cortada antes (a mitad del `append()` o justo después) no movió
		// nada y la reanudación aplica el plan completo.
		$d = self::plan_deltas( $plan->entries, M0014AddBalanceLifetimeNet::since() );
		$this->balances->apply_delta( $user_id, $d['points'], $d['earned'], $d['redeemed'] );
		if ( 0 !== $d['net'] && $this->balances instanceof LifetimeNetLedger ) {
			$this->balances->apply_net_delta( $user_id, $d['net'] );
		}
		// La marca va pegada al delta: es lo que impide aplicarlo dos veces si la corrida se corta después.
		update_user_meta( $user_id, self::META_HISTORY_IMPORTED, current_time( 'mysql', true ) );

		// Los lotes, por la misma reproducción que `wp acrwd recalc`.
		$this->recalculator->rebuild_lots( $user_id );

		/** Este hook está documentado en `WalletService::record()`. */
		do_action( 'acrwd_points_credited', $user_id, $plan->net(), TransactionType::Adjust, null, LedgerReason::YITH_IMPORT );
	}

	/**
	 * Lo que las filas de un plan mueven en el saldo, con la misma regla que `WalletService::credit()` y
	 * que `LedgerTotals` (la de `wp acrwd recalc`): `points` es la suma; `earned` las Earn positivas;
	 * `redeemed` las Redeem negativas, en positivo; `net` lo que las Refund (reversas) desde el corte de
	 * M0014 le restan al neto del tier, además de lo ganado (que `apply_delta()` ya suma al neto).
	 *
	 * @param list<Transaction> $entries
	 * @return array{points:int,earned:int,redeemed:int,net:int}
	 */
	public static function plan_deltas( array $entries, string $net_since ): array {
		$d = array(
			'points'   => 0,
			'earned'   => 0,
			'redeemed' => 0,
			'net'      => 0,
		);
		foreach ( $entries as $t ) {
			$d['points'] += $t->points_delta;
			if ( TransactionType::Earn === $t->type && $t->points_delta > 0 ) {
				$d['earned'] += $t->points_delta;
			} elseif ( TransactionType::Redeem === $t->type && $t->points_delta < 0 ) {
				$d['redeemed'] -= $t->points_delta;
			} elseif ( TransactionType::Refund === $t->type && (string) $t->created_at >= $net_since ) {
				$d['net'] += $t->points_delta;
			}
		}
		return $d;
	}

	/**
	 * Lo que hay que marcar en los pedidos de un cliente, para escribirlo en bloque al cerrar la tanda
	 * (`BulkOrderMeta`). Deja los pedidos de YITH como los dejaría este plugin, con las metas de
	 * `OrderEarningHook` y de `RedemptionCartHook`:
	 *
	 *  · premiados (y revertidos, si YITH revirtió todo): sin esto, un pedido premiado en YITH en
	 *    `processing` se premiaba OTRA VEZ al pasar a `completed`, y un reembolso posterior no
	 *    revertía lo importado;
	 *  · con canje: `_acrwd_points_redeemed` (y `_acrwd_redemption_reverted` si YITH ya lo devolvió
	 *    entero), y la línea del cupón de YITH (`ywpar_discount_*`) marcada como cupón de canje. Así
	 *    cancelar o reembolsar después de migrar devuelve los puntos como con un canje nativo, medido
	 *    por la misma `RefundMeasure` (ADR-028).
	 *
	 * Un pedido que este plugin ya premió o canjeó por su cuenta no se toca en esa mitad.
	 *
	 * @param array<int,array{award?:bool,redeem?:array{points:int,reverted:bool}}> $marks
	 * @return array<int,array{award?:bool,redeem?:array{points:int,reverted:bool}}>
	 */
	private static function order_marks( YithHistoryPlan $plan, array $marks ): array {
		foreach ( $plan->orders_awarded as $order_id ) {
			$marks[ $order_id ]['award'] = false;
		}
		foreach ( $plan->orders_reverted as $order_id ) {
			$marks[ $order_id ]['award'] = true;
		}
		foreach ( $plan->orders_redeemed as $order_id => $canje ) {
			$marks[ $order_id ]['redeem'] = $canje;
		}
		return $marks;
	}

	/**
	 * Los cupones que YITH generó para canjear (`shop_coupon` con la meta `ywpar_coupon`) van a la
	 * papelera. Si no, al desactivar YITH quedan como cupones válidos de WooCommerce, y un carrito con
	 * uno aplicaría el descuento sin descontar puntos. A la papelera y no borrados: se pueden
	 * restaurar, y la línea del pedido que los usó guarda su código igual.
	 *
	 * @return int Cupones enviados a la papelera (o que se enviarían).
	 */
	private function retire_coupons( bool $dry_run ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- una lectura de ids, una vez por corrida.
		$ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
					 WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') AND m.meta_value = %s",
					'ywpar_coupon',
					'shop_coupon',
					'1'
				)
			)
		);
		if ( $dry_run ) {
			return count( $ids );
		}
		$retirados = 0;
		foreach ( $ids as $id ) {
			if ( false !== wp_trash_post( $id ) ) {
				++$retirados;
			}
		}
		return $retirados;
	}

	/**
	 * Los clientes que YITH tenía bloqueados (`ywpar_banned_users`, un array de ids que puede traer
	 * `false`) quedan bloqueados acá: dejan de ganar y de canjear (B6).
	 *
	 * @return int Clientes bloqueados (o que se bloquearían).
	 */
	private function import_banned( bool $dry_run ): int {
		$raw = get_option( 'ywpar_banned_users', array() );
		$raw = is_string( $raw ) ? maybe_unserialize( $raw ) : $raw;
		if ( ! is_array( $raw ) ) {
			return 0;
		}
		$ids = array();
		foreach ( $raw as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 && false !== get_userdata( (int) $id ) ) {
				$ids[ (int) $id ] = true;
			}
		}
		$ids = array_keys( $ids );
		if ( ! $dry_run && array() !== $ids ) {
			$this->blocks->set_blocked_many( $ids, true );
		}
		return count( $ids );
	}

	/**
	 * El import de SALDOS (1.4.x): suma el saldo de YITH por el ledger y marca al usuario.
	 *
	 * El resultado neto es siempre `+$balance`, pase lo que pase con ganado y usado: la Earn y
	 * el Redeem llevan el lifetime, y el tercer movimiento cierra la diferencia.
	 */
	private function import_balances( int $user_id, int $balance, int $collected, int $used ): void {
		$collected = max( 0, $collected );
		$used      = max( 0, $used );
		$expira    = OrderEarningHook::lot_expiry( null );

		if ( $collected > 0 ) {
			$this->wallet->credit( $user_id, $collected, TransactionType::Earn, '', null, $expira, LedgerReason::YITH_EARNED );
		}
		if ( $used > 0 ) {
			$this->wallet->credit( $user_id, -$used, TransactionType::Redeem, '', null, null, LedgerReason::YITH_REDEEMED );
		}

		// Lo que YITH venció, canceló o ajustó a mano, que no está en ganado − usado.
		$diferencia = $balance - ( $collected - $used );
		if ( $diferencia > 0 ) {
			// Puntos que YITH dio fuera de «ganado»: entran como Earn para que venzan igual.
			$this->wallet->credit( $user_id, $diferencia, TransactionType::Earn, '', null, $expira, LedgerReason::YITH_BALANCE );
		} elseif ( $diferencia < 0 ) {
			$this->wallet->credit( $user_id, $diferencia, TransactionType::Adjust, '', null, null, LedgerReason::YITH_BALANCE );
		}

		update_user_meta( $user_id, self::META_IMPORTED, current_time( 'mysql', true ) );
	}

	/**
	 * Hora local de la tienda (como la guarda YITH) a UTC. Una fecha vacía o rota cae en el momento
	 * del import, que es lo menos malo: la fila sigue entrando y su lote vence desde hoy.
	 */
	private static function to_gmt( string $local, string $fallback ): string {
		if ( '' === $local || str_starts_with( $local, '0000-00-00' ) || false === strtotime( $local ) ) {
			return $fallback;
		}
		return get_gmt_from_date( $local );
	}

	/**
	 * Los clientes de origen: los que tienen saldo en YITH y, en el modo fiel, también los que sólo
	 * tienen historial.
	 *
	 * @return int[]
	 */
	private function candidate_user_ids( bool $with_log ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-shot migration over the usermeta table.
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s",
				self::META_BALANCE
			)
		);
		if ( $with_log && $this->log_table_exists() ) {
			$table = $wpdb->prefix . self::LOG_TABLE;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabla de YITH con el prefijo del sitio; sin valores de afuera.
			$ids = array_merge( $ids, (array) $wpdb->get_col( "SELECT DISTINCT user_id FROM `{$table}` WHERE user_id > 0" ) );
		}

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Si el log de YITH está. Se pregunta LEYÉNDOLO y no con `SHOW TABLES`: así responde igual para
	 * una tabla temporal (la suite de integración crea las tablas así) y no depende de permisos sobre
	 * `information_schema`.
	 */
	private function log_table_exists(): bool {
		if ( null !== $this->has_log ) {
			return $this->has_log;
		}
		global $wpdb;
		$table    = $wpdb->prefix . self::LOG_TABLE;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabla de YITH con el prefijo del sitio; sin valores de afuera.
		$wpdb->query( "SELECT id FROM `{$table}` LIMIT 1" );
		$this->has_log = '' === $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		return $this->has_log;
	}

	/**
	 * El log de una tanda de clientes, agrupado por cliente y en orden de id (el orden en que YITH
	 * escribió: el de los hechos).
	 *
	 * @param int[] $user_ids
	 * @return array<int,list<YithLogRow>>
	 */
	private function log_rows( array $user_ids ): array {
		global $wpdb;
		$table        = $wpdb->prefix . self::LOG_TABLE;
		$placeholders = implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- tabla de YITH con el prefijo del sitio; el IN-list sale de array_fill() sobre los mismos ids.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, action, order_id, amount, date_earning, description
				 FROM `{$table}` WHERE user_id IN ({$placeholders}) ORDER BY user_id ASC, id ASC",
				...$user_ids
			),
			ARRAY_A
		);
		// phpcs:enable

		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$fila                    = YithLogRow::from_db( $row );
				$out[ $fila->user_id ][] = $fila;
			}
		}
		return $out;
	}

	/**
	 * Las marcas de import de una tanda, en una consulta.
	 *
	 * @param int[] $user_ids
	 * @return array<int,array<string,bool>>
	 */
	private function markers( array $user_ids ): array {
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- el IN-list sale de array_fill() sobre los mismos ids.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_key FROM {$wpdb->usermeta}
				 WHERE meta_key IN (%s, %s) AND meta_value <> '' AND user_id IN ({$placeholders})",
				...array_merge( array( self::META_IMPORTED, self::META_HISTORY_IMPORTED ), $user_ids )
			),
			ARRAY_A
		);
		// phpcs:enable

		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$out[ (int) $row['user_id'] ][ (string) $row['meta_key'] ] = true;
			}
		}
		return $out;
	}

	/**
	 * Una meta entera de una tanda de clientes, en una consulta.
	 *
	 * @param int[] $user_ids
	 * @return array<int,int>
	 */
	private function user_meta_ints( array $user_ids, string $key ): array {
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- el IN-list sale de array_fill() sobre los mismos ids.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND user_id IN ({$placeholders})",
				...array_merge( array( $key ), $user_ids )
			),
			ARRAY_A
		);
		// phpcs:enable

		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$out[ (int) $row['user_id'] ] = (int) $row['meta_value'];
			}
		}
		return $out;
	}
}

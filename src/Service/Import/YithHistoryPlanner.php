<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service\Import;

use Australcode\Rewards\Domain\Wallet\LedgerReason;
use Australcode\Rewards\Domain\Wallet\LotReplay;
use Australcode\Rewards\Domain\Wallet\Transaction;
use Australcode\Rewards\Domain\Wallet\TransactionStatus;
use Australcode\Rewards\Domain\Wallet\TransactionType;

defined( 'ABSPATH' ) || exit;

/**
 * Traduce el historial de YITH de UN cliente a filas del ledger de este plugin. Puro: sin base y sin
 * WordPress (la zona horaria y la política de vencimiento entran como funciones), así que el dry-run,
 * la corrida real y los tests unitarios planifican exactamente lo mismo.
 *
 * LAS TRES REGLAS (ADR-028):
 *
 *  1. Cada fila de YITH es UNA fila del ledger, con su fecha original, su pedido y un motivo legible
 *     (`map()`); lo positivo que YITH fecha abre lote (una Earn), con vencimiento contado desde ESA
 *     fecha.
 *  2. Los lotes NO se calculan acá: se reproduce el ledger planificado con `LotReplay`, la misma regla
 *     que usan el consumo en vivo y `wp acrwd recalc`. Una sola implementación del FIFO: si el
 *     importador tuviera la suya, el primer `recalc` la «repararía».
 *  3. La autoridad es el saldo de YITH (`_ywpar_user_total_points`). Si la reproducción no llega a él,
 *     la diferencia entra como «Conciliación con YITH», fechada hoy (`reconcile()`), y además deja los
 *     lotes vivos sumando lo mismo que el saldo, para que el barrido no venza puntos que el cliente ya
 *     no tiene.
 *
 * @phpstan-type Spec array{type:TransactionType,points:int,order:?int,code:string,args:array<string,int|string>,created:string,expires:?string,status:TransactionStatus,reason:string,revert_order:?int,restore_order:?int,close_returns:?int}
 */
final class YithHistoryPlanner {

	/** Largo de la columna `reason` (varchar(191)). */
	private const REASON_MAX = 191;

	/** Largo de la columna `reason_args` (varchar(191)), donde viaja el JSON del contexto. */
	private const ARGS_MAX = 191;

	/** Acciones de YITH que ganan puntos por un pedido. */
	private const ORDER_EARN_ACTIONS = array( 'order_completed', 'order_processing' );

	/** @var callable(string):string Hora local de la tienda → UTC. */
	private $to_gmt;

	/** @var callable(string):?string Fecha UTC desde la que corre el lote → su vencimiento (o null). */
	private $expiry;

	/** @var array<int,int> Pedido → ganado vigente (del cliente que se planifica). */
	private array $earned = array();

	/** @var array<int,list<int>> Pedido → índices de sus Earn. */
	private array $earn_idx = array();

	/** @var array<int,int> Pedido → canjeado que todavía se puede devolver. */
	private array $returnable = array();

	/** @var array<int,int> Pedido → devuelto que todavía se puede volver a cobrar. */
	private array $returned = array();

	/** @var array<int,int> Pedido → puntos canjeados en él (`redeemed_points`, sin los re-cobros). */
	private array $redeemed = array();

	/** @var array<int,list<int>> Pedido → índices de sus devoluciones de canje todavía activas. */
	private array $return_idx = array();

	/** @var array<int,int> Pedido → revertido que todavía se puede deshacer. */
	private array $reversed = array();

	/**
	 * @param callable(string):string  $to_gmt Convierte `date_earning` (hora local) a UTC.
	 * @param callable(string):?string $expiry El vencimiento de un lote ganado en esa fecha UTC.
	 */
	public function __construct( callable $to_gmt, callable $expiry ) {
		$this->to_gmt = $to_gmt;
		$this->expiry = $expiry;
	}

	/**
	 * @param list<YithLogRow> $rows          El log del cliente, en orden de id.
	 * @param int              $yith_total    El saldo que YITH declara (la autoridad).
	 * @param string           $now_gmt       El momento del import (UTC).
	 * @param int              $start_balance El saldo que el cliente ya tiene acá (para `balance_after`).
	 */
	public function plan( int $user_id, array $rows, int $yith_total, string $now_gmt, int $start_balance = 0 ): YithHistoryPlan {
		$specs            = array();
		$skipped          = 0;
		$this->earned     = array();
		$this->earn_idx   = array();
		$this->returnable = array();
		$this->returned   = array();
		$this->reversed   = array();
		$this->redeemed   = array();
		$this->return_idx = array();

		foreach ( $rows as $row ) {
			if ( 0 === $row->amount ) {
				++$skipped;
				continue;
			}
			$spec = $this->map( $row, count( $specs ) );
			if ( null !== $spec['revert_order'] ) {
				$specs = $this->with_status( $specs, $this->earn_indices( $spec['revert_order'] ), TransactionStatus::Reverted );
			}
			if ( null !== $spec['restore_order'] ) {
				$specs = $this->with_status( $specs, $this->earn_indices( $spec['restore_order'] ), TransactionStatus::Active );
			}
			if ( null !== $spec['close_returns'] ) {
				// Como `close_redemption_returns_for_order()` en vivo: volver a cobrar un canje cierra sus
				// devoluciones, o el contador de lo devuelto lo seguiría restando al cancelar después.
				$specs = $this->with_status( $specs, $this->take_returns( $spec['close_returns'] ), TransactionStatus::Reverted );
			}
			$specs[] = $spec;
		}

		$log_rows = count( $rows );

		if ( 0 === $log_rows ) {
			// Saldo sin historial: un asiento único, como el import de saldos.
			if ( 0 !== $yith_total ) {
				$specs[] = $this->spec(
					$yith_total > 0 ? TransactionType::Earn : TransactionType::Adjust,
					$yith_total,
					null,
					LedgerReason::YITH_IMPORT,
					array( 'yith_log' => 0 ),
					$now_gmt,
					$yith_total > 0 ? ( $this->expiry )( $now_gmt ) : null
				);
			}
			return $this->build( $user_id, $specs, 0, 0, 0, $yith_total, 0, 0, $start_balance );
		}

		$replay_sum = 0;
		foreach ( $specs as $spec ) {
			$replay_sum += $spec['points'];
		}

		$before = count( $specs );
		$specs  = $this->reconcile( $specs, $replay_sum, $yith_total, $now_gmt );
		$recon  = 0;
		for ( $i = $before, $n = count( $specs ); $i < $n; $i++ ) {
			$recon += $specs[ $i ]['points'];
		}

		return $this->build( $user_id, $specs, $log_rows, $skipped, $replay_sum, $yith_total, $recon, count( $specs ) - $before, $start_balance );
	}

	/**
	 * Las filas planificadas con el estado de algunas cambiado (revertir o reabrir las Earn de un
	 * pedido, como hacen `revert_order()` y la reapertura en vivo).
	 *
	 * @param list<Spec> $specs
	 * @param list<int>  $indices
	 * @return list<Spec>
	 */
	private function with_status( array $specs, array $indices, TransactionStatus $status ): array {
		$out = array();
		foreach ( $specs as $i => $spec ) {
			if ( in_array( $i, $indices, true ) ) {
				$spec['status'] = $status;
			}
			$out[] = $spec;
		}
		return $out;
	}

	/**
	 * Los índices de las devoluciones de canje activas de un pedido, y las olvida (se cierran).
	 *
	 * @return list<int>
	 */
	private function take_returns( int $order ): array {
		$indices = $this->return_idx[ $order ] ?? array();
		unset( $this->return_idx[ $order ] );
		return $indices;
	}

	/**
	 * Los índices de las Earn de un pedido, en lo planificado hasta acá.
	 *
	 * @return list<int>
	 */
	private function earn_indices( int $order ): array {
		return $this->earn_idx[ $order ] ?? array();
	}

	/**
	 * Una fila de YITH a una fila del ledger.
	 *
	 * @return Spec
	 */
	private function map( YithLogRow $row, int $index ): array {
		$created = ( $this->to_gmt )( $row->date_earning );
		$order   = $row->order_id > 0 ? $row->order_id : null;
		$amount  = $row->amount;
		$ctx     = array( 'yith_log' => $row->id );
		$earn    = fn ( string $code, array $args = array(), string $reason = '' ): array => $this->spec( TransactionType::Earn, $amount, $order, $code, $args + $ctx, $created, ( $this->expiry )( $created ), $reason, $row->description );
		$move    = fn ( TransactionType $type, string $code, array $args = array(), string $reason = '' ): array => $this->spec( $type, $amount, $order, $code, $args + $ctx, $created, null, $reason, $row->description );
		$action  = $row->action;

		if ( 'expired_points' === $action ) {
			return $amount < 0
				? $move( TransactionType::Expire, LedgerReason::POINTS_EXPIRED )
				: $earn( LedgerReason::YITH_OTHER, array( 'action' => $action ) );
		}

		if ( 'admin_action' === $action ) {
			// El texto que escribió el administrador en YITH es SU motivo: `label()` lo muestra.
			$reason = mb_substr( $row->description, 0, self::REASON_MAX );
			return $amount > 0
				? $earn( LedgerReason::MANUAL_ADJUSTMENT, array(), $reason )
				: $move( TransactionType::Adjust, LedgerReason::MANUAL_ADJUSTMENT, array(), $reason );
		}

		if ( 'redeemed_points' === $action && $amount < 0 ) {
			if ( null !== $order ) {
				$this->returnable[ $order ] = ( $this->returnable[ $order ] ?? 0 ) - $amount;
				$this->redeemed[ $order ]   = ( $this->redeemed[ $order ] ?? 0 ) - $amount;
				return $move( TransactionType::Redeem, LedgerReason::ORDER_REDEEMED, array( 'order' => $order ) );
			}
			return $move( TransactionType::Redeem, LedgerReason::YITH_REDEEMED );
		}

		if ( null !== $order && in_array( $action, self::ORDER_EARN_ACTIONS, true ) && $amount > 0 ) {
			$this->earned[ $order ]     = ( $this->earned[ $order ] ?? 0 ) + $amount;
			$this->earn_idx[ $order ][] = $index;
			return $earn( LedgerReason::ORDER_EARNED, array( 'order' => $order ) );
		}

		if ( null !== $order && ( str_starts_with( $action, 'order_' ) || 'redeemed_points' === $action ) ) {
			return $amount > 0 ? $this->order_credit( $row, $index, $earn, $move ) : $this->order_debit( $row, $move );
		}

		if ( 'registration_exp' === $action ) {
			return $amount > 0
				? $earn( LedgerReason::SIGNUP_BONUS )
				: $move( TransactionType::Adjust, LedgerReason::YITH_BONUS_REMOVED );
		}

		if ( 'shared_points' === $action ) {
			return $amount > 0 ? $earn( LedgerReason::YITH_SHARED ) : $move( TransactionType::Adjust, LedgerReason::YITH_SHARED );
		}

		if ( str_ends_with( $action, '_exp' ) ) {
			return $amount > 0 ? $earn( LedgerReason::YITH_BONUS ) : $move( TransactionType::Adjust, LedgerReason::YITH_BONUS_REMOVED );
		}

		$args = array( 'action' => mb_substr( $action, 0, 40 ) );
		return $amount > 0 ? $earn( LedgerReason::YITH_OTHER, $args ) : $move( TransactionType::Adjust, LedgerReason::YITH_OTHER, $args );
	}

	/**
	 * Un positivo de pedido que no es ganar: devolver un canje, o deshacer una reversa.
	 *
	 * @return Spec
	 */
	private function order_credit( YithLogRow $row, int $index, callable $earn, callable $move ): array {
		$order  = $row->order_id;
		$amount = $row->amount;
		if ( ( $this->returnable[ $order ] ?? 0 ) > 0 ) {
			// El canje devuelto (`order_refund` positivo): reabre lo que consumió, como en vivo (ADR-014).
			$this->returnable[ $order ]  -= $amount;
			$this->returned[ $order ]     = ( $this->returned[ $order ] ?? 0 ) + $amount;
			$this->return_idx[ $order ][] = $index;
			return $move( TransactionType::Adjust, LedgerReason::REDEMPTION_RETURNED, array( 'order' => $order ) );
		}
		if ( ( $this->reversed[ $order ] ?? 0 ) > 0 ) {
			$this->reversed[ $order ] -= $amount;
			$this->earned[ $order ]    = ( $this->earned[ $order ] ?? 0 ) + $amount;
			$spec                      = $move( TransactionType::Refund, LedgerReason::ORDER_REFUND_DELETED, array( 'order' => $order ) );
			$spec['restore_order']     = $order;
			return $spec;
		}
		// Un positivo de pedido sin nada que devolver: YITH lo fecha y lo vence como cualquier punto.
		return $earn( LedgerReason::YITH_OTHER, array( 'action' => mb_substr( $row->action, 0, 40 ) ) );
	}

	/**
	 * Un negativo de pedido que no es canjear: volver a cobrar un canje devuelto, o revertir lo ganado.
	 *
	 * @return Spec
	 */
	private function order_debit( YithLogRow $row, callable $move ): array {
		$order  = $row->order_id;
		$puntos = -$row->amount;
		if ( ( $this->returned[ $order ] ?? 0 ) > 0 ) {
			// `order_processing` / `order_pending` / `order_on-hold` negativo tras una devolución.
			$this->returned[ $order ]  -= $puntos;
			$this->returnable[ $order ] = ( $this->returnable[ $order ] ?? 0 ) + $puntos;
			$spec                       = $move( TransactionType::Redeem, LedgerReason::REDEMPTION_RECHARGED, array( 'order' => $order ) );
			$spec['close_returns']      = $order;
			return $spec;
		}
		$ganado = $this->earned[ $order ] ?? 0;
		if ( $ganado > 0 ) {
			// `order_cancelled` / `order_failed`: la reversa de lo ganado, como `revert_order()`.
			$this->reversed[ $order ] = ( $this->reversed[ $order ] ?? 0 ) + $puntos;
			$this->earned[ $order ]   = max( 0, $ganado - $puntos );
			if ( $puntos >= $ganado ) {
				$spec                 = $move( TransactionType::Refund, LedgerReason::ORDER_REVERTED, array( 'order' => $order ) );
				$spec['revert_order'] = $order;
				return $spec;
			}
			return $move( TransactionType::Refund, LedgerReason::ORDER_PARTIAL_REFUND, array( 'order' => $order ) );
		}
		return $move( TransactionType::Adjust, LedgerReason::YITH_OTHER, array( 'action' => mb_substr( $row->action, 0, 40 ) ) );
	}

	/**
	 * La conciliación con el saldo de YITH, en a lo más dos asientos visibles fechados hoy.
	 *
	 * Busca dos cosas a la vez: que el saldo sea el de YITH, y que los lotes vivos sumen ese saldo (T).
	 * Si los lotes suman MÁS que el saldo de YITH (el cliente gastó más de lo que tenía en lotes, o YITH
	 * venció de más), un ajuste negativo los consume FIFO hasta T; si suman menos, una Earn abre el lote
	 * que falta, que vence desde hoy (ADR-026: lo importado vence). Lo que queda de diferencia, si queda,
	 * es un ajuste sin lote. Si aun así quedan puntos sin lote (el saldo supera a los lotes y no hay
	 * forma de fecharlos), se informan: no vencen nunca.
	 *
	 * @param list<Spec> $specs
	 * @return list<Spec>
	 */
	private function reconcile( array $specs, int $replay_sum, int $yith_total, string $now_gmt ): array {
		$lotes  = $this->live_lot_points( $specs );
		$meta   = max( 0, $yith_total );
		$saldo  = $replay_sum;
		$ctx    = array( 'yith_log' => 0 ); // marca de importado (reanudar) sin fila de YITH detrás.
		$motivo = LedgerReason::YITH_RECONCILIATION;

		if ( $lotes > $meta ) {
			$specs[] = $this->spec( TransactionType::Adjust, $meta - $lotes, null, $motivo, $ctx, $now_gmt, null );
			$saldo  += $meta - $lotes;
			$lotes   = $meta;
		}

		$falta  = $yith_total - $saldo;
		$hueco  = $meta - $lotes;
		$expira = ( $this->expiry )( $now_gmt );

		if ( $falta >= $hueco ) {
			if ( $hueco > 0 ) {
				$specs[] = $this->spec( TransactionType::Earn, $hueco, null, $motivo, $ctx, $now_gmt, $expira );
			}
			if ( $falta - $hueco > 0 ) {
				$specs[] = $this->spec( TransactionType::Adjust, $falta - $hueco, null, $motivo, $ctx, $now_gmt, null );
			}
		} elseif ( $falta > 0 ) {
			$specs[] = $this->spec( TransactionType::Earn, $falta, null, $motivo, $ctx, $now_gmt, $expira );
		} elseif ( $falta < 0 ) {
			$specs[] = $this->spec( TransactionType::Adjust, $falta, null, $motivo, $ctx, $now_gmt, null );
		}

		return $specs;
	}

	/**
	 * @param list<Spec> $specs
	 */
	private function live_lot_points( array $specs ): int {
		$total = 0;
		foreach ( $this->replay( $specs ) as $estado ) {
			$total += $estado['remaining'];
		}
		return $total;
	}

	/**
	 * La reproducción de `LotReplay` sobre las filas planificadas, con ids sintéticos 1..n.
	 *
	 * @param list<Spec> $specs
	 * @return array<int,array{remaining:int,expired:bool}>
	 */
	private function replay( array $specs ): array {
		return LotReplay::run( $this->transactions( $specs, 0 ) );
	}

	/**
	 * @param list<Spec> $specs
	 * @param array<int,int>            $remaining Remanente por id sintético (vacío: el de la Earn entera).
	 * @return list<Transaction>
	 */
	private function transactions( array $specs, int $start_balance, array $remaining = array() ): array {
		$out   = array();
		$saldo = $start_balance;
		foreach ( $specs as $i => $spec ) {
			$id     = $i + 1;
			$saldo += $spec['points'];
			$out[]  = new Transaction(
				id: $id,
				user_id: 0,
				type: $spec['type'],
				points_delta: $spec['points'],
				balance_after: $saldo,
				order_id: $spec['order'],
				reason: $spec['reason'],
				expires_at: $spec['expires'],
				status: $spec['status'],
				created_at: $spec['created'],
				points_remaining: $remaining[ $id ] ?? 0,
				reason_code: $spec['code'],
				reason_args: $spec['args'],
			);
		}
		return $out;
	}

	/**
	 * @param list<Spec> $specs
	 */
	private function build( int $user_id, array $specs, int $log_rows, int $skipped, int $replay_sum, int $yith_total, int $recon, int $recon_rows, int $start_balance ): YithHistoryPlan {
		$lotes     = $this->replay( $specs );
		$remaining = array();
		$vivos     = array();
		$en_lotes  = 0;
		foreach ( $lotes as $id => $estado ) {
			$remaining[ $id ] = $estado['remaining'];
			if ( $estado['remaining'] > 0 ) {
				$en_lotes += $estado['remaining'];
				$vivos[]   = array(
					'remaining'  => $estado['remaining'],
					'expires_at' => $specs[ $id - 1 ]['expires'],
				);
			}
		}

		$entries = array();
		foreach ( $this->transactions( $specs, $start_balance, $remaining ) as $t ) {
			$entries[] = new Transaction(
				id: null,
				user_id: $user_id,
				type: $t->type,
				points_delta: $t->points_delta,
				balance_after: $t->balance_after,
				order_id: $t->order_id,
				reason: $t->reason,
				expires_at: $t->expires_at,
				status: $t->status,
				created_at: $t->created_at,
				points_remaining: $t->points_remaining,
				reason_code: $t->reason_code,
				reason_args: $t->reason_args,
			);
		}

		$premiados  = array();
		$revertidos = array();
		foreach ( $specs as $spec ) {
			if ( TransactionType::Earn !== $spec['type'] || LedgerReason::ORDER_EARNED !== $spec['code'] || null === $spec['order'] ) {
				continue;
			}
			if ( TransactionStatus::Reverted === $spec['status'] ) {
				$revertidos[ $spec['order'] ] = true;
			} else {
				$premiados[ $spec['order'] ] = true;
			}
		}
		foreach ( array_keys( $premiados ) as $order ) {
			unset( $revertidos[ $order ] );
		}

		$saldo = $replay_sum + $recon;
		if ( 0 === $log_rows ) {
			$saldo = $yith_total;
		}

		return new YithHistoryPlan(
			user_id: $user_id,
			entries: $entries,
			log_rows: $log_rows,
			skipped_rows: $skipped,
			replay_sum: $replay_sum,
			yith_total: $yith_total,
			reconciliation: $recon,
			reconciliation_rows: $recon_rows,
			lotless: max( 0, $saldo - $en_lotes ),
			lots: $vivos,
			orders_awarded: array_map( 'intval', array_keys( $premiados ) ),
			orders_reverted: array_map( 'intval', array_keys( $revertidos ) ),
			orders_redeemed: $this->orders_redeemed(),
		);
	}

	/**
	 * Lo canjeado en cada pedido, como lo deja el canje nativo: `points` es la meta
	 * `_acrwd_points_redeemed` (lo canjeado, sin restar devoluciones: esas viven en el ledger como
	 * `redemption_returned` activas y la reversa las descuenta), y `reverted` si YITH ya devolvió
	 * todo (la meta `_acrwd_redemption_reverted`, para que cancelar no devuelva dos veces).
	 *
	 * @return array<int,array{points:int,reverted:bool}>
	 */
	private function orders_redeemed(): array {
		$out = array();
		foreach ( $this->redeemed as $order => $points ) {
			if ( $points > 0 ) {
				$out[ (int) $order ] = array(
					'points'   => $points,
					'reverted' => ( $this->returned[ $order ] ?? 0 ) >= $points,
				);
			}
		}
		return $out;
	}

	/**
	 * @param array<string,int|string> $args
	 * @return Spec
	 */
	private function spec( TransactionType $type, int $points, ?int $order, string $code, array $args, string $created, ?string $expires, string $reason = '', string $note = '' ): array {
		if ( '' === $reason ) {
			$reason = LedgerReason::english( $code, $args );
		}
		return array(
			'type'          => $type,
			'points'        => $points,
			'order'         => $order,
			'code'          => $code,
			'args'          => self::fit_args( $args, $note ),
			'created'       => $created,
			'expires'       => TransactionType::Earn === $type && $points > 0 ? $expires : null,
			'status'        => TransactionStatus::Active,
			'reason'        => mb_substr( $reason, 0, self::REASON_MAX ),
			'revert_order'  => null,
			'restore_order' => null,
			'close_returns' => null,
		);
	}

	/**
	 * Los argumentos del motivo más la descripción original de YITH (`note`), recortada para que el
	 * JSON quepa en la columna: `wpdb::insert()` no escribe una fila cuyo valor no cabe, y lo hace sin
	 * avisar (api/R-03).
	 *
	 * @param array<string,int|string> $args
	 * @return array<string,int|string>
	 */
	private static function fit_args( array $args, string $note ): array {
		$note = trim( $note );
		if ( '' === $note ) {
			return $args;
		}
		$largo = mb_strlen( $note );
		while ( $largo > 0 ) {
			$con = $args + array( 'note' => mb_substr( $note, 0, $largo ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- la misma codificación que `Transaction::to_row()`.
			if ( strlen( (string) json_encode( $con ) ) <= self::ARGS_MAX ) {
				return $con;
			}
			$largo = (int) floor( $largo * 0.8 );
		}
		return $args;
	}
}

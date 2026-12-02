<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service;

use Australcode\Rewards\Domain\Wallet\Balance;
use Australcode\Rewards\Domain\Wallet\BalanceRepository;
use Australcode\Rewards\Domain\Wallet\ConditionalDebit;
use Australcode\Rewards\Domain\Wallet\CustomerBlock;
use Australcode\Rewards\Domain\Wallet\ExpiryGateway;
use Australcode\Rewards\Domain\Wallet\LedgerReason;
use Australcode\Rewards\Domain\Wallet\LifetimeNetLedger;
use Australcode\Rewards\Domain\Wallet\Transaction;
use Australcode\Rewards\Domain\Wallet\TransactionRepository;
use Australcode\Rewards\Domain\Wallet\TransactionType;

defined( 'ABSPATH' ) || exit;

/**
 * The single entry point for points movements. Every credit/debit writes one
 * ledger entry AND updates the denormalized balance, keeping them in sync.
 *
 * lifetime_earned / lifetime_redeemed are gross running totals (never decreased
 * by refunds); points_balance is the net spendable balance.
 */
final class WalletService {

	/** Largo de la columna `reason` (varchar(191)). */
	private const REASON_MAX = 191;

	/** Largo de la columna `reason_code` (varchar(64), M0012). */
	private const REASON_CODE_MAX = 64;

	/**
	 * Las dependencias opcionales son OPCIONALES a propósito, y el contenedor las pasa
	 * siempre. La suite tiene ~40 sitios que construyen el servicio con dos argumentos, en
	 * archivos de tests de todas las olas; hacerlas obligatorias los rompe a la vez sin que
	 * ninguno pruebe nada nuevo. Sin ellas: nadie está bloqueado y el neto sigue al bruto.
	 */
	public function __construct(
		private readonly BalanceRepository $balances,
		private readonly TransactionRepository $transactions,
		private readonly ?CustomerBlock $blocks = null,
		private readonly ?LifetimeNetLedger $net = null,
		private readonly ?ConditionalDebit $debit = null,
		private readonly ?ExpiryGateway $lots = null,
		private readonly ?RoleGate $roles = null,
	) {
	}

	/**
	 * Si el usuario gana puntos por los roles del programa (`earning_roles`; vacío = todos). Como
	 * el bloqueo, frena lo AUTOMÁTICO (premios y bonos); el ajuste manual del admin sigue pasando.
	 */
	public function role_can_earn( int $user_id ): bool {
		return null === $this->roles || $this->roles->can_earn( $user_id );
	}

	/**
	 * Si el usuario canjea por los roles del programa (`redemption_roles`, filtro `acrwd_user_can_redeem`;
	 * vacío = todos). La misma pregunta que `RedemptionService::role_can_redeem()`, publicada acá para el
	 * canje por recompensas (Pro), que sólo depende de la billetera (wp-auditor/A-04).
	 */
	public function role_can_redeem( int $user_id ): bool {
		return null === $this->roles || $this->roles->can_redeem( $user_id );
	}

	/**
	 * Whether the customer is blocked (B6). The blocked customer stops earning automatic
	 * points and stops redeeming; a manual admin adjustment still applies.
	 *
	 * Lo publica W1 para las otras olas (§2.3): el canje por cupón y los bonos Pro preguntan
	 * acá en vez de sumar una dependencia a su propia factory.
	 */
	public function is_blocked( int $user_id ): bool {
		return null !== $this->blocks && $this->blocks->is_blocked( $user_id );
	}

	/**
	 * Un crédito AUTOMÁTICO (bono, premio, referido): el mismo `credit()`, con la guarda del
	 * bloqueo y el motivo como código traducible.
	 *
	 * 🔴 QUÉ DEFECTO CIERRA (dinero/D-08 ≡ pro/P-05 · wp-auditor/A-25, el camino). El contrato del
	 * bloqueo dice «deja de ganar», y sólo el premio de pedido lo miraba: los once créditos
	 * automáticos iban por `credit()` sin guarda. Éste es el camino con guarda; el ajuste manual
	 * del admin sigue por `credit()`, que es su override.
	 *
	 * @param array<string,int|string> $reason_args Argumentos del código (`order`, `coupon`, …).
	 * @return Transaction|null La fila escrita, o null si el cliente está bloqueado (no se escribe nada).
	 */
	public function credit_reward(
		int $user_id,
		int $points,
		TransactionType $type,
		string $reason_code,
		array $reason_args = array(),
		?int $order_id = null,
		?string $expires_at = null
	): ?Transaction {
		if ( $this->is_blocked( $user_id ) || ! $this->role_can_earn( $user_id ) ) {
			return null;
		}
		return $this->credit( $user_id, $points, $type, '', $order_id, $expires_at, $reason_code, $reason_args );
	}

	/**
	 * Devuelve puntos canjeados, y reabre los lotes que ese canje consumió.
	 *
	 * Es la ÚNICA forma correcta de devolver un canje (el del carrito o un cupón), porque un
	 * `Adjust` positivo a secas no abre lote: el saldo vuelve y los lotes no, y esos puntos no
	 * vencen nunca (wp-auditor/A-12, ADR-014). La reapertura la hace la reproducción cronológica
	 * del ledger (`ExpiryGateway::rebuild_lots()`), que reconoce la devolución por su código.
	 *
	 * @param int                      $points      Puntos a devolver (positivo).
	 * @param int|null                 $order_id    El pedido del canje del carrito, o null (cupón).
	 * @param string                   $reason_code Uno de `LedgerReason::RETURN_CODES`.
	 * @param array<string,int|string> $reason_args Argumentos del código.
	 * @param int|null                 $redeem_id   La fila Redeem que se devuelve, cuando no hay
	 *                                              pedido que la identifique (el cupón).
	 */
	public function return_redemption(
		int $user_id,
		int $points,
		?int $order_id,
		string $reason_code = LedgerReason::REDEMPTION_RETURNED,
		array $reason_args = array(),
		?int $redeem_id = null
	): Transaction {
		if ( null !== $order_id && ! isset( $reason_args['order'] ) ) {
			$reason_args['order'] = $order_id;
		}
		if ( null !== $redeem_id ) {
			$reason_args['redeem_id'] = $redeem_id;
		}
		return $this->credit( $user_id, $points, TransactionType::Adjust, '', $order_id, null, $reason_code, $reason_args );
	}

	/**
	 * Records a points movement. `$points` is signed (positive to grant, negative
	 * to deduct). Returns the persisted ledger entry (with its new id).
	 *
	 * `$reason_code` (un `LedgerReason::*`) y `$reason_args` son el motivo traducible; `$reason`
	 * queda para el texto libre del comerciante. Con código y sin texto, `reason` guarda la
	 * versión en inglés como respaldo de la fila cruda (REST, exports).
	 *
	 * @param array<string,int|string> $reason_args
	 */
	public function credit(
		int $user_id,
		int $points,
		TransactionType $type,
		string $reason = '',
		?int $order_id = null,
		?string $expires_at = null,
		string $reason_code = '',
		array $reason_args = array()
	): Transaction {
		if ( '' === $reason && '' !== $reason_code ) {
			$reason = LedgerReason::english( $reason_code, $reason_args );
		}
		// 🔴 api/R-03. `reason` es varchar(191), y `wpdb::insert()` NO escribe una fila cuyo valor
		// no cabe: devuelve false sin lanzar. Como el saldo se mueve primero, un motivo de 200
		// caracteres (una integración, un CSV con la glosa completa) dejaba un saldo sin fila en
		// el ledger y el REST contestaba 200 con `transaction_id: 0`. La guarda vive acá, en el
		// dominio, y no en cada llamador.
		$reason      = mb_substr( $reason, 0, self::REASON_MAX );
		$reason_code = substr( $reason_code, 0, self::REASON_CODE_MAX );

		// EL DELTA PRIMERO, y el ledger con el valor que quedó en la base.
		//
		// Antes esto era leer-modificar-escribir: se leía el saldo, se calculaba el nuevo
		// en PHP, se insertaba la transacción con ese número y recién después se escribía
		// un ABSOLUTO. Dos operaciones concurrentes sobre el mismo usuario se pisaban, y el
		// ledger —inmutable— quedaba registrando más de lo que el saldo decía.
		//
		// Ahora el delta lo aplica la base y `balance_after` sale de RELEER el resultado,
		// así que es cierto incluso si otro proceso escribió en el medio.
		$earned_delta   = ( TransactionType::Earn === $type && $points > 0 ) ? $points : 0;
		$redeemed_delta = ( TransactionType::Redeem === $type && $points < 0 ) ? -$points : 0;

		$balance = $this->balances->apply_delta( $user_id, $points, $earned_delta, $redeemed_delta );

		return $this->record( $user_id, $points, $type, $reason, $order_id, $expires_at, $reason_code, $reason_args, $balance->points_balance, $earned_delta, $redeemed_delta );
	}

	/**
	 * Un débito que se escribe SÓLO si el saldo alcanza (A-30, DS-18): la escritura del saldo es
	 * condicional y atómica, y recién si ganó se escribe la fila del ledger.
	 *
	 * @param int                      $points      Cuánto debitar (positivo).
	 * @param array<string,int|string> $reason_args
	 * @return Transaction|null La fila, o null si el saldo no alcanzaba (no se movió nada).
	 */
	public function debit_if_available(
		int $user_id,
		int $points,
		TransactionType $type,
		string $reason_code,
		array $reason_args = array(),
		?int $order_id = null,
		string $reason = ''
	): ?Transaction {
		if ( $points <= 0 ) {
			return null;
		}
		$redeemed_delta = TransactionType::Redeem === $type ? $points : 0;

		if ( null === $this->debit ) {
			// Sin el puerto (los dobles en memoria): el mismo contrato, sin la atomicidad.
			if ( $this->balances->find( $user_id )->points_balance < $points ) {
				return null;
			}
			return $this->credit( $user_id, -$points, $type, $reason, $order_id, null, $reason_code, $reason_args );
		}

		$reason      = mb_substr( '' === $reason ? LedgerReason::english( $reason_code, $reason_args ) : $reason, 0, self::REASON_MAX );
		$reason_code = substr( $reason_code, 0, self::REASON_CODE_MAX );

		$balance = $this->debit->debit_if_available( $user_id, $points, $redeemed_delta );
		if ( null === $balance ) {
			return null;
		}

		return $this->record( $user_id, -$points, $type, $reason, $order_id, null, $reason_code, $reason_args, $balance->points_balance, 0, $redeemed_delta );
	}

	/**
	 * La fila del ledger de un movimiento cuyo saldo YA se aplicó, y el aviso a quien escucha.
	 *
	 * @param array<string,int|string> $reason_args
	 */
	private function record(
		int $user_id,
		int $points,
		TransactionType $type,
		string $reason,
		?int $order_id,
		?string $expires_at,
		string $reason_code,
		array $reason_args,
		int $new_balance,
		int $earned_delta,
		int $redeemed_delta
	): Transaction {
		// Una reversa (Refund) baja lo ganado NETO, que es la base del tier (DS-03); una Refund
		// positiva (el reembolso se borró, D-20) lo repone. Canjear, ajustar o vencer no: no dicen
		// «esto no se ganó».
		if ( null !== $this->net && TransactionType::Refund === $type ) {
			$this->net->apply_net_delta( $user_id, $points );
		}

		try {
			$id = $this->transactions->insert(
				new Transaction(
					id: null,
					user_id: $user_id,
					type: $type,
					points_delta: $points,
					balance_after: $new_balance,
					order_id: $order_id,
					reason: $reason,
					expires_at: $expires_at,
					reason_code: $reason_code,
					reason_args: $reason_args,
				)
			);
		} catch ( \RuntimeException $e ) {
			// Sin fila en el ledger no hay movimiento: se deshace el delta (también atómico) y
			// se avisa. PARCHE rotulado: el arreglo de raíz es envolver delta e inserción en una
			// transacción MySQL, que acá no se hizo porque la suite de integración corre cada test
			// dentro de una transacción de WP_UnitTestCase y un START TRANSACTION anidado hace
			// commit implícito de la de afuera (rompería el aislamiento de los tests).
			$this->balances->apply_delta( $user_id, -$points, -$earned_delta, -$redeemed_delta );
			if ( null !== $this->net && TransactionType::Refund === $type ) {
				$this->net->apply_net_delta( $user_id, -$points );
			}
			throw $e;
		}

		$entry = new Transaction(
			id: $id,
			user_id: $user_id,
			type: $type,
			points_delta: $points,
			balance_after: $new_balance,
			order_id: $order_id,
			reason: $reason,
			expires_at: $expires_at,
			reason_code: $reason_code,
			reason_args: $reason_args,
		);

		/**
		 * Se dispara en TODO movimiento de la billetera, crédito o débito (`$points` con signo).
		 *
		 * Existe porque `refresh_tier()` sólo corría colgado de `acrwd_points_earned`, que es
		 * del premio de pedido: bonos, ajustes, el vínculo de invitado y el importador movían
		 * lo ganado sin refrescar el tier ni avisar a nadie (dinero/D-14). Es también el evento
		 * que le faltaba a una integración (CRM, correo de felicitación).
		 *
		 * Público desde 1.4.0 (catálogo del Help y readme).
		 *
		 * @hook acrwd_points_credited action ( int $user_id, int $points, TransactionType $type, ?int $order_id, string $reason_code )
		 *
		 * @param int             $user_id     Cliente.
		 * @param int             $points      Delta con signo.
		 * @param TransactionType $type        Tipo del movimiento.
		 * @param int|null        $order_id    Pedido asociado, si lo hay.
		 * @param string          $reason_code Código del motivo (`LedgerReason::*`), o vacío.
		 */
		do_action( 'acrwd_points_credited', $user_id, $points, $type, $order_id, $reason_code );

		// 🔴 wp-auditor/A-12 (ADR-014). Una devolución de canje —o una reversa deshecha porque se
		// borró el reembolso (D-20)— REABRE los lotes que consumió, con su vencimiento original. La
		// reapertura la calcula la reproducción cronológica del ledger (`LotReplay`), que sabe qué
		// consumió cada fila porque aplica la misma regla que el consumo en vivo. Sin esto el saldo
		// volvía y los lotes no, y esos puntos no vencían nunca.
		if ( null !== $this->lots && ( LedgerReason::is_return( $entry ) || ( TransactionType::Refund === $type && $points > 0 ) ) ) {
			$this->lots->rebuild_lots( $user_id );
		}

		return $entry;
	}

	public function get_balance( int $user_id ): Balance {
		return $this->balances->find( $user_id );
	}

	/**
	 * @return Transaction[]
	 */
	public function get_transactions( int $user_id, int $limit = 20, int $offset = 0 ): array {
		return $this->transactions->for_user( $user_id, $limit, $offset );
	}

	public function count_transactions( int $user_id ): int {
		return $this->transactions->count_for_user( $user_id );
	}

	/**
	 * Total active points earned for an order — the authoritative awarded amount.
	 * Sums the active Earn entries; 0 before award or once the order is reverted.
	 */
	public function points_earned_for_order( int $order_id ): int {
		$total = 0;
		foreach ( $this->transactions->active_for_order( $order_id ) as $entry ) {
			if ( TransactionType::Earn === $entry->type && $entry->points_delta > 0 ) {
				$total += $entry->points_delta;
			}
		}
		return $total;
	}

	/**
	 * Quién recibió el premio de un pedido: el `user_id` de sus filas Earn activas, o 0 si no tiene.
	 *
	 * 🔴 wp-auditor/A-12 (1.6.0). Las reversas cobraban al cliente ACTUAL del pedido (`customer_id`): si
	 * un admin le cambió el cliente a un pedido ya premiado, cancelarlo o reembolsarlo le quitaba los
	 * puntos al nuevo (saldo negativo) y el que los recibió se los quedaba. El ledger dice a quién se le
	 * acreditó; las reversas van contra ése. Un pedido tiene un solo premiado: reabrirlo (`maybe_reopen`)
	 * cierra las filas del ciclo anterior antes de premiar al cliente vigente.
	 */
	/**
	 * Who paid an order with points: the user of the order's Redeem entry, or 0 if none. The
	 * order's customer can change after checkout (an admin reassigns it), and the points a
	 * cancellation or refund gives back belong to whoever spent them (wp-auditor/A-12, canje).
	 */
	public function redeemer_for_order( int $order_id ): int {
		foreach ( $this->transactions->active_for_order( $order_id ) as $entry ) {
			if ( TransactionType::Redeem === $entry->type && $entry->points_delta < 0 && $entry->user_id > 0 ) {
				return $entry->user_id;
			}
		}
		return 0;
	}

	public function earner_for_order( int $order_id ): int {
		foreach ( $this->transactions->active_for_order( $order_id ) as $entry ) {
			if ( TransactionType::Earn === $entry->type && $entry->points_delta > 0 && $entry->user_id > 0 ) {
				return $entry->user_id;
			}
		}
		return 0;
	}

	/**
	 * Points already clawed back for an order — the sum of the compensating Refund
	 * entries written by a partial or full reversal.
	 *
	 * Derived from the ledger rather than tracked in order meta on purpose: the
	 * ledger is the only source of truth for what actually moved, so a partial
	 * refund, a second partial and the final full reversal all compute against the
	 * same number and cannot drift apart (nor double-charge the customer).
	 *
	 * @return int Positive magnitude of what was already taken back (0 if none).
	 */
	public function points_clawed_back_for_order( int $order_id ): int {
		// Con signo: una Refund POSITIVA (el reembolso se borró, D-20) devuelve lo recuperado y
		// baja el contador. Antes de 1.4.0 no existían, así que para los datos viejos es lo mismo.
		$total = 0;
		foreach ( $this->transactions->active_for_order( $order_id ) as $entry ) {
			if ( TransactionType::Refund === $entry->type ) {
				$total += -$entry->points_delta;
			}
		}
		return $total;
	}

	/**
	 * Points already given back to the customer for redemptions on an order.
	 *
	 * `RedemptionService::refund_redemption()` is the only writer of a positive
	 * Adjust entry carrying an order id — every other Adjust writer (admin
	 * add/subtract, bulk, CSV import, REST, the YITH opening balance and the
	 * expired-coupon refund) leaves `order_id` null. So filtering by order id is
	 * enough to isolate redemption returns; verified across all six writers.
	 *
	 * @return int Points already returned (0 if none).
	 */
	public function redemption_returned_for_order( int $order_id ): int {
		$total = 0;
		foreach ( $this->transactions->active_for_order( $order_id ) as $entry ) {
			if ( self::is_redemption_return_row( $entry ) ) {
				$total += $entry->points_delta;
			}
		}
		return $total;
	}

	/**
	 * Si una fila del pedido cuenta para el canje devuelto: una devolución (+, un código de
	 * `RETURN_CODES` o un Adjust positivo viejo sin código) o una devolución deshecha porque el
	 * reembolso se borró (−, D-20). Se mira el código y no sólo el signo: un Adjust negativo con
	 * pedido de otro origen no puede restarle al cliente lo que le devolvieron.
	 */
	private static function is_redemption_return_row( Transaction $entry ): bool {
		if ( TransactionType::Adjust !== $entry->type ) {
			return false;
		}
		if ( $entry->points_delta > 0 ) {
			$code = LedgerReason::code_of( $entry );
			return '' === $code || in_array( $code, LedgerReason::RETURN_CODES, true );
		}
		return LedgerReason::REDEMPTION_UNRETURNED === $entry->reason_code;
	}

	/**
	 * Devuelve al cliente lo que una reversa parcial le había quitado, porque el reembolso que la
	 * originó se borró (dinero/D-20, DS-05). Es una Refund POSITIVA: baja el contador de lo
	 * recuperado y sube el neto del tier.
	 *
	 * @return int Puntos devueltos.
	 */
	public function restore_order_partial( int $order_id, int $user_id, int $points ): int {
		if ( $points <= 0 ) {
			return 0;
		}
		$this->credit( $user_id, $points, TransactionType::Refund, '', $order_id, null, LedgerReason::ORDER_REFUND_DELETED, array( 'order' => $order_id ) );
		return $points;
	}

	/**
	 * Vuelve a cobrar canje ya devuelto, porque el reembolso que lo devolvió se borró (D-20). Un
	 * Adjust NEGATIVO con pedido: baja el contador de devoluciones. El saldo puede quedar
	 * negativo (DS-17): el cliente ya recibió el descuento.
	 */
	public function unreturn_redemption( int $order_id, int $user_id, int $points ): int {
		if ( $points <= 0 ) {
			return 0;
		}
		$this->credit( $user_id, -$points, TransactionType::Adjust, '', $order_id, null, LedgerReason::REDEMPTION_UNRETURNED, array( 'order' => $order_id ) );
		return $points;
	}

	/**
	 * Claws back part of what an order earned, without closing the order out.
	 *
	 * Unlike revert_order() this deliberately leaves the Earn entries ACTIVE: a
	 * later partial refund — or the final full reversal — still needs to see the
	 * original award to work out its own share. Closing them here would make the
	 * second partial compute against 0.
	 *
	 * @param int $points Positive magnitude to take back.
	 * @return int Points taken back (0 if the amount was not positive).
	 */
	public function revert_order_partial( int $order_id, int $user_id, int $points ): int {
		if ( $points <= 0 ) {
			return 0;
		}

		$this->credit( $user_id, -$points, TransactionType::Refund, '', $order_id, null, LedgerReason::ORDER_PARTIAL_REFUND, array( 'order' => $order_id ) );

		return $points;
	}

	/**
	 * Reverts the points earned for an order (on refund/cancel): marks the active
	 * earn entries as reverted and adds a compensating Refund entry. Idempotent at
	 * the data level — if there are no active earn entries, it does nothing.
	 *
	 * Anything already taken back by partial refunds is subtracted first, so a
	 * partial-then-full sequence takes back the award exactly once. The earn
	 * entries are closed even when nothing is left to take, otherwise the order
	 * would stay open forever once the partials had already covered it.
	 *
	 * @return int Points reverted by THIS call (0 if the partials already covered it).
	 */
	public function revert_order( int $order_id, int $user_id ): int {
		$total = 0;
		$ids   = array();

		foreach ( $this->transactions->active_for_order( $order_id ) as $entry ) {
			if ( TransactionType::Earn === $entry->type && $entry->points_delta > 0 ) {
				$total += $entry->points_delta;
				if ( null !== $entry->id ) {
					$ids[] = $entry->id;
				}
			}
		}

		if ( $total <= 0 ) {
			return 0;
		}

		$remaining = $total - $this->points_clawed_back_for_order( $order_id );

		// 🔴 dinero/D-05: la Refund se escribe ANTES de marcar la Earn revertida. El consumo sólo
		// ve lotes activos, así que marcarla primero dejaba a la Refund comiéndose el lote de
		// OTRO pedido, y el propio revertido con remanente: puntos que no vencían nunca.
		if ( $remaining > 0 ) {
			$this->credit( $user_id, -$remaining, TransactionType::Refund, '', $order_id, null, LedgerReason::ORDER_REVERTED, array( 'order' => $order_id ) );
		}

		$this->transactions->mark_reverted( $ids );

		return max( 0, $remaining );
	}

	/**
	 * Cierra las devoluciones de canje de un pedido y dice cuánto sumaban.
	 *
	 * QUÉ CASO CIERRA. Cuando un pedido revertido vuelve a estar pagado hay que volver a
	 * cobrar el canje. Si las entradas de devolución quedaran ACTIVAS, un segundo ciclo
	 * failed → pagado → failed vería «ya devolví todo» y la segunda caída no devolvería
	 * nada. Marcarlas revertidas devuelve el contador a cero sin tocar su semántica —sigue
	 * sumando Adjust positivos ACTIVOS— y sin depender del signo, que un ajuste
	 * administrativo contra el mismo pedido volvería ambiguo.
	 *
	 * NO mueve el saldo: eso lo hace el débito explícito de quien llama. Acá sólo se cierra
	 * el tramo del ledger.
	 *
	 * @return int Cuánto sumaban las devoluciones cerradas.
	 */
	public function close_redemption_returns_for_order( int $order_id ): int {
		$total = 0;
		$ids   = array();
		foreach ( $this->transactions->active_for_order( $order_id ) as $entry ) {
			if ( null !== $entry->id && self::is_redemption_return_row( $entry ) ) {
				$total += $entry->points_delta; // con signo (D-20)
				$ids[]  = $entry->id;
			}
		}
		if ( array() !== $ids ) {
			$this->transactions->mark_reverted( $ids );
		}
		return $total;
	}

	/**
	 * Cierra las entradas Refund de un pedido, para que el ciclo siguiente arranque limpio.
	 *
	 * QUÉ CASO CIERRA. El gemelo exacto de `close_redemption_returns_for_order()`, del otro
	 * lado del mismo evento: cuando un pedido revertido vuelve a estar pagado hay que volver
	 * a premiarlo. Si estas entradas quedaran ACTIVAS, `points_clawed_back_for_order()`
	 * seguiría contando el clawback del ciclo anterior, y eso rompe dos cosas a la vez:
	 *
	 *   · `revert_order()` calcularía `remaining = total - clawed_back` = 0, así que la
	 *     SEGUNDA caída a `failed` no devolvería nada y el cliente se quedaría con los
	 *     puntos de un pedido fallido;
	 *   · `reconcile_partial_refund()` mediría el trim contra un clawback que ya no
	 *     corresponde al premio vigente, y descontaría de menos.
	 *
	 * Cerrarlas es lo correcto y no pierde el prorrateo de un reembolso parcial: el premio
	 * nuevo es el entitlement COMPLETO y `maybe_award()` vuelve a llamar a
	 * `reconcile_partial_refund()` cuando el pedido trae plata devuelta, así que el trim se
	 * re-deriva desde cero en vez de arrastrarse.
	 *
	 * NO mueve el saldo: eso lo hace el crédito explícito de quien llama. Acá sólo se cierra
	 * el tramo del ledger.
	 *
	 * @return int Cuánto sumaban, en magnitud positiva, las entradas cerradas.
	 */
	public function close_reversal_refunds_for_order( int $order_id ): int {
		$total = 0;
		$ids   = array();
		foreach ( $this->transactions->active_for_order( $order_id ) as $entry ) {
			if ( TransactionType::Refund === $entry->type && null !== $entry->id ) {
				$total += -$entry->points_delta; // con signo (D-20)
				$ids[]  = $entry->id;
			}
		}
		if ( array() !== $ids ) {
			$this->transactions->mark_reverted( $ids );
		}
		return $total;
	}
}

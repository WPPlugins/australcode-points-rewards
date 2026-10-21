<?php

declare(strict_types=1);

namespace Australcode\Rewards\Domain\Wallet;

defined( 'ABSPATH' ) || exit;

/**
 * La reproducción CRONOLÓGICA del ledger de un cliente sobre sus lotes. Pura: sin base, sin WP.
 *
 * 🔴 QUÉ DEFECTO CIERRA (dinero/D-06, y la base de wp-auditor/A-12). `rebuild_lots()` restaba
 * como «gastado» todo negativo de TODA la historia y lo descontaba de los lotes vivos. Pero un
 * canje que consumió un lote que después venció ya está pagado por ese lote, que no está en el
 * conjunto que se reescribe: se restaba dos veces. Lo mismo con las Earn revertidas cuya Refund sí
 * se contaba. Todo el error iba al mismo lado —remanente bajo el real— y el cliente se quedaba con
 * puntos que no vencían. Medido: 1.000 ganados, 700 canjeados, 300 vencidos, 1.000 más, y
 * `wp acrwd recalc` dejaba el lote nuevo en 300.
 *
 * AHORA se reproduce cada fila en orden de id con las MISMAS reglas que en vivo:
 *
 *  · una Earn positiva abre un lote con su vencimiento;
 *  · un negativo que no es Expire consume lotes vivos EN ESE MOMENTO, el que vence antes primero
 *    y los sin vencimiento al final — y una Refund, primero el lote de su propio pedido (D-05);
 *  · la reversa total de un pedido (`order_reverted`) cierra además el lote de ese pedido, que en
 *    vivo queda `reverted`;
 *  · una Expire cierra los lotes vencidos a su fecha y, si su monto es mayor (el «Expirar» en lote
 *    del admin), sigue por los demás en el orden del consumo;
 *  · una devolución de canje (`LedgerReason::RETURN_CODES`) REABRE, en orden inverso, lo que el
 *    canje devuelto consumió — con su vencimiento original (wp-auditor/A-12, ADR-014). Un lote
 *    reabierto que ya venció lo cierra el barrido siguiente (DI-04);
 *  · una Refund POSITIVA (el reembolso se borró, D-20) reabre lo que consumieron las reversas de su
 *    pedido.
 *
 * No necesita tabla nueva porque es determinista: el consumo en vivo usa la misma regla (ADR-007
 * descartó la tabla lote↔consumo). Es O(n) por cliente.
 */
final class LotReplay {

	/**
	 * @var array<int,array{remaining:int,expires_at:?string,order_id:?int,expired:bool}> Lote por id.
	 */
	private array $lotes = array();

	/**
	 * Consumos en orden: [id de la fila que consumió, id del lote, puntos, puntos ya reabiertos].
	 *
	 * @var list<array{0:int,1:int,2:int,3:int}>
	 */
	private array $consumos = array();

	/** @var array<int,list<int>> Pedido => ids de sus filas Redeem (para reabrir su canje). */
	private array $canjes_por_pedido = array();

	/** @var array<int,list<int>> Pedido => ids de sus filas Refund negativas (para D-20). */
	private array $reversas_por_pedido = array();

	/**
	 * Reproduce las filas (de UN cliente, en orden de id) y devuelve el estado final de cada lote.
	 *
	 * @param list<Transaction> $filas
	 * @return array<int,array{remaining:int,expired:bool}> Lote por id.
	 */
	public static function run( array $filas ): array {
		$replay = new self();
		foreach ( $filas as $fila ) {
			$replay->aplicar( $fila );
		}

		$final = array();
		foreach ( $filas as $fila ) {
			if ( null === $fila->id || ! isset( $replay->lotes[ $fila->id ] ) ) {
				continue;
			}
			$lote = $replay->lotes[ $fila->id ];
			// Una Earn revertida es un lote cerrado: en vivo, el consumo no la ve.
			$remanente          = TransactionStatus::Reverted === $fila->status ? 0 : $lote['remaining'];
			$final[ $fila->id ] = array(
				'remaining' => $remanente,
				'expired'   => $lote['expired'] && 0 === $remanente,
			);
		}
		return $final;
	}

	private function aplicar( Transaction $fila ): void {
		$id = (int) $fila->id;

		if ( TransactionType::Earn === $fila->type && $fila->points_delta > 0 ) {
			$this->lotes[ $id ] = array(
				'remaining'  => $fila->points_delta,
				'expires_at' => $fila->expires_at,
				'order_id'   => $fila->order_id,
				'expired'    => false,
			);
			return;
		}

		if ( TransactionType::Expire === $fila->type && $fila->points_delta < 0 ) {
			$this->vencer( -$fila->points_delta, (string) $fila->created_at );
			return;
		}

		if ( $fila->points_delta < 0 ) {
			$propio = TransactionType::Refund === $fila->type ? $fila->order_id : null;
			$this->consumir( $id, -$fila->points_delta, $propio );
			if ( TransactionType::Redeem === $fila->type && null !== $fila->order_id ) {
				$this->canjes_por_pedido[ $fila->order_id ][] = $id;
			}
			if ( TransactionType::Refund === $fila->type && null !== $fila->order_id ) {
				$this->reversas_por_pedido[ $fila->order_id ][] = $id;
			}
			if ( TransactionType::Refund === $fila->type && null !== $fila->order_id
				&& LedgerReason::ORDER_REVERTED === LedgerReason::code_of( $fila ) ) {
				$this->cerrar_pedido( $fila->order_id );
			}
			return;
		}

		if ( LedgerReason::is_return( $fila ) ) {
			$consumidores = null;
			if ( null !== $fila->order_id && isset( $this->canjes_por_pedido[ $fila->order_id ] ) ) {
				$consumidores = $this->canjes_por_pedido[ $fila->order_id ];
			} elseif ( isset( $fila->reason_args['redeem_id'] ) ) {
				$consumidores = array( (int) $fila->reason_args['redeem_id'] );
			}
			$this->reabrir( $fila->points_delta, $consumidores );
			return;
		}

		if ( TransactionType::Refund === $fila->type && $fila->points_delta > 0 && null !== $fila->order_id ) {
			$this->reabrir( $fila->points_delta, $this->reversas_por_pedido[ $fila->order_id ] ?? array() );
		}
	}

	/**
	 * Los lotes vivos en el orden del consumo: el del pedido propio primero (si hay), después por
	 * vencimiento, los sin vencimiento al final, y a igual vencimiento por id.
	 *
	 * @return list<int>
	 */
	private function orden( ?int $propio ): array {
		$ids = array();
		foreach ( $this->lotes as $id => $lote ) {
			if ( $lote['remaining'] > 0 ) {
				$ids[] = $id;
			}
		}
		usort(
			$ids,
			function ( int $a, int $b ) use ( $propio ): int {
				$la = $this->lotes[ $a ];
				$lb = $this->lotes[ $b ];
				if ( null !== $propio ) {
					$pa = $la['order_id'] === $propio ? 0 : 1;
					$pb = $lb['order_id'] === $propio ? 0 : 1;
					if ( $pa !== $pb ) {
						return $pa <=> $pb;
					}
				}
				$na = null === $la['expires_at'] ? 1 : 0;
				$nb = null === $lb['expires_at'] ? 1 : 0;
				if ( $na !== $nb ) {
					return $na <=> $nb;
				}
				$cmp = strcmp( (string) $la['expires_at'], (string) $lb['expires_at'] );
				return 0 !== $cmp ? $cmp : $a <=> $b;
			}
		);
		return $ids;
	}

	private function consumir( int $consumidor, int $puntos, ?int $propio ): void {
		foreach ( $this->orden( $propio ) as $lote_id ) {
			if ( $puntos <= 0 ) {
				return;
			}
			$toma                                  = min( $this->lotes[ $lote_id ]['remaining'], $puntos );
			$this->lotes[ $lote_id ]['remaining'] -= $toma;
			$puntos                               -= $toma;
			$this->consumos[]                      = array( $consumidor, $lote_id, $toma, 0 );
		}
		// Gastar más de lo que hay en lotes no es un error: el saldo puede venir de un ajuste.
	}

	private function cerrar_pedido( int $order_id ): void {
		foreach ( $this->lotes as $id => $lote ) {
			if ( $lote['order_id'] === $order_id ) {
				$this->lotes[ $id ]['remaining'] = 0;
			}
		}
	}

	private function vencer( int $puntos, string $cuando ): void {
		$vencidos = array();
		$resto    = array();
		foreach ( $this->orden( null ) as $id ) {
			$exp = $this->lotes[ $id ]['expires_at'];
			if ( null !== $exp && '' !== $cuando && $exp <= $cuando ) {
				$vencidos[] = $id;
			} else {
				$resto[] = $id;
			}
		}
		foreach ( array_merge( $vencidos, $resto ) as $id ) {
			if ( $puntos <= 0 ) {
				return;
			}
			$lote               = $this->lotes[ $id ];
			$toma               = min( $lote['remaining'], $puntos );
			$lote['remaining'] -= $toma;
			$lote['expired']    = $lote['expired'] || 0 === $lote['remaining'];
			$this->lotes[ $id ] = $lote;
			$puntos            -= $toma;
		}
	}

	/**
	 * Reabre lo que consumieron `$consumidores` (ids de filas), del último consumo al primero.
	 *
	 * Sin consumidores identificados (null) —una devolución vieja sin pedido ni `redeem_id`— se
	 * reabre lo último que se consumió, que es la mejor aproximación sin datos a «lo que ese canje
	 * gastó». Con una lista vacía no se reabre nada.
	 *
	 * @param list<int>|null $consumidores
	 */
	private function reabrir( int $puntos, ?array $consumidores ): void {
		for ( $i = count( $this->consumos ) - 1; $i >= 0 && $puntos > 0; --$i ) {
			[ $consumidor, $lote_id, $tomado, $reabierto ] = $this->consumos[ $i ];
			if ( null !== $consumidores && ! in_array( $consumidor, $consumidores, true ) ) {
				continue;
			}
			$disponible = $tomado - $reabierto;
			if ( $disponible <= 0 || ! isset( $this->lotes[ $lote_id ] ) ) {
				continue;
			}
			$vuelve                   = min( $disponible, $puntos );
			$lote                     = $this->lotes[ $lote_id ];
			$lote['remaining']       += $vuelve;
			$lote['expired']          = false;
			$this->lotes[ $lote_id ]  = $lote;
			$this->consumos[ $i ][3] += $vuelve;
			$puntos                  -= $vuelve;
		}
	}
}

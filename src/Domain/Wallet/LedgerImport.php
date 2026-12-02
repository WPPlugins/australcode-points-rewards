<?php

declare(strict_types=1);

namespace Australcode\Rewards\Domain\Wallet;

/**
 * Escribir historia ajena en el ledger: filas con su FECHA ORIGINAL, su estado y su remanente de lote.
 *
 * POR QUÉ NO PASA POR `WalletService::credit()` (ADR-028). `credit()` es el camino de un movimiento
 * que ocurre AHORA: estampa `created_at` con la hora actual, consume lotes en vivo y avisa por
 * `acrwd_points_credited` (tiers, integraciones). Para 59.000 movimientos de los últimos años eso es
 * fechar mal la historia, disparar 59.000 avisos y una consulta de consumo por fila. Esta puerta es
 * sólo para el importador: escribe las filas tal como las planificó la reproducción del ledger
 * (`LotReplay`), y quien la usa mueve después el saldo por el delta de esas mismas filas, atómico (no
 * un absoluto recalculado, que pisaba un débito concurrente: wp-auditor/A-08), así que el saldo nunca
 * queda sin respaldo — el daño que D-07 midió en el import viejo.
 */
interface LedgerImport {

	/**
	 * Agrega las filas al ledger tal cual (fecha, estado y remanente incluidos), en orden.
	 *
	 * @param list<Transaction> $entries Filas de UN cliente, con `created_at` fijado.
	 */
	public function append( array $entries ): void;

	/**
	 * Cuántas filas importadas de YITH tiene ya cada cliente: las que llevan `yith_log` en el
	 * contexto. Es lo que hace reanudable una corrida que se cortó en medio de un cliente.
	 *
	 * @param int[] $user_ids
	 * @return array<int,int> Cliente → filas importadas (sólo los que tienen alguna).
	 */
	public function imported_rows( array $user_ids ): array;
}

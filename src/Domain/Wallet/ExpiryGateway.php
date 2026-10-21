<?php

declare(strict_types=1);

namespace Australcode\Rewards\Domain\Wallet;

/**
 * El lado core de la contabilidad por lote (ADR-007): reproducir el ledger y cerrar los lotes de un
 * cliente. Separate from TransactionRepository (whose many in-memory fakes shouldn't grow these
 * methods); the concrete impl talks to wpdb directly.
 *
 * El barrido de vencimiento se mudó a `ExpirySweep` (Pro): pro/P-25, DS-12, ADR-025.
 */
interface ExpiryGateway {

	/**
	 * Cierra TODOS los lotes vivos de un usuario (`expired`, remanente 0), vencidos o no.
	 *
	 * 🔴 QUÉ DEFECTO CIERRA (dinero/D-01 ≡ api/R-01 · pro/P-01 · wp-auditor/A-16). «Expirar» en
	 * lote escribía la fila Expire de contrapartida sin cerrar ningún lote, y el tipo Expire no
	 * consume (§5 de ADR-007: es la contrapartida de lotes que el barrido YA cerró). Los lotes
	 * quedaban vivos con todo su remanente y el barrido los volvía a cobrar el día que vencían:
	 * saldo negativo por el mismo monto. Quien expira a mano llama esto ANTES de escribir la
	 * contrapartida, igual que hace el barrido.
	 *
	 * @return int Lotes cerrados (0 si no había ninguno vivo: idempotente).
	 */
	public function close_all_for_user( int $user_id ): int;

	/**
	 * Reconstruye `points_remaining` de cada lote reproduciendo el consumo pasado.
	 *
	 * Es la reparación que le faltaba a `wp acrwd recalc`: sin esto el comando dejaba el
	 * SALDO correcto y los LOTES mal, o sea una tienda que se cree reparada y vuelve a
	 * expirar puntos ya gastados. Y `recalc` está prometido en el readme como feature free,
	 * así que es contrato público.
	 *
	 * Lo usa también la migración M0011 para el backfill: una sola implementación, porque
	 * dos copias de una regla de contabilidad divergen y nadie se entera.
	 *
	 * @param int|null $user_id Un usuario, o null para todos.
	 * @param bool     $dry_run Contar sin escribir (el `--dry-run` de recalc, D-23).
	 * @return int Lotes reescritos (o que se reescribirían).
	 */
	public function rebuild_lots( ?int $user_id = null, bool $dry_run = false ): int;
}

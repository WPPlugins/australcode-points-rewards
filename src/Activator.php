<?php

declare(strict_types=1);

namespace Australcode\Rewards;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on plugin activation. Migrations are idempotent, so running them here
 * (and again on boot via maybe_run_pending_migrations) is safe.
 *
 * Sella con el MISMO sello que el boot (`Plugin::run_migrations()`): escribía sólo la versión,
 * así que el primer request después de activar veía un sello distinto y migraba otra vez (ciclo/C-02).
 */
final class Activator {

	public static function activate(): void {
		Plugin::instance()->run_migrations();

		// e2e-ciclo/N-03: la desactivación desagendó la liberación de los canjes de pedidos impagos;
		// al volver, se reagendan (si no, esos puntos quedaban retenidos para siempre).
		\Australcode\Rewards\Hooks\RedemptionCartHook::reschedule_pending_releases();

		// El flush de las reglas queda para el `init` siguiente, con el endpoint de Mi cuenta ya
		// registrado (MyAccountRewards::add_endpoint() lo hace al ver esta option). Un
		// `flush_rewrite_rules()` acá no servía (ciclo/C-14): el `init` del plugin todavía no corrió en
		// el request de activación, así que escribía reglas SIN el endpoint y el init siguiente las
		// volvía a escribir.
		update_option( 'acrwd_flush_rewrite', '1', false );
	}
}

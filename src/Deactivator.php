<?php

declare(strict_types=1);

namespace Australcode\Rewards;

use Australcode\Rewards\Infrastructure\Cron\CronHooks;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on plugin deactivation. Intentionally conservative: never drops tables
 * or deletes data here (data removal lives in Uninstaller, on after_uninstall,
 * behind the explicit delete_data_on_uninstall opt-in). Unschedules the plugin's
 * WP-Cron events. License revalidation is owned by the Freemius SDK (no plugin
 * cron to clean up).
 */
final class Deactivator {

	public static function deactivate(): void {
		// TODAS las instancias de TODOS los eventos, incluido el único con argumentos
		// (pro/P-19 ≡ ciclo/C-13): ver CronHooks.
		CronHooks::unschedule_all();

		// 🔴 NO `flush_rewrite_rules()` (ciclo/C-14). En este request el plugin todavía está cargado
		// y su `init` ya registró el endpoint de Mi cuenta, así que el flush reescribía las reglas
		// CON `/my-account/rewards/` adentro y el endpoint seguía ruteando hasta el próximo flush
		// ajeno. Borrar la option hace que WordPress las regenere en el request siguiente, que ya
		// corre sin el plugin.
		delete_option( 'rewrite_rules' );
	}
}

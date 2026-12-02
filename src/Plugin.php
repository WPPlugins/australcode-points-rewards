<?php

declare(strict_types=1);

namespace Australcode\Rewards;

defined( 'ABSPATH' ) || exit;

use Australcode\Rewards\Admin\AdminMenu;
use Australcode\Rewards\Admin\AssetLoader;
use Australcode\Rewards\Admin\CampaignsPage;
use Australcode\Rewards\Admin\CustomerAdminPro;
use Australcode\Rewards\Admin\CustomersPage;
use Australcode\Rewards\Admin\EarningRulesPage;
use Australcode\Rewards\Admin\ImportPage;
use Australcode\Rewards\Admin\RedemptionRulesPage;
use Australcode\Rewards\Admin\ProductEarningAdmin;
use Australcode\Rewards\Admin\ReferralsPage;
use Australcode\Rewards\Admin\SettingsPage;
use Australcode\Rewards\Admin\TiersPage;
use Australcode\Rewards\Admin\ContactPage;
use Australcode\Rewards\Admin\ExpiringSoonPanel;
use Australcode\Rewards\Admin\UpgradePage;
use Australcode\Rewards\Frontend\Blocks;
use Australcode\Rewards\Frontend\Bricks\Integration as BricksIntegration;
use Australcode\Rewards\Frontend\CartPointsNotice;
use Australcode\Rewards\Frontend\CartRedeemBlock;
use Australcode\Rewards\Frontend\FloatingWidget;
use Australcode\Rewards\Frontend\FrontendAssets;
use Australcode\Rewards\Frontend\MyAccountRewards;
use Australcode\Rewards\Frontend\OrderEmailPoints;
use Australcode\Rewards\Frontend\OrderPoints;
use Australcode\Rewards\Frontend\ProductPointsHook;
use Australcode\Rewards\Frontend\ProShortcodes;
use Australcode\Rewards\Frontend\RedemptionOptions;
use Australcode\Rewards\Frontend\Shortcodes;
use Australcode\Rewards\Frontend\TierProgressRenderer;
use Australcode\Rewards\Hooks\BirthdayHook;
use Australcode\Rewards\Hooks\CartThresholdHook;
use Australcode\Rewards\Hooks\DailyLoginHook;
use Australcode\Rewards\Hooks\FirstOrderBonusHook;
use Australcode\Rewards\Hooks\GuestOrderLinkHook;
use Australcode\Rewards\Hooks\LifetimeSpendHook;
use Australcode\Rewards\Hooks\OrderEarningHook;
use Australcode\Rewards\Hooks\OrdersMilestoneHook;
use Australcode\Rewards\Hooks\ProfileBonusHook;
use Australcode\Rewards\Hooks\RedemptionCartHook;
use Australcode\Rewards\Service\RedemptionCoupon;
use Australcode\Rewards\Hooks\ReferralHook;
use Australcode\Rewards\Hooks\ReviewRewardHook;
use Australcode\Rewards\Hooks\SignupBonusHook;
use Australcode\Rewards\Cli\AwardOrderCommand;
use Australcode\Rewards\Cli\ImportCommand;
use Australcode\Rewards\Cli\RecalcCommand;
use Australcode\Rewards\Infrastructure\Cron\CronHooks;
use Australcode\Rewards\Infrastructure\Database\Migrator;
use Australcode\Rewards\Rest\CampaignsController;
use Australcode\Rewards\Rest\EarningRulesController;
use Australcode\Rewards\Rest\RedemptionController;
use Australcode\Rewards\Rest\RedemptionRulesController;
use Australcode\Rewards\Rest\TiersController;
use Australcode\Rewards\Rest\WalletController;
use Australcode\Rewards\Service\BonusReversal;
use Australcode\Rewards\Service\CampaignService;
use Australcode\Rewards\Service\EarningRuleEngine;
use Australcode\Rewards\Service\PointsExpiryService;
use Australcode\Rewards\Service\RewardEmails;
use Australcode\Rewards\Service\TierService;

/**
 * Bootstrap orchestrator.
 *
 * The only singleton in the codebase — and it holds no business logic. It wires
 * the DI container, runs pending migrations, and registers the services that
 * hook into WordPress. Everything else is resolved through the container with
 * explicit constructor injection.
 */
final class Plugin {

	private static ?Plugin $instance = null;

	private Container $container;

	private function __construct() {
		$this->container = new Container();
	}

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	public function container(): Container {
		return $this->container;
	}

	/**
	 * Entry point invoked on `plugins_loaded` (priority 20).
	 */
	public function boot(): void {
		if ( ! $this->is_woocommerce_active() ) {
			add_action( 'admin_notices', array( $this, 'render_woocommerce_missing_notice' ) );
			return;
		}

		$this->maybe_run_pending_migrations();

		// Core services (always present in both the free and premium builds).
		$this->container->get( AdminMenu::class )->register();
		$this->container->get( AssetLoader::class )->register();
		$this->container->get( UpgradePage::class )->register();
		$this->container->get( ContactPage::class )->register();
		$this->container->get( SettingsPage::class )->register();
		$this->container->get( CustomersPage::class )->register();
		$this->container->get( ImportPage::class )->register();
		$this->container->get( ProductEarningAdmin::class )->register();
		$this->container->get( OrderEarningHook::class )->register();
		$this->container->get( GuestOrderLinkHook::class )->register();
		$this->container->get( RedemptionCartHook::class )->register();
		$this->container->get( RedemptionCoupon::class )->register();
		$this->container->get( FrontendAssets::class )->register();
		$this->container->get( Shortcodes::class )->register();
		$this->container->get( Blocks::class )->register();
		$this->container->get( ProductPointsHook::class )->register();
		$this->container->get( CartPointsNotice::class )->register();
		$this->container->get( CartRedeemBlock::class )->register();
		$this->container->get( MyAccountRewards::class )->register();
		$this->container->get( FloatingWidget::class )->register();
		$this->container->get( OrderEmailPoints::class )->register();
		$this->container->get( OrderPoints::class )->register();
		// Bricks (elementos y etiquetas dinámicas): sólo cuelga `init` 11 y ahí mira si Bricks está.
		$this->container->get( BricksIntegration::class )->register();
		$this->container->get( WalletController::class )->register();
		$this->container->get( RedemptionController::class )->register();

		// Pro services (@fs_premium_only): registered only when their class shipped
		// — i.e. the premium build. They are stripped from the free WP.org build, so
		// register_if_exists() skips them there instead of fataling. The tier and
		// campaign services self-register their multipliers onto the
		// acrwd_earning_multiplier filter; the pages self-register their submenu
		// under the Australcode Rewards menu (after AdminMenu builds the parent).
		$this->register_if_exists( TierService::class );
		$this->register_if_exists( CampaignService::class );
		$this->register_if_exists( TiersPage::class );
		$this->register_if_exists( CampaignsPage::class );
		$this->register_if_exists( ReferralsPage::class );
		$this->register_if_exists( CustomerAdminPro::class );
		$this->register_if_exists( EarningRuleEngine::class );
		$this->register_if_exists( EarningRulesPage::class );
		$this->register_if_exists( RedemptionOptions::class );
		$this->register_if_exists( RedemptionRulesPage::class );
		$this->register_if_exists( SignupBonusHook::class );
		$this->register_if_exists( DailyLoginHook::class );
		$this->register_if_exists( FirstOrderBonusHook::class );
		$this->register_if_exists( ReviewRewardHook::class );
		$this->register_if_exists( BirthdayHook::class );
		$this->register_if_exists( ProfileBonusHook::class );
		$this->register_if_exists( OrdersMilestoneHook::class );
		$this->register_if_exists( CartThresholdHook::class );
		$this->register_if_exists( LifetimeSpendHook::class );
		$this->register_if_exists( ReferralHook::class );
		$this->register_if_exists( TierProgressRenderer::class );
		$this->register_if_exists( ProShortcodes::class );
		$this->register_if_exists( PointsExpiryService::class );
		$this->register_if_exists( RewardEmails::class );
		$this->register_if_exists( TiersController::class );
		$this->register_if_exists( CampaignsController::class );
		$this->register_if_exists( EarningRulesController::class );
		$this->register_if_exists( RedemptionRulesController::class );

		// Clases Pro que escriben otras olas de la tanda 1.4.0 (§2.3): se pre-registran acá
		// para que ninguna tenga que tocar este archivo. El `class_exists()` de afuera no es
		// redundante con el de `register_if_exists()`: medido, PHPStan L8 reporta
		// «Class … not found» por un `::class` suelto de una clase que no existe, y lo acepta
		// dentro de la rama de un `class_exists()` sobre esa misma clase.
		if ( class_exists( BonusReversal::class ) ) {
			$this->register_if_exists( BonusReversal::class ); // P-06 (W2).
		}
		if ( class_exists( ExpiringSoonPanel::class ) ) {
			$this->register_if_exists( ExpiringSoonPanel::class ); // A-26 (W5).
		}

		if ( defined( 'WP_CLI' ) && \WP_CLI ) {
			\WP_CLI::add_command( 'acrwd import', $this->container->get( ImportCommand::class ) );
			\WP_CLI::add_command( 'acrwd recalc', $this->container->get( RecalcCommand::class ) );
			\WP_CLI::add_command( 'acrwd award-order', $this->container->get( AwardOrderCommand::class ) );
		}
	}

	/**
	 * Resolve a service from the container and call its register() — but only if
	 * the class shipped. Pro classes are @fs_premium_only and stripped from the free
	 * WP.org build; this guard skips them there instead of fataling on a missing
	 * class. The is_object/method_exists pair keeps it type-safe (the container
	 * returns mixed for a runtime class-string).
	 *
	 * @param class-string $service_class Fully-qualified service class name.
	 */
	private function register_if_exists( string $service_class ): void {
		if ( ! class_exists( $service_class ) ) {
			return;
		}
		$service = $this->container->get( $service_class );
		if ( is_object( $service ) && method_exists( $service, 'register' ) ) {
			$service->register();
		}
	}

	/** Option con las migraciones REGISTRADAS del build que selló (Migrator::fingerprint()). */
	public const MIGRATIONS_OPTION = 'acrwd_migrations_registered';

	/** Mutex entre requests que migran a la vez (ciclo/C-04). */
	public const MIGRATING_LOCK = 'acrwd_migrating';

	/** Un lock más viejo que esto es de un proceso que murió. */
	private const MIGRATING_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Idempotent migration runner. Compares the installed stamp with the current one and runs
	 * the Migrator when they differ — so updates apply without requiring a manual
	 * deactivate/reactivate.
	 *
	 * 🔴 EL SELLO SON DOS COSAS, Y LA QUE MANDA ES LA SEGUNDA.
	 *  1. `acrwd_installed_version` = versión + sabor (`1.4.0+pro`), como la dejó W1 para C-02: el
	 *     free deja escrita la MISMA versión que trae el premium, y sin el sabor la guarda cortaba
	 *     al pasar de free a Pro.
	 *  2. `acrwd_migrations_registered` = las migraciones que REGISTRA este build
	 *     (`Migrator::fingerprint()`). e2e-ciclo/N-02, medido en el stack compartido de la tanda:
	 *     un build nuevo con la misma versión y el mismo sabor que sumaba M0013 y M0015 no las
	 *     corría nunca, porque versión+sabor no cambiaba. Lo que la guarda protege es «¿quedó
	 *     alguna migración registrada sin correr?», así que se sella eso.
	 *
	 * Y no se sella nada que no terminó (ciclo/C-04): si una migración falla, el Migrator no la
	 * registra, esto no escribe el sello y el request siguiente reintenta.
	 */
	private function maybe_run_pending_migrations(): void {
		$migrator = $this->container->get( Migrator::class );
		if ( get_option( 'acrwd_installed_version', '' ) === self::migrations_stamp()
			&& get_option( self::MIGRATIONS_OPTION, '' ) === $migrator->fingerprint() ) {
			return;
		}
		$this->run_migrations();
	}

	/**
	 * Corre las migraciones pendientes bajo un mutex y, si terminaron todas, sella el build.
	 * Lo usan el boot y `Activator` (el mismo sello en los dos lados).
	 *
	 * @return bool true si quedó todo aplicado y sellado.
	 */
	public function run_migrations(): bool {
		if ( ! self::take_migrating_lock() ) {
			// Otro request está migrando. Éste sigue sin migrar ni sellar: el siguiente lo mira.
			return false;
		}

		$migrator = $this->container->get( Migrator::class );
		try {
			$ok = $migrator->migrate();
			if ( $ok ) {
				// P1 de la familia: las tres options que el boot lee en CADA request van autoloadeadas.
				// Con `false` costaban una consulta cada una por página, también para un visitante
				// anónimo en una página donde el plugin no pinta nada (ADR-027 las daba por gratis).
				update_option( 'acrwd_installed_version', self::migrations_stamp(), true );
				update_option( self::MIGRATIONS_OPTION, $migrator->fingerprint(), true );
				// `update_option()` no toca el autoload si el valor no cambió: las filas de una
				// instalación existente se pasan acá, que corre una vez por build nuevo.
				wp_set_option_autoload_values(
					array(
						'acrwd_installed_version' => true,
						self::MIGRATIONS_OPTION   => true,
						\Australcode\Rewards\Infrastructure\Settings\OptionsSettingsRepository::OPTION_NAME => true,
					)
				);
				// El aviso de flush se borraba tras usarlo, y una option inexistente se consulta en cada
				// request. Queda vacía y autoloadeada (no hace nada si ya existe).
				add_option( 'acrwd_flush_rewrite', '', '', true );
				// Un build nuevo limpia los crons duplicados que dejó 1.3.x; el `register()` de cada
				// servicio, más abajo en este mismo boot, reagenda uno a su hora (pro/P-19).
				CronHooks::dedupe_recurring();
			} else {
				$this->migration_failure = $migrator->last_failure();
				add_action( 'admin_notices', array( $this, 'render_migration_failed_notice' ) );
			}
		} finally {
			delete_option( self::MIGRATING_LOCK );
		}

		return $ok;
	}

	private string $migration_failure = '';

	/**
	 * Toma el mutex de migraciones de forma ATÓMICA.
	 *
	 * `add_option()` no sirve de mutex: lee primero y después hace `INSERT … ON DUPLICATE KEY
	 * UPDATE`, así que dos requests que llegan juntos «ganan» los dos. `INSERT IGNORE` sobre la
	 * clave única de `option_name` deja pasar a uno solo. Un lock más viejo que el TTL es de un
	 * proceso que murió (timeout a mitad de un backfill): se borra con la misma condición de edad,
	 * así que dos requests que lo encuentran vencido no lo toman los dos.
	 */
	private static function take_migrating_lock(): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- mutex atómico sobre la clave única de wp_options; ver docblock.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
				self::MIGRATING_LOCK,
				time() - self::MIGRATING_TTL
			)
		);
		$tomado = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				self::MIGRATING_LOCK,
				(string) time()
			)
		);
		// phpcs:enable
		wp_cache_delete( self::MIGRATING_LOCK, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return 1 === $tomado;
	}

	/**
	 * Aviso para quien administra: una actualización de la base no terminó y se va a reintentar.
	 */
	public function render_migration_failed_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>';
		printf(
			/* translators: %s: the migration that failed and the database error. */
			esc_html__( 'Australcode Points and Rewards could not finish a database update (%s). It will try again on the next page load; if this notice stays, contact support.', 'australcode-points-rewards' ),
			'<code>' . esc_html( $this->migration_failure ) . '</code>'
		);
		echo '</p></div>';
	}

	/**
	 * El sello de migraciones de ESTE build: `<versión>+pro` o `<versión>+free`.
	 */
	public static function migrations_stamp(): string {
		return ACRWD_VERSION . ( class_exists( TierService::class ) ? '+pro' : '+free' );
	}

	private function is_woocommerce_active(): bool {
		return class_exists( \WooCommerce::class );
	}

	public function render_woocommerce_missing_notice(): void {
		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'Australcode Points and Rewards requires WooCommerce to be installed and active.', 'australcode-points-rewards' );
		echo '</p></div>';
	}
}

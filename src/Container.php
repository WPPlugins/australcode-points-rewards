<?php

declare(strict_types=1);

namespace Australcode\Rewards;

defined( 'ABSPATH' ) || exit;

use League\Container\Container as LeagueContainer;
use League\Container\ReflectionContainer;
use Australcode\Rewards\Domain\Campaign\CampaignRepository;
use Australcode\Rewards\Domain\Earning\EarningOverrideResolver;
use Australcode\Rewards\Domain\EarningRule\EarningRuleRepository;
use Australcode\Rewards\Domain\RedemptionRule\RedemptionRuleRepository;
use Australcode\Rewards\Domain\Referral\ReferralRepository;
use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Domain\Tier\TierRepository;
use Australcode\Rewards\Domain\Wallet\BalanceDirectory;
use Australcode\Rewards\Domain\Wallet\BalanceRepository;
use Australcode\Rewards\Domain\Wallet\ConditionalDebit;
use Australcode\Rewards\Domain\Wallet\CustomerBlock;
use Australcode\Rewards\Domain\Wallet\ExpiryGateway;
use Australcode\Rewards\Domain\Wallet\ExpirySweep;
use Australcode\Rewards\Domain\Wallet\LedgerAnalytics;
use Australcode\Rewards\Domain\Wallet\LifetimeNetLedger;
use Australcode\Rewards\Service\BalanceRecalculator;
use Australcode\Rewards\Domain\Wallet\TransactionRepository;
use Australcode\Rewards\Hooks\OrderEarningHook;
use Australcode\Rewards\Hooks\RedemptionCartHook;
use Australcode\Rewards\Infrastructure\Campaign\CustomTableCampaignRepository;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0001CreateCoreTables;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0002CreateTiersTable;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0003CreateCampaignsTable;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0004CreateReferralsTable;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0005RenameLegacyData;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0006AddTierBadge;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0007AddBalanceBlocked;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0008CreateEarningRulesTable;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0009CreateRedemptionRulesTable;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0010AddRedemptionRuleProduct;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0011AddPointsRemaining;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0012AddLedgerReasonCode;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0013AddLotReminderSent;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0014AddBalanceLifetimeNet;
use Australcode\Rewards\Infrastructure\Database\Migrations\M0015ConvertWindowsToUtc;
use Australcode\Rewards\Infrastructure\Database\Migrator;
use Australcode\Rewards\Infrastructure\Earning\MetaEarningOverrideResolver;
use Australcode\Rewards\Infrastructure\EarningRule\CustomTableEarningRuleRepository;
use Australcode\Rewards\Infrastructure\Licensing\FreemiusSdkGateway;
use Australcode\Rewards\Infrastructure\RedemptionRule\CustomTableRedemptionRuleRepository;
use Australcode\Rewards\Infrastructure\Logging\FileLogger;
use Australcode\Rewards\Infrastructure\Referral\CustomTableReferralRepository;
use Australcode\Rewards\Infrastructure\Settings\OptionsSettingsRepository;
use Australcode\Rewards\Infrastructure\Settings\ProSettingsRepository;
use Australcode\Rewards\Infrastructure\Tier\CustomTableTierRepository;
use Australcode\Rewards\Infrastructure\Wallet\CustomTableBalanceDirectory;
use Australcode\Rewards\Infrastructure\Wallet\CustomTableBalanceRepository;
use Australcode\Rewards\Infrastructure\Wallet\CustomTableCustomerBlock;
use Australcode\Rewards\Infrastructure\Wallet\CustomTableExpiryGateway;
use Australcode\Rewards\Infrastructure\Wallet\CustomTableExpirySweep;
use Australcode\Rewards\Infrastructure\Wallet\CustomTableLedgerAnalytics;
use Australcode\Rewards\Infrastructure\Wallet\CustomTableTransactionRepository;
use Australcode\Rewards\Cli\AwardOrderCommand;
use Australcode\Rewards\Cli\ImportCommand;
use Australcode\Rewards\Cli\RecalcCommand;
use Australcode\Rewards\Service\CampaignService;
use Australcode\Rewards\Service\EarningCalculator;
use Australcode\Rewards\Service\EarningRuleEngine;
use Australcode\Rewards\Service\Import\YithImporter;
use Australcode\Rewards\Service\Import\YithSettingsImporter;
use Australcode\Rewards\Domain\Wallet\LedgerImport;
use Australcode\Rewards\Infrastructure\Wallet\CustomTableLedgerImport;
use Australcode\Rewards\Infrastructure\Orders\BulkOrderMeta;
use Australcode\Rewards\Service\RedemptionRuleService;
use Australcode\Rewards\Service\Licensing\FeatureMap;
use Australcode\Rewards\Service\Licensing\FreemiusGateway;
use Australcode\Rewards\Service\Licensing\LicenseGate;
use Australcode\Rewards\Service\RedemptionCoupon;
use Australcode\Rewards\Service\RedemptionService;
use Australcode\Rewards\Service\RefundMeasure;
use Australcode\Rewards\Service\RoleGate;
use Australcode\Rewards\Service\ReferralService;
use Australcode\Rewards\Service\TierService;
use Australcode\Rewards\Service\WalletService;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Thin wrapper over League\Container.
 *
 * Strategy (mirrors the Australcode Uniform Images canon):
 *  - Explicit factory closures for every shared binding. NOTE: calling
 *    `add($id)->setShared(true)` WITHOUT a factory makes League ignore the
 *    delegated ReflectionContainer and construct with zero args → ArgumentCountError.
 *    Always provide a closure for bindings with dependencies.
 *  - A delegated ReflectionContainer (cached) auto-wires everything else
 *    (e.g. hook classes, controllers) by constructor type-hints.
 *  - No singletons of services — only this container is long-lived per request.
 */
final class Container implements ContainerInterface {

	private LeagueContainer $container;

	public function __construct() {
		$this->container = new LeagueContainer();
		// Auto-wire fallback for unregistered classes (cached reflection).
		$this->container->delegate( new ReflectionContainer( true ) );
		$this->register_bindings();
	}

	private function register_bindings(): void {
		$this->container->add(
			LoggerInterface::class,
			static fn (): LoggerInterface => new FileLogger()
		)->setShared( true );

		// El repositorio core se autocablea (delegado de reflexión); desde A-26 no recibe nada: el
		// núcleo no fuerza claves Pro porque ya no consume ninguna (DS-12, ADR-025).
		//
		// `ProSettingsRepository` (Pro, @fs_premium_only; lo escribe W5 — DS-12) decora el core con
		// el FeatureMap: es el único que fuerza las claves Pro sin licencia. Contrato fijado por W1
		// para esa clase: `__construct( SettingsRepository $inner, FeatureMap $features,
		// LicenseGate $gate )`. En el free no existe y queda el core a secas.
		$this->container->add(
			SettingsRepository::class,
			function (): SettingsRepository {
				$core = $this->container->get( OptionsSettingsRepository::class );
				if ( class_exists( ProSettingsRepository::class ) && class_exists( FeatureMap::class ) ) {
					// Con la clase ya escrita (W5), PHPStan sabe que implementa la interfaz: el
					// `instanceof` que dejó W1 para cuando no existía salía siempre verdadero.
					return new ProSettingsRepository(
						$core,
						$this->container->get( FeatureMap::class ),
						$this->container->get( LicenseGate::class )
					);
				}
				return $core;
			}
		)->setShared( true );

		$this->container->add(
			Migrator::class,
			static function (): Migrator {
				// M0002/M0003/M0004 create the Pro tier/campaign/referral tables and
				// are @fs_premium_only — absent from the free WP.org build. Guard each
				// so the free Migrator only registers the migrations whose class shipped
				// (order preserved: M0005 always runs last). class_exists on the literal
				// ::class never loads a missing file.
				$migrations = array( new M0001CreateCoreTables() );
				if ( class_exists( M0002CreateTiersTable::class ) ) {
					$migrations[] = new M0002CreateTiersTable();
				}
				if ( class_exists( M0003CreateCampaignsTable::class ) ) {
					$migrations[] = new M0003CreateCampaignsTable();
				}
				if ( class_exists( M0004CreateReferralsTable::class ) ) {
					$migrations[] = new M0004CreateReferralsTable();
				}
				$migrations[] = new M0005RenameLegacyData();
				if ( class_exists( M0006AddTierBadge::class ) ) {
					$migrations[] = new M0006AddTierBadge();
				}
				// M0007 (is_blocked on balances) is CORE — the earn/redeem guards read
				// the column in both builds — so it is registered unconditionally.
				$migrations[] = new M0007AddBalanceBlocked();
				// M0008 (earning rules table) is Pro/@fs_premium_only — guard like M0002-4/6.
				if ( class_exists( M0008CreateEarningRulesTable::class ) ) {
					$migrations[] = new M0008CreateEarningRulesTable();
				}
				// M0009 (redemption rules table) is Pro/@fs_premium_only.
				if ( class_exists( M0009CreateRedemptionRulesTable::class ) ) {
					$migrations[] = new M0009CreateRedemptionRulesTable();
				}
				// M0010 (product_id on redemption rules) is Pro/@fs_premium_only.
				if ( class_exists( M0010AddRedemptionRuleProduct::class ) ) {
					$migrations[] = new M0010AddRedemptionRuleProduct();
				}
				// M0011 (points_remaining en transactions) es CORE, no Pro: la expiración
				// es Pro, pero la columna vive en la tabla de transacciones —que existe en
				// todos los builds— y quien la mantiene es `WalletService::credit()`, del
				// núcleo. Gatearla dejaría al free escribiendo contra un esquema sin ella.
				$migrations[] = new M0011AddPointsRemaining();
				// M0012 (reason_code/reason_args del ledger, D-17) es CORE por la misma razón que
				// M0011: la tabla de transacciones existe en todos los builds.
				$migrations[] = new M0012AddLedgerReasonCode();
				// M0013 (aviso de vencimiento por lote, P-10) es Pro: la escribe W2.
				//
				// W1 dejó un `instanceof Migration` alrededor de M0013 y M0015 porque, sin las clases
				// escritas, PHPStan L8 no sabía que implementaban `Migration`. Con las clases ya
				// escritas por W2, PHPStan reporta ese `instanceof` como siempre verdadero (medido:
				// `instanceof.alwaysTrue`), así que se registran a secas dentro de `class_exists()`.
				if ( class_exists( M0013AddLotReminderSent::class ) ) {
					$migrations[] = new M0013AddLotReminderSent();
				}
				// M0014 (lifetime_net en balances, D-10/DS-03) es CORE: la columna vive en la
				// tabla de saldos y la mantiene `WalletService::credit()`.
				$migrations[] = new M0014AddBalanceLifetimeNet();
				// M0015 (ventanas de campañas y reglas a UTC, P-03/DS-16) es Pro: la escribe W2.
				if ( class_exists( M0015ConvertWindowsToUtc::class ) ) {
					$migrations[] = new M0015ConvertWindowsToUtc();
				}
				return new Migrator( $migrations );
			}
		)->setShared( true );

		$this->container->add(
			BalanceRepository::class,
			static fn (): BalanceRepository => new CustomTableBalanceRepository()
		)->setShared( true );

		$this->container->add(
			BalanceDirectory::class,
			static fn (): BalanceDirectory => new CustomTableBalanceDirectory()
		)->setShared( true );

		// Customer block flag (B6) — CORE: written by the Pro tools, read by the
		// earn/redeem guards in both builds. Backed by the is_blocked column (M0007).
		$this->container->add(
			CustomerBlock::class,
			static fn (): CustomerBlock => new CustomTableCustomerBlock()
		)->setShared( true );

		$this->container->add(
			EarningOverrideResolver::class,
			static fn (): EarningOverrideResolver => new MetaEarningOverrideResolver()
		)->setShared( true );

		$this->container->add(
			TransactionRepository::class,
			static fn (): TransactionRepository => new CustomTableTransactionRepository()
		)->setShared( true );

		$this->container->add(
			ExpiryGateway::class,
			static fn (): ExpiryGateway => new CustomTableExpiryGateway()
		)->setShared( true );

		// La puerta del importador fiel al ledger (ADR-028).
		$this->container->add(
			LedgerImport::class,
			static fn (): LedgerImport => new CustomTableLedgerImport()
		)->setShared( true );

		// El barrido de vencimiento es Pro (pro/P-25, DS-12, ADR-025): sólo lo consumen
		// PointsExpiryService y ExpiringSoonPanel, los dos @fs_premium_only.
		if ( class_exists( CustomTableExpirySweep::class ) && interface_exists( ExpirySweep::class ) ) {
			$this->container->add(
				ExpirySweep::class,
				static fn (): ExpirySweep => new CustomTableExpirySweep()
			)->setShared( true );
		}

		$this->container->add(
			LedgerAnalytics::class,
			static fn (): LedgerAnalytics => new CustomTableLedgerAnalytics()
		)->setShared( true );

		// El bloqueo (D-08: `credit_reward()`/`is_blocked()`) y el neto (D-10: una reversa lo
		// baja) entran acá, en el único punto de estrangulamiento del dinero.
		$this->container->add(
			WalletService::class,
			function (): WalletService {
				$balances = $this->container->get( BalanceRepository::class );
				return new WalletService(
					$balances,
					$this->container->get( TransactionRepository::class ),
					$this->container->get( CustomerBlock::class ),
					$balances instanceof LifetimeNetLedger ? $balances : null,
					$balances instanceof ConditionalDebit ? $balances : null,
					$this->container->get( ExpiryGateway::class ),
					$this->container->get( RoleGate::class )
				);
			}
		)->setShared( true );

		$this->container->add(
			RoleGate::class,
			fn (): RoleGate => new RoleGate( $this->container->get( SettingsRepository::class ) )
		)->setShared( true );

		$this->container->add(
			RedemptionService::class,
			fn (): RedemptionService => new RedemptionService(
				$this->container->get( WalletService::class ),
				$this->container->get( SettingsRepository::class ),
				$this->container->get( CustomerBlock::class ),
				$this->container->get( RoleGate::class )
			)
		)->setShared( true );

		$this->container->add(
			RedemptionCoupon::class,
			fn (): RedemptionCoupon => new RedemptionCoupon(
				$this->container->get( SettingsRepository::class ),
				$this->container->get( RedemptionService::class ),
				$this->container->get( RedemptionCartHook::class )
			)
		)->setShared( true );

		$this->container->add(
			RedemptionCartHook::class,
			fn (): RedemptionCartHook => new RedemptionCartHook(
				$this->container->get( RedemptionService::class ),
				$this->container->get( RefundMeasure::class )
			)
		)->setShared( true );

		// Migration tooling (WP-CLI: `wp acrwd import yith`).
		$this->container->add(
			YithImporter::class,
			fn (): YithImporter => new YithImporter(
				$this->container->get( WalletService::class ),
				$this->container->get( LedgerImport::class ),
				$this->container->get( BalanceRepository::class ),
				$this->container->get( BalanceRecalculator::class ),
				$this->container->get( CustomerBlock::class ),
				new BulkOrderMeta()
			)
		)->setShared( true );

		$this->container->add(
			YithSettingsImporter::class,
			static fn (): YithSettingsImporter => new YithSettingsImporter()
		)->setShared( true );

		$this->container->add(
			ImportCommand::class,
			fn (): ImportCommand => new ImportCommand(
				$this->container->get( YithImporter::class ),
				$this->container->get( YithSettingsImporter::class )
			)
		)->setShared( true );

		$this->container->add(
			BalanceRecalculator::class,
			fn (): BalanceRecalculator => new BalanceRecalculator(
				$this->container->get( LedgerAnalytics::class ),
				$this->container->get( BalanceRepository::class ),
				$this->container->get( BalanceDirectory::class ),
				$this->container->get( ExpiryGateway::class )
			)
		)->setShared( true );

		$this->container->add(
			RecalcCommand::class,
			fn (): RecalcCommand => new RecalcCommand(
				$this->container->get( BalanceRecalculator::class )
			)
		)->setShared( true );

		$this->container->add(
			AwardOrderCommand::class,
			fn (): AwardOrderCommand => new AwardOrderCommand(
				$this->container->get( OrderEarningHook::class )
			)
		)->setShared( true );

		// Licensing — Freemius SDK behind the FreemiusGateway port.
		// The SDK owns activation/validation/crypto/grace-period;
		// the plugin keeps only the provider-agnostic gating layer.
		$this->container->add(
			FreemiusGateway::class,
			static fn (): FreemiusGateway => new FreemiusSdkGateway()
		)->setShared( true );

		// FeatureMap es @fs_premium_only (A-26, DS-12): en el free no existe, y nadie lo pide.
		if ( class_exists( FeatureMap::class ) ) {
			$this->container->add(
				FeatureMap::class,
				static fn (): FeatureMap => new FeatureMap(
					array(
						'signup_points'            => 0,
						'daily_login_points'       => 0,
						'daily_login_streak_bonus' => 0,
						'first_order_points'       => 0,
						'review_points'            => 0,
						'points_expiration_months' => 0,
						'birthday_points'          => 0,
						'referrer_points'          => 0,
						'referee_points'           => 0,
						'profile_points'           => 0,
						'orders_milestone_points'  => 0,
						'cart_threshold_points'    => 0,
						'lifetime_spend_points'    => 0,
						'expiry_reminder_days'     => 0,
						'notify_points_updated'    => false,
					)
				)
			)->setShared( true );
		}

		$this->container->add(
			LicenseGate::class,
			fn (): LicenseGate => new LicenseGate(
				$this->container->get( FreemiusGateway::class )
			)
		)->setShared( true );

		// Pro features (Tiers / Campaigns / Referrals) are @fs_premium_only: the
		// repo, service and Domain/Infrastructure trees are stripped from the free
		// WP.org build. Each binding is guarded by class_exists on the concrete
		// repository so the free container never references a missing class (the
		// ::class literals are compile-time strings — they never autoload). The
		// services self-register their earning hooks in Plugin::boot(), also guarded.

		// Tiers / VIP (Phase 5) — Pro.
		if ( class_exists( CustomTableTierRepository::class ) ) {
			$this->container->add(
				TierRepository::class,
				static fn (): TierRepository => new CustomTableTierRepository()
			)->setShared( true );

			$this->container->add(
				TierService::class,
				fn (): TierService => new TierService(
					$this->container->get( TierRepository::class ),
					$this->container->get( BalanceRepository::class ),
					$this->container->get( LicenseGate::class )
				)
			)->setShared( true );
		}

		// Campaigns — Pro.
		if ( class_exists( CustomTableCampaignRepository::class ) ) {
			$this->container->add(
				CampaignRepository::class,
				static fn (): CampaignRepository => new CustomTableCampaignRepository()
			)->setShared( true );

			$this->container->add(
				CampaignService::class,
				fn (): CampaignService => new CampaignService(
					$this->container->get( CampaignRepository::class ),
					$this->container->get( LicenseGate::class )
				)
			)->setShared( true );
		}

		// Referrals — Pro.
		if ( class_exists( CustomTableReferralRepository::class ) ) {
			$this->container->add(
				ReferralRepository::class,
				static fn (): ReferralRepository => new CustomTableReferralRepository()
			)->setShared( true );

			$this->container->add(
				ReferralService::class,
				fn (): ReferralService => new ReferralService(
					$this->container->get( ReferralRepository::class ),
					$this->container->get( WalletService::class ),
					$this->container->get( SettingsRepository::class )
				)
			)->setShared( true );
		}

		// Earning rules engine (B1) — Pro. The engine wires onto the
		// acrwd_earning_multiplier + acrwd_earning_bonus_points filters; the free build
		// drops it (no listener). EarningCalculator (core, auto-wired) powers the
		// dry-run preview.
		if ( class_exists( CustomTableEarningRuleRepository::class ) ) {
			$this->container->add(
				EarningRuleRepository::class,
				static fn (): EarningRuleRepository => new CustomTableEarningRuleRepository()
			)->setShared( true );

			$this->container->add(
				EarningRuleEngine::class,
				fn (): EarningRuleEngine => new EarningRuleEngine(
					$this->container->get( EarningRuleRepository::class ),
					$this->container->get( LicenseGate::class ),
					$this->container->get( EarningCalculator::class )
				)
			)->setShared( true );
		}

		// Advanced redemption (B7) — Pro. Rules mint WC coupons; the wallet-direct
		// redemption stays free. The free build drops these (the frontend renderer +
		// cron are stripped).
		if ( class_exists( CustomTableRedemptionRuleRepository::class ) ) {
			$this->container->add(
				RedemptionRuleRepository::class,
				static fn (): RedemptionRuleRepository => new CustomTableRedemptionRuleRepository()
			)->setShared( true );

			$this->container->add(
				RedemptionRuleService::class,
				fn (): RedemptionRuleService => new RedemptionRuleService(
					$this->container->get( WalletService::class ),
					$this->container->get( LicenseGate::class )
				)
			)->setShared( true );
		}
	}

	/**
	 * @template T of object
	 * @param class-string<T> $id
	 * @return T
	 */
	public function get( string $id ): mixed {
		return $this->container->get( $id );
	}

	public function has( string $id ): bool {
		return $this->container->has( $id );
	}
}

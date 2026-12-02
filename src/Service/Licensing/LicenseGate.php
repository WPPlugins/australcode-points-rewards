<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service\Licensing;

use Australcode\Rewards\Domain\License\LicenseTier;

defined( 'ABSPATH' ) || exit;

/**
 * The single point of feature gating. is_pro_active() for the binary Pro flag.
 * DI, not a singleton — trivially mockable in tests via the FreemiusGateway port.
 *
 * The 2026-06-09 billing-provider migration changed only the adapter behind
 * {@see FreemiusGateway}, not this contract nor its consumers — which is the
 * whole point of the port. (The provider name is deliberately not repeated here:
 * the residue grep cannot tell history from a live dependency, so the mention
 * was re-reported as a finding at every audit since 1.0.3 while the reason it
 * documents is the one worth keeping.)
 */
final class LicenseGate {

	public function __construct( private readonly FreemiusGateway $freemius ) {
	}

	/**
	 * True if Pro features should be available now.
	 *
	 * Delegates to the port, which requires both entitlement (paid license or
	 * trial) and the premium build running.
	 */
	public function is_pro_active(): bool {
		return $this->freemius->can_use_premium_code();
	}

	/**
	 * True when the customer HAS paid but the premium build is not running yet.
	 *
	 * The third state: neither "Pro active" (the code is not on disk) nor "Free"
	 * (they already paid). It is the normal state between checkout and installing
	 * the Pro ZIP, and while it had no name the Dashboard told a paying customer
	 * "License: Free" and the submenu offered them "Upgrade".
	 *
	 * For COPY and NAVIGATION only — never to gate features.
	 */
	public function needs_premium_build(): bool {
		return $this->freemius->has_entitlement() && ! $this->freemius->can_use_premium_code();
	}

	/**
	 * True when the customer paid, the license expired, and the plan blocks
	 * features on expiry — so Pro is off and the way back is RENEW, not BUY.
	 *
	 * The fourth state. Plan 52006 is configured is_block_features:true, which is
	 * exactly the configuration that produces it. Without naming it, a lapsed
	 * customer reads the acquisition pitch and is offered to purchase what they
	 * already own a lapsed license for.
	 *
	 * For COPY and NAVIGATION only — never to gate features. Gating stays
	 * is_pro_active(); a lapsed license must NOT open Pro.
	 */
	public function has_lapsed_license(): bool {
		return $this->freemius->has_lapsed_license();
	}

	/**
	 * True when el build premium corre y NO hay licencia de ninguna clase: ni
	 * activa, ni comprada-sin-instalar, ni caducada.
	 *
	 * El quinto estado, y el que no tenía superficie. El SDK SÍ ofrece activar
	 * una licencia acá, pero sólo como *row action* en la lista de Plugins
	 * (`self::is_plugins_page()`, class-freemius.php:13245): nunca dentro del
	 * plugin. Quien instaló el Pro y busca dónde pegar su clave no la encuentra
	 * en ninguna de nuestras pantallas.
	 *
	 * Los otros cuatro estados se excluyen a propósito: con entitlement el
	 * camino es Account, y con licencia caducada es RENOVAR, no activar.
	 *
	 * For COPY and NAVIGATION only — never to gate features.
	 */
	public function needs_license_activation(): bool {
		return $this->freemius->is_premium_build()
			&& ! $this->freemius->has_entitlement()
			&& ! $this->freemius->has_lapsed_license();
	}

	/**
	 * La clase del disparador del diálogo de activación, ya derivada del SDK.
	 */
	public function license_activation_trigger_class(): string {
		return $this->freemius->license_activation_trigger_class();
	}

	/**
	 * Imprime el diálogo de activación en la pantalla actual.
	 */
	public function print_license_activation_dialog(): void {
		$this->freemius->print_license_activation_dialog();
	}

	/**
	 * URL of the SDK Account page. Where a customer who already paid manages the
	 * license or downloads the Pro build — not the pricing page.
	 */
	public function account_url(): string {
		return $this->freemius->account_url();
	}

	/** El contacto de soporte del Pro (Freemius), o '' sin SDK. */
	public function contact_url(): string {
		return $this->freemius->contact_url();
	}

	/**
	 * Active tier. null if there is no usable Pro license (Free state).
	 *
	 * Free/Pro only: premium active ⇒ Pro; otherwise null. Never returns Free
	 * (that is the null case), consistent with the gate's historical contract.
	 */
	public function tier(): ?LicenseTier {
		return $this->freemius->can_use_premium_code() ? LicenseTier::Pro : null;
	}

	/**
	 * URL of the native Freemius pricing/upgrade page. For in-admin upsell CTAs —
	 * the custom License page was removed in the Freemius migration.
	 */
	public function upgrade_url(): string {
		return $this->freemius->upgrade_url();
	}
}

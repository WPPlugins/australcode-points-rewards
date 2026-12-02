<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Licensing;

use Australcode\Rewards\Service\Licensing\FreemiusGateway;

defined( 'ABSPATH' ) || exit;

/**
 * Production adapter of {@see FreemiusGateway} over the real Freemius SDK.
 *
 * Delegates to the global acrwd_fs() instance. Defensive against the SDK being
 * absent: if acrwd_fs() returns null (e.g. a build without `composer install`),
 * every method degrades to "Free" (no premium, no plan, no quota) instead of
 * fataling — the plugin keeps working as free.
 */
final class FreemiusSdkGateway implements FreemiusGateway {

	/**
	 * The SDK instance, or null if unavailable.
	 *
	 * @return \Freemius|null
	 */
	private function fs() {
		return function_exists( 'acrwd_fs' ) ? acrwd_fs() : null;
	}

	public function can_use_premium_code(): bool {
		$fs = $this->fs();
		// Two legs, not one. can_use_premium_code() answers ENTITLEMENT (a valid
		// license or trial in fs_accounts), never which build is running: on the
		// free-stripped ZIP with an active Pro license — the normal state right
		// after buying, before the premium ZIP is installed — it returns true
		// while is_premium() is false, so a bare gate lights up the Pro UI over
		// a backend that was stripped out of the build (measured in aceml,
		// FS-103). Freemius flips is_premium to false when it generates the free
		// ZIP, so the second leg is what tells the two builds apart.
		return null !== $fs && (bool) $fs->can_use_premium_code() && (bool) $fs->is_premium();
	}

	public function has_entitlement(): bool {
		$fs = $this->fs();
		// Only the ENTITLEMENT leg — deliberately blind to which build is running.
		// On the free ZIP right after buying this is true while
		// can_use_premium_code() (the gate) is false, and that gap is precisely
		// the state the UI has to name instead of calling the customer "Free".
		return null !== $fs && (bool) $fs->can_use_premium_code();
	}

	public function is_premium_build(): bool {
		$fs = $this->fs();

		// Sólo la pierna del BUILD. Freemius pone is_premium en false cuando genera
		// el ZIP free, así que esto distingue los dos artefactos sin mirar fs_accounts
		// — que es justo el error que documenta can_use_premium_code() más arriba.
		return null !== $fs && (bool) $fs->is_premium();
	}

	public function license_activation_trigger_class(): string {
		$fs = $this->fs();

		return null === $fs ? '' : 'activate-license-trigger ' . $fs->get_unique_affix();
	}

	public function print_license_activation_dialog(): void {
		$fs = $this->fs();
		if ( null === $fs || ! $fs->is_premium() ) {
			return;
		}

		$fs->_add_license_activation_dialog_box();
	}

	public function has_lapsed_license(): bool {
		$fs = $this->fs();
		if ( null === $fs ) {
			return false;
		}

		$license = $fs->_get_license();
		if ( empty( $license ) ) {
			return false;
		}

		// is_features_enabled() is is_active() && ( ! is_block_features || ! is_expired() ),
		// so asking it instead of is_expired() makes this follow the PLAN's own
		// model: on a plan that does not block features an expired license still
		// grants them, and calling that "lapsed" would be false. The is_active()
		// leg is explicit because a CANCELLED license also fails
		// is_features_enabled(), and a cancelled license has nothing to renew.
		return (bool) $license->is_active() && ! $license->is_features_enabled();
	}

	public function account_url(): string {
		$fs = $this->fs();
		if ( null !== $fs ) {
			return (string) $fs->get_account_url();
		}
		// SDK absent: the native Account slug nested under the plugin menu, same
		// shape as the upgrade_url() fallback.
		return admin_url( 'admin.php?page=acrwd-account' );
	}

	public function contact_url(): string {
		$fs = $this->fs();
		// Sólo en el build premium: ahí el SDK registra la pantalla `acrwd-contact` (oculta del
		// submenú con `contact => false`, pero viva). En el free la registra como enlace externo y
		// la URL de admin no existiría.
		return null !== $fs && $fs->is_premium() ? (string) $fs->contact_url() : '';
	}

	public function license_quota(): ?int {
		$fs = $this->fs();
		if ( null === $fs ) {
			return null;
		}

		$license = $fs->_get_license();
		if ( empty( $license ) || $license->is_unlimited() ) {
			return null;
		}

		return (int) $license->quota;
	}

	public function upgrade_url(): string {
		$fs = $this->fs();
		if ( null !== $fs ) {
			return (string) $fs->get_upgrade_url();
		}
		// SDK absent (build without composer install): fall back to the native
		// Freemius pricing slug nested under the plugin menu.
		return admin_url( 'admin.php?page=acrwd-pricing' );
	}
}

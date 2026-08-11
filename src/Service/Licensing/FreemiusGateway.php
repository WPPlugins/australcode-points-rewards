<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service\Licensing;

defined( 'ABSPATH' ) || exit;

/**
 * Port to the Freemius SDK for license gating.
 *
 * The minimal contract {@see LicenseGate} needs from the Freemius SDK. It
 * isolates the rest of the plugin from the concrete SDK API (`acrwd_fs()`): the
 * gate depends on this interface, not on the global \Freemius class. This keeps
 * the gate's consumers untouched if the SDK changes and makes gating trivial to
 * test (fake the port, no SDK boot needed).
 *
 * Production implementation:
 * {@see \Australcode\Rewards\Infrastructure\Licensing\FreemiusSdkGateway}.
 */
interface FreemiusGateway {

	/**
	 * True if premium code should be available now.
	 *
	 * Two dimensions, both required: entitlement (an active paid license OR a
	 * trial, acrwd_fs()->can_use_premium_code()) AND the premium build actually
	 * running (acrwd_fs()->is_premium()). Entitlement alone is not enough — the
	 * free ZIP is stripped of the Pro code, so opening Pro features on it yields
	 * UI over a missing backend. Implementations compose both legs; consumers
	 * ask this one question. The central "is Pro active?" gate.
	 */
	public function can_use_premium_code(): bool;

	/**
	 * True if there is a paid entitlement right now (valid license OR trial),
	 * regardless of which build is running.
	 *
	 * Composing both legs is right for GATING and insufficient for TALKING: with
	 * only the composite question every surface reads a binary and offers Pro to
	 * whoever has just bought it. This leg answers "did they pay?", so a surface
	 * can tell "never bought" apart from "bought, premium build not installed
	 * yet". Never use it to gate Pro code — that stays can_use_premium_code(),
	 * because the code the feature needs is not on disk in that state.
	 */
	public function has_entitlement(): bool;

	/**
	 * True when the customer HAS a license that is no longer granting features:
	 * they paid, it expired, and the plan blocks features on expiry.
	 *
	 * A fourth state, distinct from the other three. Without it a lapsed customer
	 * falls into the acquisition pitch and gets offered to BUY what they only need
	 * to RENEW. Deliberately NOT "is the license expired": with a plan configured
	 * as is_block_features:false an expired license keeps granting the features,
	 * so "renew to get them back" would be a lie. The question follows the PLAN's
	 * model, not an assumption about it.
	 *
	 * A cancelled license is NOT lapsed — there is nothing to renew.
	 */
	public function has_lapsed_license(): bool;

	/**
	 * URL of the SDK Account page (license, activated sites, Pro download).
	 *
	 * Distinct from upgrade_url(), which is the PRICING page. Post-purchase
	 * surfaces ("Manage license", "Download the Pro version") must route here:
	 * sending a paying customer to pricing offers them to buy what they own.
	 */
	public function account_url(): string;

	/**
	 * Number of sites the active license allows.
	 *
	 * null = unlimited (or no usable license). An int = finite cap. Maps to the
	 * SDK license quota (is_unlimited() ⇒ null).
	 */
	public function license_quota(): ?int;

	/**
	 * URL of the native Freemius pricing/upgrade page for this product.
	 *
	 * Maps to acrwd_fs()->get_upgrade_url(). In-admin upsell CTAs route here
	 * instead of a hardcoded admin slug — the custom License page was removed in
	 * the Freemius migration; licensing lives on the SDK's Pricing/Account pages.
	 */
	public function upgrade_url(): string;
}

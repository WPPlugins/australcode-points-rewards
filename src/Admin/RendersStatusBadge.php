<?php

declare(strict_types=1);

namespace Australcode\Rewards\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The status vocabulary of every list table, in one place.
 *
 * Four tables (Campaigns, Earning rules, Redemption rewards, Referrals) rendered
 * status as plain black text while the Admin Kit publishes eight canonical
 * status variants and the plugin consumed exactly one (`--pro`). A column of
 * four identical black words is not scannable, and the merchant reads the whole
 * table to find the one row that is off.
 *
 * It lives in a trait rather than being copied per page for the reason that
 * makes copies expensive: two definitions of "Active" drift, one cannot. Adding
 * a status here changes every table at once.
 *
 * Two notes on variant choice, both measured against the installed kit rather
 * than assumed:
 *
 * - `--inactive` does not exist. The kit publishes eight status variants and
 *   that is not one of them.
 * - `--voided` is NOT used, even though its slate grey is the best-looking
 *   neutral, because it is the only variant carrying `text-decoration:
 *   line-through`. In the kit's vocabulary it means *annulled*, and a paused
 *   campaign struck through reads as cancelled or deleted. `--provisional`
 *   (held, reversible) carries the "switched off on purpose" states instead,
 *   and `--skipped` (passed over, no longer applied) carries the terminal one.
 */
trait RendersStatusBadge {

	/**
	 * Pre-escaped badge markup. Callers echo it directly, so the label is escaped
	 * here and the variant is constrained to the map below.
	 */
	protected function status_badge( string $variant, string $label ): string {
		return '<span class="acds-badge acds-badge--' . esc_attr( $variant ) . '">'
			. '<span class="acds-badge__dot"></span>' . esc_html( $label ) . '</span>';
	}

	/**
	 * The on/off pair shared by earning rules and redemption rewards, where there
	 * is no time window to reason about.
	 */
	protected function active_badge( bool $active ): string {
		return $active
			? $this->status_badge( 'success', __( 'Active', 'australcode-points-rewards' ) )
			: $this->status_badge( 'provisional', __( 'Inactive', 'australcode-points-rewards' ) );
	}

	/**
	 * Campaign status is NOT the `active` boolean.
	 *
	 * A campaign whose window has passed rendered as "Paused", so the merchant
	 * could not tell "I paused it" from "it ran and finished" — measured on
	 * «Black Friday 3x», ended 2026-06-09 and still showing Paused. A campaign
	 * whose window has not opened yet is "Scheduled", which the boolean also hid.
	 *
	 * @param bool        $active    The stored on/off flag.
	 * @param string|null $starts_at MySQL UTC datetime, or null for "no start bound".
	 * @param string|null $ends_at   MySQL UTC datetime, or null for "no end bound".
	 */
	protected function window_badge( bool $active, ?string $starts_at, ?string $ends_at ): string {
		if ( ! $active ) {
			return $this->status_badge( 'provisional', __( 'Paused', 'australcode-points-rewards' ) );
		}

		$now = current_time( 'mysql', true );

		if ( null !== $ends_at && '' !== $ends_at && $ends_at < $now ) {
			return $this->status_badge( 'skipped', __( 'Ended', 'australcode-points-rewards' ) );
		}

		if ( null !== $starts_at && '' !== $starts_at && $starts_at > $now ) {
			return $this->status_badge( 'processing', __( 'Scheduled', 'australcode-points-rewards' ) );
		}

		return $this->status_badge( 'success', __( 'Active', 'australcode-points-rewards' ) );
	}
}

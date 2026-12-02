<?php

declare(strict_types=1);

namespace Australcode\Rewards\Infrastructure\Settings;

use Australcode\Rewards\Domain\Settings\Settings;
use Australcode\Rewards\Domain\Settings\SettingsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * wp_options-backed settings repository — el del núcleo, SIN overlay de licencia.
 *
 * 🔴 QUÉ CAMBIÓ (wp-auditor/A-26 ≡ ciclo/C-09 · pro/P-25, DS-12, ADR-025). Este archivo viaja en el
 * free y hacía `FeatureMap::apply_all( $raw, $gate->is_pro_active() )`: forzar valores Pro según la
 * licencia dentro del ZIP de WordPress.org, el mismo patrón (`gateProFields`) que WP.org citó al
 * rechazar a aceml por Guideline 5. El núcleo ya no fuerza nada porque ya no consume ninguna clave
 * Pro: las leen sólo clases `@fs_premium_only`. En el premium, `ProSettingsRepository` (Pro) decora
 * este repositorio con el FeatureMap, y es el único que mira la licencia.
 *
 * autoload=no; per-request cache avoids re-hydrating within a request.
 */
final class OptionsSettingsRepository implements SettingsRepository {

	public const OPTION_NAME = 'acrwd_settings';

	private ?Settings $cached = null;

	public function get(): Settings {
		if ( null !== $this->cached ) {
			return $this->cached;
		}

		$raw = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$this->cached = Settings::from_array( $raw );
		return $this->cached;
	}

	public function save( Settings $settings ): void {
		// Autoloadeada: se lee en cada request (los hooks de la tienda la consultan al registrarse).
		update_option( self::OPTION_NAME, $settings->to_array(), true );
		$this->cached = $settings;
	}
}

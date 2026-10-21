<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service\Import;

use Australcode\Rewards\Domain\Settings\Settings;
use Australcode\Rewards\Infrastructure\Settings\OptionsSettingsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Lleva los ajustes de YITH WooCommerce Points and Rewards (`ywpar_*`) a `acrwd_settings`.
 *
 * CÓMO LEE (como YITH). YITH lee con `get_option( 'ywpar_' . $x, $default )`, cae al array viejo
 * `yit_ywpar_options` si la opción no existe, y si tampoco está ahí usa el default DE LA LLAMADA. Acá
 * se replica eso con los defaults medidos en el código de YITH 4.30; una opción que no existe y no
 * tiene default conocido no se mapea (se deja el valor actual y el informe lo dice).
 *
 * QUÉ ESCRIBE. Se mezcla con lo guardado y se escribe el ARRAY crudo (lo que YITH no toca se
 * conserva tal cual). Antes de escribir se valida con `Settings::from_array()`. Las claves Pro se escriben igual: sin licencia, el overlay Pro las lee
 * con su valor free (ADR-025).
 *
 * El mapeo es puro (`map()`): recibe las opciones y la moneda, y devuelve los valores y el informe.
 */
final class YithSettingsImporter {

	/** Defaults de las llamadas de YITH 4.30 (`ywpar_get_option( $x, $default )`), medidos en su código. */
	private const YITH_DEFAULTS = array(
		'apply_redeem_restrictions'         => 'no',
		'assign_points_to_registered_guest' => 'no',
		'conversion_rate_method'            => 'fixed',
		'enable_expiration_point'           => 'no',
		'enable_points_upon_sales'          => 'yes',
		'points_round_type'                 => 'down',
		'redeeem_exclude_product_on_sale'   => 'no',
		'remove_points_coupon'              => 'yes',
		'send_email_before_expiration_date' => 'no',
		'send_email_days_before'            => 2,
		'points_on_registration'            => 0,
		'user_role_enabled_type'            => 'all',
		'user_role_redeem_type'             => 'all',
	);

	/** Opciones de YITH que no son configuración (estado interno, versión de base). */
	private const INTERNAL = array( 'db_version', '3_0_0_import_status', 'banned_users' );

	/**
	 * @return array{mapped:array<string,array{yith:string,value:mixed}>,unmapped:list<string>,notes:list<string>,written:bool}
	 */
	public function run( bool $dry_run = false ): array {
		$options = $this->read_yith_options();
		$result  = self::map(
			$options,
			function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
			(string) get_option( 'woocommerce_tax_display_shop', 'incl' )
		);

		$written = false;
		if ( ! $dry_run && array() !== $result['mapped'] ) {
			$actual = get_option( OptionsSettingsRepository::OPTION_NAME, array() );
			$actual = is_array( $actual ) ? $actual : array();
			$nuevo  = $actual;
			foreach ( $result['mapped'] as $clave => $fila ) {
				$nuevo[ $clave ] = $fila['value'];
			}
			Settings::from_array( $nuevo ); // Valida: lanza antes de escribir algo inválido.
			update_option( OptionsSettingsRepository::OPTION_NAME, $nuevo, false );
			$written = true;
		}

		$result['written'] = $written;
		return $result;
	}

	/**
	 * Todas las opciones `ywpar_*` guardadas (sin el prefijo), más las del array viejo
	 * `yit_ywpar_options` que no tengan su opción propia.
	 *
	 * @return array<string,mixed>
	 */
	private function read_yith_options(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- una lectura de nombres para el informe.
		$nombres = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ywpar_' ) . '%' ) );
		$out     = array();
		foreach ( $nombres as $nombre ) {
			$out[ substr( (string) $nombre, 6 ) ] = maybe_unserialize( get_option( (string) $nombre ) );
		}
		$viejas = get_option( 'yit_ywpar_options', array() );
		if ( is_array( $viejas ) ) {
			foreach ( $viejas as $clave => $valor ) {
				if ( is_string( $clave ) && ! array_key_exists( $clave, $out ) ) {
					$out[ $clave ] = maybe_unserialize( $valor );
				}
			}
		}
		return $out;
	}

	/**
	 * El mapeo puro.
	 *
	 * @param array<string,mixed> $yith     Opciones de YITH sin el prefijo `ywpar_`.
	 * @param string              $currency    La moneda de la tienda (las tasas de YITH van por moneda).
	 * @param string              $tax_display `woocommerce_tax_display_shop`: el default con que YITH
	 *                                         lee `earn_prices_tax` y `redeem_prices_tax`.
	 * @return array{mapped:array<string,array{yith:string,value:mixed}>,unmapped:list<string>,notes:list<string>}
	 */
	public static function map( array $yith, string $currency, string $tax_display = 'incl' ): array {
		$mapped = array();
		$notes  = array();
		$usadas = array();

		$get = static function ( string $k ) use ( $yith, &$usadas ) {
			$usadas[ $k ] = true;
			if ( array_key_exists( $k, $yith ) && false !== $yith[ $k ] ) {
				return $yith[ $k ];
			}
			return self::YITH_DEFAULTS[ $k ] ?? null;
		};
		$yes = static fn ( $v ): ?bool => null === $v ? null : 'yes' === $v || true === $v || '1' === $v || 1 === $v;
		$set = static function ( string $clave, string $origen, $valor ) use ( &$mapped ): void {
			if ( null !== $valor ) {
				$mapped[ $clave ] = array(
					'yith'  => $origen,
					'value' => $valor,
				);
			}
		};

		// Ganar.
		$set( 'earning_enabled', 'enable_points_upon_sales', $yes( $get( 'enable_points_upon_sales' ) ) );
		$tasa = self::rate( $get( 'earn_points_conversion_rate' ), $currency, 'money', 'points' );
		if ( null !== $tasa ) {
			$set( 'points_per_currency_unit', 'earn_points_conversion_rate', round( $tasa, 6 ) );
		}
		$tax = $get( 'earn_prices_tax' ) ?? $tax_display;
		$set( 'earning_include_tax', 'earn_prices_tax', 'incl' === $tax );
		$round = $get( 'points_round_type' );
		$set( 'earning_rounding', 'points_round_type', 'up' === $round ? 'ceil' : ( 'down' === $round ? 'floor' : null ) );
		$estados = self::trigger_statuses( $get( 'order_status_to_earn_points' ) );
		if ( array() !== $estados ) {
			$set( 'earning_trigger_statuses', 'order_status_to_earn_points', $estados );
		}
		$cupon = $yes( $get( 'remove_points_coupon' ) );
		$set( 'earning_base', 'remove_points_coupon', null === $cupon ? null : ( $cupon ? 'after_discounts' : 'before_discounts' ) );
		$set( 'earning_exclude_sale', 'exclude_product_on_sale', $yes( $get( 'exclude_product_on_sale' ) ) );
		// YITH acredita al dueño de la cuenta el pedido de INVITADO hecho con su correo, al ganar. Es
		// `earning_guest_email_match`; `earning_link_guest_orders` (vínculo al registrarse, con
		// retención) es otra cosa y queda sin mapear.
		$set( 'earning_guest_email_match', 'assign_points_to_registered_guest', $yes( $get( 'assign_points_to_registered_guest' ) ) );
		$notes[] = 'earning_link_guest_orders: no direct YITH equivalent (see earning_guest_email_match).';
		$set( 'earning_roles', 'user_role_enabled', self::roles( $get( 'user_role_enabled_type' ), $get( 'user_role_enabled' ) ) );

		// Bono de registro.
		$registro = $yes( $get( 'enable_points_on_registration_exp' ) );
		if ( null !== $registro ) {
			$set( 'signup_points', 'enable_points_on_registration_exp + points_on_registration', $registro ? max( 0, (int) $get( 'points_on_registration' ) ) : 0 );
		}

		// Vencimiento y aviso.
		$vence = $yes( $get( 'enable_expiration_point' ) );
		if ( null !== $vence ) {
			$meses = 0;
			if ( $vence ) {
				$meses = self::months( $get( 'days_before_expiration' ), $notes );
			}
			$set( 'points_expiration_months', 'enable_expiration_point + days_before_expiration', $meses );
		}
		$aviso = $yes( $get( 'send_email_before_expiration_date' ) );
		if ( null !== $aviso ) {
			$set( 'expiry_reminder_days', 'send_email_before_expiration_date + send_email_days_before', $aviso ? max( 0, (int) $get( 'send_email_days_before' ) ) : 0 );
		}

		// Canjear.
		$set( 'redemption_enabled', 'enable_rewards_points', $yes( $get( 'enable_rewards_points' ) ) );
		$metodo = (string) $get( 'conversion_rate_method' );
		if ( 'fixed' === $metodo ) {
			$canje = self::rate( $get( 'rewards_conversion_rate' ), $currency, 'money', 'points' );
			if ( null !== $canje ) {
				$entero = (int) round( $canje );
				if ( $entero < 1 ) {
					$notes[] = sprintf( 'rewards_conversion_rate: %s points per currency unit cannot be expressed (the minimum is 1); not mapped.', (string) $canje );
				} else {
					if ( abs( $canje - $entero ) > 0.0001 ) {
						$notes[] = sprintf( 'rewards_conversion_rate: %s points per currency unit rounded to %d.', (string) $canje, $entero );
					}
					$set( 'redemption_rate', 'rewards_conversion_rate', $entero );
				}
			}
		} else {
			$notes[] = sprintf( 'conversion_rate_method "%s": only the fixed method has an equivalent; redemption_rate not mapped.', $metodo );
		}
		$restringe = $yes( $get( 'apply_redeem_restrictions' ) );
		$tope      = 100;
		if ( true === $restringe ) {
			$pct  = (int) $get( 'max_percentual_discount' );
			$tope = $pct > 0 ? min( 100, $pct ) : 100;
		}
		$usadas['max_percentual_discount'] = true;
		$set( 'max_redemption_percent', 'apply_redeem_restrictions + max_percentual_discount', $tope );
		$set( 'redemption_mode', '(YITH redeems through a coupon)', 'coupon' );
		$otros = $get( 'other_coupons' );
		$set( 'redemption_coupon_policy', 'other_coupons', null === $otros ? null : ( 'ywpar' === $otros ? 'exclusive' : 'combine' ) );
		$set( 'redemption_exclude_sale', 'redeeem_exclude_product_on_sale', $yes( $get( 'redeeem_exclude_product_on_sale' ) ) );
		$rtax = $get( 'redeem_prices_tax' ) ?? $tax_display;
		$set( 'redemption_cap_include_tax', 'redeem_prices_tax', 'incl' === $rtax );
		$set( 'redemption_roles', 'user_role_redeem_enabled', self::roles( $get( 'user_role_redeem_type' ), $get( 'user_role_redeem_enabled' ) ) );

		// Textos y superficies.
		foreach ( array( 'points_label_singular', 'points_label_plural' ) as $label ) {
			$v = $get( $label );
			if ( is_string( $v ) && '' !== trim( $v ) ) {
				$set( $label, $label, trim( $v ) );
			}
		}
		$set( 'show_product_message', 'enabled_single_product_message', $yes( $get( 'enabled_single_product_message' ) ) );
		$pestana = $get( 'my_account_page_label' );
		if ( is_string( $pestana ) && '' !== trim( $pestana ) ) {
			$set( 'account_tab_label', 'my_account_page_label', trim( $pestana ) );
		}
		$endpoint = $get( 'my_account_page_endpoint' );
		if ( is_string( $endpoint ) && '' !== trim( $endpoint ) ) {
			$set( 'account_endpoint', 'my_account_page_endpoint', self::slug( $endpoint ) );
		}

		// Lo que existe en YITH y no tiene equivalente.
		foreach ( array( 'user_role_enabled_type', 'user_role_redeem_type', 'points_on_registration', 'days_before_expiration', 'send_email_days_before', 'max_percentual_discount' ) as $k ) {
			$usadas[ $k ] = true;
		}
		$sin = array();
		foreach ( array_keys( $yith ) as $k ) {
			if ( ! isset( $usadas[ $k ] ) && ! in_array( $k, self::INTERNAL, true ) && ! str_starts_with( $k, 'label_' ) ) {
				$sin[] = 'ywpar_' . $k;
			}
		}
		sort( $sin );

		return array(
			'mapped'   => $mapped,
			'unmapped' => $sin,
			'notes'    => $notes,
		);
	}

	/**
	 * Un endpoint de Mi cuenta como lo acepta `Settings` (minúsculas, dígitos y guiones, hasta 40), sin
	 * depender de WordPress. Uno que no queda válido no se mapea.
	 */
	private static function slug( string $raw ): ?string {
		$slug = substr( trim( (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( trim( $raw ) ) ), '-' ), 0, 40 );
		return 1 === preg_match( '/^[a-z0-9][a-z0-9-]{0,39}$/', $slug ) ? $slug : null;
	}

	/**
	 * Puntos por unidad de moneda de una tasa de YITH `{CUR: {money, points}}`: points / money. La
	 * de la moneda de la tienda, o la primera si no está.
	 *
	 * @param mixed $raw
	 */
	private static function rate( $raw, string $currency, string $money_key, string $points_key ): ?float {
		if ( ! is_array( $raw ) || array() === $raw ) {
			return null;
		}
		$fila = ( '' !== $currency && isset( $raw[ $currency ] ) ) ? $raw[ $currency ] : reset( $raw );
		if ( ! is_array( $fila ) ) {
			return null;
		}
		$money  = (float) ( $fila[ $money_key ] ?? 0 );
		$points = (float) ( $fila[ $points_key ] ?? 0 );
		if ( $money <= 0 || $points < 0 ) {
			return null;
		}
		return $points / $money;
	}

	/**
	 * `order_status_to_earn_points` guarda HOOKS (`woocommerce_order_status_completed`,
	 * `woocommerce_payment_complete`…). Quedan los estados que este plugin acepta: processing y
	 * completed (pagar deja el pedido en processing).
	 *
	 * @param mixed $raw
	 * @return list<string>
	 */
	private static function trigger_statuses( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $hook ) {
			$hook = (string) $hook;
			if ( str_ends_with( $hook, 'processing' ) || 'woocommerce_payment_complete' === $hook ) {
				$out['processing'] = true;
			} elseif ( str_ends_with( $hook, 'completed' ) ) {
				$out['completed'] = true;
			}
		}
		return array_values( array_intersect( array( 'processing', 'completed' ), array_keys( $out ) ) );
	}

	/**
	 * Roles de YITH: tipo `roles` con su lista; `all` (o una lista con «all») es todos = array vacío.
	 *
	 * @param mixed $type
	 * @param mixed $lista
	 * @return list<string>
	 */
	private static function roles( $type, $lista ): array {
		if ( 'roles' !== $type ) {
			return array();
		}
		if ( ! is_array( $lista ) ) {
			return array();
		}
		$roles = array();
		foreach ( $lista as $rol ) {
			$rol = (string) $rol;
			if ( 'all' === $rol ) {
				return array();
			}
			if ( '' !== $rol ) {
				$roles[] = $rol;
			}
		}
		return $roles;
	}

	/**
	 * `days_before_expiration` `{number, time}` a meses: en meses tal cual, en días /30 redondeado.
	 *
	 * @param mixed        $raw
	 * @param list<string> $notes
	 */
	private static function months( $raw, array &$notes ): int {
		if ( ! is_array( $raw ) ) {
			return 0;
		}
		$n    = max( 0, (int) ( $raw['number'] ?? 0 ) );
		$time = (string) ( $raw['time'] ?? 'days' );
		if ( 'months' === $time ) {
			return $n;
		}
		if ( 'years' === $time ) {
			return $n * 12;
		}
		$meses   = max( 1, (int) round( $n / 30 ) );
		$notes[] = sprintf( 'days_before_expiration: %d days rounded to %d month(s).', $n, $meses );
		return 0 === $n ? 0 : $meses;
	}
}

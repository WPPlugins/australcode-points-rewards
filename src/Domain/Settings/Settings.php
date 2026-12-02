<?php

declare(strict_types=1);

namespace Australcode\Rewards\Domain\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable settings value object.
 *
 * readonly properties (PHP 8.1). Persisted as JSON-ish array in wp_options
 * (key acrwd_settings, autoload=no). The constructor is fail-fast; fromArray()
 * is tolerant (sanitizes DB data). Pro-only earning settings (signup/login/
 * first-order/review bonuses) are forced to 0 in Free by the FeatureMap overlay
 * in OptionsSettingsRepository.
 */
final class Settings {

	/** Los defaults de las etiquetas, en inglés: se guardan así y se traducen al leerlos. */
	public const DEFAULT_LABEL_SINGULAR = 'point';
	public const DEFAULT_LABEL_PLURAL   = 'points';

	/** Esquemas de color del storefront (D6). */
	public const SCHEMES = array( 'auto', 'light', 'dark' );

	/** De dónde sale el acento: el del plugin, el del tema (theme.json) o uno propio. */
	public const ACCENTS = array( 'plugin', 'theme', 'custom' );

	/** Densidad del panel «Apariencia» (canon §5: 12/16/24 px). */
	public const DENSITIES = array( 'compact', 'normal', 'comfortable' );

	/** Radio del panel «Apariencia» (canon §5: 0/8/16 px; el kit trae 10 px, que es «soft»). */
	public const RADII = array( 'square', 'soft', 'round' );

	/** Cómo se aplica el canje en el carrito: un fee negativo (default) o un cupón virtual. */
	public const REDEMPTION_MODES = array( 'fee', 'coupon' );

	/** Qué pasa con los demás cupones cuando hay canje: conviven o se excluyen. */
	public const COUPON_POLICIES = array( 'combine', 'exclusive' );

	/** Dónde va el control de canje en el carrito clásico. */
	public const CART_POSITIONS = array( 'proceed', 'before_cart', 'none' );

	/** Dónde va el control de canje en el checkout clásico. */
	public const CHECKOUT_POSITIONS = array( 'before_form', 'before_payment', 'none' );

	/** La forma de un slug de endpoint válido. */
	private const ENDPOINT_PATTERN = '/^[a-z0-9][a-z0-9-]{0,39}$/';

	/** El endpoint de Mi cuenta que trae el plugin. */
	public const DEFAULT_ACCOUNT_ENDPOINT = 'rewards';

	/** El acento que trae el plugin: el que queda cuando el comerciante no eligió otro. */
	public const DEFAULT_ACCENT = '#0e7a5f';

	/**
	 * @param array<string,float>  $role_earning_multipliers Map of role slug => earning multiplier (FREE).
	 * @param array<int,string>    $earning_trigger_statuses Order statuses that award purchase points.
	 * @param array<string,string> $text_overrides           Wording del comerciante por clave de `acrwd_text` (§6).
	 * @param array<int,string>    $earning_roles            Roles que ganan puntos; vacío = todos.
	 * @param array<int,string>    $redemption_roles         Roles que canjean puntos; vacío = todos.
	 */
	public function __construct(
		public readonly bool $earning_enabled = true,
		public readonly bool $redemption_enabled = true,
		public readonly float $points_per_currency_unit = 1.0,
		public readonly int $redemption_rate = 100,
		public readonly string $points_label_singular = 'point',
		public readonly string $points_label_plural = 'points',
		public readonly bool $dark_mode_default = false,
		public readonly string $accent_color = '#0e7a5f',
		public readonly array $earning_trigger_statuses = array( 'completed' ),
		public readonly bool $earning_include_tax = false,
		public readonly int $min_points_to_redeem = 0,
		public readonly int $max_redemption_percent = 100,
		public readonly int $signup_points = 0,
		public readonly int $daily_login_points = 0,
		public readonly int $daily_login_streak_bonus = 0,
		public readonly int $first_order_points = 0,
		public readonly int $review_points = 0,
		public readonly int $points_expiration_months = 0,
		public readonly int $birthday_points = 0,
		public readonly int $referrer_points = 0,
		public readonly int $referee_points = 0,
		public readonly bool $show_floating_widget = false,
		public readonly bool $review_require_verified = false,
		public readonly array $role_earning_multipliers = array(),
		public readonly bool $delete_data_on_uninstall = false,
		public readonly bool $show_product_message = true,
		public readonly bool $show_cart_notice = true,
		public readonly bool $show_account_tab = true,
		public readonly bool $show_order_email = true,
		public readonly string $floating_widget_position = 'bottom-right',
		public readonly bool $show_points_value = true,
		public readonly string $msg_product = '',
		public readonly string $msg_cart = '',
		public readonly string $msg_redeem = '',
		public readonly string $msg_email = '',
		public readonly string $product_message_position = 'summary',
		public readonly string $earning_rounding = 'floor',
		public readonly bool $earning_exclude_sale = false,
		public readonly string $earning_base = 'after_discounts',
		public readonly bool $earning_exclude_redeemed = true,
		public readonly bool $earning_link_guest_orders = false,
		public readonly int $profile_points = 0,
		public readonly int $orders_milestone_count = 0,
		public readonly int $orders_milestone_points = 0,
		public readonly float $cart_threshold_amount = 0.0,
		public readonly int $cart_threshold_points = 0,
		public readonly float $lifetime_spend_amount = 0.0,
		public readonly int $lifetime_spend_points = 0,
		public readonly int $expiry_reminder_days = 0,
		public readonly bool $notify_points_updated = false,
		public readonly string $color_scheme = 'auto',
		public readonly string $appearance_accent = 'plugin',
		public readonly string $appearance_density = 'normal',
		public readonly string $appearance_radius = 'soft',
		public readonly array $text_overrides = array(),
		public readonly string $redemption_mode = 'fee',
		public readonly string $redemption_coupon_policy = 'combine',
		public readonly bool $redemption_exclude_sale = false,
		public readonly bool $redemption_cap_include_tax = false,
		public readonly array $earning_roles = array(),
		public readonly array $redemption_roles = array(),
		public readonly string $account_endpoint = self::DEFAULT_ACCOUNT_ENDPOINT,
		public readonly string $cart_redeem_position = 'proceed',
		public readonly string $checkout_redeem_position = 'before_form',
		public readonly bool $earning_guest_email_match = false,
		public readonly string $account_tab_label = '',
	) {
		if ( $points_per_currency_unit < 0 ) {
			throw new \InvalidArgumentException( 'points_per_currency_unit must be >= 0.' );
		}
		if ( $redemption_rate < 1 ) {
			throw new \InvalidArgumentException( 'redemption_rate must be >= 1.' );
		}
		if ( 1 !== preg_match( '/^#[0-9a-fA-F]{6}$/', $accent_color ) ) {
			throw new \InvalidArgumentException( 'accent_color must be a 6-digit hex color.' );
		}
		if ( array() === $earning_trigger_statuses ) {
			throw new \InvalidArgumentException( 'earning_trigger_statuses must list at least one status.' );
		}
		foreach ( $earning_trigger_statuses as $status ) {
			if ( ! in_array( $status, array( 'processing', 'completed' ), true ) ) {
				throw new \InvalidArgumentException( 'earning_trigger_statuses may only contain "processing" or "completed".' );
			}
		}
		if ( ! in_array( $earning_rounding, array( 'floor', 'round', 'ceil' ), true ) ) {
			throw new \InvalidArgumentException( 'earning_rounding must be "floor", "round" or "ceil".' );
		}
		if ( ! in_array( $earning_base, array( 'after_discounts', 'before_discounts' ), true ) ) {
			throw new \InvalidArgumentException( 'earning_base must be "after_discounts" or "before_discounts".' );
		}
		if ( $min_points_to_redeem < 0 ) {
			throw new \InvalidArgumentException( 'min_points_to_redeem must be >= 0.' );
		}
		if ( $max_redemption_percent < 1 || $max_redemption_percent > 100 ) {
			throw new \InvalidArgumentException( 'max_redemption_percent must be between 1 and 100.' );
		}
		if ( $signup_points < 0 || $daily_login_points < 0 || $daily_login_streak_bonus < 0 ) {
			throw new \InvalidArgumentException( 'earning bonus points must be >= 0.' );
		}
		if ( $first_order_points < 0 || $review_points < 0 ) {
			throw new \InvalidArgumentException( 'earning bonus points must be >= 0.' );
		}
		if ( $points_expiration_months < 0 ) {
			throw new \InvalidArgumentException( 'points_expiration_months must be >= 0.' );
		}
		if ( $birthday_points < 0 ) {
			throw new \InvalidArgumentException( 'birthday_points must be >= 0.' );
		}
		if ( $referrer_points < 0 || $referee_points < 0 ) {
			throw new \InvalidArgumentException( 'referral points must be >= 0.' );
		}
		if ( ! in_array( $floating_widget_position, array( 'bottom-right', 'bottom-left' ), true ) ) {
			throw new \InvalidArgumentException( 'floating_widget_position must be "bottom-right" or "bottom-left".' );
		}
		if ( ! in_array( $product_message_position, array( 'summary', 'before_cart', 'after_cart', 'after_meta' ), true ) ) {
			throw new \InvalidArgumentException( 'product_message_position is invalid.' );
		}
		foreach ( $role_earning_multipliers as $multiplier ) {
			if ( $multiplier < 0 ) {
				throw new \InvalidArgumentException( 'role earning multipliers must be >= 0.' );
			}
		}
		if ( $profile_points < 0 || $orders_milestone_points < 0 || $cart_threshold_points < 0 || $lifetime_spend_points < 0 ) {
			throw new \InvalidArgumentException( 'milestone bonus points must be >= 0.' );
		}
		if ( $orders_milestone_count < 0 ) {
			throw new \InvalidArgumentException( 'orders_milestone_count must be >= 0.' );
		}
		if ( $cart_threshold_amount < 0 || $lifetime_spend_amount < 0 ) {
			throw new \InvalidArgumentException( 'milestone thresholds must be >= 0.' );
		}
		if ( $expiry_reminder_days < 0 ) {
			throw new \InvalidArgumentException( 'expiry_reminder_days must be >= 0.' );
		}
		if ( ! in_array( $color_scheme, self::SCHEMES, true ) ) {
			throw new \InvalidArgumentException( 'color_scheme must be "auto", "light" or "dark".' );
		}
		if ( ! in_array( $appearance_accent, self::ACCENTS, true ) ) {
			throw new \InvalidArgumentException( 'appearance_accent must be "plugin", "theme" or "custom".' );
		}
		if ( ! in_array( $appearance_density, self::DENSITIES, true ) ) {
			throw new \InvalidArgumentException( 'appearance_density must be "compact", "normal" or "comfortable".' );
		}
		if ( ! in_array( $appearance_radius, self::RADII, true ) ) {
			throw new \InvalidArgumentException( 'appearance_radius must be "square", "soft" or "round".' );
		}
		if ( ! in_array( $redemption_mode, self::REDEMPTION_MODES, true ) ) {
			throw new \InvalidArgumentException( 'redemption_mode must be "fee" or "coupon".' );
		}
		if ( ! in_array( $redemption_coupon_policy, self::COUPON_POLICIES, true ) ) {
			throw new \InvalidArgumentException( 'redemption_coupon_policy must be "combine" or "exclusive".' );
		}
		if ( ! in_array( $cart_redeem_position, self::CART_POSITIONS, true ) ) {
			throw new \InvalidArgumentException( 'cart_redeem_position is invalid.' );
		}
		if ( ! in_array( $checkout_redeem_position, self::CHECKOUT_POSITIONS, true ) ) {
			throw new \InvalidArgumentException( 'checkout_redeem_position is invalid.' );
		}
		if ( 1 !== preg_match( self::ENDPOINT_PATTERN, $account_endpoint ) ) {
			throw new \InvalidArgumentException( 'account_endpoint must be a lowercase slug.' );
		}
	}

	/** Si el canje se aplica como cupón virtual en vez de fee negativo. */
	public function redeems_as_coupon(): bool {
		return 'coupon' === $this->redemption_mode;
	}

	/** Si el canje y los demás cupones se excluyen. */
	public function redemption_excludes_coupons(): bool {
		return 'exclusive' === $this->redemption_coupon_policy;
	}

	/**
	 * La etiqueta singular que ve el cliente. Mientras el comerciante no la cambie, el valor
	 * guardado es el default en inglés (`point`), y una tienda en español mostraba «Gana 100
	 * points» y «Aplicar points». El default se traduce al leerlo; lo que el comerciante escribió
	 * se respeta tal cual.
	 */
	public function singular_label(): string {
		return self::localized_label( $this->points_label_singular, self::DEFAULT_LABEL_SINGULAR );
	}

	/** La etiqueta plural que ve el cliente: {@see self::singular_label()}. */
	public function plural_label(): string {
		return self::localized_label( $this->points_label_plural, self::DEFAULT_LABEL_PLURAL );
	}

	/**
	 * Traduce sólo el default intacto, y sólo desde `init`: antes, WordPress avisa que la
	 * traducción se cargó demasiado temprano (6.7+) y devolvería el inglés de todos modos.
	 */
	private static function localized_label( string $value, string $default_label ): string {
		if ( $value !== $default_label || ! function_exists( '__' ) || ! function_exists( 'did_action' ) ) {
			return $value;
		}
		if ( ! did_action( 'init' ) && ! doing_action( 'init' ) ) {
			return $value;
		}
		// Literales para que el extractor de cadenas las vea: son las del .pot.
		$translated = self::DEFAULT_LABEL_SINGULAR === $default_label
			? __( 'point', 'australcode-points-rewards' )
			: __( 'points', 'australcode-points-rewards' );
		return '' !== $translated ? $translated : $value;
	}

	/**
	 * El esquema de color EFECTIVO del storefront (D6, ADR-018): `auto` hereda del tema; `light` y
	 * `dark` fuerzan la superficie de las tarjetas.
	 *
	 * Compatibilidad: hasta 1.3.x había un interruptor `dark_mode_default`. Guardado en `true` y sin
	 * un esquema elegido, se lee como `dark` —el comerciante que lo encendió sigue viéndolo oscuro—.
	 * El panel nuevo guarda el esquema y apaga la clave vieja, así que después del primer guardado
	 * manda el esquema.
	 */
	public function scheme(): string {
		return ( 'auto' === $this->color_scheme && $this->dark_mode_default ) ? 'dark' : $this->color_scheme;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public static function from_array( array $data ): self {
		return new self(
			earning_enabled: (bool) ( $data['earning_enabled'] ?? true ),
			redemption_enabled: (bool) ( $data['redemption_enabled'] ?? true ),
			points_per_currency_unit: max( 0.0, (float) ( $data['points_per_currency_unit'] ?? 1.0 ) ),
			redemption_rate: max( 1, (int) ( $data['redemption_rate'] ?? 100 ) ),
			points_label_singular: (string) ( $data['points_label_singular'] ?? 'point' ),
			points_label_plural: (string) ( $data['points_label_plural'] ?? 'points' ),
			dark_mode_default: (bool) ( $data['dark_mode_default'] ?? false ),
			accent_color: self::sanitize_hex( (string) ( $data['accent_color'] ?? '#0e7a5f' ) ),
			earning_trigger_statuses: self::sanitize_trigger_statuses(
				$data['earning_trigger_statuses'] ?? ( isset( $data['earning_trigger_status'] ) ? array( $data['earning_trigger_status'] ) : null )
			),
			earning_include_tax: (bool) ( $data['earning_include_tax'] ?? false ),
			min_points_to_redeem: max( 0, (int) ( $data['min_points_to_redeem'] ?? 0 ) ),
			max_redemption_percent: min( 100, max( 1, (int) ( $data['max_redemption_percent'] ?? 100 ) ) ),
			signup_points: max( 0, (int) ( $data['signup_points'] ?? 0 ) ),
			daily_login_points: max( 0, (int) ( $data['daily_login_points'] ?? 0 ) ),
			daily_login_streak_bonus: max( 0, (int) ( $data['daily_login_streak_bonus'] ?? 0 ) ),
			first_order_points: max( 0, (int) ( $data['first_order_points'] ?? 0 ) ),
			review_points: max( 0, (int) ( $data['review_points'] ?? 0 ) ),
			points_expiration_months: max( 0, (int) ( $data['points_expiration_months'] ?? 0 ) ),
			birthday_points: max( 0, (int) ( $data['birthday_points'] ?? 0 ) ),
			referrer_points: max( 0, (int) ( $data['referrer_points'] ?? 0 ) ),
			referee_points: max( 0, (int) ( $data['referee_points'] ?? 0 ) ),
			show_floating_widget: (bool) ( $data['show_floating_widget'] ?? false ),
			review_require_verified: (bool) ( $data['review_require_verified'] ?? false ),
			role_earning_multipliers: self::sanitize_role_map( $data['role_earning_multipliers'] ?? array() ),
			delete_data_on_uninstall: (bool) ( $data['delete_data_on_uninstall'] ?? false ),
			show_product_message: (bool) ( $data['show_product_message'] ?? true ),
			show_cart_notice: (bool) ( $data['show_cart_notice'] ?? true ),
			show_account_tab: (bool) ( $data['show_account_tab'] ?? true ),
			show_order_email: (bool) ( $data['show_order_email'] ?? true ),
			floating_widget_position: self::sanitize_widget_position( (string) ( $data['floating_widget_position'] ?? 'bottom-right' ) ),
			show_points_value: (bool) ( $data['show_points_value'] ?? true ),
			msg_product: (string) ( $data['msg_product'] ?? '' ),
			msg_cart: (string) ( $data['msg_cart'] ?? '' ),
			msg_redeem: (string) ( $data['msg_redeem'] ?? '' ),
			msg_email: (string) ( $data['msg_email'] ?? '' ),
			product_message_position: self::sanitize_position( (string) ( $data['product_message_position'] ?? 'summary' ) ),
			earning_rounding: self::sanitize_rounding( (string) ( $data['earning_rounding'] ?? 'floor' ) ),
			earning_exclude_sale: (bool) ( $data['earning_exclude_sale'] ?? false ),
			earning_base: self::sanitize_base( (string) ( $data['earning_base'] ?? 'after_discounts' ) ),
			earning_exclude_redeemed: (bool) ( $data['earning_exclude_redeemed'] ?? true ),
			earning_link_guest_orders: (bool) ( $data['earning_link_guest_orders'] ?? false ),
			profile_points: max( 0, (int) ( $data['profile_points'] ?? 0 ) ),
			orders_milestone_count: max( 0, (int) ( $data['orders_milestone_count'] ?? 0 ) ),
			orders_milestone_points: max( 0, (int) ( $data['orders_milestone_points'] ?? 0 ) ),
			cart_threshold_amount: max( 0.0, (float) ( $data['cart_threshold_amount'] ?? 0 ) ),
			cart_threshold_points: max( 0, (int) ( $data['cart_threshold_points'] ?? 0 ) ),
			lifetime_spend_amount: max( 0.0, (float) ( $data['lifetime_spend_amount'] ?? 0 ) ),
			lifetime_spend_points: max( 0, (int) ( $data['lifetime_spend_points'] ?? 0 ) ),
			expiry_reminder_days: max( 0, (int) ( $data['expiry_reminder_days'] ?? 0 ) ),
			notify_points_updated: (bool) ( $data['notify_points_updated'] ?? false ),
			color_scheme: self::sanitize_enum( $data['color_scheme'] ?? 'auto', self::SCHEMES, 'auto' ),
			appearance_accent: self::accent_source( $data ),
			appearance_density: self::sanitize_enum( $data['appearance_density'] ?? 'normal', self::DENSITIES, 'normal' ),
			appearance_radius: self::sanitize_enum( $data['appearance_radius'] ?? 'soft', self::RADII, 'soft' ),
			text_overrides: self::sanitize_text_overrides( $data['text_overrides'] ?? array() ),
			redemption_mode: self::sanitize_enum( $data['redemption_mode'] ?? 'fee', self::REDEMPTION_MODES, 'fee' ),
			redemption_coupon_policy: self::sanitize_enum( $data['redemption_coupon_policy'] ?? 'combine', self::COUPON_POLICIES, 'combine' ),
			redemption_exclude_sale: (bool) ( $data['redemption_exclude_sale'] ?? false ),
			redemption_cap_include_tax: (bool) ( $data['redemption_cap_include_tax'] ?? false ),
			earning_roles: self::sanitize_roles( $data['earning_roles'] ?? array() ),
			redemption_roles: self::sanitize_roles( $data['redemption_roles'] ?? array() ),
			account_endpoint: self::sanitize_endpoint( $data['account_endpoint'] ?? self::DEFAULT_ACCOUNT_ENDPOINT ),
			cart_redeem_position: self::sanitize_enum( $data['cart_redeem_position'] ?? 'proceed', self::CART_POSITIONS, 'proceed' ),
			checkout_redeem_position: self::sanitize_enum( $data['checkout_redeem_position'] ?? 'before_form', self::CHECKOUT_POSITIONS, 'before_form' ),
			earning_guest_email_match: (bool) ( $data['earning_guest_email_match'] ?? false ),
			account_tab_label: trim( (string) ( $data['account_tab_label'] ?? '' ) ),
		);
	}

	/**
	 * De dónde sale el acento. `theme` se elige explícitamente; entre `plugin` y `custom` decide el
	 * propio `accent_color`: un acento distinto del del plugin ES una elección del comerciante
	 * (guardada en 1.3.x o escrita por una integración), y se respeta. El panel, al elegir «el del
	 * plugin», vuelve el acento al default (SettingsPage::merge_settings()).
	 *
	 * @param array<string,mixed> $data
	 */
	private static function accent_source( array $data ): string {
		$source = self::sanitize_enum( $data['appearance_accent'] ?? 'plugin', self::ACCENTS, 'plugin' );
		if ( 'theme' === $source ) {
			return 'theme';
		}
		$accent = strtolower( (string) ( $data['accent_color'] ?? self::DEFAULT_ACCENT ) );
		return ( 1 === preg_match( '/^#[0-9a-f]{6}$/', $accent ) && self::DEFAULT_ACCENT !== $accent ) ? 'custom' : 'plugin';
	}

	/**
	 * @param mixed    $value
	 * @param string[] $allowed
	 */
	private static function sanitize_enum( mixed $value, array $allowed, string $fallback ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	/**
	 * Sólo pares clave → texto, con claves de la forma de `acrwd_text` y a lo más 8 (el tope del
	 * canon §6). El escape por clave NO se decide acá: lo decide el registro (`TextRegistry`), que
	 * sabe cuál admite HTML, al guardar y al emitir.
	 *
	 * @param mixed $value
	 * @return array<string,string>
	 */
	private static function sanitize_text_overrides( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $key => $text ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z][a-z_]{1,39}$/', $key ) && is_string( $text ) && '' !== trim( $text ) ) {
				$out[ $key ] = $text;
			}
			if ( count( $out ) >= 8 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'earning_enabled'            => $this->earning_enabled,
			'redemption_enabled'         => $this->redemption_enabled,
			'points_per_currency_unit'   => $this->points_per_currency_unit,
			'redemption_rate'            => $this->redemption_rate,
			'points_label_singular'      => $this->points_label_singular,
			'points_label_plural'        => $this->points_label_plural,
			'dark_mode_default'          => $this->dark_mode_default,
			'accent_color'               => $this->accent_color,
			'earning_trigger_statuses'   => $this->earning_trigger_statuses,
			'earning_include_tax'        => $this->earning_include_tax,
			'min_points_to_redeem'       => $this->min_points_to_redeem,
			'max_redemption_percent'     => $this->max_redemption_percent,
			'signup_points'              => $this->signup_points,
			'daily_login_points'         => $this->daily_login_points,
			'daily_login_streak_bonus'   => $this->daily_login_streak_bonus,
			'first_order_points'         => $this->first_order_points,
			'review_points'              => $this->review_points,
			'points_expiration_months'   => $this->points_expiration_months,
			'birthday_points'            => $this->birthday_points,
			'referrer_points'            => $this->referrer_points,
			'referee_points'             => $this->referee_points,
			'show_floating_widget'       => $this->show_floating_widget,
			'review_require_verified'    => $this->review_require_verified,
			'role_earning_multipliers'   => $this->role_earning_multipliers,
			'delete_data_on_uninstall'   => $this->delete_data_on_uninstall,
			'show_product_message'       => $this->show_product_message,
			'show_cart_notice'           => $this->show_cart_notice,
			'show_account_tab'           => $this->show_account_tab,
			'show_order_email'           => $this->show_order_email,
			'floating_widget_position'   => $this->floating_widget_position,
			'show_points_value'          => $this->show_points_value,
			'msg_product'                => $this->msg_product,
			'msg_cart'                   => $this->msg_cart,
			'msg_redeem'                 => $this->msg_redeem,
			'msg_email'                  => $this->msg_email,
			'product_message_position'   => $this->product_message_position,
			'earning_rounding'           => $this->earning_rounding,
			'earning_exclude_sale'       => $this->earning_exclude_sale,
			'earning_base'               => $this->earning_base,
			'earning_exclude_redeemed'   => $this->earning_exclude_redeemed,
			'earning_link_guest_orders'  => $this->earning_link_guest_orders,
			'profile_points'             => $this->profile_points,
			'orders_milestone_count'     => $this->orders_milestone_count,
			'orders_milestone_points'    => $this->orders_milestone_points,
			'cart_threshold_amount'      => $this->cart_threshold_amount,
			'cart_threshold_points'      => $this->cart_threshold_points,
			'lifetime_spend_amount'      => $this->lifetime_spend_amount,
			'lifetime_spend_points'      => $this->lifetime_spend_points,
			'expiry_reminder_days'       => $this->expiry_reminder_days,
			'notify_points_updated'      => $this->notify_points_updated,
			'color_scheme'               => $this->color_scheme,
			'appearance_accent'          => $this->appearance_accent,
			'appearance_density'         => $this->appearance_density,
			'appearance_radius'          => $this->appearance_radius,
			'text_overrides'             => $this->text_overrides,
			'redemption_mode'            => $this->redemption_mode,
			'redemption_coupon_policy'   => $this->redemption_coupon_policy,
			'redemption_exclude_sale'    => $this->redemption_exclude_sale,
			'redemption_cap_include_tax' => $this->redemption_cap_include_tax,
			'earning_roles'              => $this->earning_roles,
			'redemption_roles'           => $this->redemption_roles,
			'account_endpoint'           => $this->account_endpoint,
			'cart_redeem_position'       => $this->cart_redeem_position,
			'checkout_redeem_position'   => $this->checkout_redeem_position,
			'earning_guest_email_match'  => $this->earning_guest_email_match,
			'account_tab_label'          => $this->account_tab_label,
		);
	}

	/**
	 * Whether an order reaching $status should award purchase points. Centralises
	 * the multi-status trigger check shared by the order earning and bonus hooks.
	 */
	public function triggers_on( string $status ): bool {
		return in_array( $status, $this->earning_trigger_statuses, true );
	}

	/**
	 * Tolerant sanitizer for the role→multiplier map: keeps only string role
	 * slugs with a positive multiplier (a value of 0 or below is dropped, so the
	 * resolver falls back to the default 1.0 for that role).
	 *
	 * @param mixed $value
	 * @return array<string,float>
	 */
	private static function sanitize_role_map( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$map = array();
		foreach ( $value as $role => $multiplier ) {
			$slug   = sanitize_key( (string) $role );
			$factor = (float) $multiplier;
			if ( '' !== $slug && $factor > 0 ) {
				$map[ $slug ] = $factor;
			}
		}

		return $map;
	}

	/**
	 * Lista de slugs de rol, sin repetidos. Vacía significa «todos los roles».
	 *
	 * @param mixed $value
	 * @return array<int,string>
	 */
	private static function sanitize_roles( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$roles = array();
		foreach ( $value as $role ) {
			$slug = is_string( $role ) ? (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $role ) ) : '';
			if ( '' !== $slug && ! in_array( $slug, $roles, true ) ) {
				$roles[] = $slug;
			}
		}
		return $roles;
	}

	/**
	 * El slug del endpoint de Mi cuenta: minúsculas, dígitos y guiones. Uno inválido vuelve al del
	 * plugin en vez de romper la pestaña.
	 *
	 * @param mixed $value
	 */
	private static function sanitize_endpoint( mixed $value ): string {
		$slug = is_string( $value ) ? trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $value ) ), '-' ) : '';
		return 1 === preg_match( self::ENDPOINT_PATTERN, $slug ) ? $slug : self::DEFAULT_ACCOUNT_ENDPOINT;
	}

	private static function sanitize_hex( string $value ): string {
		return 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', $value ) ? $value : self::DEFAULT_ACCENT;
	}

	/**
	 * Tolerant sanitizer for the multi-status earning trigger. Accepts a string
	 * (legacy single status), an array, or null; keeps only known statuses, dedupes,
	 * and never returns empty (falls back to "completed" so earning is never silently
	 * disabled by an unknown stored value).
	 *
	 * @param mixed $value
	 * @return array<int,string>
	 */
	private static function sanitize_trigger_statuses( mixed $value ): array {
		if ( is_string( $value ) ) {
			$value = array( $value );
		}
		if ( ! is_array( $value ) ) {
			return array( 'completed' );
		}

		$statuses = array();
		foreach ( $value as $status ) {
			$status = (string) $status;
			if ( in_array( $status, array( 'processing', 'completed' ), true ) && ! in_array( $status, $statuses, true ) ) {
				$statuses[] = $status;
			}
		}

		return array() === $statuses ? array( 'completed' ) : $statuses;
	}

	/**
	 * The earning rate as a whole-number ratio the shopper (and the merchant) can
	 * read: 0.03 points per unit becomes "100 → 3", not a decimal to decode.
	 *
	 * It lives on the VO because two surfaces phrase the same rate — the Settings
	 * form and the storefront empty state — and a second copy of this arithmetic
	 * is a promise that can drift away from what the store actually pays out.
	 *
	 * @return array{per:int,points:float}
	 */
	public static function ratio_for_rate( float $rate ): array {
		if ( $rate <= 0 ) {
			return array(
				'per'    => 1,
				'points' => 0.0,
			);
		}
		foreach ( array( 1, 10, 100, 1000, 10000 ) as $per ) {
			$points = $rate * $per;
			if ( abs( $points - round( $points ) ) < 0.000001 ) {
				return array(
					'per'    => $per,
					'points' => round( $points ),
				);
			}
		}
		return array(
			'per'    => 1,
			'points' => $rate,
		);
	}

	/**
	 * This settings object's own earning rate as a ratio.
	 *
	 * @return array{per:int,points:float}
	 */
	public function earning_ratio(): array {
		return self::ratio_for_rate( $this->points_per_currency_unit );
	}

	private static function sanitize_rounding( string $value ): string {
		return in_array( $value, array( 'floor', 'round', 'ceil' ), true ) ? $value : 'floor';
	}

	private static function sanitize_base( string $value ): string {
		return in_array( $value, array( 'after_discounts', 'before_discounts' ), true ) ? $value : 'after_discounts';
	}

	private static function sanitize_widget_position( string $value ): string {
		return in_array( $value, array( 'bottom-right', 'bottom-left' ), true ) ? $value : 'bottom-right';
	}

	private static function sanitize_position( string $value ): string {
		return in_array( $value, array( 'summary', 'before_cart', 'after_cart', 'after_meta' ), true ) ? $value : 'summary';
	}
}

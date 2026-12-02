<?php

declare(strict_types=1);

namespace Australcode\Rewards\Admin;

use Australcode\Rewards\Domain\Settings\Settings;
use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Frontend\Appearance;
use Australcode\Rewards\Frontend\TemplateLoader;
use Australcode\Rewards\Frontend\TextRegistry;
use Australcode\Rewards\Infrastructure\Settings\OptionsSettingsRepository;
use Australcode\Rewards\Service\Licensing\LicenseGate;

defined( 'ABSPATH' ) || exit;

/**
 * Server-rendered settings form (hybrid-UI decision: PHP for config surfaces).
 *
 * The Pro-only settings rows render only in the premium build (ProEarningSettings is a
 * premium-only file), disabled with an upsell note when the license is not active. Saving NEVER
 * wipes a configured Pro value: merge_settings() starts from the raw stored option and writes a
 * Pro key only when it came in the request — la AUSENCIA de la clave en `$_POST` preserva lo
 * guardado (wp-auditor/A-26, DS-12, trampa de release.md). A disabled row is not submitted and a
 * stripped row does not exist, so both keep the stored value; re-activating a license restores the
 * admin's Pro settings without reconfiguring. El guard vive acá, del lado core de la frontera: uno
 * dentro de un archivo `@fs_premium_only` se strippearía junto con las claves que debía salvar.
 *
 * Save goes through admin-post (nonce + capability), then Settings::from_array()
 * does the final clamping/validation as a second line of defense.
 */
final class SettingsPage {

	use RendersPageHeader;
	use RendersNotice;

	public const ACTION = 'acrwd_save_settings';
	public const NONCE  = 'acrwd_settings';

	private const CAPABILITY = 'manage_woocommerce';
	private const PAGE_SLUG  = 'acrwd-settings';

	/** Sample amounts used by the live earning/redemption preview (A-103). */
	private const CALC_SAMPLE_POINTS = 1000;

	/** Pro-gated settings (forced to 0 in Free by the FeatureMap). */
	private const PRO_FIELDS = array(
		'signup_points',
		'daily_login_points',
		'daily_login_streak_bonus',
		'first_order_points',
		'review_points',
		'points_expiration_months',
		'birthday_points',
		'referrer_points',
		'referee_points',
		'profile_points',
		'orders_milestone_count',
		'orders_milestone_points',
		'cart_threshold_points',
		'lifetime_spend_points',
		'expiry_reminder_days',
	);

	/**
	 * Pro float settings (currency thresholds). Merged like PRO_FIELDS but kept as floats.
	 */
	private const PRO_FLOAT_FIELDS = array(
		'cart_threshold_amount',
		'lifetime_spend_amount',
	);

	/**
	 * Pro checkboxes. «No marcado» también es ausencia en `$_POST`, así que la fila Pro habilitada
	 * emite un campo compañero oculto con 0 antes del checkbox (ProEarningSettings): presente = se
	 * escribe lo que dice; ausente (fila deshabilitada o strippeada) = se preserva.
	 */
	private const PRO_BOOL_FIELDS = array(
		'notify_points_updated',
		'review_require_verified',
	);

	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly LicenseGate $gate,
	) {
	}

	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_save' ) );
	}

	public function handle_save(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Australcode Rewards settings.', 'australcode-points-rewards' ) );
		}
		check_admin_referer( self::NONCE );

		// Nonce + capability verified above. The payload is sanitized as text up
		// front; merge_settings() casts each field to its real type and
		// Settings::from_array() performs the final validation.
		$input = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );

		// Message templates may carry basic HTML + line breaks, which the blanket
		// sanitize_text_field above strips — re-read them raw and apply post-grade
		// kses instead (nonce already verified by check_admin_referer above).
		foreach ( array( 'msg_product', 'msg_cart', 'msg_redeem', 'msg_email' ) as $msg_key ) {
			if ( isset( $_POST[ $msg_key ] ) ) {
				$input[ $msg_key ] = wp_kses_post( wp_unslash( $_POST[ $msg_key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_kses_post sanitizes.
			}
		}
		// El wording de «Apariencia» (§6): el escape lo decide la CLAVE (TextRegistry), no el form.
		if ( isset( $_POST['acrwd_text'] ) && is_array( $_POST['acrwd_text'] ) ) {
			$input['acrwd_text'] = array();
			foreach ( wp_unslash( $_POST['acrwd_text'] ) as $text_key => $text ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- TextRegistry::sanitize() por clave, abajo.
				$text_key = sanitize_key( (string) $text_key );
				if ( in_array( $text_key, TextRegistry::keys(), true ) && is_string( $text ) ) {
					$input['acrwd_text'][ $text_key ] = TextRegistry::sanitize( $text_key, $text );
				}
			}
		}

		$raw = get_option( OptionsSettingsRepository::OPTION_NAME, array() );
		$raw = is_array( $raw ) ? $raw : array();

		$merged = $this->merge_settings( $raw, $input );
		$this->settings->save( Settings::from_array( $merged ) );

		$tab = isset( $_POST['acrwd_tab'] ) ? sanitize_key( wp_unslash( $_POST['acrwd_tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- el nonce ya se verificó arriba, en handle_save().

		wp_safe_redirect( self::redirect_url( $tab ) );
		exit;
	}

	/**
	 * A dónde vuelve el formulario después de guardar.
	 *
	 * 🔴 QUÉ DEFECTO CIERRA. El redirect era siempre a la página pelada, así que guardar
	 * desde cualquier pestaña devolvía a la primera. Quien editaba las cuatro plantillas
	 * de «Messages» aparecía en «Earning», arriba de 25 filas que no estaba mirando, sin
	 * saber si lo suyo se guardó —el aviso es genérico— y teniendo que volver a buscar su
	 * pestaña. En cada edición.
	 *
	 * La pieza que faltaba no era el deep link: `#acrwd-tab-<id>` ya funcionaba y el JS de
	 * tabs ya lo honra al cargar. Faltaba que el servidor supiera de qué pestaña venía,
	 * porque un fragmento de URL NUNCA viaja en una petición HTTP — de ahí el campo oculto
	 * que el propio JS mantiene al conmutar.
	 *
	 * Un id que no existe no necesita validarse contra la lista: `settings-tabs.js` ya cae
	 * al primer tab cuando no lo encuentra. Lo que sí importa es que no llegue crudo a una
	 * cabecera `Location`, y por eso se sanea ACÁ y no sólo en el llamador: este método
	 * construye la cabecera, así que la garantía vive donde está el riesgo y no depende de
	 * que todos los llamadores futuros se acuerden.
	 */
	private static function redirect_url( string $tab ): string {
		$url = add_query_arg(
			'acrwd_updated',
			'1',
			admin_url( 'admin.php?page=' . self::PAGE_SLUG )
		);

		$tab = sanitize_key( $tab );

		return '' === $tab ? $url : $url . '#acrwd-tab-' . $tab;
	}

	/**
	 * Pure merge: the persisted result starts from the raw stored values, then every non-Pro
	 * field is overwritten from the request (checkboxes resolved by presence). Pro fields are
	 * overwritten ONLY when their key came in the request; otherwise they keep the stored value,
	 * so neither a free build, nor a disabled row, nor a downgrade ever erases a paid configuration.
	 *
	 * @param array<string,mixed> $stored Raw stored option (NOT FeatureMap-overlaid).
	 * @param array<string,mixed> $input  Sanitized request payload.
	 * @return array<string,mixed>
	 */
	public function merge_settings( array $stored, array $input ): array {
		$result = $stored;

		$result['earning_enabled']     = ! empty( $input['earning_enabled'] );
		$result['redemption_enabled']  = ! empty( $input['redemption_enabled'] );
		$result['earning_include_tax'] = ! empty( $input['earning_include_tax'] );
		// D6 (ADR-018): el interruptor se fue; el esquema lo reemplaza y la clave vieja se apaga
		// para que no vuelva a leerse como «oscuro» (Settings::scheme()).
		$result['dark_mode_default']        = false;
		$result['show_floating_widget']     = ! empty( $input['show_floating_widget'] );
		$result['delete_data_on_uninstall'] = ! empty( $input['delete_data_on_uninstall'] );
		$result['show_product_message']     = ! empty( $input['show_product_message'] );
		$result['show_cart_notice']         = ! empty( $input['show_cart_notice'] );
		$result['show_account_tab']         = ! empty( $input['show_account_tab'] );
		$result['show_order_email']         = ! empty( $input['show_order_email'] );
		$result['show_points_value']        = ! empty( $input['show_points_value'] );

		$result['floating_widget_position'] = sanitize_text_field( (string) ( $input['floating_widget_position'] ?? 'bottom-right' ) );
		$result['product_message_position'] = sanitize_text_field( (string) ( $input['product_message_position'] ?? 'summary' ) );

		$result['msg_product'] = (string) ( $input['msg_product'] ?? '' );
		$result['msg_cart']    = (string) ( $input['msg_cart'] ?? '' );
		$result['msg_redeem']  = (string) ( $input['msg_redeem'] ?? '' );
		$result['msg_email']   = (string) ( $input['msg_email'] ?? '' );

		// Earning rate as a 2-field ratio ("for every <per>, give <points>"): the
		// merchant never types a decimal to decode (0.03). We store the canonical
		// float points_per_currency_unit = points / per (guard per >= 1).
		$earn_per                           = max( 1, (int) ( $input['acrwd_earn_per'] ?? 1 ) );
		$earn_points                        = max( 0.0, (float) ( $input['acrwd_earn_points'] ?? 0 ) );
		$result['points_per_currency_unit'] = $earn_points / $earn_per;
		$result['redemption_rate']          = (int) ( $input['redemption_rate'] ?? 0 );
		$result['min_points_to_redeem']     = (int) ( $input['min_points_to_redeem'] ?? 0 );
		$result['max_redemption_percent']   = (int) ( $input['max_redemption_percent'] ?? 0 );

		$result['earning_trigger_statuses']  = $this->collect_trigger_statuses( $input );
		$result['earning_rounding']          = sanitize_text_field( (string) ( $input['earning_rounding'] ?? 'floor' ) );
		$result['earning_base']              = sanitize_text_field( (string) ( $input['earning_base'] ?? 'after_discounts' ) );
		$result['earning_exclude_sale']      = ! empty( $input['earning_exclude_sale'] );
		$result['earning_exclude_redeemed']  = ! empty( $input['earning_exclude_redeemed'] );
		$result['earning_link_guest_orders'] = ! empty( $input['earning_link_guest_orders'] );
		$result['earning_guest_email_match'] = ! empty( $input['earning_guest_email_match'] );

		$result['redemption_mode']            = self::one_of( $input['redemption_mode'] ?? 'fee', Settings::REDEMPTION_MODES, 'fee' );
		$result['redemption_coupon_policy']   = self::one_of( $input['redemption_coupon_policy'] ?? 'combine', Settings::COUPON_POLICIES, 'combine' );
		$result['redemption_exclude_sale']    = ! empty( $input['redemption_exclude_sale'] );
		$result['redemption_cap_include_tax'] = ! empty( $input['redemption_cap_include_tax'] );
		$result['earning_roles']              = self::collect_roles( $input, 'earning_roles' );
		$result['redemption_roles']           = self::collect_roles( $input, 'redemption_roles' );
		$result['cart_redeem_position']       = self::one_of( $input['cart_redeem_position'] ?? 'proceed', Settings::CART_POSITIONS, 'proceed' );
		$result['checkout_redeem_position']   = self::one_of( $input['checkout_redeem_position'] ?? 'before_form', Settings::CHECKOUT_POSITIONS, 'before_form' );
		if ( isset( $input['account_tab_label'] ) ) {
			$result['account_tab_label'] = sanitize_text_field( (string) $input['account_tab_label'] );
		}
		if ( isset( $input['account_endpoint'] ) ) {
			$endpoint                   = sanitize_title( (string) $input['account_endpoint'] );
			$result['account_endpoint'] = '' !== $endpoint ? $endpoint : Settings::DEFAULT_ACCOUNT_ENDPOINT;
		}

		// Hex whitelist at the save site, not just text sanitisation: the accent is
		// the only setting that gets concatenated into a stylesheet
		// (FrontendAssets::enqueue), and sanitize_text_field lets `;` and `}`
		// through. sanitize_hex_color() returns null for a malformed value and ''
		// for an empty one; Settings::from_array() resolves both to the default
		// accent (null via its `??`, '' via Settings::sanitize_hex()), which is the
		// same value the old code reached. No behaviour change, explicit intent.
		$result['accent_color'] = sanitize_hex_color( (string) ( $input['accent_color'] ?? '' ) );

		// «Apariencia» (D6/D7): listas cerradas; Settings::from_array() las vuelve a validar.
		$result['color_scheme']      = self::one_of( $input['color_scheme'] ?? 'auto', Settings::SCHEMES, 'auto' );
		$result['appearance_accent'] = self::one_of( $input['appearance_accent'] ?? 'plugin', Settings::ACCENTS, 'plugin' );
		if ( isset( $input['appearance_accent'] ) && 'plugin' === $result['appearance_accent'] ) {
			// «El del plugin» es EL default: un acento propio que quedara guardado se leería como
			// elección (Settings::from_array()).
			$result['accent_color'] = Settings::DEFAULT_ACCENT;
		}
		$result['appearance_density'] = self::one_of( $input['appearance_density'] ?? 'normal', Settings::DENSITIES, 'normal' );
		$result['appearance_radius']  = self::one_of( $input['appearance_radius'] ?? 'soft', Settings::RADII, 'soft' );
		if ( isset( $input['acrwd_text'] ) && is_array( $input['acrwd_text'] ) ) {
			$texts = array();
			foreach ( $input['acrwd_text'] as $text_key => $text ) {
				if ( is_string( $text ) && '' !== trim( $text ) && 'text_overrides' === TextRegistry::field( (string) $text_key ) ) {
					$texts[ (string) $text_key ] = $text;
				}
			}
			$result['text_overrides'] = $texts;
		}

		$singular = sanitize_text_field( (string) ( $input['points_label_singular'] ?? '' ) );
		$plural   = sanitize_text_field( (string) ( $input['points_label_plural'] ?? '' ) );

		$result['points_label_singular'] = '' !== $singular ? $singular : 'point';
		$result['points_label_plural']   = '' !== $plural ? $plural : 'points';

		$result['role_earning_multipliers'] = $this->collect_role_multipliers( $input );

		// Las claves Pro, por PRESENCIA (ver el docblock de la clase): nada de licencia acá.
		foreach ( self::PRO_FIELDS as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$result[ $field ] = max( 0, (int) $input[ $field ] );
			}
		}
		foreach ( self::PRO_FLOAT_FIELDS as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$result[ $field ] = max( 0.0, (float) $input[ $field ] );
			}
		}
		foreach ( self::PRO_BOOL_FIELDS as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$result[ $field ] = ! empty( $input[ $field ] );
			}
		}

		return $result;
	}

	/**
	 * The order statuses that award purchase points, from the checkbox group. The
	 * Settings VO re-sanitises and guarantees at least one status, so an all-unchecked
	 * submit falls back to "completed" rather than silently disabling earning.
	 *
	 * @param array<string,mixed> $input Sanitized request payload.
	 * @return array<int,string>
	 */
	private function collect_trigger_statuses( array $input ): array {
		$raw = ( isset( $input['earning_trigger_statuses'] ) && is_array( $input['earning_trigger_statuses'] ) )
			? $input['earning_trigger_statuses']
			: array();

		$statuses = array();
		foreach ( $raw as $status ) {
			$statuses[] = sanitize_text_field( (string) $status );
		}

		return $statuses;
	}

	/**
	 * Parses the role→multiplier inputs (FREE). Keeps only role slugs with a
	 * positive multiplier; the rest fall back to the default 1.0 at resolve time.
	 *
	 * @param array<string,mixed> $input Sanitized request payload.
	 * @return array<string,float>
	 */
	private function collect_role_multipliers( array $input ): array {
		$raw = ( isset( $input['role_multiplier'] ) && is_array( $input['role_multiplier'] ) ) ? $input['role_multiplier'] : array();

		$map = array();
		foreach ( $raw as $slug => $value ) {
			$slug   = sanitize_key( (string) $slug );
			$factor = (float) $value;
			if ( '' !== $slug && $factor > 0 ) {
				$map[ $slug ] = $factor;
			}
		}

		return $map;
	}

	/**
	 * Los roles marcados de un grupo de casillas. Todos marcados o ninguno se guarda como lista
	 * vacía, que significa «todos los roles» (así un rol que se cree después también participa).
	 *
	 * @param array<string,mixed> $input Sanitized request payload.
	 * @return array<int,string>
	 */
	private static function collect_roles( array $input, string $field ): array {
		$raw   = ( isset( $input[ $field ] ) && is_array( $input[ $field ] ) ) ? $input[ $field ] : array();
		$roles = array();
		foreach ( $raw as $role ) {
			$slug = sanitize_key( (string) $role );
			if ( '' !== $slug && ! in_array( $slug, $roles, true ) ) {
				$roles[] = $slug;
			}
		}
		$all = function_exists( 'wp_roles' ) ? array_keys( wp_roles()->get_names() ) : array();
		return ( array() !== $all && array() === array_diff( $all, $roles ) ) ? array() : $roles;
	}

	/**
	 * Las casillas de roles: los roles del sitio, y vacío marcado como «todos».
	 *
	 * @param array<int,string> $selected Lo guardado (vacío = todos).
	 */
	private function roles_row( string $name, string $label, array $selected, string $help ): void {
		if ( ! function_exists( 'wp_roles' ) ) {
			return;
		}
		$names = array_map( 'translate_user_role', wp_roles()->get_names() );
		$this->checkboxes_row( $name, $label, array() === $selected ? array_keys( $names ) : $selected, $names, $help );
	}

	/**
	 * El valor si está en la lista, o el default.
	 *
	 * @param mixed    $value
	 * @param string[] $allowed
	 */
	private static function one_of( mixed $value, array $allowed, string $fallback ): string {
		$value = sanitize_text_field( is_string( $value ) ? $value : '' );
		return in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	/**
	 * Decomposes the stored earning rate into a clean "<points> per <per>" ratio for
	 * the 2-field input: the smallest power-of-ten base that makes points a whole
	 * number (0.03 → 3 per 100; 1.0 → 1 per 1). Pure + public for unit testing.
	 *
	 * @return array{per:int,points:float}
	 */
	public static function ratio_for_rate( float $rate ): array {
		// Delegates to the VO, which is where the arithmetic lives now that the
		// storefront empty state phrases the same rate. Kept as a seam so existing
		// callers and tests do not have to move.
		return Settings::ratio_for_rate( $rate );
	}

	public function render(): void {
		$settings = $this->settings->get();

		echo '<div class="wrap acds-root acrwd-page"><div class="acds-wrap">';
		$this->render_page_header(
			__( 'Settings', 'australcode-points-rewards' ),
			__( 'Configure how customers earn and redeem points, and how the program looks on your store.', 'australcode-points-rewards' ),
			$this->dashboard_back_action()
		);

		if ( isset( $_GET['acrwd_updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only confirmation flag, no state change.
			$this->render_notice( 'success', __( 'Settings saved.', 'australcode-points-rewards' ) );
		}
		$this->render_template_drift_notice();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		// La pestaña activa viaja como campo, no como fragmento: un `#hash` NUNCA llega al
		// servidor, así que sin esto el redirect de vuelta no puede saber de dónde se
		// guardó. Lo mantiene `settings-tabs.js` al conmutar; vacío significa «sin JS», y
		// el redirect se comporta como antes.
		echo '<input type="hidden" name="acrwd_tab" id="acrwd-active-tab" value="" />';
		wp_nonce_field( self::NONCE );

		// Tabs are show/hide (settings-tabs.js): every panel's fields stay in the DOM,
		// so a single Save submits the whole form. Without JS the panels just stack
		// (the .acrwd-tabs-js class that hides inactive panels is added by the script).
		$tabs = array(
			'earning'    => __( 'Earning', 'australcode-points-rewards' ),
			'redemption' => __( 'Redemption', 'australcode-points-rewards' ),
			'display'    => __( 'Display & Widgets', 'australcode-points-rewards' ),
			'appearance' => __( 'Appearance', 'australcode-points-rewards' ),
			'advanced'   => __( 'Advanced', 'australcode-points-rewards' ),
		);
		echo '<div class="acrwd-settings-tabs">';
		// Tab strip del Admin Kit (`.acds-tabs`). El markup anterior usaba `.nav-tab` de
		// WP core: era el último resto de chrome de core que sobrevivió al de-fork T-101,
		// y estaba arriba del todo en la pantalla más visitada del plugin.
		// El primitivo estiliza el tab activo por `[aria-selected="true"]`, así que
		// adoptarlo emite además el ARIA que este patrón siempre debió tener.
		echo '<nav class="acds-tabs acrwd-tab-nav" role="tablist">';
		$active = true;
		foreach ( $tabs as $id => $label ) {
			echo '<a class="acds-tabs__tab" role="tab" id="acrwd-tabbtn-' . esc_attr( $id ) . '"'
				. ' href="#acrwd-tab-' . esc_attr( $id ) . '"'
				. ' aria-controls="acrwd-tab-' . esc_attr( $id ) . '"'
				. ' aria-selected="' . ( $active ? 'true' : 'false' ) . '"'
				. ' data-acrwd-tab="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</a>';
			$active = false;
		}
		echo '</nav>';

		// El contrato ARIA de tabs es de DOS lados y sólo estaba escrito uno. La tira ya
		// emitía `role=tablist`, `role=tab`, `aria-selected` y `aria-controls`; los paneles
		// no declaraban `role=tabpanel` ni `aria-labelledby`, así que un lector de pantalla
		// llegaba a un contenedor anónimo y no podía decir a qué tab pertenece. Un contrato
		// a medias no es medio contrato: para la tecnología asistiva no es ninguno.
		$paneles = array(
			'earning'    => array( $this, 'render_earning_section' ),
			'redemption' => array( $this, 'render_redemption_section' ),
			'display'    => array( $this, 'render_display_section' ),
			'appearance' => array( $this, 'render_appearance_section' ),
			'advanced'   => array( $this, 'render_advanced_section' ),
		);
		$primero = true;
		foreach ( $paneles as $id => $render ) {
			echo '<div class="acrwd-tab-panel' . ( $primero ? ' is-active' : '' ) . '"'
				. ' id="acrwd-tab-' . esc_attr( $id ) . '"'
				. ' role="tabpanel"'
				. ' aria-labelledby="acrwd-tabbtn-' . esc_attr( $id ) . '"'
				. ' tabindex="0"'
				. ' data-acrwd-panel="' . esc_attr( $id ) . '">';
			call_user_func( $render, $settings );
			echo '</div>';
			$primero = false;
		}
		echo '</div>';

		// ⚠️ Las cifras de este bloque se midieron el 2026-08-30, ANTES de que
		// `wp-ui-auditor/A-11` sacara de «Earning» las tres filas de ciclo de vida de
		// los puntos hacia «Advanced». Bajaron todas; ninguna se volvió a medir, porque
		// hacerlo pide el entorno vivo y ninguna es la razón del componente — la razón
		// es el descarte silencioso, que no depende del alto. Se dejan fechadas en vez
		// de actualizadas a ojo: un número inventado sería peor que uno viejo y
		// declarado.
		// The Earning tab alone was 28 fields (~2,970 CSS px tall) and the form had no
		// dirty-state affordance and no beforeunload guard, so navigating away after
		// an edit discarded it in silence. `.acds-savebar` (Admin Kit, unused here
		// until now) is the kit's closing-action container; note it deliberately
		// does NOT float (family canon after three surfaces were measured
		// broken by sticky bars), so this closes the silent-discard hazard, not the
		// scroll distance to the button.
		// `--sticky` porque este formulario mide ~3.200px: al pie, el botón y el aviso de
		// «sin guardar» quedaban 2.473px por debajo del primer campo que se toca, así que
		// el aviso se mostraba correctamente fuera de la pantalla. La variante es sólo de
		// esta superficie: en Upgrade el mismo componente es una nota informativa.
		echo '<div class="acds-savebar acds-savebar--sticky">';
		echo '<span class="acds-savebar__hint" data-acrwd-dirty-hint hidden>'
			. esc_html__( 'You have unsaved changes.', 'australcode-points-rewards' ) . '</span>';
		echo '<div class="acds-savebar__actions">';
		echo '<button type="submit" name="acrwd_submit" id="acrwd-submit" class="acds-btn acds-btn--primary">'
			. esc_html__( 'Save changes', 'australcode-points-rewards' ) . '</button>';
		echo '</div>';
		echo '</div>';
		echo '</form>';
		// The dirty-state guard rides the handle AssetLoader already enqueued for this
		// screen. `wp_add_inline_script()` is the vehicle WP.org sanctions (wporg-compliance
		// §3) and it prints inline just like the hand-rolled tag did, so the delivery is
		// unchanged — no file for an edge cache to hold, and no raw <script> for the
		// reviewer to reject.
		//
		// The rationale the raw tag carried ("Kinsta edge-caches assets/admin/*.js") was
		// already satisfied twice over: `AssetLoader::file_version()` busts that cache by
		// `filemtime()`, and this API emits no cacheable file at all.
		wp_add_inline_script(
			AssetLoader::HANDLE_TABS,
			'(function(){'
			. 'var f=document.querySelector(".acrwd-page form");'
			. 'if(!f)return;var h=f.querySelector("[data-acrwd-dirty-hint]");var d=false;'
			. 'f.addEventListener("input",function(){if(d)return;d=true;if(h)h.hidden=false;});'
			. 'f.addEventListener("change",function(){if(d)return;d=true;if(h)h.hidden=false;});'
			. 'f.addEventListener("submit",function(){d=false;});'
			. 'window.addEventListener("beforeunload",function(e){if(d){e.preventDefault();e.returnValue="";}});'
			. '}());'
		);
		echo '</div></div>';
	}

	/**
	 * «Acumulación» en tres bloques (2026-12-02, punto 2 de Rey: que alguien sin experiencia
	 * entienda qué tiene que configurar). Medido antes: 31 filas seguidas en una sola tarjeta,
	 * ~3.000 px, con lo esencial (activar, tasa, cuándo se otorga) mezclado con casos borde
	 * (invitados, redondeo, impuestos, roles). Ahora: lo esencial arriba, los bonos Pro en su
	 * tarjeta y el resto plegado en «Más opciones». Ningún campo se fue: el POST es el mismo.
	 */
	private function render_earning_section( Settings $settings ): void {
		$this->open_card(
			__( 'Earning', 'australcode-points-rewards' ),
			__( 'How many points a purchase earns, and when they reach the customer.', 'australcode-points-rewards' )
		);

		$this->checkbox_row( 'earning_enabled', __( 'Enable earning', 'australcode-points-rewards' ), $settings->earning_enabled );
		$this->render_earn_rate_row( $settings );
		$this->render_earning_preview();
		$this->checkboxes_row(
			'earning_trigger_statuses',
			__( 'Award points when the order is', 'australcode-points-rewards' ),
			$settings->earning_trigger_statuses,
			array(
				'processing' => __( 'Processing (paid, not yet fulfilled)', 'australcode-points-rewards' ),
				'completed'  => __( 'Completed (fully paid and fulfilled)', 'australcode-points-rewards' ),
			),
			__( '<strong>Recommended: Completed only</strong> — points are awarded after the order is fully paid and fulfilled, avoiding clawbacks on cancellations. Tick Processing as well to also award as soon as payment clears (accepting the refund risk). At least one is required.', 'australcode-points-rewards' )
		);
		$this->close_card();

		// Pro earning bonuses. The renderer is @fs_premium_only, so these locked
		// settings are stripped from the free WP.org build (Guideline 5, Trialware)
		// instead of shipping disabled. class_exists keeps the free build from
		// referencing the missing class. La caducidad y los avisos SALIERON de acá:
		// se renderizan en «Advanced» (`render_lifecycle_rows`), porque caducar es
		// pérdida y no ganancia — `wp-ui-auditor/A-11`.
		if ( class_exists( ProEarningSettings::class ) ) {
			// Plegada mientras ningún bono esté encendido: son 13 filas en 0 que un comerciante nuevo
			// no necesita leer para empezar. Con uno configurado, abre sola.
			$this->open_more(
				__( 'Bonus points', 'australcode-points-rewards' ),
				__( 'Optional extra points for things other than buying. Leave a bonus at 0 to keep it off.', 'australcode-points-rewards' ),
				self::has_bonus( $settings )
			);
			// La URL va para que las 16 notas de upsell ofrezcan a dónde ir; el gate, para que la
			// fila Pro decida ELLA si se habilita: el check de licencia vive en ese archivo Pro, no
			// en éste (wp-auditor/A-26).
			( new ProEarningSettings( $this->gate->upgrade_url(), $this->gate ) )->render_rows( $settings );
			$this->close_more();
		}

		$this->open_more(
			__( 'More earning options', 'australcode-points-rewards' ),
			__( 'Rounding, coupons, sale items, guest orders, taxes and customer roles. The defaults suit most stores.', 'australcode-points-rewards' )
		);
		$this->select_row(
			'earning_rounding',
			__( 'Rounding of earned points', 'australcode-points-rewards' ),
			$settings->earning_rounding,
			array(
				'floor' => __( 'Round down (recommended)', 'australcode-points-rewards' ),
				'round' => __( 'Round to nearest', 'australcode-points-rewards' ),
				'ceil'  => __( 'Round up', 'australcode-points-rewards' ),
			),
			__( '<strong>Recommended: Round down</strong> — an order of $19 at 1 point per $10 gives 1 point, never more than the rate implies. Round up is the most generous to customers.', 'australcode-points-rewards' )
		);
		$this->select_row(
			'earning_base',
			__( 'Earn points on', 'australcode-points-rewards' ),
			$settings->earning_base,
			array(
				'after_discounts'  => __( 'Price after coupons (recommended)', 'australcode-points-rewards' ),
				'before_discounts' => __( 'Full price before coupons', 'australcode-points-rewards' ),
			),
			__( '<strong>Recommended: after coupons</strong> — customers earn on what they actually pay. Choose full price to keep rewarding the original amount even when a coupon is applied.', 'australcode-points-rewards' )
		);
		$this->checkbox_row(
			'earning_exclude_sale',
			__( 'Do not earn points on items already on sale', 'australcode-points-rewards' ),
			$settings->earning_exclude_sale,
			__( 'When on, products with an active sale price are skipped when calculating points. Off by default — on-sale items still earn.', 'australcode-points-rewards' )
		);
		$this->checkbox_row(
			'earning_exclude_redeemed',
			__( 'Do not earn points on amounts paid with points', 'australcode-points-rewards' ),
			$settings->earning_exclude_redeemed,
			__( 'Recommended on — stops customers earning new points on the part of an order they paid for by redeeming points ("points on points"). The redeemed amount is removed from the earning base.', 'australcode-points-rewards' )
		);
		$this->checkbox_row(
			'earning_guest_email_match',
			__( 'Award guest orders placed with a customer\'s email', 'australcode-points-rewards' ),
			$settings->earning_guest_email_match,
			__( 'When a guest checks out with the email of an existing account, the points go to that account. Safe to turn on: the points always go to the account owner, never to whoever placed the order.', 'australcode-points-rewards' )
		);
		$this->checkbox_row(
			'earning_link_guest_orders',
			__( 'Credit past guest orders when a customer registers', 'australcode-points-rewards' ),
			$settings->earning_link_guest_orders,
			// ⚠️ El texto NOMBRA la condición a propósito. WordPress no verifica el correo
			// al registrarse, y sólo impide reusar el de un usuario que YA existe — un
			// comprador invitado, por definición, no lo es. Así que quien conozca el correo
			// de un invitado con historial puede registrarse con él y llevarse los puntos
			// de hasta 50 pedidos ajenos, y como el enlace queda marcado, el dueño legítimo
			// ya no los puede reclamar. El ajuste viene apagado, lo que baja la exposición
			// pero no la severidad: quien lo enciende tiene que poder saber qué enciende.
			// El arreglo de fondo —exigir correo verificado, o mover la acreditación a la
			// primera compra autenticada— es una decisión de diseño y va por ADR.
			__( 'When a new account is created, match earlier guest orders by email and award the points they would have earned. Off by default; looks back at the 50 most recent guest orders. Leave it off unless your store verifies email addresses at signup: WordPress does not, so anyone who knows a guest shopper\'s email can register with it and claim those points once — and the real owner can no longer claim them.', 'australcode-points-rewards' )
		);
		$this->checkbox_row(
			'earning_include_tax',
			__( 'Include tax in the earning amount', 'australcode-points-rewards' ),
			$settings->earning_include_tax,
			// La única fila de esta sección que no traía ayuda, y la que más la
			// necesita en una tienda con precios IVA incluido: el default apagado hace
			// exactamente lo que dice, pero lo que dice no se ve. Con «1 punto por $1»
			// y un pedido de $11.900 IVA incluido el comerciante espera 11.900 y el
			// cliente recibe 10.000, porque el total de línea de WooCommerce es
			// siempre ex-impuesto. `wp-auditor/A-10`: el default es defendible, lo que
			// faltaba era que se supiera que hay algo que decidir.
			__( 'Off by default: points are calculated on the pre-tax amount, so two stores with different tax rates reward the same purchase equally. Turn it on if your prices include tax and you want customers to earn on the price they actually see — otherwise a $11,900 tax-inclusive order at 1 point per $1 earns 10,000 points, not 11,900.', 'australcode-points-rewards' )
		);

		$this->render_role_multiplier_rows( $settings );
		$this->roles_row(
			'earning_roles',
			__( 'Roles that earn', 'australcode-points-rewards' ),
			$settings->earning_roles,
			__( 'Only customers with one of these roles earn points (orders and bonuses). All ticked — or none — means everyone; to stop earning altogether, turn off "Enable earning". Manual adjustments always apply.', 'australcode-points-rewards' )
		);
		$this->close_more();
	}

	/**
	 * Per-role earning multipliers (P5, FREE). Compact repeater: only the configured
	 * overrides are shown as rows (role <select> + multiplier + remove); "Add" clones
	 * the row template. The highest of a customer's role multipliers applies on top of
	 * the base rate. The number input keeps the name role_multiplier[<slug>] (set by
	 * role-multipliers.js from the chosen role), so the POST shape and
	 * collect_role_multipliers() are unchanged.
	 */
	private function render_role_multiplier_rows( Settings $settings ): void {
		if ( ! function_exists( 'wp_roles' ) ) {
			return;
		}
		$roles = wp_roles()->get_names();
		if ( array() === $roles ) {
			return;
		}

		$role_names = array();
		foreach ( $roles as $slug => $name ) {
			$role_names[ (string) $slug ] = translate_user_role( (string) $name );
		}

		// Only roles that actually have a configured override become rows; the rest
		// stay at the default 1.0 and are offered by the "Add" <select>.
		$configured = array();
		foreach ( $settings->role_earning_multipliers as $slug => $factor ) {
			$slug = (string) $slug;
			if ( isset( $role_names[ $slug ] ) ) {
				$configured[ $slug ] = (float) $factor;
			}
		}

		echo '<div class="acds-field-row"><div class="acds-field-row__label">' . esc_html__( 'Earning by user role', 'australcode-points-rewards' ) . '</div><div>';
		echo '<p class="acds-help-text">' . esc_html__( 'Multiply points earned based on the customer’s role. 1 means no change. Add a row only for the roles you want to change; if a customer has several roles, the highest multiplier applies.', 'australcode-points-rewards' ) . '</p>';

		echo '<div class="acrwd-role-repeater' . ( array() === $configured ? ' is-empty' : '' ) . '" data-empty="'
			. esc_attr__( 'No role multipliers yet — customers earn at the base rate.', 'australcode-points-rewards' ) . '">';
		echo '<div class="acrwd-role-rows">';
		foreach ( $configured as $slug => $factor ) {
			$this->render_role_row( $role_names, $slug, $factor );
		}
		echo '</div>';
		echo '<p><button type="button" class="acds-btn acds-btn--secondary acrwd-role-add">'
			. esc_html__( '+ Add role multiplier', 'australcode-points-rewards' ) . '</button></p>';

		// Template cloned by the JS repeater. role-multipliers.js assigns the input
		// name from the selected role on add/change.
		echo '<template class="acrwd-role-row-template">';
		$this->render_role_row( $role_names, '', null );
		echo '</template>';

		echo '</div></div></div>';
	}

	/**
	 * One repeater row: role <select> + multiplier input + remove button. With an
	 * empty $slug (the template) the input has no name yet — the script sets it.
	 *
	 * @param array<string,string> $role_names Role slug => translated display name.
	 */
	private function render_role_row( array $role_names, string $slug, ?float $factor ): void {
		echo '<div class="acrwd-role-row">';

		echo '<select class="acds-select acrwd-role-select">';
		foreach ( $role_names as $role_slug => $role_name ) {
			echo '<option value="' . esc_attr( $role_slug ) . '" ' . selected( $slug, $role_slug, false ) . '>'
				. esc_html( $role_name ) . '</option>';
		}
		echo '</select>';

		echo '<input type="number" step="0.01" min="0" class="acrwd-role-value" placeholder="1"';
		if ( '' !== $slug ) {
			echo ' name="role_multiplier[' . esc_attr( $slug ) . ']"';
		}
		if ( null !== $factor ) {
			echo ' value="' . esc_attr( (string) $factor ) . '"';
		}
		echo ' />';

		echo '<button type="button" class="acds-btn acds-btn--ghost acrwd-role-remove" aria-label="'
			. esc_attr__( 'Remove this role multiplier', 'australcode-points-rewards' ) . '">'
			. esc_html__( 'Remove', 'australcode-points-rewards' ) . '</button>';

		echo '</div>';
	}

	private function render_redemption_section( Settings $settings ): void {
		$this->open_card(
			__( 'Redemption', 'australcode-points-rewards' ),
			__( 'What points are worth when a customer uses them to pay.', 'australcode-points-rewards' )
		);

		$this->checkbox_row( 'redemption_enabled', __( 'Enable redemption', 'australcode-points-rewards' ), $settings->redemption_enabled );
		$this->number_row(
			'redemption_rate',
			__( 'Points per 1 unit of discount', 'australcode-points-rewards' ),
			$settings->redemption_rate,
			array( 'min' => '1' ),
			__( 'How many points equal one unit of discount at checkout. Example: 100 means 100 points give a 1.00 discount.', 'australcode-points-rewards' )
		);
		$this->render_redemption_preview();
		$this->number_row(
			'min_points_to_redeem',
			__( 'Minimum points to redeem', 'australcode-points-rewards' ),
			$settings->min_points_to_redeem,
			array( 'min' => '0' ),
			__( 'Customers must hold at least this many points before they can redeem. 0 means no minimum.', 'australcode-points-rewards' )
		);
		$this->number_row(
			'max_redemption_percent',
			__( 'Max % of cart payable with points', 'australcode-points-rewards' ),
			$settings->max_redemption_percent,
			array(
				'min' => '1',
				'max' => '100',
			),
			__( 'Caps how much of a cart can be paid with points. 50–100% is a healthy range depending on your margins. By default the cap is measured on the products before tax: with tax-inclusive prices, 100% covers the net amount and the customer still pays the tax.', 'australcode-points-rewards' )
		);
		$this->close_card();

		$this->open_more(
			__( 'More redemption options', 'australcode-points-rewards' ),
			__( 'Taxes, sale items, how the discount is applied, other coupons and customer roles. The defaults suit most stores.', 'australcode-points-rewards' )
		);
		$this->checkbox_row(
			'redemption_cap_include_tax',
			__( 'Measure the cap on prices with tax', 'australcode-points-rewards' ),
			$settings->redemption_cap_include_tax,
			__( 'Turn it on if your prices include tax and the cap should be measured on the price customers see: then 100% lets them pay the whole product with points. With the discount-line method the discount can never exceed the pre-tax amount, whatever the cap says.', 'australcode-points-rewards' )
		);
		$this->checkbox_row(
			'redemption_exclude_sale',
			__( 'Do not redeem points on items already on sale', 'australcode-points-rewards' ),
			$settings->redemption_exclude_sale,
			__( 'When on, products with an active sale price do not count towards what can be paid with points.', 'australcode-points-rewards' )
		);
		$this->select_row(
			'redemption_mode',
			__( 'Apply the points discount as', 'australcode-points-rewards' ),
			$settings->redemption_mode,
			array(
				'fee'    => __( 'A discount line, like a payment (recommended)', 'australcode-points-rewards' ),
				'coupon' => __( 'A coupon', 'australcode-points-rewards' ),
			),
			__( '<strong>Recommended: discount line</strong> — points settle part of the total like a payment, without lowering the products\' taxable base. Choose coupon if your invoicing or other integrations only understand coupons (for example, electronic invoices that would otherwise spread the discount over shipping): the discount is then a virtual coupon spread over the products, and the cap, the debit and refunds follow it.', 'australcode-points-rewards' )
		);
		$this->select_row(
			'redemption_coupon_policy',
			__( 'Other coupons', 'australcode-points-rewards' ),
			$settings->redemption_coupon_policy,
			array(
				'combine'   => __( 'Can be combined with points', 'australcode-points-rewards' ),
				'exclusive' => __( 'Cannot be combined with points', 'australcode-points-rewards' ),
			),
			__( 'Exclusive: redeeming points removes the coupons in the cart, and no coupon can be added while points are applied.', 'australcode-points-rewards' )
		);
		$this->roles_row(
			'redemption_roles',
			__( 'Roles that can redeem', 'australcode-points-rewards' ),
			$settings->redemption_roles,
			__( 'Only customers with one of these roles can redeem points. All ticked — or none — means everyone; to stop redemption altogether, turn off "Enable redemption".', 'australcode-points-rewards' )
		);
		$this->close_more();
	}

	/**
	 * Earning rate as a friendly 2-field ratio ("For every {symbol} {per} spent,
	 * give {points} {label}") instead of a single decimal the merchant must decode
	 * (the 0.03 = 3% pain). The inputs feed admin-settings-calc.js for the live
	 * preview; merge_settings() computes the stored points_per_currency_unit from them.
	 */
	private function render_earn_rate_row( Settings $settings ): void {
		$ratio  = self::ratio_for_rate( $settings->points_per_currency_unit );
		$symbol = get_woocommerce_currency_symbol();

		echo '<div class="acds-field-row"><div class="acds-field-row__label">' . esc_html__( 'Earning rate', 'australcode-points-rewards' ) . '</div><div>';
		echo '<span class="acrwd-rate-ratio">';
		/* translators: %s: store currency symbol. */
		printf( esc_html__( 'For every %s', 'australcode-points-rewards' ), esc_html( $symbol ) );
		echo ' <input type="number" id="acrwd_earn_per" name="acrwd_earn_per" min="1" step="1" value="'
			. esc_attr( (string) $ratio['per'] ) . '" class="acds-input acrwd-input-num" /> ';
		echo esc_html__( 'spent, give', 'australcode-points-rewards' );
		echo ' <input type="number" id="acrwd_earn_points" name="acrwd_earn_points" min="0" step="0.01" value="'
			. esc_attr( $this->trim_float( $ratio['points'] ) ) . '" class="acds-input acrwd-input-num" /> ';
		echo esc_html( $settings->plural_label() ) . '.';
		echo '</span>';
		echo '<p class="acds-help-text">' . esc_html__( 'Set the reward as a simple ratio — no decimals to figure out. Example: “for every 100 spent, give 3 points”. With 100 points worth 1.00 of discount (see the Redemption tab), that is a 3% reward. Points are calculated and floored per product line.', 'australcode-points-rewards' ) . '</p>';
		echo '</div></div>';
	}

	/** Formats a float without trailing zeros for a number input value ("3.00" → "3"). */
	private function trim_float( float $value ): string {
		return rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * El monto de ejemplo del preview, DERIVADO de la moneda de la tienda.
	 *
	 * Era una constante de 10.000 sin relación con la moneda. En CLP —cero decimales—
	 * $10.000 es un pedido normal; en USD o EUR es un pedido absurdo, y este
	 * plugin es de mercado GLOBAL, así que el caso raro era el default. El
	 * contraste estaba dentro del mismo producto: el storefront ya formatea bien
	 * («You earn 3 points for every $100.00 you spend here»).
	 *
	 * `wc_get_price_decimals()` es el discriminador correcto y no una lista de monedas:
	 * las de cero decimales (CLP, JPY, KRW, ISK…) manejan órdenes de magnitud distintos
	 * por definición, y una lista se desactualiza con la moneda siguiente.
	 */
	private static function muestra_de_pedido(): int {
		return function_exists( 'wc_get_price_decimals' ) && 0 === (int) wc_get_price_decimals()
			? 10000
			: 100;
	}

	/**
	 * Live "what a customer earns" preview (A-103). The wording is translatable;
	 * admin-settings-calc.js only updates the numbers as the rate changes.
	 */
	private function render_earning_preview(): void {
		$symbol = get_woocommerce_currency_symbol();
		$monto  = self::muestra_de_pedido();
		$sample = $symbol . number_format_i18n( $monto );

		echo '<div class="acds-field-row"><div class="acds-field-row__label">' . esc_html__( 'Preview', 'australcode-points-rewards' ) . '</div><div>';
		echo '<p class="acds-muted" id="acrwd-earning-calc" data-sample="' . esc_attr( (string) $monto ) . '">';
		echo wp_kses_post(
			sprintf(
				/* translators: 1: a sample order amount (e.g. $10,000), 2: the computed points. */
				__( 'A %1$s order earns %2$s points.', 'australcode-points-rewards' ),
				'<strong>' . esc_html( $sample ) . '</strong>',
				'<strong id="acrwd-earn-preview">—</strong>'
			)
		);
		echo '</p></div></div>';
	}

	/**
	 * Live "what points are worth" preview (A-103).
	 */
	private function render_redemption_preview(): void {
		$symbol = get_woocommerce_currency_symbol();

		echo '<div class="acds-field-row"><div class="acds-field-row__label">' . esc_html__( 'Preview', 'australcode-points-rewards' ) . '</div><div>';
		echo '<p class="acds-muted" id="acrwd-redeem-calc" data-currency="' . esc_attr( $symbol ) . '" data-points="' . esc_attr( (string) self::CALC_SAMPLE_POINTS ) . '">';
		echo wp_kses_post(
			sprintf(
				/* translators: 1: a sample points amount, 2: the discount it is worth (e.g. $10). */
				__( '%1$s points are worth %2$s off.', 'australcode-points-rewards' ),
				'<strong>' . esc_html( number_format_i18n( self::CALC_SAMPLE_POINTS ) ) . '</strong>',
				'<strong id="acrwd-redeem-preview">—</strong>'
			)
		);
		echo '</p></div></div>';
	}

	/**
	 * «Visualización» agrupada por el lugar de la tienda donde aparece cada cosa (2026-12-02).
	 * Antes: 15 filas en una sola tarjeta, con cada «Posición …» visible aunque su superficie
	 * estuviera apagada. Ahora cada lugar es una tarjeta, y la posición se pliega con su
	 * interruptor (`data-acrwd-depends`, settings-tabs.js). El POST es el mismo: lo plegado se
	 * oculta, no se desactiva, así que su valor viaja y se conserva.
	 */
	private function render_display_section( Settings $settings ): void {
		$this->open_card(
			__( 'Name of your points', 'australcode-points-rewards' ),
			__( 'How your store calls its points everywhere customers see them, for example "stars" or "Club points".', 'australcode-points-rewards' )
		);
		$this->text_row( 'points_label_singular', __( 'Points label (singular)', 'australcode-points-rewards' ), $settings->singular_label() );
		$this->text_row( 'points_label_plural', __( 'Points label (plural)', 'australcode-points-rewards' ), $settings->plural_label() );
		$this->close_card();

		$this->open_card(
			__( 'Product page', 'australcode-points-rewards' ),
			__( 'Turning a surface off only hides it: it does not change how points are earned or redeemed.', 'australcode-points-rewards' )
		);
		$this->checkbox_row(
			'show_product_message',
			__( 'Product page earning message', 'australcode-points-rewards' ),
			$settings->show_product_message,
			__( 'The “Earn X points with this purchase” line on single product pages.', 'australcode-points-rewards' )
		);
		$this->open_dependent( 'show_product_message' );
		$this->select_row(
			'product_message_position',
			__( 'Product message position', 'australcode-points-rewards' ),
			$settings->product_message_position,
			array(
				'summary'     => __( 'In the product summary', 'australcode-points-rewards' ),
				'before_cart' => __( 'Before the Add to cart button', 'australcode-points-rewards' ),
				'after_cart'  => __( 'After the Add to cart button', 'australcode-points-rewards' ),
				'after_meta'  => __( 'After the product meta (SKU, categories)', 'australcode-points-rewards' ),
			),
			__( 'Where the earning message appears on the product page.', 'australcode-points-rewards' )
		);
		$this->close_dependent();
		$this->close_card();

		$this->open_card( __( 'Cart and checkout', 'australcode-points-rewards' ) );
		$this->checkbox_row(
			'show_cart_notice',
			__( 'Cart points message & redeem form', 'australcode-points-rewards' ),
			$settings->show_cart_notice,
			__( 'The balance message and “use your points” form shown on the cart.', 'australcode-points-rewards' )
		);
		$this->open_dependent( 'show_cart_notice' );
		$this->select_row(
			'cart_redeem_position',
			__( 'Redeem form position in the cart', 'australcode-points-rewards' ),
			$settings->cart_redeem_position,
			array(
				'proceed'     => __( 'Below the cart totals, next to Proceed to checkout', 'australcode-points-rewards' ),
				'before_cart' => __( 'Above the cart', 'australcode-points-rewards' ),
				'none'        => __( 'Nowhere (I place the [acrwd_redeem] shortcode myself)', 'australcode-points-rewards' ),
			),
			__( 'Page builders do not always print every WooCommerce hook: pick the place your cart template does show.', 'australcode-points-rewards' )
		);
		$this->close_dependent();
		$this->select_row(
			'checkout_redeem_position',
			__( 'Redeem form position in the checkout', 'australcode-points-rewards' ),
			$settings->checkout_redeem_position,
			array(
				'before_form'    => __( 'Above the checkout form, folded like the coupon notice', 'australcode-points-rewards' ),
				'before_payment' => __( 'Next to the payment methods', 'australcode-points-rewards' ),
				'none'           => __( 'Nowhere', 'australcode-points-rewards' ),
			),
			__( 'Next to the payment methods suits multi-step checkouts: the points are applied without reloading the page, so the customer stays on the same step.', 'australcode-points-rewards' )
		);
		$this->close_card();

		$this->open_card( __( 'My Account', 'australcode-points-rewards' ) );
		$this->checkbox_row(
			'show_account_tab',
			__( 'My Account “Rewards” tab', 'australcode-points-rewards' ),
			$settings->show_account_tab,
			__( 'The Rewards tab in My Account with the balance, redeem form and points history. This is the main customer surface — leave it on unless you place the shortcodes elsewhere.', 'australcode-points-rewards' )
		);
		$this->open_dependent( 'show_account_tab' );
		$this->text_row(
			'account_tab_label',
			__( 'My Account tab name', 'australcode-points-rewards' ),
			$settings->account_tab_label,
			__( 'Leave it empty to use "Rewards".', 'australcode-points-rewards' )
		);
		$this->text_row(
			'account_endpoint',
			__( 'My Account tab address', 'australcode-points-rewards' ),
			$settings->account_endpoint,
			__( 'The last part of the tab\'s web address (my-account/rewards). Change it only if it clashes with another plugin.', 'australcode-points-rewards' )
		);
		$this->checkbox_row(
			'show_points_value',
			__( 'Show what points are worth', 'australcode-points-rewards' ),
			$settings->show_points_value,
			__( 'Shows the money value of a customer’s balance (e.g. “worth about $10.00”) on the My Account Rewards tab, using your redemption rate.', 'australcode-points-rewards' )
		);
		$this->close_dependent();
		$this->close_card();

		$this->open_card( __( 'Emails and floating widget', 'australcode-points-rewards' ) );
		$this->checkbox_row(
			'show_order_email',
			__( 'Order email points line', 'australcode-points-rewards' ),
			$settings->show_order_email,
			__( 'Appends the updated points balance to the customer’s WooCommerce order emails.', 'australcode-points-rewards' )
		);
		$this->checkbox_row(
			'show_floating_widget',
			__( 'Floating points widget', 'australcode-points-rewards' ),
			$settings->show_floating_widget,
			__( 'A small floating badge with the points balance at a corner of every storefront page. Only logged-in customers see it; it links to their Rewards page.', 'australcode-points-rewards' )
		);
		$this->open_dependent( 'show_floating_widget' );
		$this->select_row(
			'floating_widget_position',
			__( 'Floating widget position', 'australcode-points-rewards' ),
			$settings->floating_widget_position,
			array(
				'bottom-right' => __( 'Bottom right', 'australcode-points-rewards' ),
				'bottom-left'  => __( 'Bottom left', 'australcode-points-rewards' ),
			),
			__( 'Which corner the floating widget sits in.', 'australcode-points-rewards' )
		);
		$this->close_dependent();
		$this->close_card();
	}

	private function render_advanced_section( Settings $settings ): void {
		echo '<div class="acds-surface"><div class="acds-surface__head"><h2 class="acds-surface__title">'
			. esc_html__( 'Advanced', 'australcode-points-rewards' ) . '</h2></div><div class="acds-surface__body">';
		echo '<div class="acrwd-fields">';

		// Ciclo de vida de los puntos, mudado desde «Earning». Mismo archivo
		// @fs_premium_only, así que el build free no lo referencia y el guard de
		// class_exists es el mismo que usa la sección de ganancia.
		if ( class_exists( ProEarningSettings::class ) ) {
			( new ProEarningSettings( $this->gate->upgrade_url(), $this->gate ) )->render_lifecycle_rows( $settings );
		}

		$this->checkbox_row(
			'delete_data_on_uninstall',
			__( 'Delete all plugin data on uninstall', 'australcode-points-rewards' ),
			$settings->delete_data_on_uninstall,
			__( 'When enabled, deleting this plugin permanently removes all points balances, transaction history, tiers, campaigns, referrals and settings. Off by default, so your data survives a reinstall. Deactivating the plugin never deletes data.', 'australcode-points-rewards' )
		);

		echo '</div></div></div>';
	}

	/**
	 * «Apariencia» (canon §5 y §6, D6/D7, ADR-018/019): una sola pestaña con las dos preguntas de
	 * «¿cómo hago que esto sea mío?» — cómo se VE (acento, esquema, densidad, radio: variables inline
	 * scopeadas, nunca CSS a disco) y cómo SUENA (el wording de las 8 claves de `acrwd_text`, iterado
	 * desde el registro: cero formulario a mano).
	 */
	private function render_appearance_section( Settings $settings ): void {
		echo '<div class="acds-surface"><div class="acds-surface__head"><h2 class="acds-surface__title">'
			. esc_html__( 'Look', 'australcode-points-rewards' ) . '</h2></div><div class="acds-surface__body">';
		echo '<p class="acds-muted">' . esc_html__( 'By default the rewards surfaces inherit your theme: its text color, fonts and backgrounds. These settings only change what you pick.', 'australcode-points-rewards' ) . '</p>';
		echo '<div class="acrwd-fields">';

		$theme       = Appearance::theme_accent();
		$theme_label = __( 'Use my theme\'s brand color (your theme does not publish one, so the default is used)', 'australcode-points-rewards' );
		if ( null !== $theme ) {
			/* translators: %s: the theme brand color, e.g. #ffee58. */
			$theme_label = sprintf( __( 'Use my theme\'s brand color (%s)', 'australcode-points-rewards' ), $theme );
		}
		$this->select_row(
			'appearance_accent',
			__( 'Accent color', 'australcode-points-rewards' ),
			$settings->appearance_accent,
			array(
				'plugin' => __( 'Australcode green (default)', 'australcode-points-rewards' ),
				'theme'  => $theme_label,
				'custom' => __( 'A color I choose', 'australcode-points-rewards' ),
			),
			__( 'Fills the floating badge, solid buttons and the progress bar. The text on top is picked automatically for contrast (white or near-black), so any color stays readable.', 'australcode-points-rewards' )
		);
		$this->color_row( 'accent_color', __( 'Your color', 'australcode-points-rewards' ), $settings->accent_color );
		$this->select_row(
			'color_scheme',
			__( 'Card colors', 'australcode-points-rewards' ),
			$settings->color_scheme,
			array(
				'auto'  => __( 'Automatic — follow my theme (recommended)', 'australcode-points-rewards' ),
				'light' => __( 'Always light cards', 'australcode-points-rewards' ),
				'dark'  => __( 'Always dark cards', 'australcode-points-rewards' ),
			),
			__( 'Automatic works on light and dark themes alike. Forcing a scheme only paints the rewards cards (My Account, the redeem card); inline figures and the controls inside your cart keep your theme\'s colors.', 'australcode-points-rewards' )
		);
		$this->select_row(
			'appearance_density',
			__( 'Spacing', 'australcode-points-rewards' ),
			$settings->appearance_density,
			array(
				'compact'     => __( 'Compact', 'australcode-points-rewards' ),
				'normal'      => __( 'Normal', 'australcode-points-rewards' ),
				'comfortable' => __( 'Comfortable', 'australcode-points-rewards' ),
			)
		);
		$this->select_row(
			'appearance_radius',
			__( 'Corners', 'australcode-points-rewards' ),
			$settings->appearance_radius,
			array(
				'square' => __( 'Square', 'australcode-points-rewards' ),
				'soft'   => __( 'Soft', 'australcode-points-rewards' ),
				'round'  => __( 'Rounded', 'australcode-points-rewards' ),
			)
		);
		echo '<div class="acds-field-row"><div class="acds-field-row__label">' . esc_html__( 'For developers', 'australcode-points-rewards' ) . '</div><div>';
		echo '<p class="acds-help-text">' . esc_html__( 'Every setting above is a CSS variable on .acfk.acrwd-scope (--acrwd-accent, --acrwd-on-accent, --acrwd-gap, --acrwd-radius…), so your theme can override it. Templates can be copied to yourtheme/acrwd/. The Developers screen has the full list.', 'australcode-points-rewards' ) . '</p>';
		echo '</div></div>';
		echo '</div></div></div>';

		// El color picker nativo de WordPress sobre el input del acento propio.
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_add_inline_script( 'wp-color-picker', 'jQuery(function($){$("#accent_color").wpColorPicker();});' );

		echo '<div class="acds-surface"><div class="acds-surface__head"><h2 class="acds-surface__title">'
			. esc_html__( 'Wording', 'australcode-points-rewards' ) . '</h2></div><div class="acds-surface__body">';
		echo '<p class="acds-muted">' . esc_html__( 'Customise the wording customers see — in your own language. Leave a field blank to use the built-in default (which is translated).', 'australcode-points-rewards' ) . '</p>';
		echo '<div class="acrwd-fields">';
		foreach ( TextRegistry::keys() as $key ) {
			$this->wording_row( $key, $settings );
		}
		// La plantilla propia de Mi cuenta de 1.3.x: sigue mandando ahí si se escribió.
		$this->message_row(
			'msg_redeem',
			__( 'My Account redeem card (legacy)', 'australcode-points-rewards' ),
			$settings->msg_redeem,
			__( 'Redeem up to <strong>{points}</strong> points on your current cart — worth {max_discount} off.', 'australcode-points-rewards' ),
			array( '{points}', '{points_label}', '{max_discount}' ),
			__( 'Only for the redeem card in My Account. Leave it blank to use the same sentence as the cart.', 'australcode-points-rewards' )
		);
		echo '</div></div></div>';
	}

	/**
	 * Una fila del wording, derivada del registro: el campo que la guarda (el de 1.3.x si existe),
	 * su default traducido y sus marcadores.
	 */
	private function wording_row( string $key, Settings $settings ): void {
		$meta  = $this->wording_meta( $key );
		$field = TextRegistry::field( $key );
		$name  = 'text_overrides' === $field ? 'acrwd_text[' . $key . ']' : $field;
		$this->message_row( $name, $meta['label'], TextRegistry::stored( $settings, $key ), $meta['default'], $meta['tokens'], $meta['help'] );
	}

	/**
	 * El label, el default (el MISMO literal del call site, así el .pot tiene una sola entrada) y
	 * los marcadores de cada clave.
	 *
	 * @return array{label:string,default:string,tokens:string[],help:string}
	 */
	private function wording_meta( string $key ): array {
		switch ( $key ) {
			case 'earn_product':
				return array(
					'label'   => __( 'Product page message', 'australcode-points-rewards' ),
					'default' => __( 'Earn <strong>{points} {points_label}</strong> with this purchase.', 'australcode-points-rewards' ),
					'tokens'  => array( '{points}', '{points_label}', '{value}' ),
					'help'    => __( 'Shown on single product pages and by the [acrwd_earn_message] shortcode and block.', 'australcode-points-rewards' ) . ' ' . __( '{value} is what the points are worth; without it, the worth is shown right after the points.', 'australcode-points-rewards' ),
				);
			case 'earn_guest':
				return array(
					'label'   => __( 'Product page message for guests', 'australcode-points-rewards' ),
					'default' => __( 'Create an account to earn <strong>{points} {points_label}</strong> with this purchase.', 'australcode-points-rewards' ),
					'tokens'  => array( '{points}', '{points_label}' ),
					'help'    => __( 'Guests do not earn points until they buy with an account.', 'australcode-points-rewards' ),
				);
			case 'earn_line':
				return array(
					'label'   => __( 'Cart and checkout "you will earn" line', 'australcode-points-rewards' ),
					'default' => __( "You'll earn <strong>{points} {points_label}</strong> with this order.", 'australcode-points-rewards' ),
					'tokens'  => array( '{points}', '{points_label}' ),
					'help'    => '',
				);
			case 'redeem_offer':
				return array(
					'label'   => __( 'Cart message', 'australcode-points-rewards' ),
					'default' => __( 'You have <strong>{points} {points_label}</strong> — redeem up to {max_discount} off this order.', 'australcode-points-rewards' ),
					'tokens'  => array( '{points}', '{points_label}', '{max_discount}' ),
					'help'    => __( 'The redemption offer in the cart, the checkout and My Account.', 'australcode-points-rewards' ),
				);
			case 'redeem_applied':
				return array(
					'label'   => __( 'Points applied', 'australcode-points-rewards' ),
					'default' => __( '{points} {points_label} applied to this order.', 'australcode-points-rewards' ),
					'tokens'  => array( '{points}', '{points_label}' ),
					'help'    => '',
				);
			case 'redeem_success':
				return array(
					'label'   => __( 'Redemption confirmation', 'australcode-points-rewards' ),
					'default' => __( 'Done — you redeemed {points} {points_label} for {discount} off this order.', 'australcode-points-rewards' ),
					'tokens'  => array( '{points}', '{points_label}', '{discount}' ),
					'help'    => '',
				);
			case 'redemption_fee_name':
				/* translators: %s: the store's plural label for points, capitalised (e.g. "Points"). */
				$fee = sprintf( __( '%s redemption', 'australcode-points-rewards' ), 'Points' );
				return array(
					'label'   => __( 'Discount line name', 'australcode-points-rewards' ),
					'default' => $fee,
					'tokens'  => array(),
					'help'    => __( 'The name of the discount line in the cart, the order and the invoice. Plain text.', 'australcode-points-rewards' ),
				);
			case 'order_email':
			default:
				return array(
					'label'   => __( 'Order email message', 'australcode-points-rewards' ),
					'default' => __( 'You earned rewards with this order. Your points balance is now {balance} {points_label}.', 'australcode-points-rewards' ),
					'tokens'  => array( '{balance}', '{points}', '{points_label}' ),
					'help'    => __( 'Appended to the customer order email. Basic HTML (bold, links) shows in HTML emails; plain-text emails get the text only. Never shown in refund emails.', 'australcode-points-rewards' ),
				);
		}
	}

	/**
	 * Avisa cuando el tema trae una copia de una plantilla de la tienda más vieja que la del plugin
	 * (canon §3): la copia sigue mandando, pero puede estar mostrando datos que ya no llegan.
	 */
	private function render_template_drift_notice(): void {
		$drift = ( new TemplateLoader() )->outdated_overrides();
		if ( array() === $drift ) {
			return;
		}
		$lista = array();
		foreach ( $drift as $name => $info ) {
			/* translators: 1: template file name, 2: version in the theme copy, 3: version in the plugin. */
			$lista[] = sprintf( __( '%1$s (theme copy %2$s, plugin %3$s)', 'australcode-points-rewards' ), $name, $info['theme'], $info['plugin'] );
		}
		/* translators: %s: comma-separated list of outdated templates. */
		$aviso = sprintf( __( 'Your theme overrides rewards templates that are out of date: %s. Compare them with plugin/templates/frontend/ and update your copies.', 'australcode-points-rewards' ), implode( ', ', $lista ) );
		$this->render_notice( 'warning', $aviso );
	}

	/**
	 * One message-template textarea: the merchant override, the default shown as the
	 * placeholder, a help line, and the allowed placeholder tokens as <code> chips.
	 *
	 * @param string[] $placeholders Tokens the surface fills in (e.g. '{points}').
	 */
	private function message_row( string $name, string $label, string $value, string $default_text, array $placeholders, string $help ): void {
		$id = sanitize_key( str_replace( array( '[', ']' ), '_', $name ) );
		echo '<div class="acds-field-row"><div class="acds-field-row__label"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></div><div>';
		echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="2" class="acds-textarea acrwd-mono" placeholder="'
			. esc_attr( $default_text ) . '">' . esc_textarea( $value ) . '</textarea>';
		if ( '' !== $help ) {
			echo '<p class="acds-help-text">' . esc_html( $help ) . '</p>';
		}
		$chips = array();
		foreach ( $placeholders as $placeholder ) {
			$chips[] = '<code>' . esc_html( $placeholder ) . '</code>';
		}
		if ( array() !== $chips ) {
			echo '<p class="acds-help-text">' . esc_html__( 'Placeholders:', 'australcode-points-rewards' ) . ' '
				. wp_kses_post( implode( ' ', $chips ) ) . '. '
				. esc_html__( 'Leave blank to use the default.', 'australcode-points-rewards' ) . '</p>';
		}
		echo '</div></div>';
	}

	/**
	 * 🔴 EL TÍTULO ES UN `<label for>`, NO UN `<div>`. Emitido como div, el único nombre
	 * accesible del control era la palabra «Enabled» del texto pegado al input — la misma
	 * para 16 de los 18 checkboxes del formulario, incluido `delete_data_on_uninstall`,
	 * que borra todos los datos al desinstalar y es la ÚNICA fila de su pestaña: quien
	 * navega sin ver la pantalla escuchaba una pestaña entera cuyo contenido era «Enabled,
	 * casilla de verificación».
	 *
	 * No era una carencia del componente: `message_row()` y `number_row()`, acá al lado,
	 * ya recibían el mismo `$label` y ya lo emitían como `<label for>`. Era incoherencia
	 * interna, y por eso el arreglo no toca ni un solo call site.
	 *
	 * El id se deriva del `name`, que es único por definición: es la clave que lee el
	 * guardado.
	 */
	private function checkbox_row( string $name, string $label, bool $checked, string $help = '' ): void {
		$id = 'acrwd-cb-' . $name;
		echo '<div class="acds-field-row"><div class="acds-field-row__label"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></div><div>';
		echo '<label><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( $checked, true, false ) . ' /> ';
		echo esc_html__( 'Enabled', 'australcode-points-rewards' ) . '</label>';
		if ( '' !== $help ) {
			echo '<p class="acds-help-text">' . esc_html( $help ) . '</p>';
		}
		echo '</div></div>';
	}

	/**
	 * @param array<string,string> $attrs
	 */
	private function number_row( string $name, string $label, int|float $value, array $attrs = array(), string $help = '' ): void {
		echo '<div class="acds-field-row"><div class="acds-field-row__label"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></div><div>';
		echo '<input type="number" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"';
		foreach ( $attrs as $key => $val ) {
			echo ' ' . esc_attr( $key ) . '="' . esc_attr( $val ) . '"';
		}
		echo ' class="acds-input acrwd-input-num" />';
		if ( '' !== $help ) {
			echo '<p class="acds-help-text">' . esc_html( $help ) . '</p>';
		}
		echo '</div></div>';
	}

	private function text_row( string $name, string $label, string $value, string $help = '' ): void {
		echo '<div class="acds-field-row"><div class="acds-field-row__label"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></div><div>';
		echo '<input type="text" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" class="acds-input acrwd-input-text" />';
		if ( '' !== $help ) {
			echo '<p class="acds-help-text">' . esc_html( $help ) . '</p>';
		}
		echo '</div></div>';
	}

	/** Abre una tarjeta de ajustes (título, bajada opcional y su contenedor de filas). */
	private function open_card( string $title, string $intro = '' ): void {
		echo '<div class="acds-surface acrwd-settings-card"><div class="acds-surface__head"><div><h2 class="acds-surface__title">'
			. esc_html( $title ) . '</h2>';
		if ( '' !== $intro ) {
			echo '<p class="acds-surface__lede">' . esc_html( $intro ) . '</p>';
		}
		echo '</div></div><div class="acds-surface__body"><div class="acrwd-fields">';
	}

	private function close_card(): void {
		echo '</div></div></div>';
	}

	/**
	 * Una tarjeta plegada («Más opciones»): `<details>` nativo, sin JS para abrir y cerrar, y con
	 * teclado y lector de pantalla gratis. Un campo inválido adentro se abre solo antes de que el
	 * navegador lo marque (settings-tabs.js): un `<details>` cerrado con un campo inválido
	 * bloqueaba el guardado sin decir dónde.
	 */
	private function open_more( string $title, string $intro, bool $open = false ): void {
		echo '<details class="acds-surface acrwd-settings-card acrwd-more"' . ( $open ? ' open' : '' ) . '><summary class="acds-surface__head acrwd-more__summary"><div><h2 class="acds-surface__title">'
			. esc_html( $title ) . '</h2><p class="acds-surface__lede">' . esc_html( $intro ) . '</p></div>'
			. '<span class="acrwd-more__chevron" aria-hidden="true"></span></summary>'
			. '<div class="acds-surface__body"><div class="acrwd-fields">';
	}

	/** ¿Hay algún bono Pro encendido? Decide si «Puntos de bono» abre desplegada. */
	private static function has_bonus( Settings $settings ): bool {
		$data = $settings->to_array();
		foreach ( array( 'signup_points', 'daily_login_points', 'daily_login_streak_bonus', 'first_order_points', 'review_points', 'birthday_points', 'referrer_points', 'referee_points', 'profile_points', 'orders_milestone_points', 'cart_threshold_points', 'lifetime_spend_points' ) as $key ) {
			if ( isset( $data[ $key ] ) && (float) $data[ $key ] > 0 ) {
				return true;
			}
		}
		return false;
	}

	private function close_more(): void {
		echo '</div></div></details>';
	}

	/** Filas que sólo importan con un interruptor encendido: se pliegan con él. */
	private function open_dependent( string $toggle ): void {
		echo '<div class="acrwd-dependent" data-acrwd-depends="' . esc_attr( $toggle ) . '">';
	}

	private function close_dependent(): void {
		echo '</div>';
	}

	private function color_row( string $name, string $label, string $value ): void {
		echo '<div class="acds-field-row"><div class="acds-field-row__label"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></div><div>';
		// Texto + `wp-color-picker` (el control nativo de WordPress, canon §5), que también deja
		// escribir el hex; sin JS queda un campo de texto que se valida al guardar.
		echo '<input type="text" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" class="acds-input acrwd-color" data-default-color="' . esc_attr( Settings::DEFAULT_ACCENT ) . '" /></div></div>';
	}

	/**
	 * A multi-select rendered as a checkbox group (name="<name>[]"). $selected lists
	 * the currently checked option values; the help may contain <strong>.
	 *
	 * @param array<int,string>    $selected Currently checked option values.
	 * @param array<string,string> $options  Option value => label.
	 */
	private function checkboxes_row( string $name, string $label, array $selected, array $options, string $help = '' ): void {
		echo '<div class="acds-field-row"><div class="acds-field-row__label">' . esc_html( $label ) . '</div><div><fieldset>';
		foreach ( $options as $value => $option_label ) {
			echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $value ) . '" '
				. checked( in_array( (string) $value, $selected, true ), true, false ) . ' /> '
				. esc_html( $option_label ) . '</label><br />';
		}
		echo '</fieldset>';
		if ( '' !== $help ) {
			echo '<p class="acds-help-text">' . wp_kses( $help, array( 'strong' => array() ) ) . '</p>';
		}
		echo '</div></div>';
	}

	/**
	 * @param array<string,string> $options Option value => label.
	 */
	private function select_row( string $name, string $label, string $value, array $options, string $help = '' ): void {
		echo '<div class="acds-field-row"><div class="acds-field-row__label"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></div><div>';
		echo '<select id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" class="acds-select">';
		foreach ( $options as $option_value => $option_label ) {
			echo '<option value="' . esc_attr( $option_value ) . '" ' . selected( $value, $option_value, false ) . '>'
				. esc_html( $option_label ) . '</option>';
		}
		echo '</select>';
		if ( '' !== $help ) {
			echo '<p class="acds-help-text">' . wp_kses( $help, array( 'strong' => array() ) ) . '</p>';
		}
		echo '</div></div>';
	}
}

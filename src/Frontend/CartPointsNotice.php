<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Earning\EarningOverrideResolver;
use Australcode\Rewards\Domain\Redemption\RedemptionQuote;
use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Hooks\RedemptionCartHook;
use Australcode\Rewards\Service\EarningCalculator;
use Australcode\Rewards\Service\RedemptionService;
use Australcode\Rewards\Service\RoleEarningResolver;
use Australcode\Rewards\Service\WalletService;

defined( 'ABSPATH' ) || exit;

/**
 * Shows logged-in customers their points balance on the CLASSIC cart page
 * together with an apply/update/remove form that redeems points as a wallet
 * discount (negative fee, no coupon). The amount is re-validated server-side by
 * RedemptionCartHook on every cart calculation.
 *
 * The Blocks cart is {@see CartRedeemBlock}, which renders a real control in Cart
 * totals. Until it existed this class also pushed a store notice there naming the
 * My Account page; that notice is gone rather than kept alongside, because two
 * surfaces offering the same redemption on one page is how a shopper ends up
 * applying points twice and reading two different maximums.
 *
 * It also renders the same control in the CLASSIC checkout (D4, tienda/T-04), on
 * `woocommerce_before_checkout_form` — the only checkout hook that sits OUTSIDE
 * `<form name="checkout">` (form-checkout.php:22 vs :32–64 in WC 11.0.1) — and the
 * «you'll earn X points» line in the cart totals and the checkout review.
 *
 * Both paths share redeemable_summary() (the eligibility decision) and
 * handle_apply() (the write), and the write itself is RedemptionSession::set_points(): it
 * stores what the quote lets the shopper redeem, and a rejection leaves the session alone
 * (tienda/T-11, T-11-b).
 */
final class CartPointsNotice {

	/** El script inline del checkout clásico plegado (U-21). */
	public const FOLD_HANDLE = 'acrwd-checkout-fold';

	/** El script inline que aplica el canje sin recargar (carrito y checkout clásicos). */
	public const INLINE_HANDLE = 'acrwd-redeem-inline';

	/** El endpoint `wc-ajax` del canje sin recarga. */
	public const AJAX_ACTION = 'acrwd_redeem';

	/**
	 * Las superficies del control: su clase y si va plegado. `checkout-inline` va ADENTRO del form
	 * del checkout, sin <form> propio. Una sola tabla para el render inicial y la respuesta AJAX.
	 */
	private const SURFACES = array(
		'cart'            => array( 'acrwd-points-message', false ),
		'checkout'        => array( 'acrwd-points-message acrwd-checkout-redeem', true ),
		'checkout-inline' => array( 'acrwd-points-message acrwd-checkout-redeem acrwd-checkout-redeem--inline', false ),
	);

	/**
	 * Los atributos del contrato que entiende el control del carrito y del checkout cuando lo pinta
	 * `[acrwd_redeem]` (surface_html()): los comunes y los propios del canje, con su default (lo que
	 * vale el default no viaja en `data-atts`).
	 */
	private const PRESENTATION_ATTS = array(
		'class'         => '',
		'variant'       => '',
		'align'         => '',
		'accent'        => '',
		'icon'          => '',
		'title'         => '',
		'heading_level' => '2',
		'button_text'   => '',
		'layout'        => 'row',
	);

	private readonly RedemptionSession $session;

	/**
	 * El registro del canje de ESTA request: ya se pintó un control (automático o explícito). Nunca salen
	 * dos en la misma página (visto en Bricks v2: la posición de fábrica más el elemento «Redeem Points»).
	 * De instancia: el contenedor comparte la instancia en la request. Una respuesta AJAX es otra request
	 * y pinta su control sin mirar esto. Un proceso que sirve VARIAS renderizaciones (la suite de
	 * integración, medido: 6 tests en rojo en cadena) llama a reset_request_state() entre una y otra.
	 */
	private bool $control_printed = false;

	/** @var array<string,bool> Si la página del carrito o del checkout trae un canje explícito (memo). */
	private array $explicit = array();

	/**
	 * Olvida lo que esta instancia anotó de la request en curso (el control ya pintado y el memo de la
	 * página). En una request normal no hace falta: lo usa un proceso que renderiza varias páginas.
	 *
	 * @internal
	 */
	public function reset_request_state(): void {
		$this->control_printed = false;
		$this->explicit        = array();
	}

	/**
	 * El cuarto argumento sigue siendo RedemptionCartHook (la firma que ya usan los tests y el
	 * contenedor); la sesión del canje se arma sobre él si no llega hecha.
	 */
	public function __construct(
		private readonly WalletService $wallet,
		private readonly RedemptionService $redemption,
		private readonly SettingsRepository $settings,
		RedemptionCartHook $cart_hook,
		?RedemptionSession $session = null,
		private readonly ?EarningCalculator $calculator = null,
		private readonly ?RoleEarningResolver $roles = null,
		private readonly ?EarningOverrideResolver $overrides = null,
		private readonly SurfaceRenderer $surface = new SurfaceRenderer(),
	) {
		$this->session = $session ?? new RedemptionSession( $redemption, $cart_hook );
	}

	/** La sesión del canje que usa esta superficie (la misma que lee el carrito de Bloques). */
	public function session(): RedemptionSession {
		return $this->session;
	}

	public function register(): void {
		// coord/V-02: los multiplicadores CORE de la promesa (rol, override del producto) se nombran como
		// los Pro, por el mismo filtro; prioridad 5 para que vayan antes que tier y campaña.
		add_filter( 'acrwd_estimate_multiplier_labels', array( $this, 'core_estimate_labels' ), 5, 3 );
		// Dónde va el control (ajustes «Posición en el carrito / en el checkout»), porque un tema o
		// un builder no siempre imprime los mismos hooks que las plantillas de WooCommerce.
		//
		// Carrito, por defecto: junto al botón de pagar, DESPUÉS de los totales y fuera de todo
		// <form>: el botón de WC cuelga del mismo hook en prioridad 20. Antes colgaba de
		// `woocommerce_before_cart_totals`, adentro del panel de totales del tema y encima de su
		// título (ui/U-11). Verificado contra cart/cart-totals.php de WC 11.0.1:
		// `woocommerce_proceed_to_checkout` vive en `div.wc-proceed-to-checkout`, dentro de
		// `.cart_totals` y fuera del form del carrito. `before_cart` lo pone arriba de todo.
		$settings = $this->settings->get();
		if ( 'proceed' === $settings->cart_redeem_position ) {
			add_action( 'woocommerce_proceed_to_checkout', array( $this, 'render_cart_notice' ), 10 );
		} elseif ( 'before_cart' === $settings->cart_redeem_position ) {
			add_action( 'woocommerce_before_cart', array( $this, 'render_cart_notice' ), 15 );
		}
		// Checkout clásico, por defecto: el ÚNICO hook del checkout fuera de `<form name="checkout">`
		// (todo `woocommerce_review_order_*` y `woocommerce_checkout_*` cae adentro, y un <form> ahí
		// sería anidado). Prioridad 15: después del login y del cupón de WC (10). `before_payment` lo
		// pone junto al pago, ADENTRO del form: ahí el control va sin <form> propio y funciona por
		// AJAX (`render_checkout_inline_control()`).
		if ( 'before_form' === $settings->checkout_redeem_position ) {
			add_action( 'woocommerce_before_checkout_form', array( $this, 'render_checkout_control' ), 15 );
		} elseif ( 'before_payment' === $settings->checkout_redeem_position ) {
			add_action( 'woocommerce_review_order_before_payment', array( $this, 'render_checkout_inline_control' ), 15 );
		}
		// Canje sin recarga desde los controles del carrito y el checkout clásicos (el PRG de
		// `handle_apply()` queda como respaldo sin JS).
		add_action( 'wc_ajax_' . self::AJAX_ACTION, array( $this, 'handle_ajax' ) );
		// «Ganarás X puntos»: una fila más de las tablas de totales (carrito) y de revisión
		// (checkout, que WC refresca por AJAX con cada cambio, así la cifra sigue al total).
		add_action( 'woocommerce_cart_totals_after_order_total', array( $this, 'render_earn_row' ) );
		add_action( 'woocommerce_review_order_after_order_total', array( $this, 'render_earn_row' ) );
		// La misma línea como shortcode, para los resúmenes que un builder arma sin la tabla de WooCommerce
		// (y por eso sin sus hooks de totales).
		add_shortcode( 'acrwd_earn_line', array( $this, 'earn_line_shortcode' ) );
		// Front-end POST handler (NOT admin-post.php: that runs in admin context,
		// where WC never boots its session handler — WC()->session is null and the
		// apply would silently no-op). On wp_loaded the WC session is live.
		// Shared with the Blocks control (CartRedeemBlock), which posts the same
		// three fields: one apply path, one nonce, one place to get it wrong.
		add_action( 'wp_loaded', array( $this, 'handle_apply' ), 20 );
	}

	/**
	 * PAGE-level eligibility: could this customer redeem on this page at all?
	 *
	 * The cart-level question is redeemable_summary(); this one deliberately omits the
	 * cart, because the cart mutates without a page load and the enqueue decision
	 * cannot (FU-201). It lives next to redeemable_summary() so both surfaces keep
	 * reading ONE source for eligibility.
	 */
	public function could_redeem_here(): bool {
		$settings = $this->settings->get();
		if ( ! $settings->redemption_enabled || ! is_user_logged_in() ) {
			return false;
		}

		// Same rule as redeemable_summary(), applied to the ENQUEUE: persistent state
		// beats the entry precondition. Without this the two fixes fight each other —
		// FU-204 makes the stranded summary render `Remove` when the merchant turns the
		// surface off mid-session, but if the script is never enqueued that way out
		// exists only in the classic cart, and the Blocks shopper stays stuck.
		if ( $this->session->session_points() > 0 ) {
			return true;
		}

		if ( ! $settings->show_cart_notice ) {
			return false;
		}

		// Balance, not cart cap: the balance cannot change without a page load, the cap
		// can and does (add from the empty-cart cross-sell, bump a quantity).
		return $this->wallet->get_balance( get_current_user_id() )->points_balance > 0;
	}

	/**
	 * Balance / redeemable max / discount amount / label for the current user,
	 * or null when nothing is redeemable.
	 *
	 * Public because CartRedeemBlock feeds it to the Store API cart response: the
	 * eligibility rules (redemption on, notice on, logged in, balance > 0, cap > 0)
	 * have to be ONE decision, or classic and Blocks drift into offering different
	 * maximums for the same cart.
	 *
	 * @return array{balance:int,max:int,amount:float,label:string,stranded:bool,stranded_points:int,min_points:int}|null
	 */
	public function redeemable_summary(): ?array {
		$settings = $this->settings->get();
		if ( ! $settings->redemption_enabled || ! is_user_logged_in() ) {
			return null;
		}

		// `show_cart_notice` is an ENTRY precondition, exactly like the store minimum
		// below — and the same rule applies: a control that can leave persistent state
		// is not hidden while that state exists. Turning the surface off mid-session
		// used to strand a live redemption: the fee kept applying (apply_cart_fee only
		// asks quote(), which does not know about this setting), Remove disappeared from
		// BOTH surfaces, and process_order_redemption() debited the points anyway.
		// Measured on the sandbox: -$126.80 on a cart with no control on screen (FU-204).
		//
		// `redemption_enabled` above does NOT need this: quote() evaluates it, so the fee
		// falls away on its own and there is nothing left to undo.
		if ( ! $settings->show_cart_notice && $this->session->session_points() <= 0 ) {
			return null;
		}

		$user_id = get_current_user_id();
		$balance = $this->wallet->get_balance( $user_id )->points_balance;
		if ( $balance <= 0 ) {
			return null;
		}

		$max = $this->session->max_points( $user_id );
		if ( $max <= 0 ) {
			return null;
		}

		// This cart's cap can land BELOW the store minimum (small balance, small
		// cart, or both). Offering it anyway builds a button the server will always
		// reject: the shopper applies, the page reloads and nothing changes.
		// max_redeemable_points() deliberately does not know about the minimum — it
		// answers "how much fits", not "is this allowed" — so the comparison lives
		// here, where both surfaces read it.
		//
		// But a control that can leave persistent state is NOT hidden by its ENTRY
		// precondition while that state exists: Update and Remove live inside it, so
		// hiding it takes away the shopper's only way out of a redemption they already
		// made (FU-102 — measured: an order completed with 662 pts debited under a
		// 5,000 minimum). Correct condition = (can start) OR (has something to undo).
		//
		// session_points() and NOT applied_points(): the latter clamps through quote(),
		// which after FU-101 returns invalid('below_minimum') in exactly this scenario —
		// reading it here would zero out the very state we are trying to let the shopper
		// clear, and Remove would never render. The raw session IS the state to undo.
		if ( $max < $settings->min_points_to_redeem && $this->session->session_points() <= 0 ) {
			return null;
		}

		return array(
			'balance'         => $balance,
			'max'             => $max,
			'amount'          => $this->redemption->points_to_amount( $max ),
			'label'           => 1 === $balance ? $settings->singular_label() : $settings->plural_label(),
			// True only in the FU-102 escape hatch: the entry precondition no longer holds
			// but there is applied state to undo. The renderer must offer Remove ONLY —
			// showing Apply/Update here would build the button the server now rejects.
			// The two companions travel here so every surface (classic cart, Blocks cart)
			// reads one source instead of each recomputing the state it must explain.
			// Dos formas de quedar con estado y sin entrada: el tope del carrito cayó
			// bajo el mínimo de la tienda, o el comerciante apagó la superficie. Las dos
			// tienen que dibujar SOLO la salida, o una de las superficies ofrece un Apply
			// que el servidor va a rechazar.
			'stranded'        => $max < $settings->min_points_to_redeem || ! $settings->show_cart_notice,
			'stranded_points' => $this->session->session_points(),
			'min_points'      => $settings->min_points_to_redeem,
		);
	}

	/** La etiqueta propia de los puntos, en plural (la usa también el control de Bloques). */
	public function points_label_plural(): string {
		return $this->settings->get()->plural_label();
	}

	/**
	 * Points currently applied to the cart, clamped by the same quote the money path runs
	 * (RedemptionSession::applied_points()).
	 */
	public function applied_points(): int {
		return $this->session->applied_points();
	}

	public function render_cart_notice(): void {
		$this->render_automatic( 'cart' );
	}

	/**
	 * Un control de los hooks de WooCommerce (la posición de Ajustes), salvo que la página ya tenga uno.
	 *
	 * QUIÉN GANA (defecto 5 de 1.6.0: dos controles de canje en el checkout de Bricks v2). El explícito
	 * del comerciante —`[acrwd_redeem]`, su bloque o el elemento de Bricks— gana al automático:
	 * - si está en el contenido de la página del carrito o del checkout (shortcode, bloque o datos de
	 *   Bricks de esa página: ahí guarda Bricks v2 sus estados), el automático no se pinta aunque su hook
	 *   corra antes en el HTML, y tampoco en el refresco AJAX del checkout (`update_order_review`), que
	 *   vuelve a disparar `woocommerce_review_order_before_payment`;
	 * - si el explícito vive donde eso no se ve (una plantilla del tema, un área de widgets) y el
	 *   automático ya se imprimió, el explícito NO se pinta: el primero que sale gana. Para tener el
	 *   control donde está el elemento, la posición del carrito o del checkout va en «Nowhere».
	 */
	private function render_automatic( string $surface ): void {
		if ( $this->control_printed || $this->explicit_on_page( 'cart' === $surface ? 'cart' : 'checkout' ) ) {
			return;
		}
		ob_start();
		$this->render_redeem_control( $surface );
		$html = (string) ob_get_clean();
		if ( '' !== $html ) {
			$this->control_printed = true;
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- print_control() escapa cada pieza.
		}
	}

	/**
	 * Si la página del carrito o del checkout de WooCommerce trae `[acrwd_redeem]`, su bloque o el elemento
	 * «Redeem Points» de Bricks en su contenido. Se mira la PÁGINA configurada en WooCommerce y no la
	 * consulta actual, porque el refresco AJAX del checkout no tiene consulta.
	 *
	 * @param string $context `cart` o `checkout`.
	 */
	private function explicit_on_page( string $context ): bool {
		if ( isset( $this->explicit[ $context ] ) ) {
			return $this->explicit[ $context ];
		}
		$found = false;
		$page  = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( $context ) : 0;
		if ( $page > 0 ) {
			$content = (string) get_post_field( 'post_content', $page );
			$found   = has_shortcode( $content, 'acrwd_redeem' ) || has_block( 'acrwd/redeem', $content );
			if ( ! $found && defined( 'BRICKS_DB_PAGE_CONTENT' ) ) {
				// Bricks guarda la página (y los estados de su carrito y checkout v2) como un arreglo plano de
				// elementos: el del plugin se llama `acrwd-redeem`; un shortcode en un texto, `acrwd_redeem`.
				$bricks = get_post_meta( $page, (string) constant( 'BRICKS_DB_PAGE_CONTENT' ), true );
				$json   = is_array( $bricks ) ? (string) wp_json_encode( $bricks ) : '';
				$found  = str_contains( $json, '"acrwd-redeem"' ) || str_contains( $json, 'acrwd_redeem' );
			}
		}
		$this->explicit[ $context ] = $found;
		return $found;
	}

	/**
	 * La oferta de canje, la MISMA frase en el carrito clásico, el checkout clásico y el de
	 * Bloques (ui/U-14): la plantilla del comerciante (`msg_cart`) si la configuró —antes el
	 * carrito de Bloques la ignoraba, tienda/T-13— o el default traducido, que pasa por
	 * `acrwd_text` con la clave `redeem_offer` (W4 la usa también en Mi cuenta).
	 *
	 * @param array{balance:int,max:int,amount:float,label:string} $summary redeemable_summary().
	 */
	public function offer_html( array $summary ): string {
		$msg_cart = $this->settings->get()->msg_cart;
		if ( '' !== $msg_cart ) {
			$template = $msg_cart;
		} else {
			/* translators: keep the {points}, {points_label} and {max_discount} placeholders. */
			$template = (string) apply_filters( 'acrwd_text', __( 'You have <strong>{points} {points_label}</strong> — redeem up to {max_discount} off this order.', 'australcode-points-rewards' ), 'redeem_offer', $summary );
		}
		return MessageTemplate::render(
			$template,
			array(
				'{points}'       => esc_html( number_format_i18n( $summary['balance'] ) ),
				'{points_label}' => esc_html( $summary['label'] ),
				'{max_discount}' => wc_price( $summary['amount'] ),
			)
		);
	}

	/**
	 * «N puntos aplicados a este pedido», con la etiqueta en singular o plural según lo APLICADO
	 * (antes salía del saldo: «1 points applied», tienda/T-35). Clave `acrwd_text`
	 * `redeem_applied`.
	 */
	public function applied_html( int $applied ): string {
		$settings = $this->settings->get();
		/* translators: keep the {points} and {points_label} placeholders. */
		$template = (string) apply_filters( 'acrwd_text', __( '{points} {points_label} applied to this order.', 'australcode-points-rewards' ), 'redeem_applied', array( 'applied' => $applied ) );
		return MessageTemplate::render(
			$template,
			array(
				'{points}'       => esc_html( number_format_i18n( $applied ) ),
				'{points_label}' => esc_html( 1 === $applied ? $settings->singular_label() : $settings->plural_label() ),
			)
		);
	}

	/**
	 * El mismo control en el checkout clásico, antes del form de checkout. El PRG vuelve al
	 * checkout (el referer), y el fee aparece en la revisión del pedido con la recarga.
	 *
	 * wp-ui-auditor/U-21 (W6): abre PLEGADO, con el patrón de «Have a coupon? Click here» que
	 * WooCommerce pone justo arriba — la oferta en una línea de aviso y «Use points» que despliega
	 * el formulario—. Desplegado, el primer botón sólido del checkout era «Apply points», no la
	 * compra, y quedaba pegado a «Billing details». El aviso es el del kit (`acfk-msg`, contraste
	 * por construcción) y no `woocommerce-info`: Storefront lo pinta blanco sobre #3d9cd2 (3,0:1).
	 */
	public function render_checkout_control(): void {
		$this->render_automatic( 'checkout' );
	}

	/**
	 * El control del checkout clásico ADENTRO del formulario de checkout (posición «junto al
	 * pago»): sin <form> propio —un form anidado lo descartaría el navegador y su botón enviaría el
	 * pedido—, con botones `type="button"` y el canje por AJAX. Sin plegar: va junto al cupón, que
	 * ya trae su propio pliegue.
	 */
	public function render_checkout_inline_control(): void {
		$this->render_automatic( 'checkout-inline' );
	}

	/**
	 * El canje sin recarga (`?wc-ajax=acrwd_redeem`): la misma escritura y el mismo acuse que el
	 * PRG, y devuelve el control vuelto a pintar para que el script lo reemplace. Después el script
	 * pide a WooCommerce que refresque los totales (`update_checkout` / `wc_update_cart`).
	 */
	public function handle_ajax(): void {
		if ( ! is_user_logged_in() || ! check_ajax_referer( 'acrwd_apply_redemption', '_wpnonce', false ) ) {
			wp_send_json_error( array( 'reason' => 'forbidden' ), 403 );
		}
		$points  = isset( $_POST['acrwd_points'] ) ? absint( wp_unslash( $_POST['acrwd_points'] ) ) : 0;
		$surface = isset( $_POST['surface'] ) ? sanitize_key( wp_unslash( $_POST['surface'] ) ) : 'cart';
		$surface = isset( self::SURFACES[ $surface ] ) ? $surface : 'cart';
		$quote   = $this->session->set_points( $points );
		$result  = $this->describe_result( $quote );
		if ( function_exists( 'WC' ) && null !== WC()->cart ) {
			WC()->cart->calculate_totals();
			self::set_cart_cookies();
		}

		// El control que pintó `[acrwd_redeem]` (surface_html()) trae sus atributos en `data-atts`: la
		// respuesta es el MISMO control, con su raíz, su título y su botón.
		$atts = isset( $_POST['atts'] ) ? json_decode( sanitize_text_field( wp_unslash( $_POST['atts'] ) ), true ) : null;
		if ( is_array( $atts ) && 'checkout' !== $surface ) {
			$html = $this->surface_html( $surface, self::presentation_atts( $atts ) + SurfaceRenderer::COMMON, $result );
		} else {
			ob_start();
			$this->render_redeem_control( $surface, $result );
			$html = (string) ob_get_clean();
		}

		wp_send_json_success(
			array(
				'type' => $result['type'],
				'text' => $result['text'],
				'html' => $html,
			)
		);
	}

	/**
	 * Las cookies del carrito, ANTES de responder.
	 *
	 * 🔴 QUÉ DEFECTO CIERRA (medido en Bricks 2.4.2 sobre staging). WooCommerce fija
	 * `woocommerce_cart_hash` en `shutdown` (`WC_Cart_Session::maybe_set_cart_cookies()`), y ahí ya
	 * no puede: esta respuesta JSON salió y `headers_sent()` corta. Los temas que deciden si refrescar
	 * sus fragmentos comparando ese hash (Bricks) veían el carrito «igual» y dejaban los totales viejos
	 * hasta recargar. Es lo mismo que hace `WC_Cart_Session::set_cart_cookies()`, que es privada.
	 */
	private static function set_cart_cookies(): void {
		if ( headers_sent() || ! function_exists( 'wc_setcookie' ) || null === WC()->cart ) {
			return;
		}
		$cookies = WC()->cart->is_empty()
			? array()
			: array(
				'woocommerce_items_in_cart' => '1',
				'woocommerce_cart_hash'     => WC()->cart->get_cart_hash(),
			);
		foreach ( $cookies as $name => $value ) {
			wc_setcookie( $name, $value );
			$_COOKIE[ $name ] = $value;
		}
	}

	/**
	 * El script que aplica el canje sin recargar: intercepta el envío de los controles (los que
	 * tienen <form> caen al PRG si falla la red) y los botones del control sin <form>, reemplaza el
	 * control con el que devuelve el servidor y pide a WooCommerce que refresque los totales. Emite
	 * `acrwd:redeem` en `document` para los temas que pintan los totales por su cuenta.
	 */
	private function enqueue_inline_script(): void {
		if ( wp_script_is( self::INLINE_HANDLE, 'enqueued' ) ) {
			return;
		}
		wp_enqueue_script( self::INLINE_HANDLE, ACRWD_URL . 'assets/redeem-inline.js', array(), ACRWD_VERSION, true );
	}

	/**
	 * El disparador del checkout plegado (0,4 KB inline: sin archivo, el checkout clásico ya exige JS).
	 * En fase de CAPTURA: el scroll suave de OceanWP para enlaces con ancla corta el clic antes de que
	 * llegue a `document` en burbuja y «Use points» no abría nada (medido en la foto Antes y Después).
	 */
	private function enqueue_fold_script(): void {
		if ( wp_script_is( self::FOLD_HANDLE, 'enqueued' ) ) {
			return;
		}
		wp_register_script( self::FOLD_HANDLE, false, array(), ACRWD_VERSION, true );
		wp_enqueue_script( self::FOLD_HANDLE );
		wp_add_inline_script(
			self::FOLD_HANDLE,
			'(function(){function f(e){return e.target.closest&&e.target.closest(".acrwd-redeem-toggle");}'
			. 'document.addEventListener("click",function(e){var t=f(e);if(!t)return;e.preventDefault();var p=document.getElementById(t.getAttribute("aria-controls"));if(!p)return;'
			. 'var o=p.hidden;p.hidden=!o;t.setAttribute("aria-expanded",o?"true":"false");if(o){var i=p.querySelector("input:not([type=hidden])");if(i)i.focus();}},true);'
			. 'document.addEventListener("keydown",function(e){if(" "!==e.key)return;var t=f(e);if(t){e.preventDefault();t.click();}},true);})();'
		);
	}

	/**
	 * Cuántos puntos ganaría este carrito, o 0 cuando no corresponde prometer nada (invitado —el
	 * invitado no gana—, earning apagado, carrito vacío, cliente bloqueado o rol que no gana).
	 *
	 * 🔴 tienda/T-04 (la parte de W4, traspaso de W3). Era un PARCHE que sumaba
	 * `points_for_amount()` por línea y prometía de menos (sin el multiplicador por rol). Ahora es la
	 * estimación de carrito única de W1 (`EarningCalculator::points_for_cart()`: la base del pedido,
	 * la oferta, el IVA, «sin puntos sobre puntos» y el rol), más los multiplicadores de tier y
	 * campaña que Pro sabe estimar sin un pedido (`acrwd_estimate_multiplier`).
	 */
	public function earn_estimate(): int {
		$settings = $this->settings->get();
		$cart     = function_exists( 'WC' ) ? WC()->cart : null;
		if ( null === $this->calculator || ! $settings->earning_enabled || ! is_user_logged_in() || null === $cart || $cart->is_empty() ) {
			return 0;
		}
		$user_id = get_current_user_id();
		// A-07 (1.6.0): un cliente bloqueado o con un rol que no gana (`earning_roles`) recibe 0 al pagar;
		// no se le promete nada.
		if ( $this->wallet->is_blocked( $user_id ) || ! $this->wallet->role_can_earn( $user_id ) ) {
			return 0;
		}
		return self::estimate_multiplier( $this->calculator->points_for_cart( $cart, $user_id ), $user_id );
	}

	/**
	 * Los multiplicadores que se pueden ESTIMAR sin un pedido: el tier del cliente y la campaña
	 * vigente (listeners Pro). Una regla de ganancia con condiciones sobre el pedido no se puede
	 * estimar y no entra: la promesa puede quedar corta, nunca larga.
	 *
	 * `acrwd_estimate_multiplier` es API pública: catalogado en HelpPage y en el readme desde 1.4.0.
	 */
	public static function estimate_multiplier( int $points, int $user_id ): int {
		if ( $points <= 0 ) {
			return 0;
		}
		/**
		 * Multiplicadores de una ESTIMACIÓN (ficha, «ganarás X»), sin pedido.
		 *
		 * @hook acrwd_estimate_multiplier filter ( int $points, int $user_id )
		 */
		return max( 0, (int) apply_filters( 'acrwd_estimate_multiplier', $points, $user_id ) );
	}

	/**
	 * La línea que nombra los multiplicadores de una estimación («Includes Silver 1.25× · Loyalty
	 * month 1.5×»), o '' si no hay ninguno (wp-ui-auditor/U-22, W6): la cifra de «ganarás X» incluye
	 * el tier y la campaña, y junto a «1 point for every $1» no se podía reconciliar. Texto plano: la
	 * ficha, el carrito clásico, el checkout clásico y el de Bloques la muestran igual.
	 *
	 * @internal acrwd_estimate_multiplier_labels — el seam entre esta clase y los dos listeners Pro de la
	 *           estimación (TierProgressRenderer, ProShortcodes): cada uno agrega el nombre de SU
	 *           multiplicador, formateado con multiplier_label(). No es API pública todavía (1.4.0):
	 *           si se abre, entra al catálogo de HelpPage y al readme.
	 *
	 * @param int[] $product_ids Productos de la estimación, para nombrar su override (coord/V-02).
	 */
	public static function multipliers_text( int $user_id, array $product_ids = array() ): string {
		$labels = self::multiplier_labels( $user_id, $product_ids );
		if ( array() === $labels ) {
			return '';
		}
		/* translators: %s: the multipliers included in the estimate, e.g. "Silver 1.25× · Loyalty month 1.5×". */
		return sprintf( __( 'Includes %s', 'australcode-points-rewards' ), implode( ' · ', $labels ) );
	}

	/**
	 * La misma línea en HTML, cada multiplicador en su `<span class="acrwd-points-part">` (U-09: en la fila
	 * «Points» de los totales clásicos una parte no se corta entre «Silver» y «1.25×»). Ya escapada.
	 *
	 * @param int[] $product_ids
	 */
	public static function multipliers_html( int $user_id, array $product_ids = array() ): string {
		$labels = self::multiplier_labels( $user_id, $product_ids );
		if ( array() === $labels ) {
			return '';
		}
		$spans = array_map( static fn ( string $l ): string => '<span class="acrwd-points-part">' . esc_html( $l ) . '</span>', $labels );
		/* translators: %s: the multipliers included in the estimate, e.g. "Silver 1.25× · Loyalty month 1.5×". */
		return sprintf( esc_html__( 'Includes %s', 'australcode-points-rewards' ), implode( ' · ', $spans ) );
	}

	/**
	 * Las etiquetas de los multiplicadores de una estimación, limpias (acrwd_estimate_multiplier_labels).
	 *
	 * @param int[] $product_ids
	 * @return string[]
	 */
	private static function multiplier_labels( int $user_id, array $product_ids ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$labels = apply_filters( 'acrwd_estimate_multiplier_labels', array(), $user_id, array_map( 'intval', $product_ids ) );
		return array_values(
			array_filter(
				array_map( static fn ( $l ): string => is_scalar( $l ) ? trim( (string) $l ) : '', is_array( $labels ) ? $labels : array() ),
				static fn ( string $l ): bool => '' !== $l
			)
		);
	}

	/**
	 * Las etiquetas de los multiplicadores CORE de la estimación (coord/V-02): el del rol (Free,
	 * `role_earning_multipliers`) con el nombre traducido del rol que lo da, y el override del producto
	 * cuando la estimación es de un producto o un carrito. Los Pro (tier, campaña) los agregan sus
	 * listeners sobre el mismo filtro.
	 *
	 * @param mixed $labels      Etiquetas acumuladas.
	 * @param int   $user_id     Cliente de la estimación.
	 * @param mixed $product_ids Productos de la estimación (la ficha: uno; el carrito: sus líneas).
	 * @return string[]
	 */
	public function core_estimate_labels( $labels, int $user_id, $product_ids = array() ): array {
		$labels = is_array( $labels ) ? array_values( array_map( 'strval', $labels ) ) : array();
		if ( null !== $this->roles && $user_id > 0 ) {
			$m = $this->roles->multiplier_for_user( $user_id );
			if ( abs( $m - 1.0 ) > 0.0001 ) {
				$user  = get_userdata( $user_id );
				$map   = $this->settings->get()->role_earning_multipliers;
				$slug  = '';
				$mejor = 0.0;
				foreach ( false !== $user ? (array) $user->roles : array() as $role ) {
					if ( ( $map[ $role ] ?? 0.0 ) > $mejor ) {
						$mejor = (float) $map[ $role ];
						$slug  = (string) $role;
					}
				}
				$names    = wp_roles()->get_names();
				$nombre   = '' !== $slug && isset( $names[ $slug ] ) ? translate_user_role( $names[ $slug ] ) : __( 'Your account', 'australcode-points-rewards' );
				$labels[] = self::multiplier_label( $nombre, $m );
			}
		}
		$ids = is_array( $product_ids ) ? array_filter( array_map( 'intval', $product_ids ) ) : array();
		if ( null !== $this->overrides && array() !== $ids ) {
			$max = 1.0;
			foreach ( $ids as $pid ) {
				$max = max( $max, $this->overrides->multiplier_for_product( $pid ) );
			}
			if ( $max > 1.0001 ) {
				$labels[] = 1 === count( $ids )
					? self::multiplier_label( __( 'this product', 'australcode-points-rewards' ), $max )
					: self::multiplier_label( __( 'some products', 'australcode-points-rewards' ), $max );
			}
		}
		return $labels;
	}

	/** @return int[] Los productos de las líneas del carrito actual (para nombrar sus overrides). */
	public static function cart_product_ids(): array {
		$ids = array();
		if ( function_exists( 'WC' ) && null !== WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $line ) {
				$ids[] = (int) ( $line['product_id'] ?? 0 );
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/** El nombre de un multiplicador con su factor: «Silver 1.25×» (el formato del badge del tier). */
	public static function multiplier_label( string $name, float $multiplier ): string {
		/* translators: 1: tier or campaign name, 2: its earning multiplier, e.g. 1.25. */
		return sprintf( __( '%1$s %2$s×', 'australcode-points-rewards' ), $name, self::format_multiplier( $multiplier ) );
	}

	/** El multiplicador con los decimales que tiene: 2 → «2», 1,25 → «1,25» (tienda/T-34). */
	public static function format_multiplier( float $m ): string {
		$corto = rtrim( rtrim( number_format( $m, 2, '.', '' ), '0' ), '.' );
		$punto = strpos( $corto, '.' );
		return number_format_i18n( $m, false === $punto ? 0 : strlen( $corto ) - $punto - 1 );
	}

	/**
	 * La frase «ganarás X puntos», con la etiqueta propia de la tienda en singular o plural según
	 * la cifra. Devuelve HTML con `<strong>` (el carrito de Bloques la recibe sin etiquetas).
	 *
	 * Texto visible nuevo, así que pasa por `acrwd_text` (contrato §2.3: W3 aplica el filtro con
	 * el default traducido; el registro y el panel son de W4).
	 *
	 * `acrwd_text` es API pública (contrato §2.3): catalogado en HelpPage y en el readme desde 1.4.0.
	 */
	public function earn_text( int $points ): string {
		$settings = $this->settings->get();
		/* translators: keep the {points} and {points_label} placeholders. */
		$template = (string) apply_filters( 'acrwd_text', __( "You'll earn <strong>{points} {points_label}</strong> with this order.", 'australcode-points-rewards' ), 'earn_line', array( 'points' => $points ) );
		return MessageTemplate::render(
			$template,
			array(
				'{points}'       => esc_html( number_format_i18n( $points ) ),
				'{points_label}' => esc_html( 1 === $points ? $settings->singular_label() : $settings->plural_label() ),
			)
		);
	}

	/**
	 * `[acrwd_earn_line]`: «ganarás X puntos» del carrito actual como párrafo, o nada cuando no
	 * corresponde prometer (invitado, carrito vacío, earning apagado). Dentro de un fragmento que
	 * WooCommerce refresca, la cifra sigue al total.
	 *
	 * Pasa por SurfaceRenderer (superficie `earn-line`, 1.6.0): los hooks del §1 y los atributos
	 * comunes la alcanzan. `text` es la frase de ESTA instancia, con `{points}`, `{points_label}` y
	 * `{value}` (el monto pelado); sin él, el wording de siempre (`earn_line`).
	 *
	 * @param array<string,mixed>|string $atts
	 */
	public function earn_line_shortcode( $atts = array() ): string {
		$atts = shortcode_atts(
			array( 'text' => '' ) + SurfaceRenderer::COMMON,
			is_array( $atts ) ? $atts : array(),
			'acrwd_earn_line'
		);
		$points = $this->earn_estimate();
		if ( $points <= 0 ) {
			return '';
		}
		return $this->surface->render(
			'earn-line',
			$atts,
			fn ( array $a ): array => array(
				'points'  => $points,
				'message' => $this->earn_line_message( $points, is_string( $a['text'] ?? null ) ? $a['text'] : '' ),
			),
			array( 'acfk', 'acrwd-scope', 'acrwd-earn-line' ),
			array( SurfaceRenderer::class, 'print_paragraph' )
		);
	}

	/** La frase de la línea: el `text` de la instancia con sus marcadores, o earn_text(). */
	private function earn_line_message( int $points, string $text ): string {
		if ( '' === trim( $text ) ) {
			return $this->earn_text( $points );
		}
		$settings = $this->settings->get();
		return SurfaceRenderer::message(
			$text,
			array(
				'{points}'       => esc_html( number_format_i18n( $points ) ),
				'{points_label}' => esc_html( 1 === $points ? $settings->singular_label() : $settings->plural_label() ),
				'{value}'        => ProductPointsHook::money( $settings, $this->redemption, $points ),
			)
		);
	}

	/**
	 * Una fila `tr.acrwd-earn-line` para la tabla de totales del carrito clásico y la de revisión
	 * del checkout clásico (las dos son th + td; el td lleva `data-title` para la vista móvil).
	 */
	public function render_earn_row(): void {
		$points = $this->earn_estimate();
		if ( $points <= 0 ) {
			return;
		}
		$settings = $this->settings->get();
		$label    = $settings->plural_label();
		$heading  = HistoryPresenter::capitalize( $label );
		$parts    = self::multipliers_html( get_current_user_id(), self::cart_product_ids() );
		$parts    = '' !== $parts ? '<br><span class="acrwd-points-parts">' . $parts . '</span>' : '';
		echo '<tr class="acrwd-earn-line"><th>' . esc_html( $heading ) . '</th><td data-title="' . esc_attr( $heading ) . '">' . wp_kses_post( $this->earn_text( $points ) ) . $parts . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- multipliers_html() escapa cada pieza.
	}

	/**
	 * El control de canje server-side (carrito clásico; el checkout clásico lo reutiliza). Postea
	 * a la MISMA página (PRG en handle_apply): nunca a `admin-post.php`, donde WC no arma sesión.
	 *
	 * @param string $surface Una clave de `SURFACES`: su clase y su pliegue (el checkout clásico, U-21).
	 * @param array{type:string,text:string}|null $notice El acuse a mostrar adentro (respuesta AJAX).
	 */
	private function render_redeem_control( string $surface, ?array $notice = null ): void {
		$this->print_control( $surface, $this->redeemable_summary(), $notice );
	}

	/**
	 * Dónde está `[acrwd_redeem]` (o su bloque, o su elemento de Bricks), para pintar el control que
	 * corresponde ahí (1.6.0, fase 2b): `checkout-inline` en el checkout —que ya es un `<form>`,
	 * también el de Bricks v2: una tarjeta con su propio `<form>` quedaba anidada—, `cart` en el
	 * carrito, o '' en el resto (Mi cuenta, una página suelta: la tarjeta con su formulario).
	 *
	 * La página de gracias es parte del checkout para WooCommerce, pero ahí no hay carrito ni form.
	 */
	public static function redeem_context(): string {
		if ( function_exists( 'is_checkout' ) && is_checkout() && ! ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) {
			return 'checkout-inline';
		}
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return 'cart';
		}
		return '';
	}

	/**
	 * El control del carrito o el del checkout «junto al pago» (sin `<form>`, por AJAX) como la
	 * superficie `redeem` de un shortcode, bloque o elemento de Bricks: el MISMO render y la misma
	 * escritura que los hooks de WooCommerce, más los atributos del contrato (`class`, `variant`,
	 * `align`, `accent`, `icon` en la raíz; `title` y `heading_level` como título; `button_text`;
	 * `layout`) y los hooks del §1. Los atributos viajan en `data-atts` para que la respuesta AJAX
	 * pinte el mismo control (handle_ajax()).
	 *
	 * @param string                              $surface `cart` o `checkout-inline`.
	 * @param array<string,mixed>                 $atts    Los del shortcode (`shortcode_atts()` ya corrió).
	 * @param array{type:string,text:string}|null $notice  El acuse (respuesta AJAX).
	 */
	public function surface_html( string $surface, array $atts, ?array $notice = null ): string {
		$surface = 'checkout-inline' === $surface ? 'checkout-inline' : 'cart';
		// Ya hay un control en la página (el automático se imprimió antes, u otro explícito): nunca dos
		// (render_automatic() dice quién gana). La respuesta AJAX trae su acuse y siempre se pinta.
		if ( $this->control_printed && null === $notice ) {
			return '';
		}
		$summary = null;
		$html    = $this->surface->render(
			'redeem',
			$atts,
			function () use ( &$summary, $notice, $surface ): ?array {
				$summary = $this->redeemable_summary();
				return null === $summary && null === $notice ? null : array( 'context' => $surface );
			},
			array_merge( array( 'acfk', 'acrwd-scope', 'acfk-stack' ), explode( ' ', self::SURFACES[ $surface ][0] ) ),
			function ( array $vars ) use ( &$summary, $notice, $surface, $atts ): void {
				$a     = is_array( $vars['atts'] ?? null ) ? $vars['atts'] : array();
				$level = max( 2, min( 4, absint( $a['heading_level'] ?? 2 ) ) );
				$this->print_control(
					$surface,
					$summary,
					$notice,
					array(
						'classes'     => (string) $vars['classes'],
						'style'       => (string) ( $vars['style'] ?? '' ),
						'icon'        => (string) ( $vars['icon'] ?? '' ),
						'heading'     => SurfaceRenderer::plain( $a['title'] ?? '' ),
						'heading_tag' => 'h' . $level,
						'apply'       => SurfaceRenderer::plain( $a['button_text'] ?? '' ),
						'stacked'     => 'stacked' === SurfaceRenderer::enum( $a['layout'] ?? 'row', array( 'stacked' ) ),
						'atts'        => self::presentation_atts( $atts ),
					)
				);
			}
		);
		if ( '' !== $html ) {
			$this->control_printed = true;
		}
		return $html;
	}

	/**
	 * Los atributos de presentación no vacíos, como texto: lo que viaja en `data-atts` y vuelve en
	 * el AJAX. Se vuelven a validar al pintar (SurfaceRenderer y `plain()`), así que un `data-atts`
	 * editado a mano no saca nada que el shortcode no pudiera sacar.
	 *
	 * @param array<mixed> $atts
	 * @return array<string,string>
	 */
	public static function presentation_atts( array $atts ): array {
		$out = array();
		foreach ( self::PRESENTATION_ATTS as $key => $default ) {
			$value = $atts[ $key ] ?? '';
			if ( is_scalar( $value ) && '' !== trim( (string) $value ) && $default !== (string) $value ) {
				$out[ $key ] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * El control, con la raíz de siempre (los hooks de WooCommerce) o con la de una superficie
	 * (surface_html()): sus clases, su `style`, su icono, su título y el texto de su botón.
	 *
	 * @param string                                                                                                       $surface Una clave de `SURFACES`.
	 * @param array{balance:int,max:int,amount:float,label:string,stranded:bool,stranded_points:int,min_points:int}|null $summary redeemable_summary().
	 * @param array{type:string,text:string}|null                                                                          $notice  El acuse (respuesta AJAX).
	 * @param array<string,mixed>                                                                                          $root    La raíz de una superficie; vacío = la de siempre.
	 */
	private function print_control( string $surface, ?array $summary, ?array $notice, array $root = array() ): void {
		[ $wrapper_class, $fold ] = self::SURFACES[ $surface ] ?? self::SURFACES['cart'];
		$classes                  = is_string( $root['classes'] ?? null ) ? $root['classes'] : '';
		$base                     = '' !== $classes ? $classes : 'acfk acrwd-scope acfk-stack ' . $wrapper_class;
		$atts                     = is_array( $root['atts'] ?? null ) ? self::presentation_atts( $root['atts'] ) : array();
		if ( null === $summary ) {
			// Sin nada que canjear, el control desaparece; pero si la respuesta trae un acuse (se
			// quitó el canje y ya no hay saldo, por ejemplo) se deja el acuse en su lugar.
			if ( null !== $notice ) {
				echo '<div class="' . esc_attr( $base ) . '"' . self::style_attr( $root ) . ' ' . $this->box_attrs( $surface, $atts ) . '>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- style_attr() y box_attrs() escapan.
					. $this->notice_html( $notice ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- notice_html() escapa.
				$this->enqueue_inline_script();
			}
			return;
		}

		$max    = $summary['max'];
		$inline = 'checkout-inline' === $surface;

		// FU-102 escape hatch: the store minimum moved above what this cart can redeem
		// while a redemption was already applied. Offer the way out and nothing else —
		// the input and Apply/Update would post a value quote() now rejects.
		if ( ! empty( $summary['stranded'] ) ) {
			$stranded = '' !== $classes ? $classes . ' acfk-msg acfk-msg--error' : 'acfk acrwd-scope acfk-msg acfk-msg--error ' . $wrapper_class;
			echo '<div class="' . esc_attr( $stranded ) . '"' . self::style_attr( $root ) . ' ' . $this->box_attrs( $surface, $atts ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- style_attr() y box_attrs() escapan.
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: minimum number of points required to redeem, already formatted. */
						__( 'This redemption no longer meets the store minimum of %s. Remove it to continue.', 'australcode-points-rewards' ),
						number_format_i18n( $summary['min_points'] )
					)
				)
			);
			$this->open_form( $inline );
			echo '<button type="' . ( $inline ? 'button' : 'submit' ) . '" name="acrwd_points" value="0" formnovalidate data-acrwd-submit class="' . esc_attr( RedeemFormRenderer::button_class() ) . '">' . esc_html__( 'Remove', 'australcode-points-rewards' ) . '</button>';
			echo $inline ? '</div>' : '</form>';
			echo '</div>';
			$this->enqueue_inline_script();
			return;
		}

		// Lo APLICADO de verdad, recortado por el mismo quote del fee, y no la sesión cruda: si
		// el tope bajó (menos unidades, otro cupón) la sesión puede quedar sobre `max`, y un
		// input con value > max deja el form entero `:invalid` (tienda/T-10).
		$applied = $this->session->applied_points();

		$message = $this->offer_html( $summary );

		$input_id = wp_unique_id( 'acrwd-points-' );

		// `acfk acrwd-scope` = Frontend Kit marker (frontend-kit.md). En el carrito, sin `acfk-msg`: es
		// una sección del panel de totales, no un aviso (ui/U-11). En el checkout clásico SÍ es un
		// aviso, plegado: la línea con la oferta y el disparador, y el formulario en su panel (U-21).
		echo '<div class="' . esc_attr( $base ) . '"' . self::style_attr( $root ) . ' ' . $this->box_attrs( $surface, $atts ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- style_attr() y box_attrs() escapan.
		if ( null !== $notice ) {
			echo $this->notice_html( $notice ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- notice_html() escapa.
		}
		// El título y el icono de una superficie (`title`, `heading_level`, `icon`); sin título, el
		// icono va al comienzo de la oferta. El SVG es el fijo de SurfaceRenderer::icon_svg().
		$icon    = is_string( $root['icon'] ?? null ) ? $root['icon'] : '';
		$heading = is_string( $root['heading'] ?? null ) ? $root['heading'] : '';
		if ( '' !== $heading ) {
			$tag = in_array( $root['heading_tag'] ?? '', array( 'h2', 'h3', 'h4' ), true ) ? (string) $root['heading_tag'] : 'h2';
			echo '<' . esc_html( $tag ) . ' class="acfk-card__title">' . $icon . esc_html( $heading ) . '</' . esc_html( $tag ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $icon es el SVG fijo de SurfaceRenderer::icon_svg().
			$icon = '';
		}
		if ( $fold ) {
			$panel_id = wp_unique_id( 'acrwd-checkout-redeem-' );
			/* translators: %s: points label (plural), e.g. "points". */
			$toggle = $applied > 0 ? __( 'Change', 'australcode-points-rewards' ) : sprintf( __( 'Use %s', 'australcode-points-rewards' ), $this->settings->get()->plural_label() );
			echo '<p class="acfk-msg">' . $icon . wp_kses_post( $applied > 0 ? $this->applied_html( $applied ) : $message ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $icon es el SVG fijo de SurfaceRenderer::icon_svg().
				. ' <a href="#' . esc_attr( $panel_id ) . '" class="acrwd-redeem-toggle" role="button" aria-controls="' . esc_attr( $panel_id ) . '" aria-expanded="false">' . esc_html( $toggle ) . '</a></p>';
			echo '<div id="' . esc_attr( $panel_id ) . '" class="acrwd-redeem-panel" hidden>';
			$this->enqueue_fold_script();
		} else {
			echo '<p>' . $icon . wp_kses_post( $message ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $icon es el SVG fijo de SurfaceRenderer::icon_svg().
		}
		$this->open_form( $inline, ! empty( $root['stacked'] ) );
		$label = $this->settings->get()->plural_label();
		/* translators: %s: points label (plural), e.g. "points". The sentence is capitalized after the substitution. */
		$input_label = HistoryPresenter::capitalize( sprintf( __( '%s to use', 'australcode-points-rewards' ), $label ) );
		$propio      = is_string( $root['apply'] ?? null ) ? $root['apply'] : '';
		/* translators: %s: points label (plural), e.g. "points". */
		$apply = '' !== $propio ? $propio : sprintf( __( 'Apply %s', 'australcode-points-rewards' ), $label );
		if ( $applied > 0 ) {
			// Con puntos ya aplicados el botón actualiza: `button_text` es el texto de aplicar.
			$apply = __( 'Update', 'australcode-points-rewards' );
		}
		$type = $inline ? 'button' : 'submit';
		// Label VISIBLE (tienda/T-33) y los botones con la piel del tema (ADR-008, tienda/T-20). Sin
		// <form> (adentro del checkout) el input no lleva `name`: no viaja con el pedido.
		echo '<label class="acrwd-field-label" for="' . esc_attr( $input_id ) . '">' . esc_html( $input_label ) . '</label>';
		echo '<input type="number" id="' . esc_attr( $input_id ) . '"' . ( $inline ? '' : ' name="acrwd_points"' ) . ' min="0" max="' . esc_attr( (string) $max ) . '" step="1" value="' . esc_attr( (string) ( $applied > 0 ? min( $applied, $max ) : $max ) ) . '" /> ';
		echo '<button type="' . esc_attr( $type ) . '" data-acrwd-submit class="' . esc_attr( RedeemFormRenderer::button_class() ) . '">' . esc_html( $apply ) . '</button>';
		if ( $this->session->session_points() > 0 ) {
			// `formnovalidate`: quitar el canje no puede depender de que el número del input
			// valide contra un tope que ya cambió (tienda/T-10).
			echo ' <button type="' . esc_attr( $type ) . '" name="acrwd_points" value="0" formnovalidate data-acrwd-submit class="acrwd-remove">' . esc_html__( 'Remove', 'australcode-points-rewards' ) . '</button>';
		}
		echo ( $inline ? '</div>' : '</form>' ) . ( $fold ? '</div>' : '' ) . '</div>';
		$this->enqueue_inline_script();
		FrontendAssets::ensure();
	}

	/**
	 * El `style` de la raíz de una superficie (el atributo `accent`), ya escapado, o ''.
	 *
	 * @param array<string,mixed> $root
	 */
	private static function style_attr( array $root ): string {
		$style = is_string( $root['style'] ?? null ) ? $root['style'] : '';
		return '' !== $style ? ' style="' . esc_attr( $style ) . '"' : '';
	}

	/**
	 * Abre el contenedor de los campos: un <form> que postea a la misma página (PRG) o, adentro del
	 * checkout, un <div> que sólo maneja el script.
	 *
	 * @param bool $stacked `layout="stacked"` de una superficie: campo y botón en columna.
	 */
	private function open_form( bool $inline, bool $stacked = false ): void {
		$clase = 'acfk-row acrwd-redeem-form' . ( $stacked ? ' acrwd-l-stacked' : '' );
		if ( $inline ) {
			echo '<div class="' . esc_attr( $clase ) . '" data-acrwd-inline>';
			return;
		}
		echo '<form method="post" class="' . esc_attr( $clase ) . '">';
		wp_nonce_field( 'acrwd_apply_redemption' );
		echo '<input type="hidden" name="acrwd_action" value="apply_redemption" />';
	}

	/**
	 * Los atributos del contenedor que lee el script del canje sin recarga (ya escapados).
	 *
	 * @param array<string,string> $atts Los de una superficie (surface_html()), que el AJAX devuelve.
	 */
	private function box_attrs( string $surface, array $atts = array() ): string {
		$ajax  = class_exists( '\\WC_AJAX' ) ? \WC_AJAX::get_endpoint( self::AJAX_ACTION ) : '';
		$error = wp_specialchars_decode( $this->rejection_message( '' ), ENT_QUOTES );
		$extra = array() !== $atts ? ' data-atts="' . esc_attr( (string) wp_json_encode( $atts ) ) . '"' : '';
		return 'data-acrwd-redeem="' . esc_attr( $surface ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'acrwd_apply_redemption' ) ) . '" data-ajax="' . esc_url( $ajax ) . '" data-error="' . esc_attr( $error ) . '"' . $extra;
	}

	/**
	 * El acuse VISIBLE del canje adentro del control. No lleva `role`: lo anuncia la región viva propia
	 * de `redeem-inline.js`, que existe antes de que cambie su texto (una región que se inserta ya llena
	 * no se anuncia, y ésta además la reemplaza el refresco de WooCommerce: defecto 2 de 1.6.0).
	 *
	 * @param array{type:string,text:string} $notice
	 */
	private function notice_html( array $notice ): string {
		$error = 'error' === $notice['type'];
		return '<p class="acfk-msg acrwd-redeem-notice ' . ( $error ? 'acfk-msg--error' : 'acfk-msg--success' ) . '" data-acrwd-type="' . ( $error ? 'error' : 'success' ) . '">' . wp_kses_post( $notice['text'] ) . '</p>';
	}

	/**
	 * POST-redirect-GET handler for the redeem forms (cart, classic checkout, My Account
	 * Rewards and the Blocks cart). The form posts back to the page it lives on; this fires
	 * on wp_loaded for any front-end request carrying the marker.
	 */
	public function handle_apply(): void {
		if ( is_admin() || ! isset( $_POST['acrwd_action'] ) || 'apply_redemption' !== $_POST['acrwd_action'] ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			return;
		}
		check_admin_referer( 'acrwd_apply_redemption' );
		$points = isset( $_POST['acrwd_points'] ) ? absint( wp_unslash( $_POST['acrwd_points'] ) ) : 0;

		// La única escritura: guarda lo que el quote deja canjear, y un rechazo NO toca la
		// sesión (antes se guardaba lo pedido pase lo que pase: tienda/T-11, T-11-b).
		$quote = $this->session->set_points( $points );

		// El carrito de Bloques no imprime los avisos de sesión: los imprime el TEMA, y Astra y
		// Bricks no lo hacen (e2e-stf/N-02, medido: el aviso no llegaba ni al HTML). Desde ahí el
		// aviso viaja en la Store API y lo pinta el control; así tampoco sale dos veces en los
		// temas que sí los imprimen (TT5, Storefront).
		$result  = $this->describe_result( $quote );
		$surface = isset( $_POST['acrwd_surface'] ) ? sanitize_key( wp_unslash( $_POST['acrwd_surface'] ) ) : '';
		if ( 'blocks' === $surface ) {
			$this->session->flash_notice( $result['type'], html_entity_decode( wp_strip_all_tags( $result['text'] ), ENT_QUOTES, 'UTF-8' ) );
		} elseif ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $result['text'], $result['type'] );
		}

		$referer = wp_get_referer();
		wp_safe_redirect( false !== $referer ? $referer : ( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url() ) );
		exit;
	}

	/**
	 * Lo que el cliente tiene que leer después de una escritura del canje (HTML ya escapado), o
	 * null cuando no hubo resultado que acusar. Toda salida tiene que SONAR, y lo mismo en todas
	 * las superficies (formularios, checkout de Bloques).
	 *
	 * @param RedemptionQuote|null $quote Lo que devolvió RedemptionSession::set_points() (null = «Quitar»).
	 * @return array{type:string,text:string}
	 */
	public function describe_result( ?RedemptionQuote $quote ): array {
		if ( null === $quote ) {
			// «Quitar» siempre se acusa: el botón sólo se pinta con un canje aplicado, y si la
			// sesión lo perdió entre la página y el clic (e2e-stf/N-05: el runner async de Action
			// Scheduler reescribe la sesión del cliente) el estado final —nada aplicado— es
			// exactamente lo que dice el aviso. Callar dejaba al cliente sin saber si funcionó.
			return array(
				'type' => 'success',
				'text' => $this->removal_message(),
			);
		}
		if ( $quote->valid ) {
			// Se nombra `$quote->points`, no lo pedido: el quote clampea al saldo, al carrito y
			// al tope porcentual, así que quien pidió 900 puede haber gastado 500.
			return array(
				'type' => 'success',
				'text' => $this->success_message( $quote->points, $quote->amount ),
			);
		}
		return array(
			'type' => 'error',
			'text' => $this->rejection_message( $quote->reason ),
		);
	}

	/**
	 * El aviso del camino feliz. Recibe los puntos YA clampeados por el quote y el
	 * descuento resultante, porque las dos cifras son las que el cliente va a ver en
	 * el total: decir cuántos puntos se fueron y cuánto bajó la cuenta es lo que
	 * convierte un cambio de copy en un acuse de recibo.
	 */
	private function success_message( int $points, float $amount ): string {
		$settings = $this->settings->get();
		/* translators: keep the {points}, {points_label} and {discount} placeholders. */
		$template = (string) apply_filters( 'acrwd_text', __( 'Done — you redeemed {points} {points_label} for {discount} off this order.', 'australcode-points-rewards' ), 'redeem_success', array( 'points' => $points ) );
		return MessageTemplate::render(
			$template,
			array(
				'{points}'       => esc_html( number_format_i18n( $points ) ),
				'{points_label}' => esc_html( 1 === $points ? $settings->singular_label() : $settings->plural_label() ),
				'{discount}'     => wp_kses_post( wc_price( $amount ) ),
			)
		);
	}

	/** Quitar el canje también es un resultado del formulario, y también se acusa. */
	private function removal_message(): string {
		return sprintf(
			/* translators: %s: points label (plural). */
			esc_html__( 'Your %s were removed from this order.', 'australcode-points-rewards' ),
			esc_html( $this->settings->get()->plural_label() )
		);
	}

	/**
	 * Turns a quote rejection reason into something the shopper can act on. The
	 * raw reason is an internal machine code ({@see RedemptionQuote::invalid()});
	 * printing it would be the same silent failure with extra steps.
	 */
	private function rejection_message( string $reason ): string {
		switch ( $reason ) {
			case 'below_minimum':
				return sprintf(
					/* translators: 1: minimum amount of points the store requires per redemption, 2: points label (plural). */
					esc_html__( 'You need at least %1$s %2$s before you can redeem on this store.', 'australcode-points-rewards' ),
					esc_html( number_format_i18n( $this->settings->get()->min_points_to_redeem ) ),
					esc_html( $this->settings->get()->plural_label() )
				);
			case 'user_blocked':
			case 'role_not_allowed':
				return esc_html__( 'Point redemption is unavailable on your account. Please contact us.', 'australcode-points-rewards' );
			case 'redemption_disabled':
				return esc_html__( 'Point redemption is currently switched off in this store.', 'australcode-points-rewards' );
			case 'nothing_to_redeem':
				return esc_html__( 'There is nothing to redeem on this cart right now.', 'australcode-points-rewards' );
			case 'zero_amount':
				return sprintf(
					/* translators: %s: points label (plural). */
					esc_html__( 'That many %s is not worth a discount yet — try a larger amount.', 'australcode-points-rewards' ),
					esc_html( $this->settings->get()->plural_label() )
				);
			default:
				return sprintf(
					/* translators: %s: points label (plural). */
					esc_html__( 'We could not apply your %s to this order. Please try again.', 'australcode-points-rewards' ),
					esc_html( $this->settings->get()->plural_label() )
				);
		}
	}
}

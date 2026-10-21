<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * The redeem control for the Blocks cart (default since WooCommerce 8.3), which
 * never fires woocommerce_before_cart_totals and so never got the classic form.
 *
 * Until now the Blocks cart only got a store notice naming the My Account page,
 * so redeeming meant: read the notice → leave the cart → My Account → Rewards →
 * Apply → come back. Five navigations at the exact moment the shopper has already
 * decided to buy. The money path was never the gap — RedemptionCartHook already
 * covers Blocks via woocommerce_store_api_checkout_order_processed. The control was.
 *
 * Two halves, and the split is deliberate:
 *
 * - The DATA is a Store API cart extension. It has to be, not for elegance: the
 *   Blocks cart changes quantities over AJAX without reloading, so anything
 *   localized into the page at print time goes stale the moment the shopper edits
 *   the cart, and the redeemable maximum depends on the subtotal. Riding the cart
 *   response means the figure is recomputed by the same server code on every cart
 *   mutation. The alternative — recomputing the cap in JS — would fork the
 *   business rule into a second language.
 * - The CONTROL is a plain form POST back to CartPointsNotice::handle_apply(),
 *   the same handler the classic cart uses. No second write surface, no new nonce
 *   contract, no Store API mutation to keep in sync. It costs a page load, which
 *   is exactly what the classic cart costs today.
 *
 * The CHECKOUT of Blocks (D4, tienda/T-04) mounts the same component, but there the
 * control is NOT a form: the Blocks checkout is itself a <form>, and one inside would be
 * nested. It writes through `extensionCartUpdate` → the Store API update callback registered
 * here (namespace `acrwd`) → RedemptionSession, the same session every other surface writes.
 * The cart keeps its form POST (a page load, the same handler as the classic cart).
 *
 * The script is enqueued when the cart or checkout BLOCK RENDERS (`render_block_*`), not when
 * the page's post_content contains it: a Blocks cart placed in an FSE `page-cart` template or
 * rendered by a builder never showed the control (tienda/T-23).
 *
 * No build step (CLAUDE.md §Stack): the view is wp.element.createElement over the
 * wc-blocks-checkout slot fill, the same hand-authored idiom as assets/blocks/*.
 */
final class CartRedeemBlock {

	public const HANDLE = 'acrwd-cart-redeem';

	/** Store API extension namespace — the key our data hangs off cart.extensions. */
	public const EXTENSION_NAMESPACE = 'acrwd';

	public function __construct( private readonly CartPointsNotice $notice ) {
	}

	public function register(): void {
		// woocommerce_blocks_loaded ya disparó cuando llegamos: WooCommerce carga
		// Blocks en plugins_loaded:10 y este plugin arranca en plugins_loaded:20
		// (ver el boot del main file, que espera a WooCommerce a propósito). Colgarse
		// del hook sin más deja el callback ahí para siempre sin ejecutarse — el
		// modo de falla es MUDO: sin error, sin warning, y cart.extensions llega
		// vacío, así que el control simplemente no aparece y parece un problema de
		// JS. Verificado en el sandbox con did_action() antes de escribir esto.
		if ( did_action( 'woocommerce_blocks_loaded' ) > 0 ) {
			$this->register_store_api_data();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $this, 'register_store_api_data' ) );
		}
		add_filter( 'render_block_woocommerce/cart', array( $this, 'enqueue_on_render' ), 10, 2 );
		add_filter( 'render_block_woocommerce/checkout', array( $this, 'enqueue_on_render' ), 10, 2 );
	}

	/**
	 * Encola el control cuando el bloque de carrito o de checkout se RENDERIZA, venga de donde
	 * venga (post_content, plantilla FSE, un builder que llama a do_blocks). Antes se gateaba con
	 * `has_block( 'woocommerce/cart', get_post() )`, y en una plantilla `page-cart` editada la
	 * página está vacía: sin control, sin log, y la Store API respondiendo `redeemable:true`
	 * (tienda/T-23).
	 *
	 * Elegibilidad de PÁGINA, no de este carrito (FU-201): basta un cliente logueado. El
	 * componente decide con los datos vivos de la Store API qué mostrar (el canje, la línea
	 * «ganarás X», o nada), porque el carrito de Bloques muta sin recargar. Al invitado no se le
	 * encola: no canjea y no gana.
	 *
	 * @param string              $content HTML del bloque.
	 * @param array<string,mixed> $block   El bloque parseado.
	 */
	public function enqueue_on_render( string $content, array $block ): string {
		if ( is_user_logged_in() ) {
			$this->enqueue( 'woocommerce/checkout' === ( $block['blockName'] ?? '' ) ? 'checkout' : 'cart' );
		}
		return $content;
	}

	/**
	 * Hangs the redeemable figures off the Store API cart response so they are
	 * recomputed server-side on every cart mutation.
	 */
	public function register_store_api_data(): void {
		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			woocommerce_store_api_register_update_callback(
				array(
					'namespace' => self::EXTENSION_NAMESPACE,
					'callback'  => array( $this, 'store_api_update' ),
				)
			);
		}

		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => self::EXTENSION_NAMESPACE,
				'data_callback'   => array( $this, 'cart_extension_data' ),
				'schema_callback' => array( $this, 'cart_extension_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * La escritura del checkout de Bloques (`extensionCartUpdate`, namespace `acrwd`): la misma
	 * sesión y la misma regla que el formulario (RedemptionSession::set_points()). La Store API
	 * recalcula el carrito después, así que el fee y la línea «ganarás X» vuelven al día en la
	 * misma respuesta.
	 *
	 * @param mixed $data `{ points: int }` del cliente.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException Sin sesión iniciada.
	 */
	public function store_api_update( $data ): void {
		if ( ! is_user_logged_in() ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'acrwd_login_required',
				esc_html__( 'Log in to redeem your points.', 'australcode-points-rewards' ),
				403
			);
		}
		$points = is_array( $data ) ? absint( $data['points'] ?? 0 ) : 0;
		$quote  = $this->notice->session()->set_points( $points );
		$result = $this->notice->describe_result( $quote );
		$this->notice->session()->flash_notice( $result['type'], self::plain( $result['text'] ) );
	}

	/** La etiqueta propia de los puntos en plural. */
	private function notice_label_plural(): string {
		return $this->notice->points_label_plural();
	}

	/** Texto plano para React desde el HTML que arman los mensajes (entidades incluidas). */
	private static function plain( string $html ): string {
		return html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Una frase compuesta (HTML de los mensajes) en partes de texto plano, con la negrita marcada:
	 * React no recibe HTML, y la oferta del carrito de Bloques perdía el `<strong>` de «1,940 points»
	 * que tiene el clásico (wp-ui-auditor/U-14-b, W6). Concatenadas dicen lo mismo que `plain()`.
	 *
	 * @return array<int,array{text:string,strong:bool}>
	 */
	public static function parts( string $html ): array {
		$out    = array();
		$trozos = preg_split( '#(<strong\b[^>]*>.*?</strong>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		foreach ( false !== $trozos ? $trozos : array( $html ) as $trozo ) {
			// Sin trim (a diferencia de plain()): los espacios alrededor de la negrita son parte de la frase.
			$texto = html_entity_decode( wp_kses( $trozo, array() ), ENT_QUOTES, 'UTF-8' );
			if ( '' !== $texto ) {
				$out[] = array(
					'text'   => $texto,
					'strong' => 1 === preg_match( '#^<strong\b#i', $trozo ),
				);
			}
		}
		return $out;
	}

	/**
	 * La cifra y la frase de «ganarás X puntos» (0 y '' cuando no corresponde), y la línea de los
	 * multiplicadores que la componen (U-22, W6).
	 *
	 * @return array{earnPoints:int,earnText:string,earnParts:string}
	 */
	private function earn_data(): array {
		$points = $this->notice->earn_estimate();
		return array(
			'earnPoints' => $points,
			'earnText'   => $points > 0 ? self::plain( $this->notice->earn_text( $points ) ) : '',
			'earnParts'  => $points > 0 ? CartPointsNotice::multipliers_text( get_current_user_id(), CartPointsNotice::cart_product_ids() ) : '',
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function cart_extension_data(): array {
		$summary = $this->notice->redeemable_summary();
		// El resultado del último canje (formulario del carrito o checkout de Bloques), retirado
		// una sola vez: lo pinta el control, no el tema (e2e-stf/N-02).
		$notice = $this->notice->session()->take_notice();
		if ( null === $summary ) {
			return array_merge(
				array(
					'redeemable' => false,
					'notice'     => $notice,
				),
				$this->earn_data()
			);
		}

		$applied = $this->notice->applied_points();
		$lead    = $applied > 0 ? $this->notice->applied_html( $applied ) : $this->notice->offer_html( $summary );

		return $this->earn_data() + array(
			'redeemable'     => true,
			// La frase que abre el panel, compuesta en el servidor: la oferta (msg_cart o
			// `acrwd_text` redeem_offer, la misma del clásico) o lo aplicado, con el plural de
			// lo APLICADO (tienda/T-35, T-13, ui/U-14). Texto plano: React lo escapa.
			'lead'           => self::plain( $lead ),
			'leadParts'      => self::parts( $lead ),
			'notice'         => $notice,
			// FU-102: the entry precondition no longer holds but applied state exists.
			// The block must render the way out ONLY — an input capped below the store
			// minimum plus an Apply the server rejects is the exact FU-002 defect.
			// `applied` cannot carry this: after FU-101 the quote rejects, so
			// applied_points() reads 0 here. The raw session is what the shopper must clear.
			'stranded'       => ! empty( $summary['stranded'] ),
			'strandedPoints' => (int) $summary['stranded_points'],
			'minPoints'      => (int) $summary['min_points'],
			'balance'        => $summary['balance'],
			'max'            => $summary['max'],
			'applied'        => $applied,
			'label'          => $summary['label'],
			// La etiqueta propia en plural, para el botón y el label del campo (tienda/T-17), y la
			// clase de botón del tema de bloques (ADR-008, tienda/T-20).
			'labelPlural'    => $this->notice_label_plural(),
			'buttonClass'    => RedeemFormRenderer::button_class(),
			// Formateados en el servidor por el MISMO motivo que `amount`: acá se
			// conoce el locale, y number_format_i18n ya se usa en las otras 72
			// superficies del plugin — este camino de Bloques era la única excepción,
			// así que el carrito imprimía "12680 points" junto a "$11,960.00".
			// Los enteros crudos de arriba se conservan a propósito: son valores de
			// CONTROL (defaultValue, max y la key del remount). Solo se agrega la
			// forma para MOSTRAR; tocar los del input rompería la validación HTML5.
			'balanceLabel'   => number_format_i18n( $summary['balance'] ),
			'appliedLabel'   => number_format_i18n( $applied ),
			'minPointsLabel' => number_format_i18n( (int) $summary['min_points'] ),
			// Pre-formatted server-side: wc_price() carries the store's currency
			// position, separators and decimals, and rebuilding that in JS is how
			// a plugin ends up showing "$1.234,5" on a store that writes "1.234,50 $".
			// El decode NO es cosmética: wc_price() emite el símbolo como entidad
			// (`&#36;`), strip_tags la deja intacta y React escapa el texto que
			// recibe, así que sin esto el carrito mostraría "&#36;74.20" literal.
			'amount'         => html_entity_decode( wp_strip_all_tags( wc_price( $summary['amount'] ) ), ENT_QUOTES, 'UTF-8' ),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function cart_extension_schema(): array {
		return array(
			'redeemable'     => array(
				'description' => __( 'Whether the current customer has points to redeem on this cart.', 'australcode-points-rewards' ),
				'type'        => 'boolean',
				'readonly'    => true,
			),
			'stranded'       => array(
				'description' => __( 'Whether an applied redemption no longer meets the store minimum and can only be removed.', 'australcode-points-rewards' ),
				'type'        => 'boolean',
				'readonly'    => true,
			),
			'strandedPoints' => array(
				'description' => __( 'Points still applied to the cart while below the store minimum.', 'australcode-points-rewards' ),
				'type'        => 'integer',
				'readonly'    => true,
			),
			'minPoints'      => array(
				'description' => __( 'Minimum points the store requires to redeem.', 'australcode-points-rewards' ),
				'type'        => 'integer',
				'readonly'    => true,
			),
			'balance'        => array(
				'description' => __( 'The customer point balance.', 'australcode-points-rewards' ),
				'type'        => 'integer',
				'readonly'    => true,
			),
			'max'            => array(
				'description' => __( 'Most points redeemable against this cart.', 'australcode-points-rewards' ),
				'type'        => 'integer',
				'readonly'    => true,
			),
			'applied'        => array(
				'description' => __( 'Points currently applied to this cart.', 'australcode-points-rewards' ),
				'type'        => 'integer',
				'readonly'    => true,
			),
			'label'          => array(
				'description' => __( 'The configured name for points.', 'australcode-points-rewards' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			'labelPlural'    => array(
				'description' => __( 'The configured name for points, in plural.', 'australcode-points-rewards' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			'buttonClass'    => array(
				'description' => __( 'CSS classes of the theme button for the redeem controls.', 'australcode-points-rewards' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			'amount'         => array(
				'description' => __( 'Formatted discount the maximum is worth.', 'australcode-points-rewards' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			// Los tres pares `*Label` del payload van declarados acá o la Store API
			// los filtra y el carrito imprime "undefined". Son la forma para MOSTRAR
			// de `balance`, `applied` y `minPoints`; los enteros siguen siendo la
			// fuente para los controles del input.
			'balanceLabel'   => array(
				'description' => __( 'The customer point balance, formatted for the store locale.', 'australcode-points-rewards' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			'appliedLabel'   => array(
				'description' => __( 'Points currently applied to this cart, formatted for the store locale.', 'australcode-points-rewards' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			'minPointsLabel' => array(
				'description' => __( 'Minimum points the store requires to redeem, formatted for the store locale.', 'australcode-points-rewards' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			'earnPoints'     => array(
				'description' => __( 'Points this cart is estimated to earn for the current customer (0 when nothing is promised).', 'australcode-points-rewards' ),
				'type'        => 'integer',
				'readonly'    => true,
			),
			'earnText'       => array(
				'description' => __( 'The "you will earn" line for this cart, as plain text.', 'australcode-points-rewards' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			'lead'           => array(
				'description' => __( 'The sentence that opens the redeem panel (the offer, or what is applied), as plain text.', 'australcode-points-rewards' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			'leadParts'      => array(
				'description' => __( 'The opening sentence split into plain-text parts, marking the bold ones: [{text, strong}].', 'australcode-points-rewards' ),
				'type'        => 'array',
				'readonly'    => true,
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'text'   => array( 'type' => 'string' ),
						'strong' => array( 'type' => 'boolean' ),
					),
				),
			),
			'earnParts'      => array(
				'description' => __( 'The multipliers included in the "you will earn" figure, as plain text (empty when none).', 'australcode-points-rewards' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			'notice'         => array(
				'description' => __( 'The result of the last redemption change, shown once by the redeem panel: {type: success|error, text}.', 'australcode-points-rewards' ),
				'type'        => array( 'object', 'null' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * @param string $surface `cart` o `checkout`: el control del checkout no es un form.
	 */
	private function enqueue( string $surface ): void {
		if ( wp_script_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}

		$asset = require ACRWD_PATH . 'assets/cart-redeem.asset.php';

		// La hoja del panel de Bloques viaja con su script y sólo donde renderiza el carrito o el checkout
		// de Bloques (coord/V-01: en el checkout el slot necesita la misma sangría que WooCommerce da a sus
		// filas; en frontend.css no cabía y no tenía por qué servirse en el resto de la tienda).
		wp_enqueue_style( self::HANDLE, ACRWD_URL . 'assets/blocks-redeem.css', array(), ACRWD_VERSION );

		wp_enqueue_script(
			self::HANDLE,
			ACRWD_URL . 'assets/cart-redeem.js',
			$asset['dependencies'],
			ACRWD_VERSION,
			true
		);
		// El tercer argumento NO es opcional en un plugin que trae sus propios catálogos:
		// sin él WP busca únicamente en `WP_LANG_DIR/plugins` —donde aterrizan los language
		// packs de translate.wordpress.org— y nunca lee `languages/*.json` de la carpeta del
		// plugin. Sin esto, traducir el `.po` no cambia una sola palabra en pantalla.
		wp_set_script_translations( self::HANDLE, 'australcode-points-rewards', ACRWD_PATH . 'languages' );

		// The cart form posts to the cart itself and is verified by the SAME nonce the
		// classic form uses, because it lands in the same handler. The checkout writes
		// through the Store API (extensionCartUpdate), which carries its own nonce.
		wp_add_inline_script(
			self::HANDLE,
			'window.acrwdCartRedeem = ' . wp_json_encode(
				array(
					'nonce'     => wp_create_nonce( 'acrwd_apply_redemption' ),
					'cartUrl'   => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url(),
					'surface'   => 'checkout' === $surface ? 'checkout' : 'cart',
					'namespace' => self::EXTENSION_NAMESPACE,
				)
			) . ';',
			'before'
		);
	}
}

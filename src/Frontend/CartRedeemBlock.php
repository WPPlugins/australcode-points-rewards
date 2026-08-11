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
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * True when the current request is the Blocks cart for a logged-in customer who
	 * COULD redeem here — deliberately NOT «has something to redeem in this exact
	 * cart». Esa distinción es el fix entero de FU-201; el detalle está abajo.
	 *
	 * Note there is no JS-off fallback to keep, and that is not an oversight: the
	 * Blocks cart is itself a React app, so a page where this script cannot run is
	 * a page with no cart to redeem against.
	 */
	public function is_active(): bool {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() || ! is_user_logged_in() ) {
			return false;
		}
		$page = get_post();
		if ( ! $page instanceof \WP_Post || ! has_block( 'woocommerce/cart', $page ) ) {
			return false;
		}

		// Elegibilidad de PÁGINA, no de este carrito: el carrito de Bloques es una app
		// React que muta sin recargar, así que un carrito no canjeable al imprimir pasa
		// a serlo segundos después (vaciar → agregar desde el cross-sell del bloque de
		// carrito vacío; subir cantidad hasta pasar el mínimo). Gatear el ENCOLADO con
		// el subtotal de este render dejaba al cliente en una página cuyo script no
		// existe, con la Store API respondiendo `redeemable: true` y nada en pantalla —
		// la misma staleness de print-time que esta clase evita ruteando los DATOS por
		// la Store API. Falla muda: 0 consola, 0 log (FU-201).
		//
		// La elegibilidad por carrito no se pierde: el componente lee `data.redeemable`
		// de la respuesta viva y devuelve null cuando es falsa, y esa respuesta se
		// recalcula server-side en cada mutación.
		return $this->notice->could_redeem_here();
	}

	/**
	 * Hangs the redeemable figures off the Store API cart response so they are
	 * recomputed server-side on every cart mutation.
	 */
	public function register_store_api_data(): void {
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
	 * @return array<string,mixed>
	 */
	public function cart_extension_data(): array {
		$summary = $this->notice->redeemable_summary();
		if ( null === $summary ) {
			return array( 'redeemable' => false );
		}

		return array(
			'redeemable'     => true,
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
			'applied'        => $this->notice->applied_points(),
			'label'          => $summary['label'],
			// Formateados en el servidor por el MISMO motivo que `amount`: acá se
			// conoce el locale, y number_format_i18n ya se usa en las otras 72
			// superficies del plugin — este camino de Bloques era la única excepción,
			// así que el carrito imprimía "12680 points" junto a "$11,960.00".
			// Los enteros crudos de arriba se conservan a propósito: son valores de
			// CONTROL (defaultValue, max y la key del remount). Solo se agrega la
			// forma para MOSTRAR; tocar los del input rompería la validación HTML5.
			'balanceLabel'   => number_format_i18n( $summary['balance'] ),
			'appliedLabel'   => number_format_i18n( (int) $this->notice->applied_points() ),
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
		);
	}

	public function enqueue(): void {
		if ( ! $this->is_active() ) {
			return;
		}

		$asset = require ACRWD_PATH . 'assets/cart-redeem.asset.php';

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

		// The form posts to the cart itself and is verified by the SAME nonce the
		// classic form uses, because it lands in the same handler.
		wp_add_inline_script(
			self::HANDLE,
			'window.acrwdCartRedeem = ' . wp_json_encode(
				array(
					'nonce'   => wp_create_nonce( 'acrwd_apply_redemption' ),
					'cartUrl' => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url(),
				)
			) . ';',
			'before'
		);
	}
}

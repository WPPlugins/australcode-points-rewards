<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\Settings;
use Australcode\Rewards\Domain\Settings\SettingsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * El CSS de la tienda: dónde se encola y qué variables lleva.
 *
 * DOS caminos, y los dos terminan en el mismo handle:
 *
 * 1. En `wp_enqueue_scripts` (el `<head>`), sólo donde una superficie VA a pintarse y se puede
 *    saber de antemano: el widget, la ficha con su mensaje, el carrito y el checkout de un cliente
 *    logueado, Mi cuenta, o una página cuyo contenido trae un shortcode o bloque del plugin
 *    (tienda/T-32: antes se servían 21 KB en el checkout de un invitado y en toda ficha).
 * 2. Cuando la superficie SE PINTA (SurfaceRenderer, y los renderers que no pasan por él):
 *    `FrontendAssets::ensure()`. Es lo que cubre a un builder o a una plantilla FSE que embebe el
 *    shortcode donde la detección no mira (tienda/T-03: `[acrwd_tier]` suelto no cargaba nada).
 *    Si la superficie se pinta ANTES de `wp_enqueue_scripts` —un tema de bloques arma la plantilla
 *    antes del `<head>`— no se registra nada todavía: se anota, y el encolado del `<head>` lo hace
 *    después del arbitraje del kit (tienda/T-19: registrar temprano le ganaba a un hermano con un
 *    kit más nuevo).
 *
 * Las variables del panel «Apariencia» y del esquema de color cuelgan de este handle
 * (Appearance::inline_css()), scopeadas a `.acrwd-scope`. Canon: references/frontend.md.
 */
final class FrontendAssets {

	public const HANDLE = 'acrwd-frontend';

	/**
	 * Las reglas de las superficies Pro (tier, lista de canjes, referidos) viven en su propio archivo,
	 * que la cabecera `@fs_premium_only` saca del free (pro/P-30: vivían en frontend.css sin marca de
	 * strip). Se encola junto al CSS propio si el archivo existe: separación por AUSENCIA, sin mirar
	 * la licencia.
	 */
	public const HANDLE_PRO = 'acrwd-frontend-pro';

	/**
	 * Handle sin archivo para las reglas por superficie (SURFACE_CSS). Van en su PROPIO bloque inline y
	 * no en el de las variables: el inline de `acrwd-frontend` es el contrato de ADR-018/019 (sólo
	 * variables en `.acrwd-scope`, sin paleta fija) y MYA-05 lo afirma; mezclar reglas ahí lo rompía
	 * (medido en Después, tras W6).
	 */
	public const HANDLE_SURFACE = 'acrwd-surface';

	private const PRO_CSS = 'assets/frontend-pro.css';

	/**
	 * El widget flotante tiene su propia hoja (1.6.0), AUTOSUFICIENTE: no depende del kit ni de
	 * `frontend.css` (run-peso, 1.5.7: con el widget prendido un cliente recibía ~13,3 KB de CSS del
	 * plugin en TODA página, también en una sin superficie). Se encola en el `<head>` donde el widget es
	 * visible y, de respaldo, cuando se pinta (FloatingWidget::render()). Donde va sola, lleva el
	 * inline de «Apariencia» (sus variables `--acrwd-*`): sin eso perdía el acento del comerciante.
	 */
	public const HANDLE_WIDGET = 'acrwd-frontend-widget';

	private const WIDGET_CSS = 'assets/frontend-widget.css';

	/**
	 * Reglas de UNA superficie o de un estado, colgadas del handle sólo donde aplican (W6): `frontend.css`
	 * tiene tope de 4 KB y no tiene por qué servirlas en el resto de la tienda. Mismo criterio que
	 * `blocks-redeem.css`, que viaja con su script; acá son tan pocas que no justifican un archivo.
	 *
	 * - `checkout`: el canje plegado del checkout clásico respira antes de «Billing details» y después del
	 *   aviso del cupón (Bricks lo deja con margen 0: quedaban pegados), y el disparador se lee como
	 *   enlace aunque el tema pinte los enlaces del color del texto (Bricks, TT5) (U-21).
	 * - `cart`: el canje junto a «Proceed to checkout» se separa 24 px del botón de pagar (U-02).
	 * - `cart` y `checkout`: la línea de multiplicadores de la fila «Points» de los totales clásicos
	 *   (`tr.acrwd-earn-line`, sin `.acrwd-scope`) va secundaria y sin el `text-transform` del tema (U-09).
	 * - `account`: el ritmo de Mi cuenta → Rewards: el doble de gap ENTRE secciones que dentro de
	 *   ellas, y los títulos de sección (1,25em) sobre los de tarjeta (1,125em) (U-05).
	 * - `scheme`: con un esquema forzado la tarjeta la pinta el plugin y el botón es del tema, que no
	 *   sabe de esa tarjeta: un anillo del color de texto del esquema le da un límite ≥ 3:1 por
	 *   construcción (U-27: el negro de TT5 sobre la tarjeta oscura daba 1,06:1).
	 */
	private const SURFACE_CSS = array(
		'checkout' => '.acrwd-checkout-redeem{margin:1em 0 2em}.acrwd-redeem-toggle{text-decoration:underline}',
		'cart'     => '.wc-proceed-to-checkout .acrwd-scope{margin-bottom:24px}',
		'earn_row' => '.acrwd-earn-line .acrwd-points-parts{font-size:.875em;font-weight:400}.acrwd-earn-line :is(td,.acrwd-points-parts){text-transform:none}.acrwd-points-part{white-space:nowrap}',
		'account'  => '.acrwd-scope.acrwd-rewards{gap:calc(var(--acfk-gap,16px)*2)}.acrwd-rewards :is(.acrwd-section-title,.acrwd-redeem-options__title){font-size:1.25em}',
		'scheme'   => '.acrwd-scope .acfk-card .acrwd-btn{box-shadow:0 0 0 1px var(--acrwd-_scheme-fg,#0000)}',
	);

	/** Una superficie se pintó (o se va a pintar) en esta request antes del `<head>`. */
	private static bool $needed = false;

	/** El inline de «Apariencia» de esta request, para colgarlo de la hoja del widget cuando va sola. */
	private static string $vars_css = '';

	public function __construct( private readonly SettingsRepository $settings ) {
	}

	public function register(): void {
		// Priority 5: the kit offer goes BEFORE the arbitration (6) and before
		// our own enqueue (10), which declares the dependency on the handle.
		add_action( 'wp_enqueue_scripts', array( $this, 'offer_kit' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		// La capa de textos (§6) vive con la de presentación: el wording del comerciante y el
		// escape por clave de `acrwd_text`. No necesita cableado propio en el contenedor.
		( new TextRegistry( $this->settings ) )->register();
	}

	/**
	 * Asegura el CSS de la tienda para una superficie que se está pintando.
	 *
	 * Antes de `wp_enqueue_scripts` sólo lo anota (el arbitraje del kit todavía no corrió); después,
	 * encola el kit (acfk_ensure) y el handle propio, que WordPress imprime en el footer.
	 */
	public static function ensure(): void {
		if ( ! did_action( 'wp_enqueue_scripts' ) ) {
			self::$needed = true;
			return;
		}
		Kit::ensure();
		if ( wp_style_is( self::HANDLE, 'registered' ) ) {
			wp_enqueue_style( self::HANDLE );
			if ( wp_style_is( self::HANDLE_PRO, 'registered' ) ) {
				wp_enqueue_style( self::HANDLE_PRO );
			}
			if ( wp_style_is( self::HANDLE_SURFACE, 'registered' ) ) {
				wp_enqueue_style( self::HANDLE_SURFACE );
			}
		}
	}

	/**
	 * Offers this plugin's copy of the Frontend Kit for arbitration.
	 *
	 * Does not enqueue: the winner is the highest version among every Australcode
	 * plugin present on the page, which is safe because the kit contract is
	 * additive within a major.
	 */
	public function offer_kit(): void {
		if ( self::$needed || $this->should_enqueue() ) {
			Kit::offer();
		}
	}

	/**
	 * Registra SIEMPRE el handle (con sus variables) y lo encola sólo donde hay superficie: así un
	 * render tardío (ensure()) encuentra el handle listo y no tiene que adivinar la URL.
	 */
	public function enqueue(): void {
		if ( ! wp_style_is( self::HANDLE, 'registered' ) ) {
			wp_register_style( self::HANDLE, ACRWD_URL . 'assets/frontend.css', array( ACFK_HANDLE ), ACRWD_VERSION );

			// El panel «Apariencia» y el esquema de color (D6/D7, ADR-018/019): variables inline
			// scopeadas y colgadas de este handle, sanitizadas al guardar y otra vez al emitir
			// (Appearance). Con todo por defecto no se emite nada.
			$settings = $this->settings->get();
			$css            = Appearance::inline_css( $settings, 'theme' === $settings->appearance_accent ? Appearance::theme_accent() : null );
			self::$vars_css = $css;
			if ( '' !== $css ) {
				wp_add_inline_style( self::HANDLE, $css );
			}
			// Sin dependencias: el widget no necesita el kit ni frontend.css (peso, 1.6.0).
			wp_register_style( self::HANDLE_WIDGET, ACRWD_URL . self::WIDGET_CSS, array(), ACRWD_VERSION );
			$deps = array( self::HANDLE );
			if ( is_readable( ACRWD_PATH . self::PRO_CSS ) ) {
				wp_register_style( self::HANDLE_PRO, ACRWD_URL . self::PRO_CSS, array( self::HANDLE ), ACRWD_VERSION );
				$deps[] = self::HANDLE_PRO;
			}
			$surface = self::surface_css( $settings );
			if ( '' !== $surface ) {
				wp_register_style( self::HANDLE_SURFACE, false, $deps, ACRWD_VERSION ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
				wp_add_inline_style( self::HANDLE_SURFACE, $surface );
			}
		}

		$needed       = self::$needed;
		self::$needed = false; // lo anotado antes del <head> se consume acá: una vez por página.
		if ( $needed || $this->should_enqueue() ) {
			if ( ! wp_style_is( ACFK_HANDLE, 'registered' ) ) {
				// Nadie ofreció el kit a tiempo (la superficie se anotó después de la prioridad 5):
				// se asegura la copia propia, que es la única que hay.
				Kit::ensure();
			}
			wp_enqueue_style( self::HANDLE );
			if ( wp_style_is( self::HANDLE_PRO, 'registered' ) ) {
				wp_enqueue_style( self::HANDLE_PRO );
			}
			if ( wp_style_is( self::HANDLE_SURFACE, 'registered' ) ) {
				wp_enqueue_style( self::HANDLE_SURFACE );
			}
		}
		if ( FloatingWidget::visible_here( $this->settings->get() ) ) {
			self::enqueue_widget();
		}
	}

	/**
	 * La hoja del widget, cuando el widget se pinta (respaldo del encolado del `<head>`). NO asegura el
	 * kit ni `frontend.css`: el widget no los usa (peso, 1.6.0).
	 */
	public static function ensure_widget(): void {
		if ( did_action( 'wp_enqueue_scripts' ) && wp_style_is( self::HANDLE_WIDGET, 'registered' ) ) {
			self::enqueue_widget();
		}
	}

	/**
	 * Encola la hoja del widget. Si `frontend.css` no va en esta página (todavía), le cuelga el inline de
	 * «Apariencia»: las variables del acento viven ahí. Si después una superficie encola `frontend.css`
	 * (ensure() al pintarse), la regla de variables sale dos veces, idéntica: inocuo, y más barato que
	 * servir 12 KB para no repetir 60 B.
	 */
	private static function enqueue_widget(): void {
		if ( wp_style_is( self::HANDLE_WIDGET, 'enqueued' ) ) {
			return;
		}
		if ( '' !== self::$vars_css && ! wp_style_is( self::HANDLE, 'enqueued' ) ) {
			wp_add_inline_style( self::HANDLE_WIDGET, self::$vars_css );
		}
		wp_enqueue_style( self::HANDLE_WIDGET );
	}

	/** Las reglas de SURFACE_CSS que corresponden a esta request (se deciden en `wp_enqueue_scripts`). */
	public static function surface_css( Settings $settings ): string {
		$css = '';
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			$css .= self::SURFACE_CSS['checkout'];
		}
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			$css .= self::SURFACE_CSS['cart'];
		}
		if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() ) ) {
			$css .= self::SURFACE_CSS['earn_row'];
		}
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			$css .= self::SURFACE_CSS['account'];
		}
		if ( '' !== Appearance::scheme_css( $settings->scheme() ) ) {
			$css .= self::SURFACE_CSS['scheme'];
		}
		return $css;
	}

	/**
	 * Only ship CSS where a rewards surface WILL render and that can be known before the page is
	 * printed. Builders rendering the shortcode outside post_content get it from ensure() at render
	 * time, or can force it via the acrwd_enqueue_frontend filter.
	 */
	private function should_enqueue(): bool {
		$settings = $this->settings->get();
		$logged   = is_user_logged_in();
		$should   = false;

		// El widget flotante NO cuenta como superficie: su hoja es autosuficiente (enqueue_widget()).
		if ( function_exists( 'is_product' ) && is_product() ) {
			$should = $settings->earning_enabled && $settings->show_product_message;
		} elseif ( function_exists( 'is_account_page' ) && is_account_page() ) {
			$should = $logged;
		} elseif ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() ) ) {
			// El control de canje y la línea «ganarás X» son sólo para el cliente logueado.
			$should = $logged && ( $settings->redemption_enabled || $settings->earning_enabled );
		} else {
			$post = get_post();
			if ( $post instanceof \WP_Post ) {
				$content = (string) $post->post_content;
				foreach ( array( 'balance', 'history', 'earn_message', 'earn_line', 'order_points', 'redeem', 'tier', 'referral' ) as $sc ) {
					if ( has_shortcode( $content, 'acrwd_' . $sc ) || has_block( 'acrwd/' . str_replace( '_', '-', $sc ), $post ) ) {
						$should = true;
						break;
					}
				}
			}
		}

		/**
		 * Force-load the storefront CSS where the automatic detection above cannot
		 * see the plugin's output — typically a page builder that renders the
		 * shortcode from its own storage instead of `post_content`.
		 *
		 * @hook acrwd_enqueue_frontend filter ( bool $should )
		 *
		 * @param bool $should Whether the detection decided to enqueue.
		 */
		return (bool) apply_filters( 'acrwd_enqueue_frontend', $should );
	}
}

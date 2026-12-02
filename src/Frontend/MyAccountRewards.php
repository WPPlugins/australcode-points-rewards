<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Service\RedemptionService;
use Australcode\Rewards\Service\WalletService;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Rewards" tab to WooCommerce My Account showing the customer's balance, how points are
 * earned, the Pro tier and rewards (through `acrwd_myaccount_after_summary`), the cart discount and
 * the points history — every section through SurfaceRenderer and its templates (D7). The rewrite endpoint is registered on init; rewrite rules
 * flush on the first init after activation (acrwd_flush_rewrite option set by
 * the Activator) and whenever the endpoint slug changes, so the URL works
 * without the admin re-saving permalinks.
 */
final class MyAccountRewards {

	private const HISTORY_PER_PAGE = 20;
	private const HISTORY_PAGE_ARG = 'acrwd_history_page';

	public const ENDPOINT = 'rewards';

	private readonly HistoryPresenter $history;

	public function __construct(
		private readonly WalletService $wallet,
		private readonly SettingsRepository $settings,
		private readonly RedeemFormRenderer $redeem_form,
		private readonly RedemptionService $redemption,
		private readonly SurfaceRenderer $surface = new SurfaceRenderer(),
	) {
		$this->history = new HistoryPresenter( $wallet, $settings );
	}

	/**
	 * Whether the current request is this tab (the floating widget stays out of it: it would repeat
	 * the balance the tab already shows, and at 375 px it covered the tab's own content — ui/U-01).
	 */
	public static function is_current(): bool {
		global $wp;
		$endpoint = (string) apply_filters( 'acrwd_account_endpoint', self::ENDPOINT );
		$endpoint = '' !== $endpoint ? $endpoint : self::ENDPOINT;
		// `is_wc_endpoint_url()` sólo conoce los endpoints de WooCommerce: el de este plugin es un
		// rewrite endpoint propio, así que se mira la query var directamente.
		return function_exists( 'is_account_page' ) && is_account_page() && $wp instanceof \WP && isset( $wp->query_vars[ $endpoint ] );
	}

	public function register(): void {
		// El slug del ajuste «Endpoint de Mi cuenta» entra como el valor por defecto del filtro
		// (prioridad 1): los cuatro lugares que leen el slug lo ven, y un tema que ya usa el filtro
		// sigue mandando.
		add_filter( 'acrwd_account_endpoint', array( $this, 'configured_endpoint' ), 1 );
		add_action( 'init', array( $this, 'add_endpoint' ) );
		add_filter( 'query_vars', array( $this, 'add_query_var' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_item' ) );
		// El título de la página de la pestaña (MYA-06-b): ver page_title().
		add_filter( 'the_title', array( $this, 'page_title' ), 10, 2 );
		add_filter( 'document_title_parts', array( $this, 'document_title' ) );
	}

	public function add_endpoint(): void {
		$endpoint = $this->endpoint();
		// La misma máscara que WooCommerce usa para sus endpoints de Mi cuenta: EP_PAGES (y EP_ROOT sólo
		// si la portada es Mi cuenta o el checkout). Con EP_ROOT siempre, una PÁGINA con el mismo slug en la
		// raíz (p. ej. /tigo-puntos/) caía en la regla del endpoint y WordPress servía la portada.
		$mascara = function_exists( 'WC' ) && WC()->query instanceof \WC_Query ? WC()->query->get_endpoints_mask() : EP_PAGES;
		add_rewrite_endpoint( $endpoint, $mascara );
		// Registered on init (not construction time) so themes can hook the
		// acrwd_account_endpoint filter from functions.php before it resolves.
		add_action( 'woocommerce_account_' . $endpoint . '_endpoint', array( $this, 'render_content' ) );
		add_filter( 'woocommerce_endpoint_' . $endpoint . '_title', array( $this, 'endpoint_title' ) );

		// El registro guarda slug y máscara: cambiar cualquiera de los dos regenera las reglas.
		$registro = $endpoint . '@' . $mascara;
		if ( '' !== (string) get_option( 'acrwd_flush_rewrite', '' ) || get_option( 'acrwd_registered_endpoint' ) !== $registro ) {
			flush_rewrite_rules();
			// Vacía y autoloadeada, no borrada: una option que no existe cuesta una consulta por request.
			update_option( 'acrwd_flush_rewrite', '', true );
			update_option( 'acrwd_registered_endpoint', $registro );
		}
	}

	/** El nombre de la pestaña: el del ajuste, o «Rewards» traducido. */
	public function tab_label(): string {
		$label = $this->settings->get()->account_tab_label;
		return '' !== $label ? $label : __( 'Rewards', 'australcode-points-rewards' );
	}

	/**
	 * El título de la página del endpoint (el `<h1>` y el `<title>` de Mi cuenta) = el nombre de la pestaña.
	 *
	 * @param mixed $title El título que trae WooCommerce.
	 * @return mixed
	 */
	public function endpoint_title( $title ) {
		unset( $title );
		return $this->tab_label();
	}

	/**
	 * El `<h1>` de la pestaña abierta = la etiqueta de la pestaña (MYA-06-b, caso E2E en rojo en 1.5.7).
	 *
	 * POR QUÉ NO ALCANZABA `woocommerce_endpoint_<slug>_title`. Ese filtro lo aplica
	 * `WC_Query::get_endpoint_title()`, y la única que lo pide para el título de la página es
	 * `wc_page_endpoint_title()` (WC 11.2.1, `includes/wc-page-functions.php:20`), que corta en
	 * `is_wc_endpoint_url()`: sólo conoce los query vars de WooCommerce, y el de este plugin es un rewrite
	 * endpoint propio. La pestaña salía titulada «My account». Esto hace lo mismo que WooCommerce con los
	 * suyos, con sus mismas condiciones (consulta principal, dentro del loop, la página consultada), y pasa por el filtro de
	 * WooCommerce: quien ya lo usaba para renombrar la pestaña sigue mandando.
	 *
	 * @param mixed $title   El título.
	 * @param mixed $post_id El post del título (WordPress lo pasa desde 3.0; 0 si no).
	 * @return mixed
	 */
	public function page_title( $title, $post_id = 0 ) {
		if ( ! is_string( $title ) || ! $this->title_applies() || ! in_the_loop() ) {
			return $title;
		}
		if ( (int) $post_id > 0 && get_queried_object_id() !== (int) $post_id ) {
			return $title;
		}
		// Sin quitarse tras el primer uso (wc_page_endpoint_title() tampoco lo hace): Astra pide el título
		// del mismo post dentro del loop antes del <h1>, y un filtro de una sola vez se gastaba ahí (medido:
		// «Orders» llegaba al <h1> de Astra y la pestaña seguía en «My account»).
		return $this->endpoint_page_title( $title );
	}

	/**
	 * El `<title>` del documento en la pestaña: lo mismo que `wc_page_endpoint_document_title_parts()`.
	 *
	 * @param mixed $parts Las partes del título del documento.
	 * @return mixed
	 */
	public function document_title( $parts ) {
		if ( ! is_array( $parts ) || ! $this->title_applies() ) {
			return $parts;
		}
		remove_filter( 'document_title_parts', array( $this, 'document_title' ) );
		$parts['title'] = $this->endpoint_page_title( (string) ( $parts['title'] ?? '' ) );
		return $parts;
	}

	/** La consulta principal de la página de Mi cuenta con la pestaña abierta (fuera de wp-admin). */
	private function title_applies(): bool {
		return ! is_admin() && is_main_query() && is_page() && self::is_current();
	}

	/** El título por el filtro de WooCommerce para endpoints (donde ya cuelga endpoint_title()). */
	private function endpoint_page_title( string $title ): string {
		$filtrado = apply_filters( 'woocommerce_endpoint_' . $this->endpoint() . '_title', $title, $this->endpoint(), '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- el filtro de WooCommerce para el título de un endpoint (WC_Query::get_endpoint_title()).
		return is_string( $filtrado ) && '' !== $filtrado ? $filtrado : $title;
	}

	/**
	 * El slug guardado en los ajustes, en lugar del de fábrica.
	 *
	 * @param mixed $endpoint Lo que trae el filtro.
	 * @return mixed
	 */
	public function configured_endpoint( $endpoint ) {
		return self::ENDPOINT === $endpoint ? $this->settings->get()->account_endpoint : $endpoint;
	}

	/**
	 * Endpoint slug, filterable for sites where "rewards" collides with another
	 * plugin or needs localising. Canonical definition of the filter — the other
	 * call sites (FloatingWidget, RedemptionOptions) read the same slug back.
	 *
	 * @hook acrwd_account_endpoint filter ( string $endpoint )
	 */
	private function endpoint(): string {
		$endpoint = (string) apply_filters( 'acrwd_account_endpoint', self::ENDPOINT );
		return '' !== $endpoint ? $endpoint : self::ENDPOINT;
	}

	/**
	 * @param string[] $vars
	 * @return string[]
	 */
	public function add_query_var( array $vars ): array {
		$vars[] = $this->endpoint();
		return $vars;
	}

	/**
	 * Inserts the Rewards item just before Logout.
	 *
	 * @param array<string,string> $items
	 * @return array<string,string>
	 */
	public function add_menu_item( array $items ): array {
		if ( ! $this->settings->get()->show_account_tab ) {
			return $items;
		}

		$logout = null;
		if ( isset( $items['customer-logout'] ) ) {
			$logout = $items['customer-logout'];
			unset( $items['customer-logout'] );
		}

		$items[ $this->endpoint() ] = $this->tab_label();

		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}

		return $items;
	}

	public function render_content(): void {
		if ( ! is_user_logged_in() || ! $this->settings->get()->show_account_tab ) {
			return;
		}

		$user_id = get_current_user_id();

		// `acfk acrwd-scope` is the Frontend Kit marker: it declares the tokens for this fragment and
		// switches on the theme inheritance. The sections INSIDE the tab do not carry it again
		// (tienda/T-28): an override on `.acrwd-rewards` has to reach every card. `acfk-stack` gives
		// the tab its vertical rhythm (ui/U-02).
		$html = $this->surface->render(
			'rewards',
			array(),
			fn (): array => array( 'user_id' => $user_id ),
			array( 'acfk', 'acrwd-scope', 'acfk-stack', 'acrwd-rewards' ),
			function ( array $vars ) use ( $user_id ): void {
				echo '<div class="' . esc_attr( $vars['classes'] ) . '">';
				$this->render_sections( $user_id );
				echo '</div>';
			}
		);
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- cada pieza escapa; SurfaceRenderer re-escapa lo filtrado.
	}

	/** Las secciones de la pestaña, en orden: resumen, tier y canjes (Pro), descuento, historial. */
	private function render_sections( int $user_id ): void {
		$balance  = $this->wallet->get_balance( $user_id );
		$settings = $this->settings->get();
		$label    = $settings->plural_label();

		// ui/U-16: el saldo disponible es la cifra principal; lo acumulado, secundaria. ui/U-15: la
		// regla de ganancia se ve siempre, no sólo con el historial vacío.
		$value_html = '';
		if ( $settings->show_points_value && $settings->redemption_enabled ) {
			$value = $this->redemption->points_to_amount( $balance->points_balance );
			if ( $value > 0 ) {
				/* translators: %s: the money value of the points balance (e.g. $10.00). */
				$value_html = sprintf( esc_html__( 'worth about %s', 'australcode-points-rewards' ), wp_kses_post( wc_price( $value ) ) );
			}
		}
		/* translators: %s: points label (plural), e.g. "points". */
		$balance_label = sprintf( __( 'Available %s', 'australcode-points-rewards' ), $label );
		$summary       = $this->surface->render(
			'rewards-summary',
			array(),
			fn (): array => array(
				'balance'        => number_format_i18n( $balance->points_balance ),
				'balance_label'  => $balance_label,
				'value_html'     => $value_html,
				// Neto de reversas, el mismo número que sube de nivel: con el bruto, un pedido ganado y
				// cancelado seguía sumando en «Total ganado» (medido: 479.650 para un cliente que se
				// quedó con 59.940). El bruto sigue en el admin, con su explicación.
				'lifetime'       => number_format_i18n( $balance->lifetime_net ),
				'lifetime_label' => __( 'Total earned', 'australcode-points-rewards' ),
				'rule'           => $this->history->earning_sentence(),
			),
			array( 'acfk-stack', 'acrwd-rewards-overview' ),
			'rewards-summary.php'
		);
		echo $summary; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plantilla escapada.

		/**
		 * Fires in the My Account Rewards tab after the balance summary. The Pro
		 * VIP-tier renderer (TierProgressRenderer) hooks this to show the tier badge
		 * and progress-to-next-tier bar; stripped (no listener) in the free build, so
		 * the seam keeps MyAccountRewards free of any Pro coupling.
		 *
		 * @hook acrwd_myaccount_after_summary action ( int $user_id, Balance $balance )
		 *
		 * @param int                                          $user_id Customer id.
		 * @param \Australcode\Rewards\Domain\Wallet\Balance $balance The customer's current balance.
		 */
		do_action( 'acrwd_myaccount_after_summary', $user_id, $balance );

		echo $this->redeem_form->html( $user_id, array(), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plantilla escapada.
		$this->render_history( $user_id );
	}

	private function render_history( int $user_id ): void {
		// The ledger is the customer's trust surface: this is where someone who asks
		// "where did my points go?" comes to look. Cutting the list at 20 without
		// saying so left them reading a list that does not know it is incomplete (FU-303).
		$total = $this->wallet->count_transactions( $user_id );
		$pages = (int) ceil( $total / self::HISTORY_PER_PAGE );
		$paged = max( 1, min( $this->history_page(), max( 1, $pages ) ) );

		$history = $this->surface->render(
			'history',
			array( 'limit' => self::HISTORY_PER_PAGE ),
			function () use ( $user_id, $paged, $pages ): array {
				$rows = $this->history->rows( $user_id, self::HISTORY_PER_PAGE, ( $paged - 1 ) * self::HISTORY_PER_PAGE );
				/* translators: %s: points label (plural), e.g. "points". The sentence is capitalized after the substitution. */
				$title = HistoryPresenter::capitalize( sprintf( __( '%s history', 'australcode-points-rewards' ), $this->settings->get()->plural_label() ) );
				return array(
					'title'      => $title,
					'headers'    => $this->history->headers(),
					'rows'       => $rows,
					'empty'      => array() === $rows ? $this->history->empty_state() : null,
					'pagination' => $this->pagination( $paged, $pages ),
				);
			},
			array( 'acfk-stack', 'acrwd-history-section' ),
			'history.php'
		);
		echo $history; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plantilla escapada.
	}

	/**
	 * Page links for the history table, or null on a single page (the shape of most young stores —
	 * an empty pager there would be worse than the truncation it replaces). The arrows are
	 * decorative and outside the translatable text, mirrored in RTL (tienda/T-34).
	 *
	 * @return array{label:string,status:string,prev:array{url:string,text:string,arrow:string}|null,next:array{url:string,text:string,arrow:string}|null}|null
	 */
	private function pagination( int $paged, int $pages ): ?array {
		if ( $pages <= 1 ) {
			return null;
		}
		$rtl = function_exists( 'is_rtl' ) && is_rtl();
		/* translators: 1: current page number, 2: total pages. */
		$status = sprintf( __( 'Page %1$s of %2$s', 'australcode-points-rewards' ), number_format_i18n( $paged ), number_format_i18n( $pages ) );
		$prev   = $paged > 1 ? array(
			'url'   => $this->history_page_url( $paged - 1 ),
			'text'  => __( 'Previous', 'australcode-points-rewards' ),
			'arrow' => $rtl ? '→' : '←',
		) : null;
		$next   = $paged < $pages ? array(
			'url'   => $this->history_page_url( $paged + 1 ),
			'text'  => __( 'Next', 'australcode-points-rewards' ),
			'arrow' => $rtl ? '←' : '→',
		) : null;
		return array(
			'label'  => __( 'Points history pages', 'australcode-points-rewards' ),
			'status' => $status,
			'prev'   => $prev,
			'next'   => $next,
		);
	}

	/**
	 * The requested history page. Read straight from the query string rather than a
	 * registered query var: `get_query_var()` returns nothing for an unregistered
	 * name, and that failure renders IDENTICALLY to the truncation bug this fixes —
	 * page 1 forever, with a pager that looks like it works.
	 */
	private function history_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination param, no state change.
		$paged = isset( $_GET[ self::HISTORY_PAGE_ARG ] ) ? absint( wp_unslash( $_GET[ self::HISTORY_PAGE_ARG ] ) ) : 1;
		return max( 1, $paged );
	}

	private function history_page_url( int $paged ): string {
		return add_query_arg( self::HISTORY_PAGE_ARG, $paged );
	}
}

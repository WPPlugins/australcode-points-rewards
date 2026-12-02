<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend\Bricks;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Frontend\CartPointsNotice;
use Australcode\Rewards\Frontend\ProductPointsHook;
use Australcode\Rewards\Service\RedemptionService;
use Australcode\Rewards\Service\WalletService;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Las etiquetas dinámicas de Bricks del plugin (grupo «Australcode Rewards», 1.6.0 fase 2b), con el
 * patrón de `{acrwd_order_points}` (OrderPoints): la lista (`bricks/dynamic_tags_list`), la etiqueta
 * suelta (`bricks/dynamic_data/render_tag`, para condiciones «dynamic data») y dentro de un texto
 * (`bricks/dynamic_data/render_content`, `bricks/frontend/render_data`).
 *
 * Texto plano, sin HTML (dentro de un texto va con `esc_html`), y VACÍAS cuando no hay nada que
 * mostrar, así una condición «no vacío» de Bricks las puede usar para esconder un bloque:
 *
 * - `{acrwd_balance}`        el saldo del cliente (número formateado; 0 se muestra); invitado: vacío.
 * - `{acrwd_balance_value}`  lo que vale ese saldo en dinero, con el formato de la tienda, a la tasa
 *                            de canje (la cifra de `[acrwd_balance format="money"]`); vacío sin canje,
 *                            sin saldo o para el invitado.
 * - `{acrwd_points_label}`   la etiqueta plural de los puntos de la tienda.
 * - `{acrwd_product_points}` los puntos que gana el producto del contexto (el post del loop o de la
 *                            plantilla; si no, el `global $product`): la MISMA estimación del mensaje
 *                            de ficha (ProductPointsHook::message_data()); vacío si no gana.
 * - `{acrwd_cart_points}`    lo que gana el carrito actual: la MISMA cifra de «ganarás X»
 *                            (CartPointsNotice::earn_estimate()); vacío para el invitado o sin carrito.
 *
 * Se registran sólo con Bricks activo (Integration::boot()).
 */
final class DynamicTags {

	public const TAGS = array( 'acrwd_balance', 'acrwd_balance_value', 'acrwd_points_label', 'acrwd_product_points', 'acrwd_cart_points' );

	public function __construct(
		private readonly WalletService $wallet,
		private readonly SettingsRepository $settings,
		private readonly RedemptionService $redemption,
		private readonly ProductPointsHook $product_points,
		private readonly CartPointsNotice $cart,
	) {
	}

	public function register(): void {
		add_filter( 'bricks/dynamic_tags_list', array( $this, 'tags_list' ) );
		add_filter( 'bricks/dynamic_data/render_tag', array( $this, 'render_tag' ), 10, 3 );
		add_filter( 'bricks/dynamic_data/render_content', array( $this, 'render_content' ), 10, 2 );
		add_filter( 'bricks/frontend/render_data', array( $this, 'render_content' ), 10, 2 );
	}

	/**
	 * Etiqueta => texto de la lista de Bricks.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'acrwd_balance'        => esc_html__( 'Points balance (number)', 'australcode-points-rewards' ),
			'acrwd_balance_value'  => esc_html__( 'Points balance value (money)', 'australcode-points-rewards' ),
			'acrwd_points_label'   => esc_html__( 'Points label (plural)', 'australcode-points-rewards' ),
			'acrwd_product_points' => esc_html__( 'Points the product earns', 'australcode-points-rewards' ),
			'acrwd_cart_points'    => esc_html__( 'Points the cart earns', 'australcode-points-rewards' ),
		);
	}

	/**
	 * @param mixed $tags
	 * @return array<int,mixed>
	 */
	public function tags_list( $tags ): array {
		$tags  = is_array( $tags ) ? array_values( $tags ) : array();
		$group = esc_html__( 'Australcode Rewards', 'australcode-points-rewards' );
		foreach ( self::labels() as $tag => $label ) {
			$tags[] = array(
				'name'  => '{' . $tag . '}',
				'label' => $label,
				'group' => $group,
			);
		}
		return $tags;
	}

	/**
	 * La etiqueta suelta (con o sin llaves): su valor, o la etiqueta intacta si no es del plugin.
	 *
	 * @param mixed $tag
	 * @param mixed $post
	 * @param mixed $context
	 * @return mixed
	 */
	public function render_tag( $tag, $post = null, $context = 'text' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- firma del filtro.
		if ( ! is_string( $tag ) ) {
			return $tag;
		}
		$name = trim( $tag, '{}' );
		return in_array( $name, self::TAGS, true ) ? $this->value( $name, $post ) : $tag;
	}

	/**
	 * Las etiquetas dentro de un texto («Tienes {acrwd_balance} {acrwd_points_label}»).
	 *
	 * @param mixed $content
	 * @param mixed $post
	 * @return mixed
	 */
	public function render_content( $content, $post = null ) {
		if ( ! is_string( $content ) || ! str_contains( $content, '{acrwd_' ) ) {
			return $content;
		}
		foreach ( self::TAGS as $tag ) {
			if ( str_contains( $content, '{' . $tag . '}' ) ) {
				$content = str_replace( '{' . $tag . '}', esc_html( $this->value( $tag, $post ) ), $content );
			}
		}
		return $content;
	}

	/**
	 * El valor de una etiqueta, en texto plano, o '' si no hay nada que mostrar.
	 *
	 * @param mixed $post El post del contexto de Bricks (WP_Post o id), para `{acrwd_product_points}`.
	 */
	public function value( string $tag, $post = null ): string {
		switch ( $tag ) {
			case 'acrwd_balance':
				return is_user_logged_in() ? number_format_i18n( $this->wallet->get_balance( get_current_user_id() )->points_balance ) : '';
			case 'acrwd_balance_value':
				return $this->balance_value();
			case 'acrwd_points_label':
				return $this->settings->get()->plural_label();
			case 'acrwd_product_points':
				$product = self::product( $post );
				$data    = null !== $product ? $this->product_points->message_data( $product ) : null;
				return null !== $data && $data['points'] > 0 ? number_format_i18n( $data['points'] ) : '';
			case 'acrwd_cart_points':
				$points = $this->cart->earn_estimate();
				return $points > 0 ? number_format_i18n( $points ) : '';
		}
		return '';
	}

	/** Lo que vale el saldo, como `[acrwd_balance format="money"]` pero en texto plano. */
	private function balance_value(): string {
		if ( ! is_user_logged_in() || ! $this->settings->get()->redemption_enabled ) {
			return '';
		}
		$balance = $this->wallet->get_balance( get_current_user_id() )->points_balance;
		$amount  = $balance > 0 ? $this->redemption->points_to_amount( $balance ) : 0.0;
		return $amount > 0 ? html_entity_decode( wp_strip_all_tags( (string) wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' ) : '';
	}

	/**
	 * El producto del contexto: el post que pasa Bricks si es un producto, o el `global $product`.
	 *
	 * @param mixed $post
	 */
	private static function product( $post ): ?WC_Product {
		$id = $post instanceof \WP_Post ? $post->ID : ( is_numeric( $post ) ? (int) $post : 0 );
		if ( $id > 0 && function_exists( 'wc_get_product' ) && 'product' === get_post_type( $id ) ) {
			$product = wc_get_product( $id );
			if ( $product instanceof WC_Product ) {
				return $product;
			}
		}
		global $product;
		return $product instanceof WC_Product ? $product : null;
	}
}

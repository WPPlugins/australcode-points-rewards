<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Service\RedemptionService;
use Australcode\Rewards\Service\WalletService;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Los puntos que GANÓ un pedido, para la página de gracias: el shortcode `[acrwd_order_points]` y la
 * etiqueta dinámica de Bricks `{acrwd_order_points}`.
 *
 * LA FUENTE ES EL LEDGER, no una meta nueva. El pedido sólo guarda `_acrwd_points_awarded` (la fecha);
 * el monto vive en sus movimientos: lo ganado (Earn) menos lo recuperado por reembolsos (Refund), la
 * misma cuenta de `acrwd_order_earned_points`. Así sirve para los pedidos premiados antes de 1.5.7 y un
 * reembolso parcial baja la cifra sin que nadie la reescriba.
 *
 * A diferencia de ese filtro, acá NO hay preview: «ganaste» sólo se dice de lo acreditado. Un pedido
 * todavía sin premiar (el disparo es «completado» y el pago lo dejó en «procesando»), revertido, o con
 * los puntos retenidos de un invitado, no imprime nada.
 *
 * Quién lo ve: el pedido de un cliente, sólo ese cliente con su sesión; el de un invitado, quien trae
 * su `key` (la de la URL de la página de gracias) y no tendría que verificar su correo para ver el
 * pedido en WooCommerce (A-10). Sin eso, nada: el id de un pedido se adivina.
 */
final class OrderPoints {

	private const AWARDED_META  = '_acrwd_points_awarded';
	private const REVERTED_META = '_acrwd_points_reverted';
	private const TAG           = 'acrwd_order_points';

	public function __construct(
		private readonly WalletService $wallet,
		private readonly SettingsRepository $settings,
		private readonly ?RedemptionService $redemption = null,
		private readonly SurfaceRenderer $surface = new SurfaceRenderer(),
	) {
	}

	public function register(): void {
		add_shortcode( 'acrwd_order_points', array( $this, 'shortcode' ) ); // Literal: HelpPageTest lo lee del fuente.
		add_filter( 'bricks/dynamic_tags_list', array( $this, 'bricks_tags' ) );
		add_filter( 'bricks/dynamic_data/render_tag', array( $this, 'bricks_render_tag' ), 10, 3 );
		add_filter( 'bricks/dynamic_data/render_content', array( $this, 'bricks_render_content' ), 10, 2 );
		add_filter( 'bricks/frontend/render_data', array( $this, 'bricks_render_content' ), 10, 2 );
	}

	/**
	 * `[acrwd_order_points]`
	 *
	 * - `order_id`: el pedido; por defecto, el de la página de gracias (`order-received`).
	 * - `format`: `text` (por defecto, la frase) o `number` (sólo la cifra, sin etiqueta ni envoltorio:
	 *   Tigo lo usa así dentro de un texto de Bricks; los atributos comunes no aplican).
	 * - `text`: la plantilla de la frase, con `{points}`, `{points_label}` y `{value}` (el monto pelado).
	 * - los comunes de SurfaceRenderer (`class`, `variant`, `align`, `accent`, `icon`): la frase pasa
	 *   por SurfaceRenderer (superficie `order-points`, 1.6.0) y los hooks del §1 la alcanzan.
	 *
	 * @param array<string,mixed>|string $atts
	 */
	public function shortcode( $atts ): string {
		$atts   = shortcode_atts(
			array(
				'order_id' => 0,
				'format'   => 'text',
				'text'     => '',
			) + SurfaceRenderer::COMMON,
			is_array( $atts ) ? $atts : array(),
			self::TAG
		);
		$points = $this->points( (int) $atts['order_id'] );
		if ( $points <= 0 ) {
			return '';
		}
		if ( 'number' === $atts['format'] ) {
			return esc_html( number_format_i18n( $points ) );
		}

		return $this->surface->render(
			'order-points',
			$atts,
			fn ( array $a ): array => array(
				'points'  => $points,
				'message' => $this->message( $points, is_string( $a['text'] ?? null ) ? $a['text'] : '' ),
			),
			array( 'acfk', 'acrwd-scope', 'acrwd-order-points' ),
			array( SurfaceRenderer::class, 'print_paragraph' )
		);
	}

	/** La frase: el `text` de la instancia (escapado antes de reemplazar) o la de siempre. */
	private function message( int $points, string $text ): string {
		$settings = $this->settings->get();
		$values   = array(
			'{points}'       => esc_html( number_format_i18n( $points ) ),
			'{points_label}' => esc_html( 1 === $points ? $settings->singular_label() : $settings->plural_label() ),
			'{value}'        => ProductPointsHook::money( $settings, $this->redemption, $points ),
		);
		if ( '' !== trim( $text ) ) {
			return SurfaceRenderer::message( $text, $values );
		}
		/* translators: keep the {points} and {points_label} placeholders. */
		return MessageTemplate::render( __( 'You earned <strong>{points} {points_label}</strong> with this order.', 'australcode-points-rewards' ), $values );
	}

	/**
	 * Los puntos netos que dejó el pedido, o 0 si no corresponde mostrarlos (no existe, no es de
	 * quien mira, todavía no se premió, se revirtió o un reembolso se los llevó todos).
	 *
	 * @param int $order_id 0 = el pedido de la página de gracias.
	 */
	public function points( int $order_id = 0 ): int {
		$order = $this->order( $order_id );
		if ( null === $order || ! self::viewer_owns( $order ) ) {
			return 0;
		}
		if ( '' === (string) $order->get_meta( self::AWARDED_META ) || '' !== (string) $order->get_meta( self::REVERTED_META ) ) {
			return 0;
		}
		$earned = $this->wallet->points_earned_for_order( $order->get_id() );
		if ( $earned <= 0 ) {
			return 0;
		}
		return max( 0, $earned - $this->wallet->points_clawed_back_for_order( $order->get_id() ) );
	}

	/**
	 * @param array<int, array<string, string>> $tags
	 * @return array<int, array<string, string>>
	 */
	public function bricks_tags( $tags ): array {
		$tags   = (array) $tags;
		$tags[] = array(
			'name'  => '{' . self::TAG . '}',
			'label' => esc_html__( 'Points earned by the order (thank-you page)', 'australcode-points-rewards' ),
			'group' => esc_html__( 'Australcode Rewards', 'australcode-points-rewards' ),
		);
		return $tags;
	}

	/**
	 * La etiqueta suelta (sin llaves): la cifra, o '' si no hay nada que mostrar (para la condición
	 * «dynamic data» de Bricks: `{acrwd_order_points}` no vacío).
	 *
	 * @param mixed $tag
	 * @param mixed $post
	 * @param mixed $context
	 * @return mixed
	 */
	public function bricks_render_tag( $tag, $post = null, $context = 'text' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- firma del filtro.
		if ( self::TAG !== $tag && '{' . self::TAG . '}' !== $tag ) {
			return $tag;
		}
		return $this->tag_value();
	}

	/**
	 * La etiqueta dentro de un texto («Ganaste {acrwd_order_points} Tigo Puntos»).
	 *
	 * @param mixed $content
	 * @param mixed $post
	 * @return mixed
	 */
	public function bricks_render_content( $content, $post = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- firma del filtro.
		if ( ! is_string( $content ) || ! str_contains( $content, '{' . self::TAG . '}' ) ) {
			return $content;
		}
		return str_replace( '{' . self::TAG . '}', esc_html( $this->tag_value() ), $content );
	}

	private function tag_value(): string {
		$points = $this->points();
		return $points > 0 ? number_format_i18n( $points ) : '';
	}

	private function order( int $order_id ): ?WC_Order {
		if ( $order_id <= 0 ) {
			$order_id = absint( get_query_var( 'order-received' ) );
		}
		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * El pedido de un cliente, sólo él con su sesión; el de un invitado, quien trae su `key`.
	 */
	private static function viewer_owns( WC_Order $order ): bool {
		$customer = $order->get_customer_id();
		if ( $customer > 0 ) {
			return get_current_user_id() === $customer;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- la key del pedido es la credencial (lo mismo que hace WooCommerce en la página de gracias); sólo se lee.
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		return '' !== $key && hash_equals( (string) $order->get_order_key(), $key ) && ! self::guest_must_verify_email( $order );
	}

	/**
	 * Si WooCommerce le exigiría al invitado verificar su correo antes de mostrarle el pedido.
	 *
	 * 🔴 wp-auditor/A-10 (1.6.0). Con la `key` sola se mostraban los puntos de un pedido de invitado que
	 * la propia página de gracias de WooCommerce esconde detrás del formulario «verifica tu correo»
	 * (pasados los 10 minutos de gracia y sin la sesión de quien compró): un enlace reenviado o filtrado
	 * mostraba lo que WooCommerce ya no muestra.
	 *
	 * PARCHE rotulado: la regla vive en `Automattic\WooCommerce\Internal\Utilities\Users::
	 * should_user_verify_order_email()` (WooCommerce 8.0+), que es INTERNA. Se llama sólo si existe
	 * (`class_exists` + `method_exists`); sin ella, la key sigue bastando, como antes. La raíz es que
	 * WooCommerce no expone una API pública de «este visitante puede ver este pedido»: si la publica,
	 * esto pasa a ella. Lo que el invitado acaba de tipear en ese formulario se le pasa igual que lo hace
	 * WooCommerce (`check_submission` con el nonce `wc_verify_email`).
	 */
	private static function guest_must_verify_email( WC_Order $order ): bool {
		$users = 'Automattic\\WooCommerce\\Internal\\Utilities\\Users';
		// Los stubs de WooCommerce no traen esta clase interna: PHPStan da el `method_exists()` por falso.
		if ( ! class_exists( $users ) || ! method_exists( $users, 'should_user_verify_order_email' ) ) { // @phpstan-ignore function.impossibleType
			return false;
		}
		$supplied = null;
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- el nonce de WooCommerce se verifica acá mismo.
		$nonce = isset( $_POST['check_submission'] ) ? sanitize_text_field( wp_unslash( $_POST['check_submission'] ) ) : '';
		if ( '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wc_verify_email' ) && isset( $_POST['email'] ) ) {
			$supplied = sanitize_email( wp_unslash( $_POST['email'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return (bool) $users::should_user_verify_order_email( $order->get_id(), $supplied, 'order-received' );
	}
}

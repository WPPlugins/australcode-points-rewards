<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Service\WalletService;
use WC_Email;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Appends a points line to the customer's WooCommerce order email when that
 * order earned points — reusing WC's existing transactional emails rather than
 * shipping standalone email classes. Skips admin copies and orders that didn't
 * earn (no awarded meta).
 *
 * 🔴 QUÉ DEFECTOS CIERRA.
 * - tienda/T-01 (la mitad del render; la del orden de hooks es wp-auditor/A-18, W1): WooCommerce
 *   arma el correo de REEMBOLSO antes de que la reversa marque el pedido, así que la línea «You
 *   earned rewards… balance is now X» salía ahí con el saldo todavía inflado, y en cada correo
 *   posterior de un pedido revertido. Ahora no sale en los correos de reembolso ni en un pedido
 *   revertido, reembolsado o cancelado, y dice lo que ESTE pedido dejó (`{points}`).
 * - tienda/T-31: la plantilla admitía HTML al guardar y lo imprimía escapado (`&lt;strong&gt;`), y
 *   el texto plano metía entidades (`&#039;`). HTML de post en el correo HTML, texto sin etiquetas
 *   ni entidades en el plano.
 */
final class OrderEmailPoints {

	private const AWARDED_META  = '_acrwd_points_awarded';
	private const REVERTED_META = '_acrwd_points_reverted';

	/** Los correos que cuentan una devolución: ahí «ganaste puntos» es falso. */
	private const REFUND_EMAILS = array( 'customer_refunded_order', 'customer_partially_refunded_order', 'customer_cancelled_order', 'customer_failed_order' );

	public function __construct(
		private readonly WalletService $wallet,
		private readonly SettingsRepository $settings,
	) {
	}

	public function register(): void {
		add_action( 'woocommerce_email_after_order_table', array( $this, 'render' ), 15, 4 );
	}

	public function render( WC_Order $order, bool $sent_to_admin, bool $plain_text, WC_Email $email ): void {
		if ( $sent_to_admin || in_array( (string) $email->id, self::REFUND_EMAILS, true ) ) {
			return;
		}

		$user_id = $order->get_customer_id();
		if ( $user_id <= 0 || '' === (string) $order->get_meta( self::AWARDED_META ) || '' !== (string) $order->get_meta( self::REVERTED_META ) ) {
			return;
		}
		if ( $order->has_status( array( 'refunded', 'cancelled', 'failed' ) ) ) {
			return;
		}

		$settings = $this->settings->get();
		if ( ! $settings->show_order_email ) {
			return;
		}
		$balance = $this->wallet->get_balance( $user_id )->points_balance;
		$label   = 1 === $balance ? $settings->points_label_singular : $settings->points_label_plural;
		// Lo que ESTE pedido dejó, neto de reembolsos parciales (la API de lectura de W1).
		$earned = (int) apply_filters( 'acrwd_order_earned_points', 0, $order );

		// `msg_email` del comerciante lo aplica TextRegistry por esta clave.
		/* translators: keep the {balance}, {points} and {points_label} placeholders. */
		$template = (string) apply_filters( 'acrwd_text', __( 'You earned rewards with this order. Your points balance is now {balance} {points_label}.', 'australcode-points-rewards' ), 'order_email', array( 'order_id' => $order->get_id() ) );
		$message  = MessageTemplate::render(
			$template,
			array(
				'{balance}'      => number_format_i18n( $balance ),
				'{points}'       => number_format_i18n( max( 0, $earned ) ),
				'{points_label}' => $label,
			)
		);

		if ( $plain_text ) {
			// Texto plano: ni etiquetas ni entidades (un correo de texto no se decodifica).
			echo "\n" . html_entity_decode( wp_strip_all_tags( $message ), ENT_QUOTES, 'UTF-8' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- texto plano sin etiquetas; no es HTML.
		} else {
			echo '<p style="margin:16px 0;">' . wp_kses_post( $message ) . '</p>';
		}
	}
}

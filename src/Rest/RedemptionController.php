<?php

declare(strict_types=1);

namespace Australcode\Rewards\Rest;

use Australcode\Rewards\Domain\Redemption\RedemptionQuote;
use Australcode\Rewards\Frontend\RedemptionSession;
use Australcode\Rewards\Service\RedemptionService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * REST endpoints under acrwd/v1/redemption:
 *  - GET  /redemption/quote   preview points -> discount (no side effects)
 *  - POST /redemption/apply   store the chosen points in the cart session
 *  - POST /redemption/clear   remove the redemption from the session
 *
 * The actual debit happens at checkout (RedemptionCartHook), not here.
 *
 * Cada handler carga la sesión y el carrito de WooCommerce antes de leerlos
 * (RedemptionSession::ensure_cart(), el patrón de la Store API): por `wp-json/` WC no los
 * arma, y sin esto el tope del carrito daba 0 y todo canje contestaba `nothing_to_redeem`
 * (api/R-04 ≡ A-9; la causa medida y lo descartado, en docs/adr/016). La escritura es la de
 * todas las superficies: RedemptionSession::set_points() guarda lo que el quote deja canjear.
 */
final class RedemptionController extends AbstractController {

	public function __construct(
		private readonly RedemptionService $redemption,
		private readonly RedemptionSession $session,
	) {
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$points_arg = array(
			// Sin sanitize_callback propio a propósito: uno propio reemplaza al
			// `rest_parse_request_arg` por defecto y se salta la validación del schema
			// (con `absint`, `points=-5` se canjeaba como 5).
			'points' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/redemption/quote',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_quote' ),
				'permission_callback' => array( $this, 'check_logged_in' ),
				'args'                => $points_arg,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/redemption/apply',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'apply' ),
				'permission_callback' => array( $this, 'check_logged_in' ),
				'args'                => $points_arg,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/redemption/clear',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'clear' ),
				'permission_callback' => array( $this, 'check_logged_in' ),
			)
		);
	}

	public function check_logged_in(): bool {
		return is_user_logged_in();
	}

	public function get_quote( WP_REST_Request $request ): WP_REST_Response {
		$cart  = $this->session->ensure_cart();
		$quote = null !== $cart
			? $this->redemption->quote_cart( get_current_user_id(), (int) $request->get_param( 'points' ), $cart )
			: $this->session->quote( (int) $request->get_param( 'points' ) );
		return new WP_REST_Response( $this->payload( $quote ), 200 );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function apply( WP_REST_Request $request ) {
		$this->session->ensure_cart();
		if ( ! $this->session->has_session() ) {
			return $this->no_session();
		}

		$quote = $this->session->set_points( (int) $request->get_param( 'points' ) );
		if ( null === $quote || ! $quote->valid ) {
			return new WP_REST_Response( $this->payload( $quote ?? RedemptionQuote::invalid( 'nothing_to_redeem' ) ), 422 );
		}

		return new WP_REST_Response( $this->payload( $quote ), 200 );
	}

	/**
	 * `cleared:true` sólo cuando, después de limpiar, la sesión no tiene canje: antes contestaba
	 * true aunque no hubiera sesión donde limpiar, y el fee seguía en el carrito.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function clear( WP_REST_Request $request ) {
		unset( $request );
		$this->session->ensure_cart();
		if ( ! $this->session->clear() ) {
			return $this->no_session();
		}
		return new WP_REST_Response(
			array(
				'cleared' => true,
				'applied' => $this->session->session_points(),
			),
			200
		);
	}

	private function no_session(): WP_Error {
		return new WP_Error(
			'acrwd_no_cart_session',
			__( 'There is no cart session to apply the redemption to.', 'australcode-points-rewards' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function payload( RedemptionQuote $quote ): array {
		return array(
			'valid'  => $quote->valid,
			'points' => $quote->points,
			'amount' => $quote->amount,
			'reason' => $quote->reason,
		);
	}
}

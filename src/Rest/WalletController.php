<?php

declare(strict_types=1);

namespace Australcode\Rewards\Rest;

use Australcode\Rewards\Domain\Wallet\Transaction;
use Australcode\Rewards\Domain\Wallet\LedgerReason;
use Australcode\Rewards\Domain\Wallet\TransactionType;
use Australcode\Rewards\Service\WalletService;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * REST endpoints under acrwd/v1/wallet:
 *  - GET  /wallet/balance        current user's balance
 *  - GET  /wallet/transactions   current user's ledger (paginated)
 *  - POST /wallet/adjust         admin manual adjustment
 *
 * `/wallet/adjust` valida en la frontera (usuario existente, puntos ≠ 0 y en rango, motivo
 * ≤ 191 caracteres) y dispara `acrwd_points_adjusted` como la pantalla Clientes, salvo
 * `notify=false` (api/R-06, DS-19).
 */
final class WalletController extends AbstractController {

	/** Techo de una página del ledger (api/R-15). */
	private const MAX_PAGE = 100;

	/** Un ajuste manual no mueve más de mil millones de puntos: más es un error de integración. */
	private const MAX_ADJUST = 1000000000;

	public function __construct( private readonly WalletService $wallet ) {
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/wallet/balance',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_balance' ),
				'permission_callback' => array( $this, 'check_logged_in' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/wallet/transactions',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_transactions' ),
				'permission_callback' => array( $this, 'check_logged_in' ),
				// Sin sanitize_callback propio: el schema (minimum/maximum) valida y rechaza con
				// 400. Con `absint` no había techo y `limit=-5` se leía como 5 (api/R-15).
				'args'                => array(
					'limit'  => array(
						'type'    => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => self::MAX_PAGE,
					),
					'offset' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/wallet/adjust',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'adjust' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
				'args'                => array(
					'user_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'minimum'           => 1,
						'validate_callback' => array( $this, 'validate_existing_user' ),
					),
					'points'  => array(
						'type'              => 'integer',
						'required'          => true,
						'minimum'           => -self::MAX_ADJUST,
						'maximum'           => self::MAX_ADJUST,
						'validate_callback' => array( $this, 'validate_non_zero' ),
					),
					// maxLength en CARACTERES (rest_validate_request_arg usa mb_strlen), igual
					// que `reason varchar(191)`: un motivo que no cabe hacía fallar el INSERT del
					// ledger DESPUÉS de mover el saldo (api/R-03). Se valida antes de sanear.
					'reason'  => array(
						'type'              => 'string',
						'default'           => '',
						'maxLength'         => self::MAX_TEXT,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
					// DS-19: el ajuste por REST avisa al cliente igual que el de la pantalla; una
					// integración masiva lo apaga por request.
					'notify'  => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
	}

	public function check_logged_in(): bool {
		return is_user_logged_in();
	}

	public function get_balance( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );
		$balance = $this->wallet->get_balance( get_current_user_id() );
		return new WP_REST_Response( $balance->to_row(), 200 );
	}

	public function get_transactions( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$limit   = max( 1, (int) $request->get_param( 'limit' ) );
		$offset  = max( 0, (int) $request->get_param( 'offset' ) );

		$data = array_map(
			static fn ( Transaction $entry ): array => array(
				'id'            => $entry->id,
				'type'          => $entry->type->value,
				'points_delta'  => $entry->points_delta,
				'balance_after' => $entry->balance_after,
				'order_id'      => $entry->order_id,
				'reason'        => $entry->reason,
				'created_at'    => $entry->created_at,
			),
			$this->wallet->get_transactions( $user_id, $limit, $offset )
		);

		return new WP_REST_Response(
			array(
				'transactions' => $data,
				'total'        => $this->wallet->count_transactions( $user_id ),
			),
			200
		);
	}

	public function adjust( WP_REST_Request $request ): WP_REST_Response {
		$user_id = (int) $request->get_param( 'user_id' );
		$points  = (int) $request->get_param( 'points' );
		$reason  = (string) $request->get_param( 'reason' );

		// dinero/D-17: el motivo es un CÓDIGO, que se traduce al mostrar en el idioma de quien mira.
		// Sin texto, `credit()` guarda el inglés de la plantilla como respaldo; con texto, se guarda el
		// del comerciante y `LedgerReason::label()` lo muestra tal cual.
		$entry = $this->wallet->credit(
			$user_id,
			$points,
			TransactionType::Adjust,
			$reason,
			null,
			null,
			LedgerReason::MANUAL_ADJUSTMENT
		);

		if ( (bool) $request->get_param( 'notify' ) ) {
			/** This action is documented in src/Admin/CustomersPage.php (acrwd_points_adjusted). */
			do_action( 'acrwd_points_adjusted', $user_id, $points );
		}

		return new WP_REST_Response(
			array(
				'transaction_id' => $entry->id,
				'balance_after'  => $entry->balance_after,
				'points'         => $entry->points_delta,
				'type'           => $entry->type->value,
				'reason'         => $entry->reason,
				'created_at'     => $entry->created_at,
			),
			200
		);
	}
}

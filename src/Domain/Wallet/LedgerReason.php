<?php

declare(strict_types=1);

namespace Australcode\Rewards\Domain\Wallet;

defined( 'ABSPATH' ) || exit;

/**
 * El motivo de un movimiento del ledger como CÓDIGO más argumentos, traducido al mostrarlo.
 *
 * 🔴 QUÉ DEFECTO CIERRA (dinero/D-17 ≡ pro/P-21 · tienda/T-16 · wp-auditor/A-31). El motivo se
 * guardaba como un literal en inglés —o, cuando pasaba por `__()`, congelado en el idioma de
 * QUIEN escribió: el cron, el admin— y se imprimía tal cual. Una tienda en es_CL mostraba
 * «Earned from order #123» en Mi cuenta, y un comentario `translators:` sobre un `sprintf` sin
 * `__()` le anunciaba a las herramientas de i18n una llamada que no existía.
 *
 * AHORA. Quien escribe guarda `reason_code` (una de las constantes de acá) y `reason_args`
 * (JSON: `order`, `coupon`, `product`, `streak`, `count`). `reason` sigue guardando el texto en
 * inglés, como respaldo para quien lee la fila cruda (REST, exports), pero ya no es lo que se
 * muestra: `label()` traduce en el idioma de quien MIRA.
 *
 * LAS FILAS VIEJAS. M0012 rellena el código de los literales conocidos, y `infer()` —la misma
 * tabla de patrones— es además el respaldo en vivo de `label()` y de la reproducción del ledger
 * (`CustomTableExpiryGateway::rebuild_lots()`), así que una fila sin código se reconoce igual.
 * Un texto libre del comerciante no calza con ningún patrón y se muestra tal cual: es su idioma.
 *
 * CORE: lo usan el free y el Pro. Los códigos de bonos y cupones son Pro en su uso, pero una
 * constante no es código Pro: sin ella el free no podría ni mostrar un historial importado.
 */
final class LedgerReason {

	// Pedidos (core).
	public const ORDER_EARNED          = 'order_earned';
	public const GUEST_ORDER_EARNED    = 'guest_order_earned';
	public const ORDER_PARTIAL_REFUND  = 'order_partial_refund';
	public const ORDER_REVERTED        = 'order_reverted';
	public const ORDER_REDEEMED        = 'order_redeemed';
	public const REDEMPTION_RETURNED   = 'redemption_returned';
	public const REDEMPTION_RECHARGED  = 'redemption_recharged';
	public const REDEMPTION_RELEASED   = 'redemption_released_unpaid';
	public const ORDER_REFUND_DELETED  = 'order_refund_deleted';
	public const REDEMPTION_UNRETURNED = 'redemption_return_reversed';

	// Vencimiento y ajustes.
	public const POINTS_EXPIRED        = 'points_expired';
	public const POINTS_EXPIRED_MANUAL = 'points_expired_manual';
	public const MANUAL_ADJUSTMENT     = 'manual_adjustment';
	public const BULK_ADDITION         = 'bulk_addition';
	public const BULK_DEDUCTION        = 'bulk_deduction';

	// Importación YITH (DS-15).
	public const YITH_IMPORT   = 'yith_import';
	public const YITH_EARNED   = 'yith_earned';
	public const YITH_REDEEMED = 'yith_redeemed';
	public const YITH_BALANCE  = 'yith_balance_adjustment';

	// Importación FIEL del historial de YITH (ADR-028): lo que no tiene un código propio del plugin.
	public const YITH_RECONCILIATION = 'yith_reconciliation';
	public const YITH_BONUS          = 'yith_bonus';
	public const YITH_BONUS_REMOVED  = 'yith_bonus_removed';
	public const YITH_SHARED         = 'yith_shared_points';
	public const YITH_OTHER          = 'yith_other';

	// Bonos (Pro en su uso).
	public const SIGNUP_BONUS           = 'signup_bonus';
	public const DAILY_LOGIN            = 'daily_login';
	public const FIRST_ORDER_BONUS      = 'first_order_bonus';
	public const REVIEW_BONUS           = 'review_bonus';
	public const BIRTHDAY_BONUS         = 'birthday_bonus';
	public const PROFILE_BONUS          = 'profile_bonus';
	public const ORDERS_MILESTONE_BONUS = 'orders_milestone_bonus';
	public const CART_THRESHOLD_BONUS   = 'cart_threshold_bonus';
	public const LIFETIME_SPEND_BONUS   = 'lifetime_spend_bonus';
	public const REFERRAL_REFERRER      = 'referral_referrer';
	public const REFERRAL_REFEREE       = 'referral_referee';
	public const BONUS_REVERTED         = 'bonus_reverted';

	// Canje por cupón (Pro en su uso).
	public const COUPON_REDEEMED         = 'coupon_redeemed';
	public const COUPON_RESERVE_RELEASED = 'coupon_reserve_released';
	public const COUPON_EXPIRED_REFUND   = 'coupon_expired_refund';

	/**
	 * Los códigos que DEVUELVEN puntos canjeados. La reproducción del ledger los usa para
	 * reabrir los lotes que consumió el canje devuelto (A-12, ADR-014).
	 */
	public const RETURN_CODES = array(
		self::REDEMPTION_RETURNED,
		self::REDEMPTION_RELEASED,
		self::COUPON_RESERVE_RELEASED,
		self::COUPON_EXPIRED_REFUND,
	);

	/**
	 * Código => plantilla en inglés (la que se guarda en `reason` y la que reconoce `infer()`).
	 *
	 * El marcador es siempre `%s`, y el ORDEN de los argumentos es el de `ARGS`. No hay
	 * `__()` acá a propósito: estas son las cadenas de los datos, no de la interfaz. Las
	 * traducibles están en `label()`, una por una, para que las herramientas de i18n las vean.
	 */
	private const TEMPLATES = array(
		self::ORDER_EARNED            => 'Earned from order #%s',
		self::GUEST_ORDER_EARNED      => 'Earned from guest order #%s',
		self::ORDER_PARTIAL_REFUND    => 'Partial refund of order #%s',
		self::ORDER_REVERTED          => 'Reverted points from order #%s',
		self::ORDER_REDEEMED          => 'Redeemed on order #%s',
		self::REDEMPTION_RETURNED     => 'Redemption refunded from order #%s',
		self::REDEMPTION_RECHARGED    => 'Redemption re-charged: order #%s was paid after all',
		self::REDEMPTION_RELEASED     => 'Redemption released: order #%s was not paid in time',
		self::ORDER_REFUND_DELETED    => 'Refund deleted: points from order #%s restored',
		self::REDEMPTION_UNRETURNED   => 'Refund deleted: redemption on order #%s charged again',
		self::POINTS_EXPIRED          => 'Points expired',
		self::POINTS_EXPIRED_MANUAL   => 'Points expired (manual)',
		self::MANUAL_ADJUSTMENT       => 'Manual adjustment',
		self::BULK_ADDITION           => 'Bulk addition',
		self::BULK_DEDUCTION          => 'Bulk deduction',
		self::YITH_IMPORT             => 'Balance brought over from your history',
		self::YITH_EARNED             => 'Points earned (history brought over)',
		self::YITH_REDEEMED           => 'Points used (history brought over)',
		self::YITH_BALANCE            => 'Balance adjustment (history brought over)',
		self::YITH_RECONCILIATION     => 'Balance adjusted when bringing over your history',
		self::YITH_BONUS              => 'Bonus points',
		self::YITH_BONUS_REMOVED      => 'Bonus points removed',
		self::YITH_SHARED             => 'Points shared',
		self::YITH_OTHER              => 'Points adjustment',
		self::SIGNUP_BONUS            => 'Signup bonus',
		self::DAILY_LOGIN             => 'Daily login (streak %s)',
		self::FIRST_ORDER_BONUS       => 'First order bonus (order #%s)',
		self::REVIEW_BONUS            => 'Review bonus (product #%s)',
		self::BIRTHDAY_BONUS          => 'Birthday bonus',
		self::PROFILE_BONUS           => 'Profile completion bonus',
		self::ORDERS_MILESTONE_BONUS  => 'Orders milestone bonus (%s orders)',
		self::CART_THRESHOLD_BONUS    => 'Cart threshold bonus (order #%s)',
		self::LIFETIME_SPEND_BONUS    => 'Lifetime spend milestone bonus',
		self::REFERRAL_REFERRER       => 'Referral reward (referrer)',
		self::REFERRAL_REFEREE        => 'Referral reward (referee)',
		self::BONUS_REVERTED          => 'Bonus reverted: order #%s',
		self::COUPON_REDEEMED         => 'Redeemed for coupon %s',
		self::COUPON_RESERVE_RELEASED => 'Redemption reserve released for %s',
		self::COUPON_EXPIRED_REFUND   => 'Refund: coupon %s expired unused',
	);

	/**
	 * Textos que el ledger GUARDÓ en versiones anteriores para un código, para que `infer()` los siga
	 * reconociendo en una fila sin código. Hasta 1.4.x los motivos del import nombraban a YITH; desde
	 * 1.5.0 el texto que ve el cliente es neutro (el plugin anterior no se le nombra) y el detalle queda
	 * en el contexto del asiento (`reason_args`: `yith_log`, `action`).
	 */
	private const LEGACY_TEMPLATES = array(
		self::YITH_IMPORT   => 'Imported from YITH Points and Rewards',
		self::YITH_EARNED   => 'Imported from YITH: points collected',
		self::YITH_REDEEMED => 'Imported from YITH: points used',
		self::YITH_BALANCE  => 'Imported from YITH: balance adjustment',
	);

	/** Código => nombre del argumento que llena el `%s` (o null si no lleva). */
	private const ARGS = array(
		self::ORDER_EARNED            => 'order',
		self::GUEST_ORDER_EARNED      => 'order',
		self::ORDER_PARTIAL_REFUND    => 'order',
		self::ORDER_REVERTED          => 'order',
		self::ORDER_REDEEMED          => 'order',
		self::REDEMPTION_RETURNED     => 'order',
		self::REDEMPTION_RECHARGED    => 'order',
		self::REDEMPTION_RELEASED     => 'order',
		self::ORDER_REFUND_DELETED    => 'order',
		self::REDEMPTION_UNRETURNED   => 'order',
		self::DAILY_LOGIN             => 'streak',
		self::FIRST_ORDER_BONUS       => 'order',
		self::REVIEW_BONUS            => 'product',
		self::ORDERS_MILESTONE_BONUS  => 'count',
		self::CART_THRESHOLD_BONUS    => 'order',
		self::BONUS_REVERTED          => 'order',
		self::COUPON_REDEEMED         => 'coupon',
		self::COUPON_RESERVE_RELEASED => 'coupon',
		self::COUPON_EXPIRED_REFUND   => 'coupon',
	);

	/** Argumentos que son números (el resto, como el código de cupón, es texto). */
	private const NUMERIC_ARGS = array( 'order', 'product', 'streak', 'count' );

	/** Si el código existe en el catálogo. */
	public static function is_known( string $code ): bool {
		return isset( self::TEMPLATES[ $code ] );
	}

	/**
	 * El texto en inglés que se guarda en `reason`, como respaldo de la fila cruda.
	 *
	 * @param array<string,scalar> $args
	 */
	public static function english( string $code, array $args = array() ): string {
		if ( ! isset( self::TEMPLATES[ $code ] ) ) {
			return '';
		}
		$arg = self::ARGS[ $code ] ?? null;
		if ( null === $arg ) {
			return self::TEMPLATES[ $code ];
		}
		return sprintf( self::TEMPLATES[ $code ], (string) ( $args[ $arg ] ?? '' ) );
	}

	/**
	 * Reconoce un motivo guardado como texto (una fila anterior a M0012).
	 *
	 * Mira el literal en inglés y, si WordPress está cargado, también su traducción en el
	 * idioma de este request: `GuestOrderLinkHook`, `CartThresholdHook` y el canje por cupón
	 * pasaban por `__()` al ESCRIBIR, así que en una tienda en español quedó el español.
	 *
	 * @return array{0:string,1:array<string,int|string>}|null Código y argumentos, o null si no calza.
	 */
	public static function infer( string $reason ): ?array {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			return null;
		}
		$pares = array();
		foreach ( self::TEMPLATES as $code => $template ) {
			$pares[] = array( $code, $template );
		}
		foreach ( self::LEGACY_TEMPLATES as $code => $template ) {
			$pares[] = array( $code, $template );
		}
		foreach ( $pares as [ $code, $template ] ) {
			$plantillas = array( $template );
			if ( function_exists( 'translate' ) ) {
				// phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.NonSingularStringLiteralText -- reconocer lo que ya se escribió traducido, no traducir para mostrar.
				$traducida = (string) translate( $template, 'australcode-points-rewards' );
				if ( $traducida !== $template ) {
					$plantillas[] = $traducida;
				}
			}
			foreach ( $plantillas as $plantilla ) {
				// `preg_quote()` no escapa `%`, así que el marcador sobrevive y se vuelve el grupo.
				$regex = '#^' . str_replace( '%s', '(.+?)', preg_quote( $plantilla, '#' ) ) . '$#u';
				if ( 1 !== preg_match( $regex, $reason, $m ) ) {
					continue;
				}
				$arg = self::ARGS[ $code ] ?? null;
				if ( null === $arg ) {
					return array( $code, array() );
				}
				$valor = (string) ( $m[1] ?? '' );
				if ( in_array( $arg, self::NUMERIC_ARGS, true ) ) {
					if ( 1 !== preg_match( '/^\d+$/', $valor ) ) {
						continue;
					}
					return array( $code, array( $arg => (int) $valor ) );
				}
				return array( $code, array( $arg => $valor ) );
			}
		}
		return null;
	}

	/**
	 * El código de una fila: el guardado, o el inferido de su texto si es anterior a M0012.
	 */
	public static function code_of( Transaction $t ): string {
		if ( '' !== $t->reason_code ) {
			return $t->reason_code;
		}
		$inferido = self::infer( $t->reason );
		return null === $inferido ? '' : $inferido[0];
	}

	/** Si la fila devuelve puntos canjeados (reabre lotes en la reproducción, A-12). */
	public static function is_return( Transaction $t ): bool {
		return $t->points_delta > 0
			&& TransactionType::Adjust === $t->type
			&& in_array( self::code_of( $t ), self::RETURN_CODES, true );
	}

	/**
	 * El motivo para MOSTRAR, traducido en el idioma de quien mira. Texto plano: escapa quien
	 * lo imprime.
	 */
	public static function label( Transaction $t ): string {
		$code = $t->reason_code;
		$args = $t->reason_args;
		if ( '' === $code ) {
			$inferido = self::infer( $t->reason );
			if ( null === $inferido ) {
				return $t->reason; // texto libre del comerciante: su idioma, tal cual.
			}
			[ $code, $args ] = $inferido;
		}

		// Un ajuste con texto propio muestra el texto: es lo que escribió el comerciante.
		if ( in_array( $code, array( self::MANUAL_ADJUSTMENT, self::BULK_ADDITION, self::BULK_DEDUCTION ), true )
			&& '' !== $t->reason
			&& self::english( $code, $args ) !== $t->reason ) {
			return $t->reason;
		}

		$valor = self::display_arg( $code, $args );
		$texto = self::translated_template( $code );
		if ( '' === $texto ) {
			return '' !== $t->reason ? $t->reason : $code;
		}
		return null === $valor ? $texto : sprintf( $texto, $valor );
	}

	/**
	 * El argumento listo para mostrar. Un pedido se muestra por su NÚMERO, no por su id
	 * interno: son distintos en cualquier tienda con un plugin de numeración.
	 *
	 * @param array<string,int|string|float|bool> $args
	 */
	private static function display_arg( string $code, array $args ): ?string {
		$arg = self::ARGS[ $code ] ?? null;
		if ( null === $arg ) {
			return null;
		}
		$valor = (string) ( $args[ $arg ] ?? '' );
		if ( 'order' === $arg && '' !== $valor && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( (int) $valor );
			if ( $order instanceof \WC_Order ) {
				return (string) $order->get_order_number();
			}
		}
		return $valor;
	}

	/**
	 * La plantilla traducida. Una llamada `__()` por cadena, con su comentario, para que
	 * `make-pot` las encuentre todas — y ninguna dentro de un array o un ternario.
	 */
	private static function translated_template( string $code ): string {
		switch ( $code ) {
			case self::ORDER_EARNED:
				/* translators: %s: order number. */
				return __( 'Earned from order #%s', 'australcode-points-rewards' );
			case self::GUEST_ORDER_EARNED:
				/* translators: %s: order number. */
				return __( 'Earned from guest order #%s', 'australcode-points-rewards' );
			case self::ORDER_PARTIAL_REFUND:
				/* translators: %s: order number. */
				return __( 'Partial refund of order #%s', 'australcode-points-rewards' );
			case self::ORDER_REVERTED:
				/* translators: %s: order number. */
				return __( 'Reverted points from order #%s', 'australcode-points-rewards' );
			case self::ORDER_REDEEMED:
				/* translators: %s: order number. */
				return __( 'Redeemed on order #%s', 'australcode-points-rewards' );
			case self::REDEMPTION_RETURNED:
				/* translators: %s: order number. */
				return __( 'Redemption refunded from order #%s', 'australcode-points-rewards' );
			case self::REDEMPTION_RECHARGED:
				/* translators: %s: order number. */
				return __( 'Redemption re-charged: order #%s was paid after all', 'australcode-points-rewards' );
			case self::REDEMPTION_RELEASED:
				/* translators: %s: order number. */
				return __( 'Redemption released: order #%s was not paid in time', 'australcode-points-rewards' );
			case self::ORDER_REFUND_DELETED:
				/* translators: %s: order number. */
				return __( 'Refund deleted: points from order #%s restored', 'australcode-points-rewards' );
			case self::REDEMPTION_UNRETURNED:
				/* translators: %s: order number. */
				return __( 'Refund deleted: redemption on order #%s charged again', 'australcode-points-rewards' );
			case self::POINTS_EXPIRED:
				return __( 'Points expired', 'australcode-points-rewards' );
			case self::POINTS_EXPIRED_MANUAL:
				return __( 'Points expired (manual)', 'australcode-points-rewards' );
			case self::MANUAL_ADJUSTMENT:
				return __( 'Manual adjustment', 'australcode-points-rewards' );
			case self::BULK_ADDITION:
				return __( 'Bulk addition', 'australcode-points-rewards' );
			case self::BULK_DEDUCTION:
				return __( 'Bulk deduction', 'australcode-points-rewards' );
			case self::YITH_IMPORT:
				return __( 'Balance brought over from your history', 'australcode-points-rewards' );
			case self::YITH_EARNED:
				return __( 'Points earned (history brought over)', 'australcode-points-rewards' );
			case self::YITH_REDEEMED:
				return __( 'Points used (history brought over)', 'australcode-points-rewards' );
			case self::YITH_BALANCE:
				return __( 'Balance adjustment (history brought over)', 'australcode-points-rewards' );
			case self::YITH_RECONCILIATION:
				return __( 'Balance adjusted when bringing over your history', 'australcode-points-rewards' );
			case self::YITH_BONUS:
				return __( 'Bonus points', 'australcode-points-rewards' );
			case self::YITH_BONUS_REMOVED:
				return __( 'Bonus points removed', 'australcode-points-rewards' );
			case self::YITH_SHARED:
				return __( 'Points shared', 'australcode-points-rewards' );
			case self::YITH_OTHER:
				return __( 'Points adjustment', 'australcode-points-rewards' );
			case self::SIGNUP_BONUS:
				return __( 'Signup bonus', 'australcode-points-rewards' );
			case self::DAILY_LOGIN:
				/* translators: %s: consecutive days of the login streak. */
				return __( 'Daily login (streak %s)', 'australcode-points-rewards' );
			case self::FIRST_ORDER_BONUS:
				/* translators: %s: order number. */
				return __( 'First order bonus (order #%s)', 'australcode-points-rewards' );
			case self::REVIEW_BONUS:
				/* translators: %s: product id. */
				return __( 'Review bonus (product #%s)', 'australcode-points-rewards' );
			case self::BIRTHDAY_BONUS:
				return __( 'Birthday bonus', 'australcode-points-rewards' );
			case self::PROFILE_BONUS:
				return __( 'Profile completion bonus', 'australcode-points-rewards' );
			case self::ORDERS_MILESTONE_BONUS:
				/* translators: %s: number of orders. */
				return __( 'Orders milestone bonus (%s orders)', 'australcode-points-rewards' );
			case self::CART_THRESHOLD_BONUS:
				/* translators: %s: order number. */
				return __( 'Cart threshold bonus (order #%s)', 'australcode-points-rewards' );
			case self::LIFETIME_SPEND_BONUS:
				return __( 'Lifetime spend milestone bonus', 'australcode-points-rewards' );
			case self::REFERRAL_REFERRER:
				return __( 'Referral reward (referrer)', 'australcode-points-rewards' );
			case self::REFERRAL_REFEREE:
				return __( 'Referral reward (referee)', 'australcode-points-rewards' );
			case self::BONUS_REVERTED:
				/* translators: %s: order number. */
				return __( 'Bonus reverted: order #%s', 'australcode-points-rewards' );
			case self::COUPON_REDEEMED:
				/* translators: %s: coupon code. */
				return __( 'Redeemed for coupon %s', 'australcode-points-rewards' );
			case self::COUPON_RESERVE_RELEASED:
				/* translators: %s: coupon code. */
				return __( 'Redemption reserve released for %s', 'australcode-points-rewards' );
			case self::COUPON_EXPIRED_REFUND:
				/* translators: %s: coupon code. */
				return __( 'Refund: coupon %s expired unused', 'australcode-points-rewards' );
		}
		return '';
	}
}

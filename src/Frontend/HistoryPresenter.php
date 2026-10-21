<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\SettingsRepository;
use Australcode\Rewards\Domain\Wallet\LedgerReason;
use Australcode\Rewards\Service\WalletService;

defined( 'ABSPATH' ) || exit;

/**
 * Los datos del historial de puntos, iguales en `[acrwd_history]`, su bloque y la pestaña Mi
 * cuenta → Rewards (plantilla `history.php`).
 *
 * 🔴 dinero/D-17 (la parte de mostrar, W4). El motivo se imprimía crudo: el literal en inglés que
 * guardaba quien escribió la fila, con el id INTERNO del pedido. Ahora sale de
 * `LedgerReason::label()` (W1): traducido en el idioma de quien mira y con el NÚMERO del pedido.
 */
final class HistoryPresenter {

	public function __construct(
		private readonly WalletService $wallet,
		private readonly SettingsRepository $settings,
	) {
	}

	/**
	 * Las filas para la plantilla.
	 *
	 * @return list<array{date:string,activity:string,delta:string}>
	 */
	public function rows( int $user_id, int $limit, int $offset = 0 ): array {
		$rows = array();
		foreach ( $this->wallet->get_transactions( $user_id, $limit, $offset ) as $entry ) {
			// U+2212 minus matches the admin ledger glyph (CustomersPage::signed()).
			$delta = ( $entry->points_delta < 0 ? '−' : '+' ) . number_format_i18n( abs( $entry->points_delta ) );
			// created_at is stored in UTC; render in the store timezone, site format.
			$when   = null !== $entry->created_at
				? (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), (int) strtotime( $entry->created_at . ' UTC' ) )
				: '—';
			$rows[] = array(
				'date'     => $when,
				'activity' => LedgerReason::label( $entry ),
				'delta'    => $delta,
			);
		}
		return $rows;
	}

	/**
	 * Las cabeceras de columna. La de los puntos lleva la etiqueta propia de la tienda (T-17).
	 *
	 * @return array{date:string,activity:string,points:string}
	 */
	public function headers(): array {
		return array(
			'date'     => __( 'Date', 'australcode-points-rewards' ),
			'activity' => __( 'Activity', 'australcode-points-rewards' ),
			'points'   => self::capitalize( $this->settings->get()->points_label_plural ),
		);
	}

	/**
	 * El estado vacío: qué hacer para tener puntos, no sólo «todavía no hay».
	 *
	 * @return array{title:string,text:string,cta_url:string,cta:string}
	 */
	public function empty_state(): array {
		/* translators: %s: points label (plural), e.g. "points". */
		$title = sprintf( __( 'No %s yet', 'australcode-points-rewards' ), $this->settings->get()->points_label_plural );
		return array(
			'title'   => $title,
			'text'    => $this->earning_sentence(),
			'cta_url' => function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : '',
			'cta'     => __( 'Start shopping', 'australcode-points-rewards' ),
		);
	}

	/**
	 * La regla de ganancia en una frase, del ajuste vivo y con la misma razón que muestra el admin:
	 * «1 punto por cada $1» acá y en Ajustes son el mismo número por construcción (ui/U-15: ahora
	 * se muestra también con historial, bajo el resumen).
	 */
	public function earning_sentence(): string {
		$settings = $this->settings->get();
		$ratio    = $settings->earning_ratio();
		$points   = (float) $ratio['points'];
		$label    = 1.0 === $points ? $settings->points_label_singular : $settings->points_label_plural;

		if ( ! $settings->earning_enabled || $points <= 0.0 ) {
			/* translators: %s: points label (plural). */
			return sprintf( __( '%s from your orders will show up here.', 'australcode-points-rewards' ), self::capitalize( $settings->points_label_plural ) );
		}

		$per = html_entity_decode( wp_strip_all_tags( wc_price( (float) $ratio['per'] ) ), ENT_QUOTES, 'UTF-8' );

		// wp-ui-auditor/U-22 (W6): la base es el precio SIN impuestos (salvo que el comerciante lo
		// incluya): en una tienda que muestra precios con IVA, «1 por cada $1» no se reconciliaba
		// con la cifra de la ficha. Se dice sólo cuando es verdad: impuestos encendidos y fuera de la base.
		if ( ! $settings->earning_include_tax && function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() ) {
			return sprintf(
				/* translators: 1: points amount, 2: points label, 3: formatted currency amount. */
				__( 'You earn %1$s %2$s for every %3$s you spend here, before tax.', 'australcode-points-rewards' ),
				number_format_i18n( $points ),
				$label,
				$per
			);
		}

		return sprintf(
			/* translators: 1: points amount, 2: points label, 3: formatted currency amount. */
			__( 'You earn %1$s %2$s for every %3$s you spend here.', 'australcode-points-rewards' ),
			number_format_i18n( $points ),
			$label,
			$per
		);
	}

	/** Primera letra en mayúscula, multibyte (la etiqueta puede ser «éxitos»). */
	public static function capitalize( string $text ): string {
		return mb_strtoupper( mb_substr( $text, 0, 1 ) ) . mb_substr( $text, 1 );
	}
}

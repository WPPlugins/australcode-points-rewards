<?php

declare(strict_types=1);

namespace Australcode\Rewards\Frontend;

use Australcode\Rewards\Domain\Settings\Settings;
use Australcode\Rewards\Domain\Settings\SettingsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * La capa de textos (canon §6, ADR-019): el registro de las claves de `acrwd_text`, el filtro que
 * aplica el wording del comerciante y el escape por clave.
 *
 * El filtro `acrwd_text( string $text, string $key, array $ctx )` lo aplican los call sites con el
 * default SIEMPRE traducido por `__()` con su literal (así el extractor del `.pot` lo ve y las
 * traducciones no se tocan). Este registro:
 *
 * - declara las claves: a lo más 8, tope duro del canon (empty state, CTA, badge, éxito/error de la
 *   acción principal…). Labels, errores de validación y texto de accesibilidad se TRADUCEN, no se
 *   customizan. Un test cruza este registro contra los call sites de `src/` (diferencia simétrica
 *   = 0): una clave que nadie llama es un campo muerto en el panel; una llamada sin entrada es un
 *   texto invisible para el panel y la documentación.
 * - aplica, en prioridad 5, lo que el comerciante escribió en «Apariencia → Wording» (o en el campo
 *   heredado de 1.3.x que corresponda: `msg_product`, `msg_cart`, `msg_email`);
 * - aplica al final (prioridad máxima) el filtro dinámico `acrwd_text_{$key}` y el escape que la
 *   clave declara (`allows_html`): se decide acá, no en cada call site, que es donde se olvida.
 */
final class TextRegistry {

	/**
	 * clave => [ campo de Settings que la guarda desde 1.3.x (o '' si vive en `text_overrides`),
	 * admite HTML, dónde se ve ].
	 */
	private const KEYS = array(
		'earn_product'        => array( 'msg_product', true, 'ProductPointsHook, [acrwd_earn_message]' ),
		'earn_guest'          => array( '', true, 'ProductPointsHook, [acrwd_earn_message] (invitado)' ),
		'earn_line'           => array( '', true, 'CartPointsNotice (carrito y checkout), CartRedeemBlock' ),
		'redeem_offer'        => array( 'msg_cart', true, 'CartPointsNotice, CartRedeemBlock, RedeemFormRenderer' ),
		'redeem_applied'      => array( '', true, 'CartPointsNotice, CartRedeemBlock, RedeemFormRenderer' ),
		'redeem_success'      => array( '', true, 'CartPointsNotice::describe_result()' ),
		'redemption_fee_name' => array( '', false, 'RedemptionCartHook (línea del carrito y del pedido)' ),
		'order_email'         => array( 'msg_email', true, 'OrderEmailPoints' ),
	);

	public function __construct( private readonly SettingsRepository $settings ) {
	}

	public function register(): void {
		add_filter( 'acrwd_text', array( $this, 'apply_override' ), 5, 2 );
		add_filter( 'acrwd_text', array( $this, 'finalize' ), PHP_INT_MAX, 3 );
	}

	/** @return string[] Las claves registradas. */
	public static function keys(): array {
		return array_keys( self::KEYS );
	}

	/** El campo de Settings que guarda el wording de una clave. */
	public static function field( string $key ): string {
		return isset( self::KEYS[ $key ] ) && '' !== self::KEYS[ $key ][0] ? self::KEYS[ $key ][0] : 'text_overrides';
	}

	public static function allows_html( string $key ): bool {
		return isset( self::KEYS[ $key ] ) && self::KEYS[ $key ][1];
	}

	/** Dónde se ve el texto (para el panel y la documentación). */
	public static function where( string $key ): string {
		return self::KEYS[ $key ][2] ?? '';
	}

	/** Sanea un texto para una clave: HTML de post si la clave lo admite, texto plano si no. */
	public static function sanitize( string $key, string $text ): string {
		return self::allows_html( $key ) ? self::sanitize_html( $text ) : sanitize_text_field( $text );
	}

	/**
	 * La política de las claves con HTML (`allows_html`): el HTML de un post. La usan también los
	 * textos por instancia de las superficies (el atributo `text` de un shortcode o bloque, 1.6.0),
	 * que no entran al registro (tope de 8 claves) pero se escapan igual.
	 */
	public static function sanitize_html( string $text ): string {
		return wp_kses_post( $text );
	}

	/** El wording guardado para una clave, o ''. */
	public static function stored( Settings $settings, string $key ): string {
		if ( ! isset( self::KEYS[ $key ] ) ) {
			return '';
		}
		$field = self::KEYS[ $key ][0];
		if ( '' !== $field ) {
			$value = $settings->to_array()[ $field ] ?? '';
			return is_string( $value ) ? $value : '';
		}
		return $settings->text_overrides[ $key ] ?? '';
	}

	/**
	 * Prioridad 5: el wording del comerciante, si escribió uno, en vez del default traducido.
	 *
	 * @param mixed $text
	 * @param mixed $key
	 */
	public function apply_override( $text, $key ): string {
		$text = is_string( $text ) ? $text : '';
		if ( ! is_string( $key ) ) {
			return $text;
		}
		$custom = self::stored( $this->settings->get(), $key );
		return '' !== trim( $custom ) ? $custom : $text;
	}

	/**
	 * Prioridad máxima: el filtro dinámico por clave y el escape que la clave declara.
	 *
	 * @param mixed $text
	 * @param mixed $key
	 * @param mixed $ctx
	 */
	public function finalize( $text, $key, $ctx = array() ): string {
		$text = is_string( $text ) ? $text : '';
		if ( ! is_string( $key ) || ! isset( self::KEYS[ $key ] ) ) {
			return $text;
		}
		/**
		 * El mismo texto, filtrado por UNA clave: `acrwd_text_{$key}` ( string $text, array $ctx ).
		 * Evita un `if ( 'clave' === $key )` en cada snippet del comerciante.
		 *
		 * @internal acrwd_text_ — prefijo del filtro dinámico; su contrato es el de acrwd_text.
		 */
		$text = (string) apply_filters( "acrwd_text_{$key}", $text, is_array( $ctx ) ? $ctx : array() );
		return self::sanitize( $key, $text );
	}
}

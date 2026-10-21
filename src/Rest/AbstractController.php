<?php

declare(strict_types=1);

namespace Australcode\Rewards\Rest;

use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Base for REST controllers. Each controller implements register() to hook
 * rest_api_init and declare its routes under the acrwd/v1 namespace.
 *
 * Admin-facing endpoints use check_admin_permission(); Pro endpoints add a
 * server-side LicenseGate check on top (Phase 4).
 *
 * La validación de argumentos vive en el SCHEMA (`type`, `minimum`, `maximum`, `enum`,
 * `maxLength`, `format`) y la corre `rest_parse_request_arg`. Por eso los args no llevan un
 * `sanitize_callback` propio: uno propio reemplaza al parser por defecto y el schema deja de
 * validarse (api/R-07: `absint` daba vuelta el signo; un enum desconocido caía al default).
 * Cuando hace falta una regla que el schema no expresa, va en un `validate_callback` que
 * primero corre la del schema (los de abajo).
 */
abstract class AbstractController {

	protected const REST_NAMESPACE = 'acrwd/v1';

	/** Largo de `wp_acrwd_*.name` y del motivo del ledger (varchar 191). */
	protected const MAX_TEXT = 191;

	abstract public function register(): void;

	public function check_admin_permission(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Schema + «el usuario existe». Un id que no es de nadie creaba una billetera fantasma.
	 *
	 * @param mixed           $value   Valor recibido.
	 * @param WP_REST_Request $request Request.
	 * @param string          $param   Nombre del argumento.
	 * @return true|WP_Error
	 */
	public function validate_existing_user( $value, WP_REST_Request $request, string $param ) {
		$schema = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $schema ) {
			return $schema;
		}
		if ( false === get_userdata( (int) $value ) ) {
			return new WP_Error(
				'rest_invalid_param',
				sprintf(
					/* translators: %s: request parameter name. */
					__( '%s is not an existing user.', 'australcode-points-rewards' ),
					$param
				),
				array( 'status' => 400 )
			);
		}
		return true;
	}

	/**
	 * Schema + «distinto de cero». Un ajuste de 0 puntos no es un ajuste: es una fila de ruido.
	 *
	 * @param mixed           $value   Valor recibido.
	 * @param WP_REST_Request $request Request.
	 * @param string          $param   Nombre del argumento.
	 * @return true|WP_Error
	 */
	public function validate_non_zero( $value, WP_REST_Request $request, string $param ) {
		$schema = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $schema ) {
			return $schema;
		}
		if ( 0 === (int) $value ) {
			return new WP_Error(
				'rest_invalid_param',
				sprintf(
					/* translators: %s: request parameter name. */
					__( '%s must not be zero.', 'australcode-points-rewards' ),
					$param
				),
				array( 'status' => 400 )
			);
		}
		return true;
	}

	/**
	 * Schema + «no queda vacío después de sanear». `"   "` o `"<b></b>"` pasaban el `required` y
	 * se guardaban como un nombre vacío; la pantalla equivalente los rechaza.
	 *
	 * @param mixed           $value   Valor recibido.
	 * @param WP_REST_Request $request Request.
	 * @param string          $param   Nombre del argumento.
	 * @return true|WP_Error
	 */
	public function validate_clean_text( $value, WP_REST_Request $request, string $param ) {
		$schema = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $schema ) {
			return $schema;
		}
		if ( '' === sanitize_text_field( (string) $value ) ) {
			return new WP_Error(
				'rest_invalid_param',
				sprintf(
					/* translators: %s: request parameter name. */
					__( '%s cannot be empty.', 'australcode-points-rewards' ),
					$param
				),
				array( 'status' => 400 )
			);
		}
		return true;
	}

	/**
	 * Un error del dominio (el constructor de un VO lanzó) como `WP_Error`, con la misma forma
	 * `{code, message, data.status}` que el resto de la API de WordPress. Antes salía como
	 * `{error: msg}` con 422.
	 */
	protected function domain_error( \InvalidArgumentException $e ): WP_Error {
		return new WP_Error( 'rest_invalid_param', $e->getMessage(), array( 'status' => 400 ) );
	}

	/**
	 * Schema de una fecha de ventana (campañas, reglas): RFC 3339 (`2026-10-01T00:00:00-03:00`,
	 * `…Z`, o sin offset = hora de la tienda), o null para «sin límite». Una fecha que no es
	 * fecha es un 400; antes llegaba tal cual a una columna datetime.
	 *
	 * @return array<string,mixed>
	 */
	protected static function window_date_arg( string $description ): array {
		return array(
			'description' => $description,
			'type'        => array( 'string', 'null' ),
			'format'      => 'date-time',
		);
	}

	/**
	 * Una fecha de ventana ya validada, en UTC `Y-m-d H:i:s`: es contra lo que comparan los
	 * motores de campañas y reglas (`current_time( 'mysql', true )`). Sin offset se interpreta
	 * en la zona horaria de la tienda, que es la hora que escribe el comerciante (pro/P-03).
	 *
	 * @param mixed $value Valor del request (string RFC 3339, '' o null).
	 */
	protected static function window_date_to_utc( $value ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}
		$value = trim( $value );
		try {
			$date = 1 === preg_match( '/(?:Z|[+-]\d{2}(?::?\d{2})?)$/i', $value )
				? new \DateTimeImmutable( $value )
				: new \DateTimeImmutable( $value, wp_timezone() );
		} catch ( \Exception $e ) {
			return null;
		}
		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Una ventana que termina antes de empezar no corre nunca: se rechaza en la frontera.
	 */
	protected function inverted_window( ?string $starts_at, ?string $ends_at ): ?WP_Error {
		if ( null !== $starts_at && null !== $ends_at && $ends_at < $starts_at ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'ends_at must be later than starts_at.', 'australcode-points-rewards' ),
				array( 'status' => 400 )
			);
		}
		return null;
	}

	/**
	 * Schema del nombre de una fila Pro: requerido al crear, no vacío después de sanear y que
	 * quepa en su columna.
	 *
	 * @return array<string,mixed>
	 */
	protected function name_arg( bool $create ): array {
		$arg = array(
			'type'              => 'string',
			'minLength'         => 1,
			'maxLength'         => self::MAX_TEXT,
			'validate_callback' => array( $this, 'validate_clean_text' ),
			'sanitize_callback' => 'sanitize_text_field',
		);
		if ( $create ) {
			$arg['required'] = true;
		}
		return $arg;
	}

	/**
	 * El valor de un campo en un POST (del request o su default) o en un PUT (del request si lo
	 * trae, o el de la fila que se edita). En un PUT los args no llevan default, así que
	 * `has_param()` distingue «no lo mandó» de «lo mandó vacío».
	 *
	 * @param mixed $current Valor actual de la fila (sólo PUT).
	 * @return mixed
	 */
	protected static function field( WP_REST_Request $request, string $key, $current ) {
		return $request->has_param( $key ) ? $request->get_param( $key ) : $current;
	}

	protected function not_found(): WP_Error {
		return new WP_Error(
			'rest_not_found',
			__( 'No item exists with that id.', 'australcode-points-rewards' ),
			array( 'status' => 404 )
		);
	}
}

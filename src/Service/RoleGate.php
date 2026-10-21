<?php

declare(strict_types=1);

namespace Australcode\Rewards\Service;

use Australcode\Rewards\Domain\Settings\SettingsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Qué roles participan del programa: los que ganan y los que canjean (`earning_roles`,
 * `redemption_roles`). Una lista vacía significa «todos», que es el comportamiento de siempre.
 *
 * Por qué existe: una tienda que reserva el programa a sus clientes (`customer`) no quiere que el
 * equipo —administradores, gestores de tienda— acumule ni canjee puntos con sus compras de prueba,
 * ni que un rol mayorista gane sobre precios que ya vienen rebajados. El multiplicador por rol no
 * alcanza: un multiplicador en 0 se descarta (vuelve a 1,0) a propósito, y el canje no tiene
 * multiplicador.
 *
 * Basta con UN rol del usuario en la lista. Un invitado (id 0) no tiene rol: la pregunta no aplica
 * y la decide quien llama (un invitado no gana ni canjea en ningún caso).
 */
final class RoleGate {

	public function __construct(
		private readonly SettingsRepository $settings,
	) {
	}

	public function can_earn( int $user_id ): bool {
		$allowed = $this->allows( $this->settings->get()->earning_roles, $user_id );
		/**
		 * Si un usuario gana puntos según los roles del programa.
		 *
		 * @hook acrwd_user_can_earn filter ( bool $allowed, int $user_id )
		 *
		 * @param bool $allowed Lo que deciden los ajustes.
		 * @param int  $user_id El usuario.
		 */
		return (bool) apply_filters( 'acrwd_user_can_earn', $allowed, $user_id );
	}

	public function can_redeem( int $user_id ): bool {
		$allowed = $this->allows( $this->settings->get()->redemption_roles, $user_id );
		/**
		 * Si un usuario puede canjear puntos según los roles del programa.
		 *
		 * @hook acrwd_user_can_redeem filter ( bool $allowed, int $user_id )
		 *
		 * @param bool $allowed Lo que deciden los ajustes.
		 * @param int  $user_id El usuario.
		 */
		return (bool) apply_filters( 'acrwd_user_can_redeem', $allowed, $user_id );
	}

	/**
	 * @param array<int,string> $roles La lista del ajuste; vacía = todos.
	 */
	private function allows( array $roles, int $user_id ): bool {
		if ( array() === $roles || $user_id <= 0 ) {
			return true;
		}
		$user = get_userdata( $user_id );
		if ( false === $user ) {
			return false;
		}
		return array() !== array_intersect( array_map( 'strval', (array) $user->roles ), $roles );
	}
}

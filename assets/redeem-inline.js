/**
 * Canje sin recarga en el carrito y el checkout clásicos (CartPointsNotice::enqueue_inline_script).
 *
 * Intercepta el envío del control (con <form>: si la red falla, cae al PRG de siempre) y los
 * botones del control sin <form> (adentro del checkout). Reemplaza el control por el que devuelve
 * el servidor y pide a WooCommerce que refresque los totales. Emite `acrwd:redeem` en `document`.
 * Sin dependencias: jQuery sólo se usa si está, para los eventos de WooCommerce.
 */
( function () {
	function caja( el ) {
		return el && el.closest ? el.closest( '[data-acrwd-redeem]' ) : null;
	}
	function refrescar() {
		var $ = window.jQuery;
		if ( ! $ ) {
			return;
		}
		if ( document.querySelector( 'form.checkout' ) ) {
			$( document.body ).trigger( 'update_checkout' );
		} else {
			$( document.body ).trigger( 'wc_update_cart' );
			// Los temas que pintan los totales del carrito como fragmentos (Bricks, carritos laterales)
			// se refrescan por los fragmentos de WooCommerce, no por la plantilla del carrito.
			$( document.body ).trigger( 'wc_fragment_refresh' );
		}
	}
	function enviar( box, puntos ) {
		var datos = new FormData();
		datos.append( 'acrwd_points', puntos || '0' );
		datos.append( 'surface', box.getAttribute( 'data-acrwd-redeem' ) || 'cart' );
		datos.append( '_wpnonce', box.getAttribute( 'data-nonce' ) || '' );
		box.setAttribute( 'aria-busy', 'true' );
		return fetch( box.getAttribute( 'data-ajax' ), { method: 'POST', body: datos, credentials: 'same-origin' } )
			.then( function ( r ) {
				if ( ! r.ok ) {
					throw new Error( 'HTTP ' + r.status );
				}
				return r.json();
			} )
			.then( function ( res ) {
				var d = res && res.data ? res.data : {};
				var tmp = document.createElement( 'div' );
				tmp.innerHTML = d.html || '';
				var nuevo = tmp.firstElementChild;
				if ( nuevo ) {
					box.replaceWith( nuevo );
					var aviso = nuevo.querySelector( '.acrwd-redeem-notice' );
					if ( aviso ) {
						aviso.setAttribute( 'tabindex', '-1' );
						aviso.focus( { preventScroll: true } );
					}
				} else {
					box.remove();
				}
				refrescar();
				document.dispatchEvent( new CustomEvent( 'acrwd:redeem', { detail: d } ) );
			} );
	}
	// El botón que envió el formulario: `SubmitEvent.submitter` no existe en navegadores viejos, y
	// sin él «Quitar» enviaría el número del campo.
	var ultimo = null;
	document.addEventListener( 'click', function ( e ) {
		var b = e.target.closest ? e.target.closest( '.acrwd-redeem-form button[type=submit]' ) : null;
		ultimo = b;
	}, true );
	function fallo( box ) {
		box.removeAttribute( 'aria-busy' );
		var aviso = box.querySelector( '.acrwd-redeem-notice' );
		if ( ! aviso ) {
			aviso = document.createElement( 'p' );
			aviso.setAttribute( 'role', 'status' );
			box.insertBefore( aviso, box.firstChild );
		}
		aviso.className = 'acfk-msg acfk-msg--error acrwd-redeem-notice';
		aviso.textContent = box.getAttribute( 'data-error' ) || '';
	}
	function valor( box, boton ) {
		if ( boton && '0' === boton.value ) {
			return '0';
		}
		var input = box.querySelector( 'input[type=number]' );
		return input ? input.value : '0';
	}
	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		var box = form.matches && form.matches( '.acrwd-redeem-form' ) ? caja( form ) : null;
		if ( ! box || ! window.fetch ) {
			return;
		}
		e.preventDefault();
		var boton = e.submitter || ultimo;
		var puntos = valor( box, boton );
		enviar( box, puntos ).catch( function () {
			// Respaldo sin AJAX: el PRG de siempre, con el valor del botón que se apretó.
			var campo = form.querySelector( 'input[name=acrwd_points]' );
			if ( campo ) {
				campo.value = puntos;
			} else {
				campo = document.createElement( 'input' );
				campo.type = 'hidden';
				campo.name = 'acrwd_points';
				campo.value = puntos;
				form.appendChild( campo );
			}
			form.submit();
		} );
	} );
	document.addEventListener( 'click', function ( e ) {
		var boton = e.target.closest ? e.target.closest( '[data-acrwd-inline] [data-acrwd-submit]' ) : null;
		var box = caja( boton );
		if ( ! box ) {
			return;
		}
		e.preventDefault();
		enviar( box, valor( box, boton ) ).catch( function () {
			fallo( box );
		} );
	} );
	// Enter en el campo del control sin <form> no puede enviar el pedido: aplica el canje.
	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Enter' !== e.key || ! e.target.matches || ! e.target.matches( '[data-acrwd-inline] input' ) ) {
			return;
		}
		e.preventDefault();
		var box = caja( e.target );
		var aplicar = box ? box.querySelector( '[data-acrwd-submit]:not([value="0"])' ) : null;
		if ( aplicar ) {
			aplicar.click();
		}
	} );
} )();

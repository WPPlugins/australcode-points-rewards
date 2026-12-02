/**
 * Settings tab navigation (show/hide).
 *
 * The whole settings form is a single <form> with one Save button; every tab
 * panel stays in the DOM so all fields submit together. This script only toggles
 * which panel is visible. Adding the .acrwd-tabs-js class is what enables the
 * "hide inactive panels" CSS — without JS the panels stack and everything still
 * works. Vanilla JS, no build.
 */
( function () {
	'use strict';

	var container = document.querySelector( '.acrwd-settings-tabs' );
	if ( ! container ) {
		return;
	}

	// `.acds-tabs__tab` es el primitivo del Admin Kit. Antes acá decía `.nav-tab`, de WP
	// core, y al adoptar el kit el selector quedó sin match: `tabs.length` daba 0, el
	// guard de abajo hacía `return`, y con él se perdía TODO — incluido el
	// `.acrwd-tabs-js` que habilita el CSS de ocultar paneles inactivos. Degradaba al
	// fallback sin-JS (los cinco paneles apilados), que funciona pero no es la pantalla.
	// Un cambio de markup y su selector viajan juntos o no viajan.
	var tabs = container.querySelectorAll( '.acrwd-tab-nav .acds-tabs__tab' );
	var panels = container.querySelectorAll( '.acrwd-tab-panel' );
	if ( ! tabs.length || ! panels.length ) {
		return;
	}

	container.classList.add( 'acrwd-tabs-js' );

	// El campo que le dice al servidor desde qué pestaña se guardó. Un `#hash` no viaja
	// en una petición HTTP, así que sin esto el redirect de vuelta aterriza siempre en
	// la primera pestaña — que es lo que hacía perder de vista lo recién guardado.
	var activeField = document.getElementById( 'acrwd-active-tab' );

	function activate( id, fromClick ) {
		if ( activeField ) {
			activeField.value = id;
		}
		tabs.forEach( function ( tab ) {
			// El Admin Kit estiliza el tab activo por `[aria-selected="true"]`, no por una
			// clase — así que el atributo ARIA dejó de ser decoración y es el estado.
			tab.setAttribute( 'aria-selected', tab.getAttribute( 'data-acrwd-tab' ) === id ? 'true' : 'false' );
		} );
		panels.forEach( function ( panel ) {
			panel.classList.toggle( 'is-active', panel.getAttribute( 'data-acrwd-panel' ) === id );
		} );
		// Only on click. Writing the hash during bootstrap made the browser jump to
		// the matching anchor, which scrolled the page to 229px and left the tab
		// strip itself entirely behind the fixed 32px admin bar — the merchant
		// landed mid-form without ever seeing that five tabs exist. Settings was
		// the only one of the ten admin screens that auto-scrolled on load.
		if ( fromClick && window.history && window.history.replaceState ) {
			window.history.replaceState( null, '', '#acrwd-tab-' + id );
		}
	}

	tabs.forEach( function ( tab ) {
		tab.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			activate( tab.getAttribute( 'data-acrwd-tab' ), true );
		} );
	} );

	// Honor a deep link (#acrwd-tab-display); otherwise start on the first tab.
	var ids = Array.prototype.map.call( tabs, function ( tab ) {
		return tab.getAttribute( 'data-acrwd-tab' );
	} );
	var requested = window.location.hash.replace( '#acrwd-tab-', '' );
	activate( ids.indexOf( requested ) !== -1 ? requested : ids[ 0 ] );

	// Un campo inválido dentro de una pestaña oculta o de «Más opciones» plegado bloqueaba el
	// guardado sin mostrar dónde: el navegador no puede señalar un campo invisible. Antes de que
	// lo marque, se abre su pestaña y su `<details>`.
	container.addEventListener( 'invalid', function ( event ) {
		var field = event.target;
		var panel = field.closest ? field.closest( '.acrwd-tab-panel' ) : null;
		if ( panel ) {
			activate( panel.getAttribute( 'data-acrwd-panel' ), false );
		}
		var more = field.closest ? field.closest( 'details' ) : null;
		if ( more ) {
			more.open = true;
		}
	}, true );

	// Filas que dependen de un interruptor («Posición del widget» sin widget): se pliegan con él.
	container.querySelectorAll( '[data-acrwd-depends]' ).forEach( function ( group ) {
		var toggle = container.querySelector( 'input[type="checkbox"][name="' + group.getAttribute( 'data-acrwd-depends' ) + '"]' );
		if ( ! toggle ) {
			return;
		}
		var sync = function () {
			group.hidden = ! toggle.checked;
		};
		toggle.addEventListener( 'change', sync );
		sync();
	} );
}() );

<?php
/**
 * Hand-authored asset manifest (no build step): dependencies for cart-redeem.js.
 *
 * `wc-blocks-checkout` is the package that publishes ExperimentalOrderMeta; it is
 * registered by WooCommerce Blocks, which is why the script only enqueues on a
 * page that actually renders the Blocks cart.
 */
return array(
	// `wc-blocks-data-store` va EXPLICITO porque la linea 34 hace select('wc/store/cart').
	// Hoy llega de arrastre por `wc-blocks-checkout` y funciona, pero el dia que esa
	// transitividad caiga, select() devuelve undefined, `redeemable` queda falsy y el panel
	// retorna null SIN un error en consola — el mismo modo de falla silencioso que el
	// comentario de las lineas 26-31 del JS documenta para el caso hermano.
	'dependencies' => array( 'wp-element', 'wp-plugins', 'wp-i18n', 'wp-data', 'wc-blocks-checkout', 'wc-blocks-data-store' ),
	'version'      => '1.4.0',
);

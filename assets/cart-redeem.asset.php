<?php
/**
 * Hand-authored asset manifest (no build step): dependencies for cart-redeem.js.
 *
 * `wc-blocks-checkout` is the package that publishes ExperimentalOrderMeta; it is
 * registered by WooCommerce Blocks, which is why the script only enqueues on a
 * page that actually renders the Blocks cart.
 */
return array(
	'dependencies' => array( 'wp-element', 'wp-plugins', 'wp-i18n', 'wp-data', 'wc-blocks-checkout' ),
	'version'      => '1.2.0',
);

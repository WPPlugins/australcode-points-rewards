<?php
defined( 'ABSPATH' ) || exit;

// Hand-authored asset manifest (no build step): dependencies for controls.js, the shared inspector
// controls of every block (handle `acrwd-block-controls`, registered by Frontend\Blocks).
return array(
	'dependencies' => array( 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components' ),
	'version'      => substr( (string) md5_file( __DIR__ . '/controls.js' ), 0, 12 ),
);

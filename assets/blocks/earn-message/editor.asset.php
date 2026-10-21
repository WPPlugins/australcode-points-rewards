<?php
defined( 'ABSPATH' ) || exit;

// Hand-authored asset manifest (no build step): dependencies for editor.js.
return array(
	'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components' ),
	'version'      => substr( (string) md5_file( __DIR__ . '/editor.js' ), 0, 12 ),
);

<?php
defined( 'ABSPATH' ) || exit;

// Hand-authored asset manifest (no build step): dependencies for editor.js. `acrwd-block-controls`
// is the shared inspector of every block (assets/blocks/common/controls.js, registered by Frontend\Blocks).
return array(
	'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components', 'acrwd-block-controls' ),
	'version'      => substr( (string) md5_file( __DIR__ . '/editor.js' ), 0, 12 ),
);

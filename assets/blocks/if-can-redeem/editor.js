/**
 * Editor for the acrwd/if-can-redeem block: a container (InnerBlocks) that the server renders
 * only for a customer who could redeem now (Shortcodes::render_if_can_redeem, the same rule as the
 * shortcode). In the editor its content is always visible.
 */
( function ( wp ) {
	'use strict';

	var b = window.acrwdBlocks;
	var __ = wp.i18n.__;

	var el = wp.element.createElement;
	var be = wp.blockEditor || {};
	var InnerBlocks = be.InnerBlocks;

	wp.blocks.registerBlockType( 'acrwd/if-can-redeem', {
		edit: function () {
			var props = b.useBlockProps( { className: 'acrwd-block-condition', style: { outline: '1px dashed #c3c4c7', outlineOffset: '4px' } } );
			return el(
				'div',
				props,
				el( 'p', { className: 'acrwd-block-condition__label', style: { margin: '0 0 8px', fontSize: '12px', color: '#646970' } }, __( 'Only customers who can redeem points right now see this content.', 'australcode-points-rewards' ) ),
				InnerBlocks ? el( InnerBlocks, {} ) : null
			);
		},
		save: function () {
			return InnerBlocks ? el( InnerBlocks.Content, {} ) : null;
		}
	} );
}( window.wp ) );

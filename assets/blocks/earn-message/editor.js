/**
 * Editor for the acrwd/earn-message block. Rendered server-side (render_callback shares
 * Shortcodes::render_earn_message); the editor shows a static placeholder because the figure
 * depends on the product context. Own controls: product_id (0 = the current product) and text.
 */
( function ( wp ) {
	'use strict';

	var b = window.acrwdBlocks;
	var __ = wp.i18n.__;

	wp.blocks.registerBlockType( 'acrwd/earn-message', {
		edit: b.edit( __( 'Earn points message — shows the points a product earns here.', 'australcode-points-rewards' ), function ( props ) {
			return [
				wp.components.TextControl ? b.el( wp.components.TextControl, {
					key: 'product_id',
					label: __( 'Product ID (0 = current product)', 'australcode-points-rewards' ),
					type: 'number',
					value: props.attributes.product_id,
					onChange: function ( value ) {
						props.setAttributes( { product_id: parseInt( value, 10 ) || 0 } );
					}
				} ) : null,
				b.text( props, 'text', __( 'Message', 'australcode-points-rewards' ), __( 'Placeholders: {points}, {points_label}, {value}. Empty = the store’s wording.', 'australcode-points-rewards' ) )
			];
		} ),
		save: function () {
			return null;
		}
	} );
}( window.wp ) );

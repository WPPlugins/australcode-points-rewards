/**
 * Editor for the acrwd/order-points block. Rendered server-side (render_callback shares
 * OrderPoints::shortcode); the editor shows a static placeholder because the figure depends on the
 * order of the thank-you page. Own controls: order_id, format and text.
 */
( function ( wp ) {
	'use strict';

	var b = window.acrwdBlocks;
	var __ = wp.i18n.__;

	wp.blocks.registerBlockType( 'acrwd/order-points', {
		edit: b.edit( __( 'Points earned by the order — shows “You earned X points with this order” on the thank-you page here.', 'australcode-points-rewards' ), function ( props ) {
			return [
				wp.components.TextControl ? b.el( wp.components.TextControl, {
					key: 'order_id',
					label: __( 'Order ID (0 = the thank-you page’s order)', 'australcode-points-rewards' ),
					type: 'number',
					value: props.attributes.order_id,
					onChange: function ( value ) {
						props.setAttributes( { order_id: parseInt( value, 10 ) || 0 } );
					}
				} ) : null,
				b.select( props, 'format', __( 'Format', 'australcode-points-rewards' ), [
					{ label: __( 'Sentence', 'australcode-points-rewards' ), value: 'text' },
					{ label: __( 'Number only', 'australcode-points-rewards' ), value: 'number' }
				] ),
				b.text( props, 'text', __( 'Message', 'australcode-points-rewards' ), __( 'Placeholders: {points}, {points_label}, {value}. Empty = the default sentence.', 'australcode-points-rewards' ) )
			];
		} ),
		save: function () {
			return null;
		}
	} );
}( window.wp ) );

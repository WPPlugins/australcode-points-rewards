/**
 * Editor for the acrwd/redeem block. Rendered server-side (render_callback shares
 * Shortcodes::render_redeem); the editor shows a static placeholder because the real form depends
 * on the logged-in customer's cart. Own controls: heading level, title, button text and layout.
 */
( function ( wp ) {
	'use strict';

	var b = window.acrwdBlocks;
	var __ = wp.i18n.__;

	wp.blocks.registerBlockType( 'acrwd/redeem', {
		edit: b.edit( __( 'Redeem points — shows the “use your points” cart form here.', 'australcode-points-rewards' ), function ( props ) {
			return [
				b.headingLevel( props ),
				b.text( props, 'title', __( 'Title', 'australcode-points-rewards' ), __( 'Empty = “Discount your current cart”.', 'australcode-points-rewards' ) ),
				b.text( props, 'button_text', __( 'Button text', 'australcode-points-rewards' ), __( 'Empty = “Apply points”.', 'australcode-points-rewards' ) ),
				b.select( props, 'layout', __( 'Layout', 'australcode-points-rewards' ), [
					{ label: __( 'Field and button in a row', 'australcode-points-rewards' ), value: 'row' },
					{ label: __( 'Stacked', 'australcode-points-rewards' ), value: 'stacked' }
				] )
			];
		} ),
		save: function () {
			return null;
		}
	} );
}( window.wp ) );

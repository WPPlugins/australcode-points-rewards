/**
 * Editor for the acrwd/earn-line block. Rendered server-side (render_callback shares
 * CartPointsNotice::earn_line_shortcode); the editor shows a static placeholder because the figure
 * depends on the customer's cart. Own control: text.
 */
( function ( wp ) {
	'use strict';

	var b = window.acrwdBlocks;
	var __ = wp.i18n.__;

	wp.blocks.registerBlockType( 'acrwd/earn-line', {
		edit: b.edit( __( 'Points you’ll earn — shows “You’ll earn X points with this order” for the current cart here.', 'australcode-points-rewards' ), function ( props ) {
			return [
				b.text( props, 'text', __( 'Message', 'australcode-points-rewards' ), __( 'Placeholders: {points}, {points_label}, {value}. Empty = the store’s wording.', 'australcode-points-rewards' ) )
			];
		} ),
		save: function () {
			return null;
		}
	} );
}( window.wp ) );

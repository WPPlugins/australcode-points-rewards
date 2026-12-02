/**
 * Editor for the acrwd/history block. Rendered server-side (render_callback shares
 * Shortcodes::render_history); the editor shows a static placeholder because the real output
 * depends on the logged-in customer. Own controls: rows, title, empty-state text and layout.
 */
( function ( wp ) {
	'use strict';

	var b = window.acrwdBlocks;
	var __ = wp.i18n.__;

	wp.blocks.registerBlockType( 'acrwd/history', {
		edit: b.edit( __( 'Points history — shows the logged-in customer’s recent activity here.', 'australcode-points-rewards' ), function ( props ) {
			return [
				b.number( props, 'limit', __( 'Rows to show', 'australcode-points-rewards' ), 1, 100 ),
				b.text( props, 'title', __( 'Title', 'australcode-points-rewards' ), __( 'Empty = no title.', 'australcode-points-rewards' ) ),
				b.text( props, 'empty_text', __( 'Text when there is no activity yet', 'australcode-points-rewards' ), __( 'Empty = how points are earned.', 'australcode-points-rewards' ) ),
				b.select( props, 'layout', __( 'Layout', 'australcode-points-rewards' ), [
					{ label: __( 'Table', 'australcode-points-rewards' ), value: 'table' },
					{ label: __( 'List', 'australcode-points-rewards' ), value: 'list' }
				] )
			];
		} ),
		save: function () {
			return null;
		}
	} );
}( window.wp ) );

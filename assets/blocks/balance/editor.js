/**
 * Editor for the acrwd/balance block. Rendered server-side (render_callback shares
 * Shortcodes::render_balance); the editor shows a static placeholder because the real output
 * depends on the logged-in customer. Own controls: label (store label, none or your own text),
 * value and format; the common ones (style, alignment, accent, icon) come from acrwdBlocks.
 */
( function ( wp ) {
	'use strict';

	var b = window.acrwdBlocks;
	var __ = wp.i18n.__;

	function own( props ) {
		var a = props.attributes;
		var shown = [ 'no', 'false', '0', '' ].indexOf( String( a.label ).toLowerCase() ) === -1;
		var controls = [
			b.el( wp.components.ToggleControl, {
				key: 'label',
				label: __( 'Show points label', 'australcode-points-rewards' ),
				checked: shown,
				onChange: function ( on ) {
					props.setAttributes( { label: on ? 'yes' : 'no' } );
				}
			} )
		];
		if ( shown && wp.components.TextControl ) {
			controls.push( b.el( wp.components.TextControl, {
				key: 'label-text',
				label: __( 'Custom label', 'australcode-points-rewards' ),
				help: __( 'Empty = the store’s points label.', 'australcode-points-rewards' ),
				value: a.label === 'yes' ? '' : a.label,
				onChange: function ( v ) {
					props.setAttributes( { label: v.trim() ? v : 'yes' } );
				}
			} ) );
		}
		controls.push( b.toggle( props, 'value', __( 'Show what the balance is worth', 'australcode-points-rewards' ), 'yes', 'no' ) );
		controls.push( b.select( props, 'format', __( 'Format', 'australcode-points-rewards' ), [
			{ label: __( 'Points (with label)', 'australcode-points-rewards' ), value: 'points' },
			{ label: __( 'Number only', 'australcode-points-rewards' ), value: 'number' },
			{ label: __( 'Money value', 'australcode-points-rewards' ), value: 'money' }
		] ) );
		return controls;
	}

	wp.blocks.registerBlockType( 'acrwd/balance', {
		edit: b.edit( __( 'Points balance — shows the logged-in customer’s balance here.', 'australcode-points-rewards' ), own ),
		save: function () {
			return null;
		}
	} );
}( window.wp ) );

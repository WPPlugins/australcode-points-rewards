/**
 * Controles compartidos de los bloques del plugin (1.6.0). Sin build: wp.element.createElement.
 *
 * Los atributos comunes (variant, align, accent, icon) son los mismos en todo bloque y en su
 * shortcode (SurfaceRenderer::COMMON), así que su panel vive acá una sola vez; cada editor.js
 * declara sólo los suyos. El editor muestra un marcador estático: lo real depende del cliente
 * logueado (o del carrito, o del pedido) y se pinta en el servidor.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var __ = wp.i18n.__;
	var c = wp.components || {};
	var be = wp.blockEditor || {};
	// apiVersion 3: sin useBlockProps el editor no envuelve el bloque y no se puede seleccionar
	// (tienda/T-15). WordPress 6.5+ (el piso del plugin) siempre lo trae.
	var useBlockProps = be.useBlockProps || function ( p ) {
		return p;
	};

	var placeholderStyle = {
		padding: '8px 12px',
		background: '#f6f7f8',
		border: '1px dashed #c3c4c7',
		borderRadius: '4px'
	};

	function setter( props, key ) {
		return function ( value ) {
			var attrs = {};
			attrs[ key ] = value;
			props.setAttributes( attrs );
		};
	}

	function select( props, key, label, options, asNumber ) {
		if ( ! c.SelectControl ) {
			return null;
		}
		return el( c.SelectControl, {
			key: key,
			label: label,
			value: String( props.attributes[ key ] ),
			options: options,
			onChange: function ( value ) {
				setter( props, key )( asNumber ? parseInt( value, 10 ) || 0 : value );
			}
		} );
	}

	function text( props, key, label, help ) {
		if ( ! c.TextControl ) {
			return null;
		}
		return el( c.TextControl, { key: key, label: label, help: help, value: props.attributes[ key ] || '', onChange: setter( props, key ) } );
	}

	function number( props, key, label, min, max ) {
		if ( ! c.RangeControl ) {
			return null;
		}
		return el( c.RangeControl, { key: key, label: label, value: props.attributes[ key ], min: min, max: max, onChange: setter( props, key ) } );
	}

	function toggle( props, key, label, on, off ) {
		if ( ! c.ToggleControl ) {
			return null;
		}
		return el( c.ToggleControl, {
			key: key,
			label: label,
			checked: props.attributes[ key ] === on,
			onChange: function ( checked ) {
				setter( props, key )( checked ? on : off );
			}
		} );
	}

	function headingLevel( props ) {
		return select( props, 'heading_level', __( 'Heading level', 'australcode-points-rewards' ), [
			{ label: 'H2', value: '2' },
			{ label: 'H3', value: '3' },
			{ label: 'H4', value: '4' }
		], true );
	}

	function accent( props ) {
		var value = props.attributes.accent || '';
		if ( c.ColorPalette && c.BaseControl ) {
			return el(
				c.BaseControl,
				{ key: 'accent', label: __( 'Accent color', 'australcode-points-rewards' ), help: __( 'The text on it is picked by contrast. Empty = the store’s accent.', 'australcode-points-rewards' ) },
				el( c.ColorPalette, {
					colors: [],
					value: value,
					clearable: true,
					onChange: function ( color ) {
						setter( props, 'accent' )( color || '' );
					}
				} )
			);
		}
		return text( props, 'accent', __( 'Accent color (hex)', 'australcode-points-rewards' ), __( 'For example #1e3a8a. Empty = the store’s accent.', 'australcode-points-rewards' ) );
	}

	/** Los atributos comunes: variante, alineación, acento e icono. */
	function common( props ) {
		return [
			select( props, 'variant', __( 'Style', 'australcode-points-rewards' ), [
				{ label: __( 'Default', 'australcode-points-rewards' ), value: '' },
				{ label: __( 'Card', 'australcode-points-rewards' ), value: 'card' },
				{ label: __( 'Plain (no card)', 'australcode-points-rewards' ), value: 'plain' },
				{ label: __( 'Inline with the text', 'australcode-points-rewards' ), value: 'inline' },
				{ label: __( 'Pill', 'australcode-points-rewards' ), value: 'pill' }
			] ),
			select( props, 'align', __( 'Alignment', 'australcode-points-rewards' ), [
				{ label: __( 'Default', 'australcode-points-rewards' ), value: '' },
				{ label: __( 'Start', 'australcode-points-rewards' ), value: 'start' },
				{ label: __( 'Center', 'australcode-points-rewards' ), value: 'center' },
				{ label: __( 'End', 'australcode-points-rewards' ), value: 'end' }
			] ),
			accent( props ),
			select( props, 'icon', __( 'Icon', 'australcode-points-rewards' ), [
				{ label: __( 'None', 'australcode-points-rewards' ), value: '' },
				{ label: __( 'Star', 'australcode-points-rewards' ), value: 'star' },
				{ label: __( 'Gift', 'australcode-points-rewards' ), value: 'gift' },
				{ label: __( 'Coin', 'australcode-points-rewards' ), value: 'coin' },
				{ label: __( 'Tag', 'australcode-points-rewards' ), value: 'tag' }
			] )
		];
	}

	function placeholder( label ) {
		return el( 'div', useBlockProps( { className: 'acrwd-block-placeholder', style: placeholderStyle } ), label );
	}

	/**
	 * El `edit` de un bloque: su panel «Settings» (los atributos propios que arma `own`), el panel
	 * «Appearance» (los comunes) y el marcador.
	 *
	 * @param {string}        label Texto del marcador.
	 * @param {Function|null} own   props => elementos de los atributos propios.
	 */
	function edit( label, own ) {
		return function ( props ) {
			var box = placeholder( label );
			if ( ! be.InspectorControls || ! c.PanelBody ) {
				return box;
			}
			var panels = [];
			if ( own ) {
				panels.push( el( c.PanelBody, { key: 'own', title: __( 'Settings', 'australcode-points-rewards' ), initialOpen: true }, own( props ) ) );
			}
			panels.push( el( c.PanelBody, { key: 'look', title: __( 'Appearance', 'australcode-points-rewards' ), initialOpen: ! own }, common( props ) ) );
			return el( Fragment, {}, el( be.InspectorControls, {}, panels ), box );
		};
	}

	window.acrwdBlocks = {
		el: el,
		select: select,
		text: text,
		number: number,
		toggle: toggle,
		headingLevel: headingLevel,
		common: common,
		placeholder: placeholder,
		placeholderStyle: placeholderStyle,
		useBlockProps: useBlockProps,
		edit: edit
	};
}( window.wp ) );

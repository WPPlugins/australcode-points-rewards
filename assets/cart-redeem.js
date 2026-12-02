/**
 * Redeem control and «you'll earn X points» line for the Blocks cart AND the Blocks
 * checkout, mounted into the order summary (ExperimentalOrderMeta).
 *
 * No JSX and no build step (CLAUDE.md §Stack): wp.element.createElement directly,
 * the same hand-authored idiom as assets/blocks/*\/editor.js.
 *
 * The figures come from the Store API cart response (cart.extensions.acrwd), not
 * from data printed into the page: the Blocks cart changes quantities over AJAX,
 * and the redeemable maximum depends on the subtotal, so anything printed at page
 * render goes stale the moment the shopper edits the cart.
 *
 * The copy is composed server-side (extensions.acrwd.lead / earnText / notice): one sentence
 * for the classic cart and this panel, the merchant's `msg_cart` and the `acrwd_text` filter
 * reach it, and the plural follows what is APPLIED, not the balance (tienda/T-35, T-13,
 * ui/U-14). The result of the last change arrives as `notice` and is shown here, in a live
 * region, because the Blocks cart does not print session notices — the THEME does, and Astra
 * and Bricks don't (e2e-stf/N-02).
 *
 * Writing depends on the surface (config.surface):
 * - cart: a plain form POST back to the cart, handled by CartPointsNotice::handle_apply()
 *   — the same handler, nonce and fields the classic cart uses. It costs a page load.
 * - checkout: NO <form>. The Blocks checkout is itself a form, and one inside it would be
 *   nested (and Enter in the input would submit the order). It writes through
 *   extensionCartUpdate (namespace `acrwd`), which lands in RedemptionSession — the same
 *   session and the same rule as the form — and the Store API recalculates the cart in
 *   the same response.
 */
( function ( element, plugins, blocksCheckout, i18n, wpData, config ) {
	'use strict';

	if ( ! element || ! plugins || ! blocksCheckout || ! blocksCheckout.ExperimentalOrderMeta || ! wpData || ! config ) {
		return;
	}

	var el = element.createElement;
	var useState = element.useState;
	var useEffect = element.useEffect;
	var useRef = element.useRef;
	var __ = i18n.__;
	var isCheckout = 'checkout' === config.surface;

	/**
	 * The theme's button skin (ADR-008, tienda/T-20): `wp-element-button` is what block themes
	 * style, so «Apply» looks like the theme's own buttons instead of the kit's outline. Plus the
	 * plugin's zero-specificity floor `acrwd-btn`, visible only where the theme styles nothing
	 * (Bricks outside classic WooCommerce pages: wp-ui-auditor/U-19). Server-composed.
	 */
	function buttonClass( data ) {
		return ( data && data.buttonClass ) || 'button wp-element-button acrwd-btn';
	}

	/** «Apply <label>» and «<Label> to use»: the store's own name for points (tienda/T-17). */
	function applyText( data ) {
		/* translators: %s: points label (plural), e.g. "points". */
		return i18n.sprintf( __( 'Apply %s', 'australcode-points-rewards' ), ( data && data.labelPlural ) || __( 'points', 'australcode-points-rewards' ) );
	}

	function inputLabel( data ) {
		var label = ( data && data.labelPlural ) || __( 'points', 'australcode-points-rewards' );
		/* translators: %s: points label (plural), e.g. "points". The sentence is capitalized after the substitution. */
		var text = i18n.sprintf( __( '%s to use', 'australcode-points-rewards' ), label );
		return text.charAt( 0 ).toUpperCase() + text.slice( 1 );
	}

	/**
	 * The «you'll earn X» line: server-composed text, one source for every surface. Under it, the
	 * multipliers the figure includes («Includes Silver 1.25× · …», wp-ui-auditor/U-22).
	 */
	function EarnLine( props ) {
		if ( ! props.data.earnText || ! ( parseInt( props.data.earnPoints, 10 ) > 0 ) ) {
			return null;
		}
		return el(
			'p',
			{ className: 'acrwd-earn-line' },
			props.data.earnText,
			props.data.earnParts ? el( 'br', null ) : null,
			props.data.earnParts ? el( 'span', { className: 'acrwd-points-parts' }, props.data.earnParts ) : null
		);
	}

	/**
	 * The opening sentence with the bold of the classic cart («You have **1,940 points** — …»):
	 * plain-text parts from the server, so React never receives HTML (wp-ui-auditor/U-14-b).
	 */
	function Lead( props ) {
		var parts = Array.isArray( props.data.leadParts ) ? props.data.leadParts : null;
		return el(
			'p',
			{ className: 'acrwd-blocks-redeem__lead' },
			parts
				? parts.map( function ( part, i ) {
					return part.strong ? el( 'strong', { key: i }, part.text ) : part.text;
				} )
				: props.data.lead
		);
	}

	/** Hidden fields of the cart form (same handler and nonce as the classic cart). */
	function formFields() {
		return [
			el( 'input', { key: 'n', type: 'hidden', name: '_wpnonce', value: config.nonce } ),
			el( 'input', { key: 'a', type: 'hidden', name: 'acrwd_action', value: 'apply_redemption' } ),
			// The handler sends this surface's result through the Store API, not wc_add_notice.
			el( 'input', { key: 's', type: 'hidden', name: 'acrwd_surface', value: 'blocks' } )
		];
	}

	/**
	 * The result of the last change, in a live region that is ALWAYS mounted (an updated live
	 * region is announced; one inserted with its text already in it is not). After the cart's
	 * page load the notice is already there on mount, so it also takes focus once.
	 */
	function Notice( props ) {
		var ref = useRef( null );
		var notice = props.notice;
		useEffect( function () {
			if ( notice && props.focus && ref.current ) {
				ref.current.focus();
			}
		}, [ notice, props.focus ] );
		var isError = notice && 'error' === notice.type;
		return el(
			'div',
			{
				ref: ref,
				tabIndex: -1,
				role: isError ? 'alert' : 'status',
				'aria-live': isError ? 'assertive' : 'polite',
				className: notice ? 'acfk-msg ' + ( isError ? 'acfk-msg--error' : 'acfk-msg--success' ) + ' acrwd-blocks-redeem__notice' : 'acrwd-blocks-redeem__notice'
			},
			notice ? notice.text : null
		);
	}

	/**
	 * The checkout control: a controlled input and two buttons of type="button", writing
	 * through the Store API. Enter applies instead of submitting the checkout.
	 */
	function CheckoutControl( props ) {
		var data = props.data;
		var applied = parseInt( data.applied, 10 ) || 0;
		var max = parseInt( data.max, 10 ) || 0;
		var initial = applied > 0 ? applied : max;
		var valueState = useState( String( initial ) );
		var busyState = useState( false );
		var value = valueState[ 0 ];
		var busy = busyState[ 0 ];

		function send( points ) {
			if ( busy || ! blocksCheckout.extensionCartUpdate ) {
				return;
			}
			busyState[ 1 ]( true );
			Promise.resolve(
				blocksCheckout.extensionCartUpdate( { namespace: config.namespace, data: { points: points } } )
			).then( function ( cart ) {
				busyState[ 1 ]( false );
				var ext = cart && cart.extensions && cart.extensions.acrwd;
				props.onNotice( ext && ext.notice ? ext.notice : null );
			}, function ( error ) {
				busyState[ 1 ]( false );
				props.onNotice( {
					type: 'error',
					text: ( error && error.message ) || __( 'We could not apply your points to this order. Please try again.', 'australcode-points-rewards' )
				} );
			} );
		}

		function apply() {
			var n = Math.max( 0, Math.min( max, parseInt( value, 10 ) || 0 ) );
			send( n );
		}

		return el(
			'div',
			{ className: 'acfk-row acrwd-redeem-form', role: 'group', 'aria-label': __( 'Redeem points', 'australcode-points-rewards' ) },
			el( 'label', { className: 'acrwd-field-label', htmlFor: 'acrwd-checkout-points' }, inputLabel( data ) ),
			el( 'input', {
				id: 'acrwd-checkout-points',
				type: 'number',
				min: 0,
				max: max,
				step: 1,
				value: value,
				disabled: busy,
				onChange: function ( e ) {
					valueState[ 1 ]( e.target.value );
				},
				onKeyDown: function ( e ) {
					if ( 'Enter' === e.key ) {
						e.preventDefault();
						apply();
					}
				}
			} ),
			el(
				'button',
				{ type: 'button', className: buttonClass( data ), disabled: busy, onClick: apply },
				applied > 0 ? __( 'Update', 'australcode-points-rewards' ) : applyText( data )
			),
			applied > 0 || ( parseInt( data.strandedPoints, 10 ) || 0 ) > 0
				? el(
					'button',
					{ type: 'button', className: 'acrwd-remove', disabled: busy, onClick: function () { send( 0 ); } },
					__( 'Remove', 'australcode-points-rewards' )
				)
				: null
		);
	}

	function RedeemPanel() {
		// Leído del store, NO del prop `cart` del slot: en el carrito
		// ExperimentalOrderMeta no inyecta fillProps, así que `props.cart` llega
		// undefined y el panel se auto-oculta sin decir nada — el fill monta, el
		// componente devuelve null y no hay error en consola que lo delate.
		// useSelect además re-renderiza cuando el carrito cambia por AJAX, que es
		// justo lo que hace que el máximo se mantenga al día.
		var data = wpData.useSelect( function ( select ) {
			var store = select( 'wc/store/cart' );
			var cart = store && store.getCartData ? store.getCartData() : null;
			return ( cart && cart.extensions && cart.extensions.acrwd ) || {};
		}, [] );

		// The notice of the page load (the cart's form POST) is captured on mount: the next
		// Store API response no longer carries it (it is taken once, server-side).
		var noticeState = useState( data.notice || null );
		// …and if the store resolves after the first render, the first response that carries it.
		var incoming = data.notice && data.notice.text ? data.notice.type + ':' + data.notice.text : '';
		useEffect( function () {
			if ( incoming ) {
				noticeState[ 1 ]( data.notice );
			}
		}, [ incoming ] );
		var notice = el( Notice, { notice: noticeState[ 0 ], focus: ! isCheckout } );
		var earn = el( EarnLine, { data: data } );

		if ( ! data.redeemable ) {
			return data.earnText || noticeState[ 0 ]
				? el( 'div', { className: 'acfk acrwd-scope acrwd-blocks-redeem' }, notice, earn )
				: null;
		}

		var applied = parseInt( data.applied, 10 ) || 0;
		var max = parseInt( data.max, 10 ) || 0;

		// FU-102 escape hatch: the store minimum moved above what this cart can redeem
		// while a redemption was already applied. Offer Remove and nothing else — an
		// input capped below the minimum plus an Apply the server rejects is the exact
		// FU-002 defect. `applied` is 0 here (the quote rejects after FU-101), so the
		// count comes from strandedPoints, which reads the raw session server-side.
		if ( data.stranded ) {
			var removeOnly = isCheckout
				? el(
					'div',
					{ className: 'acfk-row acrwd-redeem-form' },
					el(
						'button',
						{
							type: 'button',
							className: buttonClass( data ),
							onClick: function () {
								Promise.resolve( blocksCheckout.extensionCartUpdate( { namespace: config.namespace, data: { points: 0 } } ) ).then( function ( cart ) {
									var ext = cart && cart.extensions && cart.extensions.acrwd;
									noticeState[ 1 ]( ext && ext.notice ? ext.notice : null );
								} );
							}
						},
						__( 'Remove', 'australcode-points-rewards' )
					)
				)
				: el(
					'form',
					{ method: 'post', action: config.cartUrl, className: 'acfk-row acrwd-redeem-form' },
					formFields(),
					el(
						'button',
						{ type: 'submit', name: 'acrwd_points', value: '0', formNoValidate: true, className: buttonClass( data ) },
						__( 'Remove', 'australcode-points-rewards' )
					)
				);
			return el(
				'div',
				{ className: 'acfk acrwd-scope acrwd-blocks-redeem' },
				el(
					'p',
					{ className: 'acrwd-blocks-redeem__lead' },
					i18n.sprintf(
						/* translators: %s: minimum number of points required to redeem. */
						__( 'This redemption no longer meets the store minimum of %s. Remove it to continue.', 'australcode-points-rewards' ),
						data.minPointsLabel
					)
				),
				removeOnly,
				notice,
				earn
			);
		}

		var control = isCheckout
			? el( CheckoutControl, { key: applied + '-' + max, data: data, onNotice: noticeState[ 1 ] } )
			: el(
				'form',
				{ method: 'post', action: config.cartUrl, className: 'acfk-row acrwd-redeem-form' },
				formFields(),
				el( 'label', { className: 'acrwd-field-label', htmlFor: 'acrwd-cart-points' }, inputLabel( data ) ),
				el( 'input', {
					// The input is UNCONTROLLED (defaultValue), so it only seeds on mount.
					// `max` is a real prop and updates on every cart mutation, so without
					// this key the DOM keeps the value from the first render while max
					// drops below it: HTML5 validation then fails at FORM level and blocks
					// «Update» AND «Remove», leaving the shopper unable to undo their own
					// redemption. The key remounts the input when the server figures
					// change, which is the only moment we want to re-seed.
					key: applied + '-' + max,
					id: 'acrwd-cart-points',
					type: 'number',
					name: 'acrwd_points',
					min: 0,
					max: max,
					step: 1,
					defaultValue: applied > 0 ? Math.min( applied, max ) : max
				} ),
				el(
					'button',
					{ type: 'submit', className: buttonClass( data ) },
					applied > 0
						? __( 'Update', 'australcode-points-rewards' )
						: applyText( data )
				),
				applied > 0
					? el(
						'button',
						{ type: 'submit', name: 'acrwd_points', value: '0', formNoValidate: true, className: 'acrwd-remove' },
						__( 'Remove', 'australcode-points-rewards' )
					)
					: null
			);

		return el(
			'div',
			{ className: 'acfk acrwd-scope acrwd-blocks-redeem' },
			el( Lead, { data: data } ),
			control,
			notice,
			earn
		);
	}

	plugins.registerPlugin( 'acrwd-cart-redeem', {
		scope: 'woocommerce-checkout',
		render: function () {
			return el( blocksCheckout.ExperimentalOrderMeta, null, el( RedeemPanel, null ) );
		}
	} );
} )(
	window.wp && window.wp.element,
	window.wp && window.wp.plugins,
	window.wc && window.wc.blocksCheckout,
	window.wp && window.wp.i18n,
	window.wp && window.wp.data,
	window.acrwdCartRedeem
);

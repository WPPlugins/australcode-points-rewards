/**
 * Redeem control for the Blocks cart, mounted into Cart totals.
 *
 * No JSX and no build step (CLAUDE.md §Stack): wp.element.createElement directly,
 * the same hand-authored idiom as assets/blocks/*\/editor.js.
 *
 * The figures come from the Store API cart response (cart.extensions.acrwd), not
 * from data printed into the page: the Blocks cart changes quantities over AJAX,
 * and the redeemable maximum depends on the subtotal, so anything printed at page
 * render goes stale the moment the shopper edits the cart.
 *
 * Submitting is a plain form POST back to the cart, handled by
 * CartPointsNotice::handle_apply() — the same handler, nonce and fields the
 * classic cart uses. It costs a page load; it also costs zero new write surface.
 */
( function ( element, plugins, blocksCheckout, i18n, wpData, config ) {
	'use strict';

	if ( ! element || ! plugins || ! blocksCheckout || ! blocksCheckout.ExperimentalOrderMeta || ! wpData || ! config ) {
		return;
	}

	var el = element.createElement;
	var __ = i18n.__;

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

		if ( ! data.redeemable ) {
			return null;
		}

		var applied = parseInt( data.applied, 10 ) || 0;
		var max = parseInt( data.max, 10 ) || 0;

		// FU-102 escape hatch: the store minimum moved above what this cart can redeem
		// while a redemption was already applied. Offer Remove and nothing else — an
		// input capped below the minimum plus an Apply the server rejects is the exact
		// FU-002 defect. `applied` is 0 here (the quote rejects after FU-101), so the
		// count comes from strandedPoints, which reads the raw session server-side.
		if ( data.stranded ) {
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
				el(
					'form',
					{ method: 'post', action: config.cartUrl, className: 'acfk-row acrwd-redeem-form' },
					el( 'input', { type: 'hidden', name: '_wpnonce', value: config.nonce } ),
					el( 'input', { type: 'hidden', name: 'acrwd_action', value: 'apply_redemption' } ),
					el(
						'button',
						{ type: 'submit', name: 'acrwd_points', value: '0', className: 'acfk-btn' },
						__( 'Remove', 'australcode-points-rewards' )
					)
				)
			);
		}

		var heading = applied > 0
			? i18n.sprintf(
				/* translators: 1: applied points, 2: points label. */
				__( '%1$s %2$s applied to this order.', 'australcode-points-rewards' ),
				data.appliedLabel,
				data.label
			)
			: i18n.sprintf(
				/* translators: 1: points balance, 2: points label, 3: formatted discount amount. */
				__( 'You have %1$s %2$s — worth up to %3$s off this order.', 'australcode-points-rewards' ),
				data.balanceLabel,
				data.label,
				data.amount
			);

		return el(
			'div',
			{ className: 'acfk acrwd-scope acrwd-blocks-redeem' },
			el( 'p', { className: 'acrwd-blocks-redeem__lead' }, heading ),
			el(
				'form',
				{ method: 'post', action: config.cartUrl, className: 'acfk-row acrwd-redeem-form' },
				el( 'input', { type: 'hidden', name: '_wpnonce', value: config.nonce } ),
				el( 'input', { type: 'hidden', name: 'acrwd_action', value: 'apply_redemption' } ),
				el( 'input', {
					// The input is UNCONTROLLED (defaultValue), so it only seeds on mount.
					// `max` is a real prop and updates on every cart mutation, so without
					// this key the DOM keeps the value from the first render while max
					// drops below it: HTML5 validation then fails at FORM level and blocks
					// «Update» AND «Remove», leaving the shopper unable to undo their own
					// redemption. The key remounts the input when the server figures
					// change, which is the only moment we want to re-seed.
					key: applied + '-' + max,
					type: 'number',
					name: 'acrwd_points',
					min: 0,
					max: max,
					step: 1,
					defaultValue: applied > 0 ? applied : max,
					'aria-label': __( 'Points to redeem', 'australcode-points-rewards' )
				} ),
				el(
					'button',
					{ type: 'submit', className: 'acfk-btn' },
					applied > 0
						? __( 'Update', 'australcode-points-rewards' )
						: __( 'Apply points', 'australcode-points-rewards' )
				),
				applied > 0
					? el(
						'button',
						{ type: 'submit', name: 'acrwd_points', value: '0', className: 'acfk-btn' },
						__( 'Remove', 'australcode-points-rewards' )
					)
					: null
			)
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

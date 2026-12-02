<?php

declare(strict_types=1);

namespace Australcode\Rewards\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * "Help" page — the in-admin integration reference.
 *
 * The plugin ships a full set of customer-facing shortcodes + Gutenberg blocks, a
 * REST API and developer hooks, but until now none of them were discoverable from
 * the admin — a merchant had to read readme.txt or the block inserter to learn the
 * surfaces existed (code-vs-UI audit, 2026-06-25). This page closes that gap: a
 * read-only reference with three stacked sections (shortcodes & blocks, REST API,
 * developer hooks).
 *
 * Core / both builds. The catalogs are STATIC DATA (no reflection over the Pro
 * classes), so the free WP.org build documents the Pro shortcodes/endpoints with a
 * "Pro" badge without referencing the @fs_premium_only classes it stripped — the
 * same transparency-freemium stance as the Tiers/Campaigns upsell. No JS, no remote
 * calls: zero compliance surface.
 */
final class HelpPage {

	use RendersPageHeader;

	private const CAPABILITY = 'manage_woocommerce';

	/**
	 * Customer-facing shortcodes and their Gutenberg block duals. Public + static so
	 * the anti-drift test can assert it matches the shortcodes actually registered by
	 * Shortcodes / ProShortcodes (the catalog can never silently go stale).
	 *
	 * `atts` lists EVERY attribute (the common ones too), comma-separated, with its values in
	 * parentheses: TiendaAtributosParidadTest crosses it against the code, the block.json files
	 * and docs/tienda-frontend.md (symmetric difference = 0).
	 *
	 * @return array<int,array{tag:string,desc:string,atts:string,block:string,pro:bool}>
	 */
	public static function shortcode_catalog(): array {
		return array(
			array(
				'tag'   => 'acrwd_balance',
				'desc'  => __( 'The logged-in customer’s current points balance.', 'australcode-points-rewards' ),
				'atts'  => 'label (yes|no|text), value (yes|no), format (points|number|money), class, variant, align, accent, icon',
				'block' => __( 'Points Balance', 'australcode-points-rewards' ),
				'pro'   => false,
			),
			array(
				'tag'   => 'acrwd_history',
				'desc'  => __( 'A table of the customer’s recent points activity.', 'australcode-points-rewards' ),
				'atts'  => 'limit (1–100), title, empty_text, layout (table|list), class, variant, align, accent, icon',
				'block' => __( 'Points History', 'australcode-points-rewards' ),
				'pro'   => false,
			),
			array(
				'tag'   => 'acrwd_earn_message',
				'desc'  => __( '“Earn X points with this purchase” for a product.', 'australcode-points-rewards' ),
				'atts'  => 'product_id, text ({points}, {points_label}, {value}), class, variant, align, accent, icon',
				'block' => __( 'Earn Points Message', 'australcode-points-rewards' ),
				'pro'   => false,
			),
			array(
				'tag'   => 'acrwd_redeem',
				'desc'  => __( 'The “use your points” redeem form for the current cart.', 'australcode-points-rewards' ),
				'atts'  => 'heading_level (2–4), title, button_text, layout (row|stacked), class, variant, align, accent, icon',
				'block' => __( 'Redeem Points', 'australcode-points-rewards' ),
				'pro'   => false,
			),
			array(
				'tag'   => 'acrwd_earn_line',
				'desc'  => __( 'The “You’ll earn X points with this order” line for the current cart — for cart and checkout summaries built with a page builder.', 'australcode-points-rewards' ),
				'atts'  => 'text ({points}, {points_label}, {value}), class, variant, align, accent, icon',
				'block' => __( 'Points You’ll Earn', 'australcode-points-rewards' ),
				'pro'   => false,
			),
			array(
				'tag'   => 'acrwd_if_can_redeem',
				'desc'  => __( 'Wraps content that only customers who can redeem right now see (logged in, a role that redeems, a balance at or above the minimum) — for a “redeem your points in the cart” note in a header or a side cart.', 'australcode-points-rewards' ),
				'atts'  => '—',
				'block' => __( 'Only If the Customer Can Redeem', 'australcode-points-rewards' ),
				'pro'   => false,
			),
			array(
				'tag'   => 'acrwd_order_points',
				'desc'  => __( 'The points the order earned, on the order-received (thank-you) page: only for the order’s customer, or a guest with the order key in the URL. Shows nothing until the points are awarded, or if they were reversed. Also a Bricks dynamic tag, {acrwd_order_points}.', 'australcode-points-rewards' ),
				'atts'  => 'order_id, format (text|number), text ({points}, {points_label}, {value}), class, variant, align, accent, icon',
				'block' => __( 'Points Earned by the Order', 'australcode-points-rewards' ),
				'pro'   => false,
			),
			array(
				'tag'   => 'acrwd_tier',
				'desc'  => __( 'The customer’s current VIP tier and earning multiplier.', 'australcode-points-rewards' ),
				'atts'  => 'class, variant, align, accent, icon',
				'block' => __( 'VIP Tier', 'australcode-points-rewards' ),
				'pro'   => true,
			),
			array(
				'tag'   => 'acrwd_referral',
				'desc'  => __( 'The customer’s referral link and successful-referral count.', 'australcode-points-rewards' ),
				'atts'  => 'heading_level (2–4), title, class, variant, align, accent, icon',
				'block' => __( 'Referral Link', 'australcode-points-rewards' ),
				'pro'   => true,
			),
		);
	}

	/**
	 * The Bricks elements (category «Australcode Rewards»): one per surface, with the SAME settings as
	 * its shortcode. BricksElementosParidadTest crosses this list with Integration::elements() and
	 * docs/tienda-frontend.md.
	 *
	 * @return array<int,array{name:string,label:string,shortcode:string,pro:bool}>
	 */
	public static function bricks_elements(): array {
		return array(
			array(
				'name'      => 'acrwd-balance',
				'label'     => __( 'Points Balance', 'australcode-points-rewards' ),
				'shortcode' => 'acrwd_balance',
				'pro'       => false,
			),
			array(
				'name'      => 'acrwd-earn-message',
				'label'     => __( 'Earn Points Message', 'australcode-points-rewards' ),
				'shortcode' => 'acrwd_earn_message',
				'pro'       => false,
			),
			array(
				'name'      => 'acrwd-earn-line',
				'label'     => __( 'Points You’ll Earn', 'australcode-points-rewards' ),
				'shortcode' => 'acrwd_earn_line',
				'pro'       => false,
			),
			array(
				'name'      => 'acrwd-redeem',
				'label'     => __( 'Redeem Points', 'australcode-points-rewards' ),
				'shortcode' => 'acrwd_redeem',
				'pro'       => false,
			),
			array(
				'name'      => 'acrwd-history',
				'label'     => __( 'Points History', 'australcode-points-rewards' ),
				'shortcode' => 'acrwd_history',
				'pro'       => false,
			),
			array(
				'name'      => 'acrwd-order-points',
				'label'     => __( 'Points Earned by the Order', 'australcode-points-rewards' ),
				'shortcode' => 'acrwd_order_points',
				'pro'       => false,
			),
			array(
				'name'      => 'acrwd-tier',
				'label'     => __( 'VIP Tier', 'australcode-points-rewards' ),
				'shortcode' => 'acrwd_tier',
				'pro'       => true,
			),
			array(
				'name'      => 'acrwd-referral',
				'label'     => __( 'Referral Link', 'australcode-points-rewards' ),
				'shortcode' => 'acrwd_referral',
				'pro'       => true,
			),
		);
	}

	/**
	 * The Bricks dynamic tags (group «Australcode Rewards»): plain text, empty when there is nothing
	 * to show.
	 *
	 * @return array<int,array{tag:string,desc:string}>
	 */
	public static function bricks_tags(): array {
		return array(
			array(
				'tag'  => 'acrwd_balance',
				'desc' => __( 'The logged-in customer’s points balance (a number; empty for guests).', 'australcode-points-rewards' ),
			),
			array(
				'tag'  => 'acrwd_balance_value',
				'desc' => __( 'What that balance is worth, in the store’s currency format (empty without redemption, without points or for guests).', 'australcode-points-rewards' ),
			),
			array(
				'tag'  => 'acrwd_points_label',
				'desc' => __( 'The store’s points label, plural.', 'australcode-points-rewards' ),
			),
			array(
				'tag'  => 'acrwd_product_points',
				'desc' => __( 'The points the current product earns — the figure of the product-page message (the product of the loop or template).', 'australcode-points-rewards' ),
			),
			array(
				'tag'  => 'acrwd_cart_points',
				'desc' => __( 'The points the current cart earns — the figure of “You’ll earn X points” (empty for guests).', 'australcode-points-rewards' ),
			),
			array(
				'tag'  => 'acrwd_order_points',
				'desc' => __( 'The points the order earned, on the thank-you page (the figure of [acrwd_order_points]).', 'australcode-points-rewards' ),
			),
		);
	}

	/**
	 * REST endpoints under the acrwd/v1 namespace — one row per method+route actually registered
	 * (api/R-12; W5HelpCatalogoTest derives the registered side from src/Rest).
	 *
	 * Las tres de canje FUNCIONAN desde 1.4.0 (api/R-04 ≡ wp-auditor/A-9, ADR-016): el handler carga la
	 * sesión y el carrito de WooCommerce como la Store API, por `wp-json/` y por `?rest_route=`, con la
	 * cookie del cliente y el nonce `wp_rest`. Hasta 1.3.x esta ficha decía, con razón, que no.
	 *
	 * @return array<int,array{method:string,route:string,access:string,desc:string,pro:bool}>
	 */
	private function rest_catalog(): array {
		$logged_in = __( 'Logged-in customer', 'australcode-points-rewards' );
		$admin     = __( 'Shop manager', 'australcode-points-rewards' );

		return array(
			array(
				'method' => 'GET',
				'route'  => '/wallet/balance',
				'access' => $logged_in,
				'desc'   => __( 'The current customer’s balance and lifetime totals.', 'australcode-points-rewards' ),
				'pro'    => false,
			),
			array(
				'method' => 'GET',
				'route'  => '/wallet/transactions',
				'access' => $logged_in,
				'desc'   => __( 'The current customer’s ledger (params: limit 1–100, offset).', 'australcode-points-rewards' ),
				'pro'    => false,
			),
			array(
				'method' => 'POST',
				'route'  => '/wallet/adjust',
				'access' => $admin,
				'desc'   => __( 'Manually credit or debit a customer (params: user_id, points, reason; notify=false skips the “points adjusted” email).', 'australcode-points-rewards' ),
				'pro'    => false,
			),
			array(
				'method' => 'GET',
				'route'  => '/redemption/quote',
				'access' => $logged_in,
				'desc'   => __( 'Preview the discount for a points amount against the customer’s current cart — no side effects (param: points).', 'australcode-points-rewards' ),
				'pro'    => false,
			),
			array(
				'method' => 'POST',
				'route'  => '/redemption/apply',
				'access' => $logged_in,
				'desc'   => __( 'Apply points to the customer’s current cart (param: points). The discount shows up in the cart and checkout like any other.', 'australcode-points-rewards' ),
				'pro'    => false,
			),
			array(
				'method' => 'POST',
				'route'  => '/redemption/clear',
				'access' => $logged_in,
				'desc'   => __( 'Remove the points applied to the customer’s current cart.', 'australcode-points-rewards' ),
				'pro'    => false,
			),
			array(
				'method' => 'GET',
				'route'  => '/tiers',
				'access' => $admin,
				'desc'   => __( 'List VIP tiers.', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'POST',
				'route'  => '/tiers',
				'access' => $admin,
				'desc'   => __( 'Create a VIP tier (params: name, threshold_points, multiplier, sort_order, badge_color, badge_icon).', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'PUT/PATCH',
				'route'  => '/tiers/{id}',
				'access' => $admin,
				'desc'   => __( 'Update a VIP tier (the same params; send only the ones that change).', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'DELETE',
				'route'  => '/tiers/{id}',
				'access' => $admin,
				'desc'   => __( 'Delete a VIP tier.', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'GET',
				'route'  => '/tiers/me',
				'access' => $logged_in,
				'desc'   => __( 'The current customer’s tier.', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'GET',
				'route'  => '/campaigns',
				'access' => $admin,
				'desc'   => __( 'List campaigns.', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'POST',
				'route'  => '/campaigns',
				'access' => $admin,
				'desc'   => __( 'Create a campaign (params: name, multiplier, starts_at, ends_at, active).', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'PUT/PATCH',
				'route'  => '/campaigns/{id}',
				'access' => $admin,
				'desc'   => __( 'Update a campaign (the same params; send only the ones that change).', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'DELETE',
				'route'  => '/campaigns/{id}',
				'access' => $admin,
				'desc'   => __( 'Delete a campaign.', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'GET',
				'route'  => '/earning-rules',
				'access' => $admin,
				'desc'   => __( 'List earning rules.', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'POST',
				'route'  => '/earning-rules',
				'access' => $admin,
				'desc'   => __( 'Create an earning rule (params: name, priority, effect_type, effect_value, conditions, starts_at, ends_at, active).', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'PUT/PATCH',
				'route'  => '/earning-rules/{id}',
				'access' => $admin,
				'desc'   => __( 'Update an earning rule (the same params; send only the ones that change).', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'DELETE',
				'route'  => '/earning-rules/{id}',
				'access' => $admin,
				'desc'   => __( 'Delete an earning rule.', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'GET',
				'route'  => '/redemption-rules',
				'access' => $admin,
				'desc'   => __( 'List redemption rules (points-for-coupon rewards).', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'POST',
				'route'  => '/redemption-rules',
				'access' => $admin,
				'desc'   => __( 'Create a redemption rule (params: name, type, points_cost, value, restrictions, product_id, active).', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'PUT/PATCH',
				'route'  => '/redemption-rules/{id}',
				'access' => $admin,
				'desc'   => __( 'Update a redemption rule (the same params; send only the ones that change).', 'australcode-points-rewards' ),
				'pro'    => true,
			),
			array(
				'method' => 'DELETE',
				'route'  => '/redemption-rules/{id}',
				'access' => $admin,
				'desc'   => __( 'Delete a redemption rule.', 'australcode-points-rewards' ),
				'pro'    => true,
			),
		);
	}

	/**
	 * Public developer hooks (extension points). Internal/defense hooks
	 * (e.g. acrwd_pro_forced_values) are intentionally omitted.
	 *
	 * @return array<int,array{hook:string,type:string,signature:string,desc:string}>
	 */
	private function hooks_catalog(): array {
		return array(
			array(
				'hook'      => 'acrwd_earning_multiplier',
				'type'      => 'filter',
				'signature' => '( int $points, int $user_id, WC_Order $order )',
				'desc'      => __( 'Stack an extra earning multiplier on top of the base + per-role amount. The Pro tier (10) and campaign (20) services already hook this.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_role_earning_multiplier',
				'type'      => 'filter',
				'signature' => '( float $multiplier, int $user_id, string[] $roles )',
				'desc'      => __( 'Customise the per-role earning multiplier for a customer.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_user_can_earn',
				'type'      => 'filter',
				'signature' => '( bool $allowed, int $user_id )',
				'desc'      => __( 'Decide whether a customer earns points, after the "Roles that earn" setting.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_user_can_redeem',
				'type'      => 'filter',
				'signature' => '( bool $allowed, int $user_id )',
				'desc'      => __( 'Decide whether a customer can redeem points, after the "Roles that redeem" setting.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_redemption_coupon_code',
				'type'      => 'filter',
				'signature' => '( string $code )',
				'desc'      => __( 'Change the code of the virtual coupon used when points are redeemed as a coupon.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_earning_bonus_points',
				'type'      => 'filter',
				'signature' => '( int $bonus, int $user_id, WC_Order $order )',
				'desc'      => __( 'Add flat bonus points on top of what an order earned, after every multiplier has been applied — e.g. a fixed reward for a first order.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_order_earned_points',
				'type'      => 'filter',
				'signature' => '( int $fallback, WC_Order|int $order )',
				'desc'      => __( 'Read the points an order earned — the ledger amount once awarded (0 once reverted or for a guest order), otherwise a preview — e.g. to show the figure on the thank-you page. Accepts the order or its id.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_estimate_multiplier',
				'type'      => 'filter',
				'signature' => '( int $points, int $user_id )',
				'desc'      => __( 'Apply multipliers to an ESTIMATE shown before there is an order (“Earn X points” on the product page, “You’ll earn X” in the cart). Pro applies the tier (10) and the running campaign (20) here.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_earn_expires_at',
				'type'      => 'filter',
				'signature' => '( ?string $expires_at, ?WC_Order $order, ?string $earned_at )',
				'desc'      => __( 'The expiry date (UTC, Y-m-d H:i:s) of a new lot of points, or null for never. $earned_at is the date the lot counts from (null means now; the YITH history import passes the original date). Pro answers with the store’s expiration policy; without a listener points never expire.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_text',
				'type'      => 'filter',
				'signature' => '( string $text, string $key, array $ctx )',
				'desc'      => __( 'Change a storefront text by key (earn_product, earn_guest, earn_line, redeem_offer, redeem_applied, redeem_success, redemption_fee_name, order_email). The Appearance tab edits the same keys, and acrwd_text_{key} filters a single one; placeholders like {points} stay available.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_widget_atts',
				'type'      => 'filter',
				'signature' => '( array $atts, string $surface )',
				'desc'      => __( 'Change the resolved attributes of a storefront surface (balance, history, earn-message, redeem, rewards, widget, tier, referral) before its data is loaded.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_widget_data',
				'type'      => 'filter',
				'signature' => '( array $data, string $surface, array $atts )',
				'desc'      => __( 'Change the data a storefront surface is about to render.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_wrapper_classes',
				'type'      => 'filter',
				'signature' => '( string[] $classes, string $surface, array $atts )',
				'desc'      => __( 'Add or remove CSS classes on the root element of a storefront surface.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_widget_html',
				'type'      => 'filter',
				'signature' => '( string $html, string $surface, array $atts, array $data )',
				'desc'      => __( 'Post-process the final HTML of a storefront surface. The result is escaped again.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_before_render',
				'type'      => 'action',
				'signature' => '( string $surface, array $atts, array $data )',
				'desc'      => __( 'Print markup right before a storefront surface.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_after_render',
				'type'      => 'action',
				'signature' => '( string $surface, array $atts, array $data )',
				'desc'      => __( 'Print markup right after a storefront surface.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_locate_template',
				'type'      => 'filter',
				'signature' => '( string $path, string $name )',
				'desc'      => __( 'The path of a storefront template. By default a copy in your (child) theme’s acrwd/ folder wins over the plugin’s templates/frontend/.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_account_endpoint',
				'type'      => 'filter',
				'signature' => '( string $endpoint )',
				'desc'      => __( 'Change the My Account “Rewards” endpoint slug (default "rewards").', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_enqueue_frontend',
				'type'      => 'filter',
				'signature' => '( bool $should )',
				'desc'      => __( 'Force-load the storefront CSS where the plugin cannot detect it automatically (some page builders).', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_points_credited',
				'type'      => 'action',
				'signature' => '( int $user_id, int $points, TransactionType $type, ?int $order_id, string $reason_code )',
				'desc'      => __( 'Fires after ANY movement of a customer’s balance — orders, bonuses, adjustments, imports, reversals. $points is signed. The one to listen to if you mirror balances somewhere else.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_points_earned',
				'type'      => 'action',
				'signature' => '( int $user_id, WC_Order $order )',
				'desc'      => __( 'Fires after an order’s points are awarded — react with a webhook, notification, etc.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_tier_changed',
				'type'      => 'action',
				'signature' => '( int $user_id, ?Tier $tier )',
				'desc'      => __( 'Fires when a customer’s VIP tier changes (Pro) — e.g. sync the tier to a CRM. $tier is null when they drop below the lowest tier.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_myaccount_after_summary',
				'type'      => 'action',
				'signature' => '( int $user_id, Balance $balance )',
				'desc'      => __( 'Fires in the My Account “Rewards” tab right after the balance summary — add your own panel above the redeem form and history.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_points_adjusted',
				'type'      => 'action',
				'signature' => '( int $user_id, int $points )',
				'desc'      => __( 'Fires after a single manual adjustment — on the Customers screen, or via POST /wallet/adjust unless it is sent with notify=false. Bulk actions and CSV imports do not fire it. The points are signed: positive added, negative removed.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_email_points_expiring',
				'type'      => 'action',
				'signature' => '( int $user_id, int $points, string $expires )',
				'desc'      => __( 'Fires once per customer whose points are about to expire, when the daily reminder job runs (Pro) — send your own notification instead of the bundled email.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_tier_label',
				'type'      => 'filter',
				'signature' => '( string $label, string $tier_id )',
				'desc'      => __( 'Supply the display label for a VIP tier id (Pro answers this) — useful if you render tiers in your own template.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_customers_csv_columns',
				'type'      => 'filter',
				'signature' => '( array $columns )',
				'desc'      => __( 'Add columns to the Customers CSV export: each entry is a header plus a callable that receives the Balance and returns the cell. Cells are formula-neutralised. Pro adds “Tier” here.', 'australcode-points-rewards' ),
			),
			array(
				'hook'      => 'acrwd_admin_dashboard_panels',
				'type'      => 'action',
				'signature' => '( int $now_ts )',
				'desc'      => __( 'Print your own card in the Dashboard panel row, after “Top movers”. Pro renders “Expiring soon” here.', 'australcode-points-rewards' ),
			),
		);
	}

	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'australcode-points-rewards' ) );
		}

		echo '<div class="wrap acds-root acrwd-page"><div class="acds-wrap">';
		$this->render_page_header(
			// El ítem del menú y el <title> ya decían «Developers» desde el rename que
			// argumenta AdminMenu::menu_labels() — «Help» manda a un comerciante a
			// documentación de integración y le hace concluir que el plugin no lo ayuda,
			// y el nombre es una promesa. El H2 se había quedado atrás, que es el único
			// lugar donde el usuario mira después de hacer clic.
			__( 'Developers', 'australcode-points-rewards' ),
			__( 'Shortcodes, blocks, the REST API and developer hooks — everything to place and extend your rewards program.', 'australcode-points-rewards' ),
			$this->dashboard_back_action()
		);

		$this->render_shortcodes_section();
		$this->render_bricks_section();
		$this->render_rest_section();
		$this->render_hooks_section();

		echo '</div></div>';
	}

	private function render_shortcodes_section(): void {
		echo '<div class="acds-surface"><div class="acds-surface__head"><h2 class="acds-surface__title">'
			. esc_html__( 'Shortcodes & blocks', 'australcode-points-rewards' ) . '</h2>'
			. '<span class="acrwd-surface-meta">' . esc_html__( 'place rewards surfaces anywhere', 'australcode-points-rewards' ) . '</span></div>';
		echo '<div class="acds-surface__body">';
		echo '<p class="acds-muted">' . esc_html__( 'Drop a shortcode into any page, post, widget or page-builder block. Each one is also a Gutenberg block — search “Australcode” or “points” in the block inserter. Customer-facing surfaces render nothing for logged-out visitors.', 'australcode-points-rewards' ) . '</p>';
		echo '<p class="acds-muted">' . esc_html__( 'Every surface takes the same common attributes, in the shortcode and in its block: variant (card, plain, inline or pill), align (start, center or end), accent (a hex color; the text on it is picked by contrast), icon (star, gift, coin or tag) and class. Without them a surface looks exactly as before.', 'australcode-points-rewards' ) . '</p>';

		echo '<table class="acds-tbl acds-table-cards acrwd-ref-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Shortcode', 'australcode-points-rewards' ) . '</th>';
		echo '<th>' . esc_html__( 'What it shows', 'australcode-points-rewards' ) . '</th>';
		echo '<th>' . esc_html__( 'Attributes', 'australcode-points-rewards' ) . '</th>';
		echo '<th>' . esc_html__( 'Block', 'australcode-points-rewards' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( self::shortcode_catalog() as $row ) {
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Shortcode', 'australcode-points-rewards' ) . '"><code class="acrwd-code">[' . esc_html( $row['tag'] ) . ']</code>' . wp_kses_post( $this->pro_badge( $row['pro'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'What it shows', 'australcode-points-rewards' ) . '">' . esc_html( $row['desc'] ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Attributes', 'australcode-points-rewards' ) . '"><code class="acrwd-code">' . esc_html( $row['atts'] ) . '</code></td>';
			echo '<td data-label="' . esc_attr__( 'Block', 'australcode-points-rewards' ) . '">' . esc_html( $row['block'] ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		// Sin la nota «Shortcodes marked Pro render only with an active Pro license» (wp-auditor/A-26,
		// DS-12): era un check de licencia en un archivo free, y el badge «Pro» de cada fila ya dice
		// que es Pro.
		echo '</div></div>';
	}

	private function render_bricks_section(): void {
		echo '<div class="acds-surface"><div class="acds-surface__head"><h2 class="acds-surface__title">'
			. esc_html__( 'Bricks Builder', 'australcode-points-rewards' ) . '</h2>'
			. '<span class="acrwd-surface-meta">' . esc_html__( 'elements and dynamic tags', 'australcode-points-rewards' ) . '</span></div>';
		echo '<div class="acds-surface__body">';
		echo '<p class="acds-muted">' . esc_html__( 'With Bricks active, every surface is also a native element in the “Australcode Rewards” category, with the same settings as its shortcode (and the same values). On the checkout, the Redeem Points element shows a box with no form of its own; place it, and Points You’ll Earn, where Bricks does not run the WooCommerce hooks — its “WooCommerce v2” cart and checkout, for example.', 'australcode-points-rewards' ) . '</p>';

		echo '<table class="acds-tbl acds-table-cards acrwd-ref-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Element', 'australcode-points-rewards' ) . '</th>';
		echo '<th>' . esc_html__( 'Same as', 'australcode-points-rewards' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( self::bricks_elements() as $row ) {
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Element', 'australcode-points-rewards' ) . '">' . esc_html( $row['label'] ) . wp_kses_post( $this->pro_badge( $row['pro'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Same as', 'australcode-points-rewards' ) . '"><code class="acrwd-code">[' . esc_html( $row['shortcode'] ) . ']</code></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		echo '<table class="acds-tbl acds-table-cards acrwd-ref-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Dynamic tag', 'australcode-points-rewards' ) . '</th>';
		echo '<th>' . esc_html__( 'What it returns', 'australcode-points-rewards' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( self::bricks_tags() as $row ) {
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Dynamic tag', 'australcode-points-rewards' ) . '"><code class="acrwd-code">{' . esc_html( $row['tag'] ) . '}</code></td>';
			echo '<td data-label="' . esc_attr__( 'What it returns', 'australcode-points-rewards' ) . '">' . esc_html( $row['desc'] ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div></div>';
	}

	private function render_rest_section(): void {
		echo '<div class="acds-surface"><div class="acds-surface__head"><h2 class="acds-surface__title">'
			. esc_html__( 'REST API', 'australcode-points-rewards' ) . '</h2>'
			. '<span class="acrwd-surface-meta">' . esc_html__( 'integrate programmatically', 'australcode-points-rewards' ) . '</span></div>';
		echo '<div class="acds-surface__body">';
		echo '<p class="acds-muted">' . sprintf(
			/* translators: %s: the REST API base URL. */
			esc_html__( 'Base URL: %s. Authenticate with the logged-in cookie + nonce, or with an Application Password for server-to-server calls.', 'australcode-points-rewards' ),
			'<code class="acrwd-code">' . esc_url( rest_url( 'acrwd/v1' ) ) . '</code>'
		) . '</p>';

		echo '<table class="acds-tbl acds-table-cards acrwd-ref-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Method', 'australcode-points-rewards' ) . '</th>';
		echo '<th>' . esc_html__( 'Endpoint', 'australcode-points-rewards' ) . '</th>';
		echo '<th>' . esc_html__( 'Access', 'australcode-points-rewards' ) . '</th>';
		echo '<th>' . esc_html__( 'Purpose', 'australcode-points-rewards' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $this->rest_catalog() as $row ) {
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Method', 'australcode-points-rewards' ) . '"><code class="acrwd-code">' . esc_html( $row['method'] ) . '</code></td>';
			echo '<td data-label="' . esc_attr__( 'Endpoint', 'australcode-points-rewards' ) . '"><code class="acrwd-code">' . esc_html( $row['route'] ) . '</code>' . wp_kses_post( $this->pro_badge( $row['pro'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Access', 'australcode-points-rewards' ) . '">' . esc_html( $row['access'] ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Purpose', 'australcode-points-rewards' ) . '">' . esc_html( $row['desc'] ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table></div></div>';
	}

	private function render_hooks_section(): void {
		echo '<div class="acds-surface"><div class="acds-surface__head"><h2 class="acds-surface__title">'
			. esc_html__( 'Developer hooks', 'australcode-points-rewards' ) . '</h2>'
			. '<span class="acrwd-surface-meta">' . esc_html__( 'extend with code', 'australcode-points-rewards' ) . '</span></div>';
		echo '<div class="acds-surface__body">';
		echo '<p class="acds-muted">' . esc_html__( 'Actions and filters for extending the rewards engine from a theme or companion plugin.', 'australcode-points-rewards' ) . '</p>';

		echo '<table class="acds-tbl acds-table-cards acrwd-ref-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Hook', 'australcode-points-rewards' ) . '</th>';
		echo '<th>' . esc_html__( 'Type', 'australcode-points-rewards' ) . '</th>';
		echo '<th>' . esc_html__( 'Signature', 'australcode-points-rewards' ) . '</th>';
		echo '<th>' . esc_html__( 'Purpose', 'australcode-points-rewards' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $this->hooks_catalog() as $row ) {
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Hook', 'australcode-points-rewards' ) . '"><code class="acrwd-code">' . esc_html( $row['hook'] ) . '</code></td>';
			echo '<td data-label="' . esc_attr__( 'Type', 'australcode-points-rewards' ) . '">' . esc_html( $row['type'] ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Signature', 'australcode-points-rewards' ) . '"><code class="acrwd-code">' . esc_html( $row['signature'] ) . '</code></td>';
			echo '<td data-label="' . esc_attr__( 'Purpose', 'australcode-points-rewards' ) . '">' . esc_html( $row['desc'] ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table></div></div>';
	}

	/** Pre-escaped "Pro" badge markup, or '' for Free rows. */
	private function pro_badge( bool $pro ): string {
		return $pro
			? ' <span class="acds-badge acds-badge--pro">' . esc_html__( 'Pro', 'australcode-points-rewards' ) . '</span>'
			: '';
	}
}

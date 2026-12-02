<?php
/**
 * Australcode Admin Kit — página "Upgrade" (superficie de crecimiento).
 *
 * Template parcial copiable: cada plugin de pago de la familia lo registra como
 * su ÚLTIMO submenú — label condicional: Free "Upgrade" / Pro "License" (es-CL
 * "Licencia"), `menu_slug` invariante. Presenta el pitch Pro + el CTA de licencia. Un
 * solo ítem de menú de crecimiento por plugin — menos invasivo, sube el ticket.
 * (El cross-sell de la familia vive SOLO en las landings web — el cross-sell solo en las landings,
 * retiro del catálogo in-plugin por compliance "storefront" de WP.org.)
 *
 * Estructura: pitch Pro + CTA a la pricing/account NATIVA del SDK de Freemius
 * (NO es una página propia — el SDK la inyecta bajo el `menu.slug`). SIN admin
 * notices — canon anti-AM-abuse del brand record. Free → pitch + CTA "Upgrade to
 * Pro". Pro → estado + "Manage license" + CONFIRMACIÓN de lo que la licencia
 * cubre (reusa $acds_pro_features en clave "ya lo tienes", no "desbloquea").
 * La vitrina en estado Pro ORIENTA; NUNCA duplica datos de licencia del SDK
 * (plan, renovación, sitios activados) — eso vive en la Account nativa, que es
 * la única fuente de verdad de la licencia. Decision sobre la licencia como fuente de verdad.
 *
 * Degradación por capability (patrón `UpgradeCta` de Rewards): las pantallas
 * nativas de Freemius (pricing/account) requieren `manage_options`; un shop
 * manager (`manage_woocommerce` sin `manage_options`) que sigue el link choca
 * con un `wp_die`. Por eso: admin → botón; el resto → nota "ask an administrator".
 *
 * Espera (con defaults seguros):
 *   $acds_upgrade_url          string — $gate->upgrade_url() (pricing/account del SDK)
 *   $acds_can_manage_license   bool   — current_user_can('manage_options')
 *   $acds_is_pro               bool   — el plugin corre con licencia Pro activa
 *   $acds_pro_features         array  — bullets de las capacidades Pro (de
 *                                       docs/feature-tier-matrix.md). Se consume en LOS CUATRO
 *                                       estados: Free = qué desbloquea; Pro = qué cubre tu
 *                                       licencia; pendiente-de-build = qué te espera; vencida =
 *                                       qué quedó en pausa. Vacío →
 *                                       copy genérico (Free) / se omite el bloque, sin inventar.
 *   $acds_account_url          string — $gate->account_url() (Account del SDK: licencia +
 *                                       descarga del build Pro). Default = $acds_upgrade_url.
 *   $acds_needs_premium_build  bool   — TERCER estado (FM-102/el tercer estado (entitlement sin build premium)): hay entitlement pero
 *                                       corre el build free. Ni "Pro activo" (las features no
 *                                       están en disco) ni "Free" (ya pagó): se le muestra el
 *                                       paso que falta, no un CTA de compra. Default false.
 *   $acds_has_lapsed_license   bool   — CUARTO estado: pagó y la licencia VENCIÓ con el
 *                                       plan en `is_block_features: true`, así que las features
 *                                       están en pausa. Sin esto cae al pitch de adquisición y se
 *                                       le ofrece COMPRAR a quien solo tiene que RENOVAR. El host
 *                                       lo alimenta con `! $license->is_features_enabled()` sobre
 *                                       una licencia vencida (NO con `is_expired()` a secas: con
 *                                       `is_block_features: false` una licencia vencida sigue
 *                                       dando las features). Default false.
 *   $acds_free_features        array  — (1.2.0) lo que ya trae el free. Si viene junto a
 *                                       $acds_pro_features, el estado Free muestra la comparación
 *                                       «Free · Pro» en dos columnas en vez de una sola lista.
 *   $acds_support_url          string — (1.2.0) dónde pedir ayuda, en TODOS los estados. Desde
 *                                       2026-12-02 la familia oculta «Contact Us»/«Support Forum»
 *                                       de Freemius del submenú, así que el soporte vive acá: el
 *                                       foro de WP.org sin licencia, `$fs->contact_url()` con ella.
 *   $acds_support_label        string — texto del enlace. Default «Contact support».
 *
 * Wrapper: dentro de la página del plugin (.acds-root > .acds-wrap), después
 * del page-header (+ wp-header-end), con activeTab='upgrade'.
 *
 * Cuerpo en function-scope (IIFE + get_defined_vars): los locales del parcial
 * viven en el closure, NO en el scope global del include → elimina
 * WordPress.NamingConventions.PrefixAllGlobals family-wide. El contrato
 * NO cambia: el host setea $acds_* y hace require.
 *
 * @package Australcode\AdminKit
 */

defined( 'ABSPATH' ) || exit;

( static function ( array $acds_ctx ): void {
	$acds_upgrade_url        = isset( $acds_ctx['acds_upgrade_url'] ) ? (string) $acds_ctx['acds_upgrade_url'] : '';
	$acds_can_manage_license = isset( $acds_ctx['acds_can_manage_license'] ) ? (bool) $acds_ctx['acds_can_manage_license'] : current_user_can( 'manage_options' );
	$acds_is_pro             = isset( $acds_ctx['acds_is_pro'] ) ? (bool) $acds_ctx['acds_is_pro'] : false;
	$acds_pro_features       = isset( $acds_ctx['acds_pro_features'] ) && is_array( $acds_ctx['acds_pro_features'] ) ? $acds_ctx['acds_pro_features'] : array();
	// FU-102 — «Manage license» apuntaba a la PRICING (reusaba $acds_upgrade_url): a quien ya
	// pagó se le ofrecía comprar de nuevo. Su destino es la Account del SDK. Fallback a la
	// pricing para el consumidor que aún no pase la URL → retrocompatible.
	$acds_account_url = isset( $acds_ctx['acds_account_url'] ) ? (string) $acds_ctx['acds_account_url'] : $acds_upgrade_url;
	// FM-102/el tercer estado (entitlement sin build premium) — TERCER estado: hay entitlement (licencia o trial válido) pero corre el
	// build free, así que el código Pro no está en disco. Separar las 2 patas del contrato
	// el gating que no habla es correcto para GATEAR e insuficiente para HABLAR: sin esto, las superficies
	// leen un booleano binario y le venden Pro a quien acaba de comprarlo. Default false →
	// los consumidores que no lo pasen se comportan igual que antes.
	$acds_needs_premium_build = isset( $acds_ctx['acds_needs_premium_build'] ) ? (bool) $acds_ctx['acds_needs_premium_build'] : false;
	// el cuarto estado (licencia vencida) — CUARTO estado: pagó un año y la licencia VENCIÓ. El host lo alimenta con
	// `! $license->is_features_enabled()` sobre una licencia existente y NO cancelada — NO con
	// `is_expired()`: si el plan tuviera `is_block_features: false`, una licencia vencida sigue
	// dando las features y decir «renueva para recuperarlas» sería falso. Delegando en
	// `is_features_enabled()` el estado sigue al MODELO DEL PLAN, no a una suposición sobre él.
	// Default false → los consumidores que no lo pasen se comportan igual que antes.
	$acds_has_lapsed_license = isset( $acds_ctx['acds_has_lapsed_license'] ) ? (bool) $acds_ctx['acds_has_lapsed_license'] : false;

	// el cuarto estado (licencia vencida) le dio al parcial 4 ESTADOS de licencia; el TIER es el eje ortogonal y seguía
	// hardcodeado en «Pro». Un consumidor con planes Pro/Agency le decía «Pro active» a quien
	// compró Agency — medido en acprv 0.5.0 con `plan=agency`. Es la lectura de
	// la etiqueta condicional del CTA/la licencia como fuente de verdad una vuelta más adentro: no le ofrecemos comprar, pero le decimos que compró
	// otra cosa. Default 'Pro' → el consumidor que no lo pase renderiza byte-idéntico a hoy.
	$acds_plan_label = isset( $acds_ctx['acds_plan_label'] ) && '' !== (string) $acds_ctx['acds_plan_label']
		? (string) $acds_ctx['acds_plan_label']
		: __( 'Pro', 'australcode-points-rewards' );

	// EL PRECIO, junto al CTA. Sin esta ranura la página de adquisición no decía nunca cuánto
	// cuesta: el costo quedaba a un clic, del otro lado de un checkout externo, que es donde
	// más gente abandona. Opcional a propósito — un consumidor sin precio fijo no lo setea y
	// el bloque no se emite, así que los que no lo pasen renderizan byte-idéntico a hoy.
	$acds_price = isset( $acds_ctx['acds_price'] ) ? (string) $acds_ctx['acds_price'] : '';

	// 1.2.0 — comparación Free · Pro y soporte. Opcionales: sin ellas el parcial rinde como antes.
	$acds_free_features = isset( $acds_ctx['acds_free_features'] ) && is_array( $acds_ctx['acds_free_features'] ) ? $acds_ctx['acds_free_features'] : array();
	$acds_support_url   = isset( $acds_ctx['acds_support_url'] ) ? (string) $acds_ctx['acds_support_url'] : '';
	$acds_support_label = isset( $acds_ctx['acds_support_label'] ) && '' !== (string) $acds_ctx['acds_support_label']
		? (string) $acds_ctx['acds_support_label']
		: __( 'Contact support', 'australcode-points-rewards' );
	?>
	<?php if ( $acds_is_pro ) : ?>
		<div class="acds-license-box acds-license-box--active">
			<span class="acds-badge acds-badge--success"><span class="acds-badge__dot"></span>
			<?php
				/* translators: %s: license plan name, e.g. Pro or Agency. */
				printf( esc_html__( '%s active', 'australcode-points-rewards' ), esc_html( $acds_plan_label ) );
			?>
			</span>
			<div class="acds-license-box__detail">
			<?php
				/* translators: %s: license plan name, e.g. Pro or Agency. */
				printf( esc_html__( 'Thanks for going %s — every feature is unlocked.', 'australcode-points-rewards' ), esc_html( $acds_plan_label ) );
			?>
			</div>
			<?php if ( '' !== $acds_account_url && $acds_can_manage_license ) : ?>
				<div class="acds-license-box__actions">
					<a class="acds-btn acds-btn--secondary acds-btn--sm" href="<?php echo esc_url( $acds_account_url ); ?>"><?php esc_html_e( 'Manage license', 'australcode-points-rewards' ); ?></a>
				</div>
			<?php endif; ?>
		</div>
		<?php if ( $acds_pro_features ) : ?>
			<div class="acds-upgrade">
				<div class="acds-upgrade__title">
				<?php
					/* translators: %s: license plan name, e.g. Pro or Agency. */
					printf( esc_html__( 'Included in your %s license', 'australcode-points-rewards' ), esc_html( $acds_plan_label ) );
				?>
				</div>
				<div class="acds-upgrade__body">
					<ul>
						<?php foreach ( $acds_pro_features as $acds_pro_feature ) : ?>
							<li><?php echo esc_html( (string) $acds_pro_feature ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			</div>
		<?php endif; ?>
	<?php elseif ( $acds_needs_premium_build ) : ?>
		<div class="acds-license-box acds-license-box--active">
			<span class="acds-badge acds-badge--success"><span class="acds-badge__dot"></span><?php esc_html_e( 'License active', 'australcode-points-rewards' ); ?></span>
			<div class="acds-license-box__detail"><?php esc_html_e( 'Your license is active. One step left: install the Pro version of the plugin — its features live in that download, so they stay off until it is running.', 'australcode-points-rewards' ); ?></div>
			<?php if ( '' !== $acds_account_url && $acds_can_manage_license ) : ?>
				<div class="acds-license-box__actions">
					<a class="acds-btn acds-btn--primary acds-btn--sm" href="<?php echo esc_url( $acds_account_url ); ?>"><?php esc_html_e( 'Download the Pro version', 'australcode-points-rewards' ); ?></a>
				</div>
			<?php else : ?>
				<p class="acds-muted"><?php esc_html_e( 'Ask a site administrator to install the Pro version.', 'australcode-points-rewards' ); ?></p>
			<?php endif; ?>
		</div>
		<?php if ( $acds_pro_features ) : ?>
			<div class="acds-upgrade">
				<div class="acds-upgrade__title"><?php esc_html_e( 'Waiting for you in the Pro version', 'australcode-points-rewards' ); ?></div>
				<div class="acds-upgrade__body">
					<ul>
						<?php foreach ( $acds_pro_features as $acds_pro_feature ) : ?>
							<li><?php echo esc_html( (string) $acds_pro_feature ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			</div>
		<?php endif; ?>
	<?php elseif ( $acds_has_lapsed_license ) : ?>
		<div class="acds-license-box acds-license-box--expired">
			<span class="acds-badge acds-badge--warning"><span class="acds-badge__dot"></span><?php esc_html_e( 'License lapsed', 'australcode-points-rewards' ); ?></span>
			<div class="acds-license-box__detail"><?php esc_html_e( 'Your license expired, so the Pro features are paused. Nothing was deleted — your data is intact and comes back the moment the license is renewed.', 'australcode-points-rewards' ); ?></div>
			<?php if ( '' !== $acds_account_url && $acds_can_manage_license ) : ?>
				<div class="acds-license-box__actions">
					<a class="acds-btn acds-btn--primary acds-btn--sm" href="<?php echo esc_url( $acds_account_url ); ?>"><?php esc_html_e( 'Renew license', 'australcode-points-rewards' ); ?></a>
				</div>
			<?php else : ?>
				<p class="acds-muted"><?php esc_html_e( 'Ask a site administrator to renew the license.', 'australcode-points-rewards' ); ?></p>
			<?php endif; ?>
		</div>
		<?php if ( $acds_pro_features ) : ?>
			<div class="acds-upgrade">
				<div class="acds-upgrade__title"><?php esc_html_e( 'Paused until you renew', 'australcode-points-rewards' ); ?></div>
				<div class="acds-upgrade__body">
					<ul>
						<?php foreach ( $acds_pro_features as $acds_pro_feature ) : ?>
							<li><?php echo esc_html( (string) $acds_pro_feature ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			</div>
		<?php endif; ?>
	<?php else : ?>
		<div class="acds-upgrade">
			<?php
			// el titulo que no repite el verbo del CTA: the title must NOT repeat the CTA verb — with the CTA's conditional label
			// adopted, "Upgrade to Pro" was rendering up to 4× in a single viewport (title, CTA,
			// menu item, Freemius Account link). The other three branches already carry their own
			// title ("Included in your Pro license" / "Waiting for you in the Pro version" /
			// "Paused until you renew").
			?>
			<div class="acds-upgrade__title"><?php esc_html_e( 'What you get with Pro', 'australcode-points-rewards' ); ?></div>
			<div class="acds-upgrade__body">
				<?php if ( $acds_pro_features && $acds_free_features ) : ?>
					<div class="acds-upgrade__compare">
						<div class="acds-upgrade__col">
							<div class="acds-upgrade__col-title"><?php esc_html_e( 'Free — what you have now', 'australcode-points-rewards' ); ?></div>
							<ul>
								<?php foreach ( $acds_free_features as $acds_free_feature ) : ?>
									<li><?php echo esc_html( (string) $acds_free_feature ); ?></li>
								<?php endforeach; ?>
							</ul>
						</div>
						<div class="acds-upgrade__col acds-upgrade__col--pro">
							<div class="acds-upgrade__col-title"><?php esc_html_e( 'Pro adds', 'australcode-points-rewards' ); ?></div>
							<ul>
								<?php foreach ( $acds_pro_features as $acds_pro_feature ) : ?>
									<li><?php echo esc_html( (string) $acds_pro_feature ); ?></li>
								<?php endforeach; ?>
							</ul>
						</div>
					</div>
				<?php elseif ( $acds_pro_features ) : ?>
					<ul>
						<?php foreach ( $acds_pro_features as $acds_pro_feature ) : ?>
							<li><?php echo esc_html( (string) $acds_pro_feature ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p><?php esc_html_e( 'Unlock every Pro feature — same clean code, honest pricing, support that answers.', 'australcode-points-rewards' ); ?></p>
				<?php endif; ?>
			</div>
			<?php if ( '' !== $acds_price ) : ?>
				<p class="acds-upgrade__price"><?php echo esc_html( $acds_price ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== $acds_upgrade_url && $acds_can_manage_license ) : ?>
				<a class="acds-btn acds-btn--primary" href="<?php echo esc_url( $acds_upgrade_url ); ?>"><?php esc_html_e( 'Upgrade to Pro', 'australcode-points-rewards' ); ?></a>
			<?php else : ?>
				<p class="acds-muted"><?php esc_html_e( 'Ask a site administrator to activate a Pro license.', 'australcode-points-rewards' ); ?></p>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<?php if ( '' !== $acds_support_url ) : ?>
		<p class="acds-upgrade__support">
			<?php esc_html_e( 'Questions or something not working?', 'australcode-points-rewards' ); ?>
			<a href="<?php echo esc_url( $acds_support_url ); ?>"><?php echo esc_html( $acds_support_label ); ?></a>
		</p>
	<?php endif; ?>
	<?php
} )( get_defined_vars() );

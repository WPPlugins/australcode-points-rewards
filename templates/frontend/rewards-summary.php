<?php
/**
 * El resumen de la pestaña Mi cuenta → Rewards: el saldo disponible (la cifra principal), lo que
 * vale, lo acumulado (secundario) y cómo se ganan los puntos.
 *
 * Override: copia este archivo a `tu-tema/acrwd/rewards-summary.php`.
 *
 * - `$acrwd['classes']`                 string  clases de la raíz.
 * - `$acrwd['data']['balance']`         string  saldo disponible, formateado.
 * - `$acrwd['data']['balance_label']`   string  «Available {etiqueta}».
 * - `$acrwd['data']['value_html']`      string  «worth about $X» (HTML), o ''.
 * - `$acrwd['data']['lifetime']`        string  acumulado, formateado.
 * - `$acrwd['data']['lifetime_label']`  string
 * - `$acrwd['data']['rule']`            string  la regla de ganancia en una frase (texto plano).
 *
 * @package Australcode\Rewards
 * @version 1.4.0
 *
 * @var array{classes:string,data:array<string,string>} $acrwd
 */

defined( 'ABSPATH' ) || exit;

$acrwd_d = $acrwd['data'];
?>
<div class="<?php echo esc_attr( $acrwd['classes'] ); ?>">
	<div class="acfk-grid acrwd-rewards-summary">
		<div class="acfk-card acrwd-rewards-card acrwd-rewards-card--balance">
			<div class="acfk-stat__value acrwd-stat"><?php echo esc_html( $acrwd_d['balance'] ); ?></div>
			<div class="acfk-stat__label"><?php echo esc_html( $acrwd_d['balance_label'] ); ?></div>
			<?php if ( '' !== $acrwd_d['value_html'] ) : ?>
				<div class="acfk-card__meta acrwd-rewards-value"><?php echo wp_kses_post( $acrwd_d['value_html'] ); ?></div>
			<?php endif; ?>
		</div>
		<div class="acfk-card acrwd-rewards-card acrwd-rewards-card--lifetime">
			<div class="acfk-stat__value acrwd-stat acrwd-stat--minor"><?php echo esc_html( $acrwd_d['lifetime'] ); ?></div>
			<div class="acfk-stat__label"><?php echo esc_html( $acrwd_d['lifetime_label'] ); ?></div>
		</div>
	</div>
	<?php if ( '' !== $acrwd_d['rule'] ) : ?>
		<p class="acfk-card__meta acrwd-earning-rule"><?php echo esc_html( $acrwd_d['rule'] ); ?></p>
	<?php endif; ?>
</div>
<?php

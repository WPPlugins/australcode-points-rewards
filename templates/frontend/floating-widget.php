<?php
/**
 * El widget flotante con el saldo (opcional, Ajustes → Display). No se pinta en el checkout, el
 * carrito ni la pestaña Rewards (tienda/T-26 ≡ ui/U-01).
 *
 * Override: copia este archivo a `tu-tema/acrwd/floating-widget.php`. El botón de cerrar necesita
 * `data-acrwd-widget-close` y el contenedor `data-acrwd-widget` (los usa el script de 1 KB que
 * recuerda el cierre en la sesión del navegador).
 *
 * - `$acrwd['classes']`            string  clases de la raíz.
 * - `$acrwd['data']['url']`        string  la pestaña Rewards.
 * - `$acrwd['data']['points']`     string  el saldo formateado.
 * - `$acrwd['data']['label']`      string  la etiqueta de los puntos.
 * - `$acrwd['data']['value_html']` string  lo que vale el saldo en dinero, con su conector
 *                                          («(worth $19)», U-23), o ''.
 * - `$acrwd['data']['sr']`         string  texto para lector de pantalla después del saldo.
 * - `$acrwd['data']['close']`      string  nombre accesible del botón de ocultar.
 *
 * @package Australcode\Rewards
 * @version 1.4.0
 *
 * @var array{classes:string,data:array<string,string>} $acrwd
 */

defined( 'ABSPATH' ) || exit;

$acrwd_d     = $acrwd['data'];
$acrwd_value = '' !== $acrwd_d['value_html'] ? ' <span class="acrwd-widget__value">' . wp_kses_post( $acrwd_d['value_html'] ) . '</span>' : '';
?>
<div class="<?php echo esc_attr( $acrwd['classes'] ); ?>" data-acrwd-widget>
	<a class="acrwd-widget__link" href="<?php echo esc_url( $acrwd_d['url'] ); ?>"><span class="acrwd-widget-balance"><?php echo esc_html( $acrwd_d['points'] ); ?></span> <span class="acrwd-widget-label"><?php echo esc_html( $acrwd_d['label'] ); ?></span><?php echo $acrwd_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- armado arriba con wp_kses_post. ?><span class="acfk-sr"> — <?php echo esc_html( $acrwd_d['sr'] ); ?></span></a>
	<button type="button" class="acrwd-widget__close" data-acrwd-widget-close aria-label="<?php echo esc_attr( $acrwd_d['close'] ); ?>" hidden><span aria-hidden="true">&times;</span></button>
</div>
<?php

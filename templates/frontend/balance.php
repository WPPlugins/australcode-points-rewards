<?php
/**
 * El saldo del cliente: `[acrwd_balance]` y el bloque `acrwd/balance`.
 *
 * Override: copia este archivo a `tu-tema/acrwd/balance.php`. Recibe `$acrwd` con los datos YA
 * resueltos y escapados donde corresponde; no hace queries ni reglas de negocio.
 *
 * - `$acrwd['classes']`             string  clases de la raíz (lleva `acfk acrwd-scope`).
 * - `$acrwd['data']['points']`      string  el saldo formateado para el idioma de la tienda.
 * - `$acrwd['data']['label']`       string  la etiqueta de los puntos ('' si label="no").
 * - `$acrwd['data']['value_html']`  string  el valor en dinero (HTML de `wc_price()`), o ''.
 *
 * @package Australcode\Rewards
 * @version 1.4.0
 *
 * @var array{classes:string,data:array{points:string,label:string,value_html:string}} $acrwd
 */

defined( 'ABSPATH' ) || exit;

$acrwd_label = '' !== $acrwd['data']['label'] ? ' ' . $acrwd['data']['label'] : '';
$acrwd_value = '' !== $acrwd['data']['value_html'] ? ' <span class="acrwd-balance-value">' . wp_kses_post( $acrwd['data']['value_html'] ) . '</span>' : '';
?>
<span class="<?php echo esc_attr( $acrwd['classes'] ); ?>"><?php echo esc_html( $acrwd['data']['points'] . $acrwd_label ); ?><?php echo $acrwd_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- armado arriba con wp_kses_post. ?></span><?php

<?php
/**
 * El saldo del cliente: `[acrwd_balance]` y el bloque `acrwd/balance`.
 *
 * Override: copia este archivo a `tu-tema/acrwd/balance.php`. Recibe `$acrwd` con los datos YA
 * resueltos y escapados donde corresponde; no hace queries ni reglas de negocio.
 *
 * - `$acrwd['classes']`             string  clases de la raíz (lleva `acfk acrwd-scope`).
 * - `$acrwd['style']`               string  variables inline de la raíz (atributo `accent`), o '' (1.6.0).
 * - `$acrwd['icon']`                string  el SVG del atributo `icon`, o '' (1.6.0).
 * - `$acrwd['data']['points']`      string  el saldo formateado para el idioma de la tienda (con
 *                                           `format="money"`, el monto en texto plano).
 * - `$acrwd['data']['label']`       string  la etiqueta de los puntos ('' si label="no" o format≠points;
 *                                           el texto del atributo si `label` es un texto libre).
 * - `$acrwd['data']['value_html']`  string  el valor en dinero (HTML de `wc_price()`), o ''.
 * - `$acrwd['data']['money_html']`  string  con `format="money"`, el saldo en dinero (HTML de
 *                                           `wc_price()`) en lugar de los puntos; si no, '' (1.6.0).
 *
 * @package Australcode\Rewards
 * @version 1.6.0
 *
 * @var array{classes:string,style?:string,icon?:string,data:array{points:string,label:string,value_html:string,money_html?:string}} $acrwd
 */

defined( 'ABSPATH' ) || exit;

$acrwd_label = '' !== $acrwd['data']['label'] ? ' ' . $acrwd['data']['label'] : '';
$acrwd_value = '' !== $acrwd['data']['value_html'] ? ' <span class="acrwd-balance-value">' . wp_kses_post( $acrwd['data']['value_html'] ) . '</span>' : '';
$acrwd_style = (string) ( $acrwd['style'] ?? '' );
$acrwd_money = (string) ( $acrwd['data']['money_html'] ?? '' );
?>
<span class="<?php echo esc_attr( $acrwd['classes'] ); ?>"<?php echo '' !== $acrwd_style ? ' style="' . esc_attr( $acrwd_style ) . '"' : ''; ?>><?php echo (string) ( $acrwd['icon'] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG fijo de SurfaceRenderer::icon_svg(). ?><?php if ( '' !== $acrwd_money ) : ?><?php echo wp_kses_post( $acrwd_money ); ?><?php else : ?><?php echo esc_html( $acrwd['data']['points'] . $acrwd_label ); ?><?php echo $acrwd_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- armado arriba con wp_kses_post. ?><?php endif; ?></span><?php

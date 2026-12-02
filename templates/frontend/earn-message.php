<?php
/**
 * «Gana X puntos con esta compra»: la ficha de producto y `[acrwd_earn_message]` / bloque
 * `acrwd/earn-message` (un solo render: la plantilla del comerciante `msg_product` manda en los dos).
 *
 * Override: copia este archivo a `tu-tema/acrwd/earn-message.php`.
 *
 * - `$acrwd['classes']`             string  clases de la raíz.
 * - `$acrwd['style']`               string  variables inline de la raíz (atributo `accent`), o '' (1.6.0).
 * - `$acrwd['icon']`                string  el SVG del atributo `icon`, o '' (1.6.0).
 * - `$acrwd['data']['message']`     string  la frase ya compuesta (HTML permitido de un post), CON su
 *                                           valor en dinero adentro, antes del punto (U-24).
 * - `$acrwd['data']['value_html']`  string  ese valor suelto («(worth $9)»), o '': ya va en `message`.
 * - `$acrwd['data']['points']`      int     la cifra (la JS de variaciones la actualiza).
 * - `$acrwd['data']['parts']`       string  los multiplicadores que suma la cifra, en texto plano
 *                                           («Includes Silver 1.25× · Loyalty month 1.5×»), o '' (U-22).
 *
 * @package Australcode\Rewards
 * @version 1.6.0
 *
 * @var array{classes:string,style?:string,icon?:string,data:array{message:string,value_html:string,points:int,parts:string}} $acrwd
 */

defined( 'ABSPATH' ) || exit;

$acrwd_parts = ! empty( $acrwd['data']['parts'] ) ? '<br><span class="acrwd-points-parts">' . esc_html( (string) $acrwd['data']['parts'] ) . '</span>' : '';
$acrwd_style = (string) ( $acrwd['style'] ?? '' );
?>
<p class="<?php echo esc_attr( $acrwd['classes'] ); ?>"<?php echo '' !== $acrwd_style ? ' style="' . esc_attr( $acrwd_style ) . '"' : ''; ?> data-acrwd-points="<?php echo esc_attr( (string) $acrwd['data']['points'] ); ?>"><?php echo (string) ( $acrwd['icon'] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG fijo de SurfaceRenderer::icon_svg(). ?><?php echo wp_kses_post( $acrwd['data']['message'] ); ?><?php echo $acrwd_parts; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- armado arriba con esc_html. ?></p>
<?php

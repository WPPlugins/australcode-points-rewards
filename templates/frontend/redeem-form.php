<?php
/**
 * El descuento con puntos sobre el carrito actual: Mi cuenta → Rewards y `[acrwd_redeem]` / bloque
 * `acrwd/redeem`. Postea a la MISMA página (PRG en CartPointsNotice::handle_apply()), nunca a
 * admin-post.php, donde WooCommerce no arma sesión.
 *
 * Override: copia este archivo a `tu-tema/acrwd/redeem-form.php`. Conserva los `name` de los
 * campos y el nonce: son el contrato con el handler.
 *
 * - `$acrwd['classes']`             string  clases de la raíz.
 * - `$acrwd['data']['heading']`     string  título («Discount your current cart»).
 * - `$acrwd['data']['heading_tag']` string  h2|h3|h4 (atributo `heading_level`).
 * - `$acrwd['data']['message']`     string  la oferta o lo aplicado (HTML de un post).
 * - `$acrwd['data']['input_id']`    string  id del campo (para su <label>).
 * - `$acrwd['data']['input_label']` string  label VISIBLE del campo.
 * - `$acrwd['data']['max']`         int     tope de este carrito.
 * - `$acrwd['data']['value']`       int     valor sembrado (lo aplicado recortado, o el tope).
 * - `$acrwd['data']['apply']`       string  texto del botón principal.
 * - `$acrwd['data']['remove']`      string  texto de «Quitar», o '' si no hay nada aplicado.
 * - `$acrwd['data']['button_class']` string clases del botón (las del tema: `button`, `wp-element-button`).
 *
 * @package Australcode\Rewards
 * @version 1.4.0
 *
 * @var array{classes:string,data:array<string,mixed>} $acrwd
 */

defined( 'ABSPATH' ) || exit;

$acrwd_d   = $acrwd['data'];
$acrwd_tag = in_array( $acrwd_d['heading_tag'], array( 'h2', 'h3', 'h4' ), true ) ? $acrwd_d['heading_tag'] : 'h2';
?>
<div class="<?php echo esc_attr( $acrwd['classes'] ); ?>">
	<<?php echo esc_html( $acrwd_tag ); ?> class="acfk-card__title"><?php echo esc_html( $acrwd_d['heading'] ); ?></<?php echo esc_html( $acrwd_tag ); ?>>
	<p><?php echo wp_kses_post( $acrwd_d['message'] ); ?></p>
	<form method="post" class="acfk-row acrwd-redeem-form">
		<?php wp_nonce_field( 'acrwd_apply_redemption' ); ?>
		<input type="hidden" name="acrwd_action" value="apply_redemption" />
		<label class="acrwd-field-label" for="<?php echo esc_attr( $acrwd_d['input_id'] ); ?>"><?php echo esc_html( $acrwd_d['input_label'] ); ?></label>
		<input type="number" id="<?php echo esc_attr( $acrwd_d['input_id'] ); ?>" name="acrwd_points" min="0" max="<?php echo esc_attr( (string) $acrwd_d['max'] ); ?>" step="1" value="<?php echo esc_attr( (string) $acrwd_d['value'] ); ?>" />
		<button type="submit" class="<?php echo esc_attr( $acrwd_d['button_class'] ); ?>"><?php echo esc_html( $acrwd_d['apply'] ); ?></button>
		<?php if ( '' !== $acrwd_d['remove'] ) : ?>
			<button type="submit" name="acrwd_points" value="0" formnovalidate class="acrwd-remove"><?php echo esc_html( $acrwd_d['remove'] ); ?></button>
		<?php endif; ?>
	</form>
</div>
<?php

<?php
/**
 * El historial de puntos: `[acrwd_history]`, el bloque `acrwd/history` y la pestaña Mi cuenta →
 * Rewards (con título y paginación).
 *
 * Override: copia este archivo a `tu-tema/acrwd/history.php`.
 *
 * - `$acrwd['classes']`            string  clases de la raíz.
 * - `$acrwd['data']['title']`      string  título de la sección ('' en el shortcode).
 * - `$acrwd['data']['headers']`    array{date:string,activity:string,points:string}
 * - `$acrwd['data']['rows']`       list<array{date:string,activity:string,delta:string}> — `activity`
 *                                  es el motivo traducido (LedgerReason::label()), en texto plano.
 * - `$acrwd['data']['empty']`      array{title:string,text:string,cta_url:string,cta:string}|null
 * - `$acrwd['data']['pagination']` array{label:string,status:string,prev:array{url:string,text:string,arrow:string}|null,next:array{url:string,text:string,arrow:string}|null}|null
 *
 * @package Australcode\Rewards
 * @version 1.4.0
 *
 * @var array{classes:string,data:array<string,mixed>} $acrwd
 */

defined( 'ABSPATH' ) || exit;

$acrwd_d    = $acrwd['data'];
$acrwd_wrap = '' !== $acrwd_d['title'] || null !== $acrwd_d['pagination'];
// Sin título ni paginación (el shortcode y el bloque) la raíz ES la tabla o el estado vacío: ahí van
// `acfk acrwd-scope` y las clases del comerciante (`class`/`className`), como en 1.3.x.
$acrwd_root  = $acrwd_wrap ? '' : $acrwd['classes'] . ' ';
$acrwd_table = $acrwd_root . 'acfk-table acfk-table--cards acrwd-history';
$acrwd_empty = $acrwd_root . 'acfk-card acfk-empty acfk-stack acrwd-history-empty';
?>
<?php if ( $acrwd_wrap ) : ?>
<div class="<?php echo esc_attr( $acrwd['classes'] ); ?>">
	<?php if ( '' !== $acrwd_d['title'] ) : ?>
	<h2 class="acfk-card__title acrwd-section-title"><?php echo esc_html( $acrwd_d['title'] ); ?></h2>
	<?php endif; ?>
<?php endif; ?>
<?php if ( null !== $acrwd_d['empty'] ) : ?>
	<div class="<?php echo esc_attr( $acrwd_empty ); ?>">
		<p class="acfk-card__title"><?php echo esc_html( $acrwd_d['empty']['title'] ); ?></p>
		<p><?php echo esc_html( $acrwd_d['empty']['text'] ); ?></p>
		<?php if ( '' !== $acrwd_d['empty']['cta_url'] ) : ?>
			<p><a class="acfk-btn acfk-btn--solid" href="<?php echo esc_url( $acrwd_d['empty']['cta_url'] ); ?>"><?php echo esc_html( $acrwd_d['empty']['cta'] ); ?></a></p>
		<?php endif; ?>
	</div>
<?php else : ?>
	<table class="<?php echo esc_attr( $acrwd_table ); ?>">
		<thead><tr><th><?php echo esc_html( $acrwd_d['headers']['date'] ); ?></th><th><?php echo esc_html( $acrwd_d['headers']['activity'] ); ?></th><th class="acrwd-delta"><?php echo esc_html( $acrwd_d['headers']['points'] ); ?></th></tr></thead>
		<tbody>
		<?php foreach ( $acrwd_d['rows'] as $acrwd_row ) : ?>
			<tr><td class="acrwd-history-date" data-label="<?php echo esc_attr( $acrwd_d['headers']['date'] ); ?>"><?php echo esc_html( $acrwd_row['date'] ); ?></td><td class="acrwd-history-activity" data-label="<?php echo esc_attr( $acrwd_d['headers']['activity'] ); ?>"><?php echo esc_html( $acrwd_row['activity'] ); ?></td><td class="acrwd-delta" data-label="<?php echo esc_attr( $acrwd_d['headers']['points'] ); ?>"><?php echo esc_html( $acrwd_row['delta'] ); ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php if ( null !== $acrwd_d['pagination'] ) : ?>
		<nav class="acfk-row acrwd-history-nav" aria-label="<?php echo esc_attr( $acrwd_d['pagination']['label'] ); ?>">
			<span class="acrwd-history-pages"><?php echo esc_html( $acrwd_d['pagination']['status'] ); ?></span>
			<span class="acrwd-history-links">
			<?php
			foreach ( array( 'prev', 'next' ) as $acrwd_dir ) :
				$acrwd_link = $acrwd_d['pagination'][ $acrwd_dir ];
				if ( null === $acrwd_link ) {
					continue;
				}
				$acrwd_arrow = '<span aria-hidden="true">' . esc_html( $acrwd_link['arrow'] ) . '</span>';
				$acrwd_text  = esc_html( $acrwd_link['text'] );
				?>
				<a class="button acrwd-history-link" href="<?php echo esc_url( $acrwd_link['url'] ); ?>"><?php echo 'prev' === $acrwd_dir ? $acrwd_arrow . ' ' . $acrwd_text : $acrwd_text . ' ' . $acrwd_arrow; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- las dos piezas se escaparon arriba. ?></a>
			<?php endforeach; ?>
			</span>
		</nav>
	<?php endif; ?>
<?php endif; ?>
<?php if ( $acrwd_wrap ) : ?>
</div>
<?php endif; ?>
<?php

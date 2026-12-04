<?php
/**
 * Sets publicados de la sección actual.
 *
 * @package Aralia
 */

use Aralia\Catalog\Taxonomies;
use Aralia\Sets\Pricing;
use Aralia\Sets\SetPostType;
use Aralia\Tone\ToneRules;

defined( 'ABSPATH' ) || exit;

$aralia_section = get_queried_object();
if ( ! $aralia_section instanceof WP_Term || 'aralia_seccion' !== $aralia_section->taxonomy ) {
	return;
}
$aralia_sets = get_posts(
	array(
		'post_type'      => SetPostType::TYPE,
		'post_status'    => 'publish',
		'has_password'   => false,
		'posts_per_page' => -1,
		'orderby'        => 'title',
		'order'          => 'ASC',
		'tax_query'      => array(
			array(
				'taxonomy' => 'aralia_seccion',
				'field'    => 'term_id',
				'terms'    => $aralia_section->term_id,
			),
		), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
	)
);
if ( ! $aralia_sets ) {
	echo '<p>Aún no hay sets disponibles en esta sección.</p>';
}
$aralia_tones = get_terms(
	array(
		'taxonomy'   => 'pa_tono',
		'hide_empty' => false,
	)
);
foreach ( $aralia_sets as $aralia_set ) {
	$aralia_definition = get_post_meta( $aralia_set->ID, SetPostType::META, true );
	if ( ! is_array( $aralia_definition ) ) {
		continue;
	}
	$aralia_fixed = 'fixed' === ( $aralia_definition['kind'] ?? '' );
	$aralia_state = Pricing::availability( $aralia_definition );
	$aralia_quote = Pricing::catalog_quote( $aralia_definition );
	?>
	<article class="ara-set-card" id="set-<?php echo esc_attr( (string) $aralia_set->ID ); ?>">
		<h2><?php echo esc_html( $aralia_set->post_title ); ?></h2>
		<?php echo get_the_post_thumbnail( $aralia_set, 'medium' ); ?>
		<?php
		if ( ! empty( $aralia_definition['for_whom'] ) ) :
			?>
			<p><?php echo esc_html( $aralia_definition['for_whom'] ); ?></p><?php endif; ?>
		<p>
		<?php
		echo esc_html(
			array(
				'soldout'               => 'Agotado',
				'available_with_change' => 'Disponible con cambio',
				'available'             => 'Disponible',
			)[ $aralia_state ]
		);
		?>
			</p>
		<?php if ( $aralia_quote ) : ?>
			<p data-default-quote>
			<?php
			if ( $aralia_quote['show_value'] ) :
				?>
				Piezas por separado <?php echo wp_kses_post( wc_price( $aralia_quote['subtotal'] ) ); ?> · <?php endif; ?>Tu set <?php echo wp_kses_post( wc_price( $aralia_quote['total'] ) ); ?></p>
		<?php endif; ?>
		<?php
		$aralia_source    = 'set';
		$aralia_source_id = $aralia_set->ID;
		require __DIR__ . '/group-form.php';
		?>
		<?php
		if ( function_exists( 'aralia_theme_stock_alert_for_piece' ) ) {
			$aralia_ids = $aralia_fixed ? array( $aralia_definition['fixed_product_id'] ?? 0 ) : array_column( $aralia_definition['steps'] ?? array(), 'default_product_id' );
			foreach ( array_unique( $aralia_ids ) as $aralia_id ) {
				$aralia_alert = aralia_theme_stock_alert_for_piece( (int) $aralia_id );
				if ( '' !== $aralia_alert ) {
					echo '<h3>' . esc_html( get_the_title( $aralia_id ) ) . '</h3>';
					echo $aralia_alert; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Formulario escapado por el tema.
				}
			}
		}
		?>
	</article>
	<?php
}

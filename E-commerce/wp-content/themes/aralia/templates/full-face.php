<?php
/**
 * Listado y ficha de marca Full face.
 *
 * @package Aralia
 */

defined( 'ABSPATH' ) || exit;

wp_enqueue_script( 'aralia-set-card-view-script' );
$aralia_tones = get_terms(
	array(
		'taxonomy'   => 'pa_tono',
		'hide_empty' => false,
	)
);
ob_start();
block_template_part( 'header' );
?>
<main class="wp-block-group alignwide">
	<h1><?php echo esc_html( $title ); ?></h1>
	<?php foreach ( $brands as $aralia_brand ) : ?>
		<article>
			<?php if ( '' === $slug ) : ?>
				<h2><a href="<?php echo esc_url( home_url( '/full-face/' . $aralia_brand->slug . '/' ) ); ?>">Full face con <?php echo esc_html( $aralia_brand->name ); ?></a></h2>
			<?php endif; ?>
			<?php echo wp_get_attachment_image( (int) get_term_meta( $aralia_brand->term_id, '_ara_ff_image_id', true ), 'medium' ); ?>
			<?php $aralia_look = \Aralia\FullFace\Builder::for_brand( $aralia_brand->term_id ); ?>
			<ul>
			<?php foreach ( $aralia_look['steps'] as $aralia_step => $aralia_line ) : ?>
				<?php if ( $aralia_line['product_id'] ) : ?>
					<li><?php echo esc_html( \Aralia\Catalog\Taxonomies::STEPS[ $aralia_step ][0] ); ?> · <a href="<?php echo esc_url( get_permalink( $aralia_line['product_id'] ) ); ?>"><?php echo esc_html( get_the_title( $aralia_line['product_id'] ) ); ?></a></li>
				<?php endif; ?>
			<?php endforeach; ?>
			</ul>
			<p data-default-quote>Desde <?php echo wp_kses_post( wc_price( $aralia_look['total'] ) ); ?></p>
			<?php
			$aralia_source     = 'fullface';
			$aralia_source_id  = $aralia_brand->term_id;
			$aralia_definition = array( 'steps' => $aralia_look['composition'] );
			$aralia_state      = 'available';
			$aralia_fixed      = false;
			require ARALIA_CORE_DIR . 'blocks/set-card/group-form.php';
			?>
		</article>
	<?php endforeach; ?>
</main>
<?php
block_template_part( 'footer' );
$aralia_body = ob_get_clean();
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head><meta charset="<?php bloginfo( 'charset' ); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><?php wp_head(); ?></head>
<body <?php body_class(); ?>><?php wp_body_open(); ?><div class="wp-site-blocks"><?php echo $aralia_body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Bloques de WP y plantilla escapada. ?></div><?php wp_footer(); ?></body>
</html>

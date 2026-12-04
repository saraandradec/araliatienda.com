<?php
/**
 * Selección de piezas y tono para un grupo del catálogo.
 *
 * @package Aralia
 */

use Aralia\Catalog\Taxonomies;
use Aralia\Tone\ToneRules;

defined( 'ABSPATH' ) || exit;

$aralia_source     = isset( $aralia_source ) ? (string) $aralia_source : '';
$aralia_source_id  = isset( $aralia_source_id ) ? (int) $aralia_source_id : 0;
$aralia_state      = isset( $aralia_state ) ? (string) $aralia_state : '';
$aralia_fixed      = ! empty( $aralia_fixed );
$aralia_definition = isset( $aralia_definition ) && is_array( $aralia_definition ) ? $aralia_definition : array();
$aralia_tones      = isset( $aralia_tones ) && is_array( $aralia_tones ) ? $aralia_tones : array();
?>
		<form data-source="<?php echo esc_attr( $aralia_source ); ?>" data-state="<?php echo esc_attr( $aralia_state ); ?>" data-set-id="<?php echo esc_attr( (string) $aralia_source_id ); ?>" data-cart-url="<?php echo esc_url( rest_url( 'wc/store/v1/cart' ) ); ?>" data-add-url="<?php echo esc_url( rest_url( 'wc/store/v1/cart/extensions' ) ); ?>">
		<?php if ( $aralia_fixed ) : ?>
			<ul>
			<?php foreach ( (array) get_post_meta( (int) ( $aralia_definition['fixed_product_id'] ?? 0 ), '_ara_components', true ) as $aralia_piece ) : ?>
				<?php
				if ( $aralia_piece && 'publish' === get_post_status( $aralia_piece ) && '' === get_post_field( 'post_password', $aralia_piece ) ) :
					?>
					<li><?php echo esc_html( get_the_title( $aralia_piece ) ); ?></li><?php endif; ?>
			<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<?php foreach ( $aralia_definition['steps'] ?? array() as $aralia_step ) : ?>
				<label><?php echo esc_html( Taxonomies::STEPS[ $aralia_step['step_key'] ][0] ?? $aralia_step['step_key'] ); ?>
				<select data-step="<?php echo esc_attr( $aralia_step['step_key'] ); ?>" data-default="<?php echo esc_attr( (string) $aralia_step['default_product_id'] ); ?>">
				<?php foreach ( array_merge( array( $aralia_step['default_product_id'] ), $aralia_step['alternatives'] ) as $aralia_piece ) : ?>
					<?php
					if ( 'publish' !== get_post_status( $aralia_piece ) || '' !== get_post_field( 'post_password', $aralia_piece ) || ( $aralia_piece !== $aralia_step['default_product_id'] && ! has_term( $aralia_step['step_key'], 'aralia_paso', $aralia_piece ) ) ) {
						continue;
					}
					?>
					<?php $aralia_product = wc_get_product( $aralia_piece ); ?>
					<option <?php disabled( ! $aralia_product || ! $aralia_product->is_purchasable() || 'instock' !== $aralia_product->get_stock_status() ); ?> value="<?php echo esc_attr( (string) $aralia_piece ); ?>" data-tone="<?php echo ToneRules::is_tone_dependent( $aralia_piece ) ? '1' : '0'; ?>"><?php echo esc_html( get_the_title( $aralia_piece ) ); ?></option>
				<?php endforeach; ?>
				<option value="">Quitar este paso</option>
				</select></label>
			<?php endforeach; ?>
			<label data-set-tone hidden>Tu tono <select name="tone"><option value="">Elige tu tono</option>
			<?php foreach ( $aralia_tones as $aralia_tone ) : ?>
				<option value="<?php echo esc_attr( $aralia_tone->slug ); ?>"><?php echo esc_html( $aralia_tone->name ); ?></option>
			<?php endforeach; ?>
			</select></label>
		<?php endif; ?>
		<button type="submit" disabled>Agregar todo</button>
		<p role="status"></p>
		</form>

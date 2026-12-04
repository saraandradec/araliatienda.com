<?php
/**
 * Tarjeta del catálogo.
 *
 * @package Aralia
 */

use Aralia\Catalog\CatalogListing;
use Aralia\Catalog\PriceHistory;
use Aralia\Tone\ToneRules;

defined( 'ABSPATH' ) || exit;

$aralia_card_id      = (int) ( $block->context['postId'] ?? get_the_ID() );
$aralia_card_product = function_exists( 'wc_get_product' ) ? wc_get_product( $aralia_card_id ) : null;
if ( ! $aralia_card_product instanceof WC_Product || 'product' !== get_post_type( $aralia_card_id ) || 'publish' !== $aralia_card_product->get_status() || '' !== get_post_field( 'post_password', $aralia_card_id, 'raw' ) ) {
	return;
}
do_action( 'litespeed_tag_add', 'ara_p_' . $aralia_card_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- acción de LiteSpeed Cache.

$aralia_card_url        = $aralia_card_product->get_permalink();
$aralia_card_name       = $aralia_card_product->get_name();
$aralia_card_brands     = wp_get_post_terms( $aralia_card_id, 'product_brand', array( 'fields' => 'names' ) );
$aralia_card_swatch     = (int) get_post_meta( $aralia_card_id, '_ara_swatch_id', true );
$aralia_card_date       = get_post_timestamp( $aralia_card_id );
$aralia_card_new_days   = max( 0, (int) get_option( 'aralia_new_days', 21 ) );
$aralia_card_is_new     = false !== $aralia_card_date && $aralia_card_date >= time() - $aralia_card_new_days * DAY_IN_SECONDS;
$aralia_card_price      = $aralia_card_product->get_price();
$aralia_card_price_html = '';
if ( $aralia_card_product instanceof WC_Product_Variable ) {
	$aralia_card_public_prices = array_filter(
		$aralia_card_product->get_variation_prices( true )['price'],
		static fn( int $id ): bool => '' === get_post_field( 'post_password', $id, 'raw' ),
		ARRAY_FILTER_USE_KEY
	);
	if ( $aralia_card_public_prices ) {
		$aralia_card_min        = reset( $aralia_card_public_prices );
		$aralia_card_max        = end( $aralia_card_public_prices );
		$aralia_card_price_html = $aralia_card_min === $aralia_card_max ? wc_price( $aralia_card_min ) : wc_format_price_range( $aralia_card_min, $aralia_card_max );
	}
} elseif ( '' !== $aralia_card_price ) {
	$aralia_card_regular    = $aralia_card_product->get_regular_price( 'edit' );
	$aralia_card_strike     = (float) $aralia_card_price === (float) $aralia_card_regular ? PriceHistory::strike_for( $aralia_card_product ) : null;
	$aralia_card_display    = wc_get_price_to_display( $aralia_card_product );
	$aralia_card_price_html = null === $aralia_card_strike ? wc_price( $aralia_card_display ) : wc_format_sale_price(
		(string) wc_get_price_to_display( $aralia_card_product, array( 'price' => $aralia_card_strike ) ),
		(string) $aralia_card_display
	);
}
$aralia_card_tone_options = array();
if ( $aralia_card_product instanceof WC_Product_Variable && ToneRules::is_tone_dependent( $aralia_card_id ) ) {
	foreach ( $aralia_card_product->get_children() as $aralia_card_child ) {
		$aralia_card_variation = wc_get_product( $aralia_card_child );
		if ( ! $aralia_card_variation instanceof WC_Product_Variation || 'publish' !== $aralia_card_variation->get_status() || '' !== get_post_field( 'post_password', $aralia_card_child, 'raw' ) ) {
			continue;
		}
		$aralia_card_attributes = $aralia_card_variation->get_attributes();
		$aralia_card_tone       = $aralia_card_attributes['pa_tono'] ?? '';
		$aralia_card_term       = '' !== $aralia_card_tone ? get_term_by( 'slug', $aralia_card_tone, 'pa_tono' ) : false;
		if ( $aralia_card_term instanceof WP_Term ) {
			if ( 0 === $aralia_card_swatch ) {
				$aralia_card_variant_swatch = (int) get_post_meta( $aralia_card_variation->get_id(), '_ara_swatch_id', true );
				$aralia_card_swatch         = $aralia_card_variant_swatch > 0 ? $aralia_card_variant_swatch : (int) get_term_meta( $aralia_card_term->term_id, 'swatch_id', true );
			}
			if ( $aralia_card_variation->is_purchasable() && $aralia_card_variation->is_in_stock() && ! in_array( '', $aralia_card_attributes, true ) ) {
				$aralia_card_tone_options[ $aralia_card_variation->get_id() ] = 1 === count( $aralia_card_attributes )
					? $aralia_card_term->name : wc_get_formatted_variation( $aralia_card_variation, true, false );
			}
		}
	}
}
$aralia_card_image = wp_kses_post( $aralia_card_product->get_image( 'woocommerce_thumbnail', array( 'alt' => '' ) ) );
if ( CatalogListing::should_prioritize_image() ) {
	$aralia_card_image_tag = new WP_HTML_Tag_Processor( $aralia_card_image );
	if ( $aralia_card_image_tag->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
		$aralia_card_image_tag->set_attribute( 'fetchpriority', 'high' );
		$aralia_card_image_tag->set_attribute( 'loading', 'eager' );
		$aralia_card_image = $aralia_card_image_tag->get_updated_html();
	}
}
?>
<article <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress devuelve atributos escapados. ?>>
	<div class="ara-card-media"><?php echo $aralia_card_image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML saneado y atributos fijos añadidos con el procesador de etiquetas. ?></div>
	<div class="ara-card-body">
		<?php if ( $aralia_card_swatch > 0 ) : ?>
			<?php echo wp_kses_post( wp_get_attachment_image( $aralia_card_swatch, array( 28, 28 ), false, array( 'class' => 'ara-card-swatch' ) ) ); ?>
		<?php endif; ?>
		<?php if ( is_array( $aralia_card_brands ) && $aralia_card_brands ) : ?>
			<p class="ara-card-brand"><?php echo esc_html( implode( ', ', $aralia_card_brands ) ); ?></p>
		<?php endif; ?>
		<h2 class="ara-card-title"><a href="<?php echo esc_url( $aralia_card_url ); ?>"><?php echo esc_html( $aralia_card_name ); ?></a></h2>
		<?php if ( '' !== $aralia_card_price_html ) : ?>
			<p class="ara-card-price"><?php echo wp_kses_post( $aralia_card_price_html ); ?></p>
		<?php endif; ?>
		<?php if ( $aralia_card_is_new ) : ?>
			<p class="ara-card-new"><?php esc_html_e( 'Nuevo', 'aralia' ); ?></p>
		<?php endif; ?>
		<?php if ( $aralia_card_tone_options ) : ?>
			<form class="ara-card-purchase" data-aralia-card-cart="<?php echo esc_url( rest_url( 'wc/store/v1/cart' ) ); ?>" data-aralia-card-add="<?php echo esc_url( rest_url( 'wc/store/v1/cart/add-item' ) ); ?>" data-aralia-card-error="<?php esc_attr_e( 'No pudimos agregar la pieza. Intenta de nuevo.', 'aralia' ); ?>" data-aralia-card-success="<?php esc_attr_e( 'Pieza agregada al carrito.', 'aralia' ); ?>" action="<?php echo esc_url( $aralia_card_url ); ?>">
				<label>
					<span><?php esc_html_e( 'Tono', 'aralia' ); ?></span>
					<select name="variation_id" required>
						<option value=""><?php esc_html_e( 'Selecciona tu tono', 'aralia' ); ?></option>
						<?php foreach ( $aralia_card_tone_options as $aralia_card_variation_id => $aralia_card_tone_name ) : ?>
							<option value="<?php echo esc_attr( (string) $aralia_card_variation_id ); ?>"><?php echo esc_html( $aralia_card_tone_name ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button class="wp-element-button" type="submit"><?php esc_html_e( 'Agregar', 'aralia' ); ?></button>
				<p class="ara-card-message" role="status"></p>
				<a class="ara-card-cart-link" hidden href="<?php echo esc_url( wc_get_cart_url() ); ?>"><?php esc_html_e( 'Ver carrito', 'aralia' ); ?></a>
			</form>
			<?php
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fragmento del filtro de renderizado del bloque.
			echo apply_filters( 'aralia_product_card_availability', '', $aralia_card_id );
			?>
		<?php else : ?>
			<?php
			$aralia_card_button_label       = static function ( string $label, WC_Product $product ) use ( $aralia_card_id ): string {
				if ( $aralia_card_id === $product->get_id() && $product->is_type( 'simple' ) && $product->is_purchasable() && $product->is_in_stock() ) {
					return __( 'Agregar', 'aralia' );
				}
				return $label;
			};
			$aralia_card_button_description = static function ( string $description, WC_Product $product ) use ( $aralia_card_button_label ): string {
				if ( __( 'Agregar', 'aralia' ) === $aralia_card_button_label( '', $product ) ) {
					/* translators: %s: nombre del producto. */
					return sprintf( __( 'Agregar %s al carrito', 'aralia' ), $product->get_name() );
				}
				return $description;
			};
			add_filter( 'woocommerce_product_add_to_cart_text', $aralia_card_button_label, 10, 2 );
			add_filter( 'woocommerce_product_add_to_cart_description', $aralia_card_button_description, 10, 2 );
			$aralia_card_button = new WP_Block(
				array(
					'blockName' => 'woocommerce/product-button',
					'attrs'     => array( 'isDescendentOfQueryLoop' => true ),
				),
				array( 'postId' => $aralia_card_id )
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce produce el HTML interactivo del botón.
			echo $aralia_card_button->render();
			remove_filter( 'woocommerce_product_add_to_cart_text', $aralia_card_button_label, 10 );
			remove_filter( 'woocommerce_product_add_to_cart_description', $aralia_card_button_description, 10 );
			?>
		<?php endif; ?>
	</div>
</article>

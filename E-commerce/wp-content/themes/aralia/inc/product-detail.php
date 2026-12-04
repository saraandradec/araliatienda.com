<?php
/**
 * Presentación de la ficha de producto de Aralía.
 *
 * @package Aralia
 */

defined( 'ABSPATH' ) || exit;

/**
 * Agrega swatches al selector nativo de WooCommerce.
 *
 * @param string              $html Selector original.
 * @param array<string,mixed> $args Argumentos del selector.
 */
function aralia_theme_tone_swatches( string $html, array $args ): string {
	$product = $args['product'] ?? null;
	if ( ! is_product() || ! $product instanceof WC_Product_Variable || get_queried_object_id() !== $product->get_id()
		|| 'pa_tono' !== ( $args['attribute'] ?? '' ) || ! class_exists( \Aralia\Tone\ToneRules::class )
		|| ! \Aralia\Tone\ToneRules::is_tone_dependent( $product->get_id() ) || post_password_required( $product->get_id() ) ) {
		return $html;
	}

	$images = array();
	foreach ( $product->get_visible_children() as $id ) {
		$slug = (string) get_post_meta( $id, 'attribute_pa_tono', true );
		if ( '' !== $slug && ! isset( $images[ $slug ] ) && '' === get_post_field( 'post_password', $id, 'raw' ) ) {
			$image = (int) get_post_meta( $id, '_ara_swatch_id', true );
			if ( $image > 0 ) {
				$images[ $slug ] = $image;
			}
		}
	}
	$swatches = '';
	foreach ( $args['options'] ?? array() as $slug ) {
		$term = get_term_by( 'slug', $slug, 'pa_tono' );
		if ( ! $term instanceof WP_Term ) {
			continue;
		}
		$image     = $images[ $slug ] ?? (int) get_term_meta( $term->term_id, 'swatch_id', true );
		$swatches .= '<button type="button" data-tone="' . esc_attr( $term->slug ) . '" aria-pressed="false">'
			. ( $image ? wp_get_attachment_image( $image, 'thumbnail', false, array( 'alt' => '' ) ) : '' )
			. esc_html( $term->name ) . '</button>';
	}
	return $swatches ? $html . '<div class="ara-tone-swatches" data-tone-swatches hidden>' . $swatches . '</div><p role="status" data-tone-label hidden></p>' : $html;
}
add_filter( 'woocommerce_dropdown_variation_attribute_options_html', 'aralia_theme_tone_swatches', 10, 2 );

/**
 * Devuelve el producto público de la ficha.
 *
 * @return WC_Product|null
 */
function aralia_theme_public_detail_product(): ?WC_Product {
	if ( ! function_exists( 'is_product' ) || ! is_product() ) {
		return null;
	}
	$id      = get_queried_object_id();
	$product = wc_get_product( $id );
	return $product instanceof WC_Product && 'publish' === $product->get_status() && '' === get_post_field( 'post_password', $id, 'raw' ) ? $product : null;
}

/** Información editorial del producto. */
function aralia_theme_product_details(): string {
	$product = aralia_theme_public_detail_product();
	if ( ! $product ) {
		return '';
	}
	$details = '';
	$fields  = array(
		'_ara_how_to'      => __( 'Cómo se usa', 'aralia' ),
		'_ara_ingredients' => __( 'Ingredientes', 'aralia' ),
		'_ara_invima'      => __( 'Registro INVIMA', 'aralia' ),
	);
	foreach ( $fields as $meta => $label ) {
		$value = trim( (string) $product->get_meta( $meta ) );
		if ( '' !== $value ) {
			$details .= '<section><h2>' . esc_html( $label ) . '</h2>' . wpautop( esc_html( $value ) ) . '</section>';
		}
	}
	$matches = '';
	foreach ( array_slice( $product->get_cross_sell_ids(), 0, 2 ) as $id ) {
		$match = wc_get_product( $id );
		if ( $match instanceof WC_Product && 'publish' === $match->get_status() && '' === get_post_field( 'post_password', $id, 'raw' ) && $match->is_visible() ) {
			$matches .= '<li><a href="' . esc_url( $match->get_permalink() ) . '">' . wp_kses_post( $match->get_image( 'woocommerce_thumbnail', array( 'alt' => '' ) ) ) . esc_html( $match->get_name() ) . '</a></li>';
		}
	}
	if ( $matches ) {
		$details .= '<section><h2>' . esc_html__( 'Combina con', 'aralia' ) . '</h2><ul class="ara-product-matches">' . $matches . '</ul></section>';
	}
	$packaging = get_page_by_path( 'como-llega', OBJECT, 'page' );
	if ( $packaging instanceof WP_Post && 'publish' === $packaging->post_status && '' === $packaging->post_password ) {
		$details .= '<section><h2>' . esc_html__( 'Cómo llega', 'aralia' ) . '</h2><a href="' . esc_url( (string) get_permalink( $packaging ) ) . '">' . esc_html__( 'Ver cómo llega tu pedido', 'aralia' ) . '</a></section>';
	}
	return $details ? '<div class="ara-product-details alignwide">' . $details . '</div>' : '';
}
add_shortcode( 'aralia_product_details', 'aralia_theme_product_details' );

/** Controles que completan el formulario nativo de compra. */
function aralia_theme_product_controls(): string {
	$product = aralia_theme_public_detail_product();
	if ( ! $product ) {
		return '';
	}
	wp_enqueue_script(
		'aralia-product-detail',
		get_theme_file_uri( 'assets/js/product-detail.js' ),
		array( 'jquery' ),
		(string) wp_get_theme()->get( 'Version' ),
		array(
			'strategy'  => 'defer',
			'in_footer' => true,
		)
	);

	$brand     = get_the_term_list( $product->get_id(), 'product_brand', '', ', ' );
	$output    = is_string( $brand ) ? '<p class="ara-product-brand">' . wp_kses_post( $brand ) . '</p>' : '';
	$output   .= '<button type="button" data-product-share="' . esc_url( $product->get_permalink() ) . '" hidden>' . esc_html__( 'Compartir', 'aralia' ) . '</button><span role="status" data-share-status></span>';
	$threshold = (float) get_option( 'aralia_free_shipping_threshold', 0 );
	if ( $threshold > 0 && is_finite( $threshold ) ) {
		$output .= '<div data-shipping-threshold="' . esc_attr( (string) $threshold ) . '" data-cart-url="' . esc_url( rest_url( 'wc/store/v1/cart' ) ) . '" hidden><progress max="100" value="0" aria-label="' . esc_attr__( 'Progreso hacia el envío gratis', 'aralia' ) . '"></progress><p role="status"></p></div>';
	}
	if ( $product->is_in_stock() && ( $product->is_type( 'simple' ) || $product->is_type( 'variable' ) ) && $product->is_purchasable() ) {
		$prices = $product instanceof WC_Product_Variable
			? array_filter(
				$product->get_variation_prices( true )['price'],
				static fn( int $id ): bool => '' === get_post_field( 'post_password', $id, 'raw' ),
				ARRAY_FILTER_USE_KEY
			)
			: array( wc_get_price_to_display( $product ) );
		$price  = $prices ? reset( $prices ) : '';
		if ( '' !== $price ) {
			$display = wc_price( $price );
			$maximum = end( $prices );
			if ( $price !== $maximum ) {
				$display = esc_html__( 'Desde', 'aralia' ) . ' ' . $display;
			}
			$output .= '<div class="ara-mobile-purchase" data-mobile-purchase hidden><span data-mobile-price>' . wp_kses_post( $display ) . '</span><button type="button" class="wp-element-button" data-mobile-buy>'
			. esc_html( $product->is_type( 'variable' ) ? __( 'Elegir opciones', 'aralia' ) : __( 'Agregar', 'aralia' ) ) . '</button></div>';
		}
	}
	return $output;
}
add_shortcode( 'aralia_product_controls', 'aralia_theme_product_controls' );


/**
 * Prioriza la imagen principal de la ficha y conserva la carga diferida de la galería.
 *
 * @param string $html HTML de una imagen de galería.
 * @return string
 */
function aralia_theme_gallery_primary_image( string $html ): string {
	$image = new WP_HTML_Tag_Processor( $html );
	if ( $image->next_tag(
		array(
			'tag_name'   => 'IMG',
			'class_name' => 'wp-post-image',
		)
	) ) {
		$image->set_attribute( 'fetchpriority', 'high' );
		$image->set_attribute( 'loading', 'eager' );
	}
	return $image->get_updated_html();
}
add_filter( 'woocommerce_single_product_image_thumbnail_html', 'aralia_theme_gallery_primary_image' );

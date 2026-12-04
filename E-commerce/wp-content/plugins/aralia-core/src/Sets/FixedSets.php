<?php
/**
 * Composición informativa de los sets físicamente armados.
 *
 * @package Aralia
 */

namespace Aralia\Sets;

defined( 'ABSPATH' ) || exit;

final class FixedSets {

	/** Registra el campo en la pestaña General del producto simple. */
	public static function register(): void {
		add_shortcode( 'aralia_fixed_set_value', array( self::class, 'value' ) );
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save' ) );
	}

	/** Comparación de valor en la ficha del producto armado. */
	public static function value(): string {
		$id = get_queried_object_id();
		if ( ! is_product() || ! get_post_meta( $id, '_ara_components', true ) ) {
			return '';
		}
		$quote = Pricing::catalog_quote(
			array(
				'kind'             => 'fixed',
				'fixed_product_id' => $id,
			)
		);
		if ( ! $quote || ! $quote['show_value'] ) {
			return '';
		}
		return '<p>Piezas por separado ' . wp_kses_post( wc_price( $quote['subtotal'] ) ) . ' · Tu set ' . wp_kses_post( wc_price( $quote['total'] ) ) . '</p>';
	}

	/** Muestra la composición guardada con el producto que se vende. */
	public static function field(): void {
		global $post;
		$ids = get_post_meta( $post->ID, '_ara_components', true );
		woocommerce_wp_text_input(
			array(
				'id'            => 'aralia_fixed_components',
				'label'         => 'Piezas del set fijo',
				'description'   => 'Para Cejas y Labios. Escribe los IDs separados por comas, con una marca distinta por pieza.',
				'value'         => is_array( $ids ) ? implode( ', ', $ids ) : '',
				'wrapper_class' => 'show_if_simple',
			)
		);
	}

	/**
	 * WooCommerce comprueba el nonce y los permisos antes de procesar el producto.
	 *
	 * @param \WC_Product $product Producto del editor.
	 */
	public static function save( \WC_Product $product ): void {
		if ( ! $product instanceof \WC_Product_Simple || ! isset( $_POST['aralia_fixed_components'] ) || ! is_string( $_POST['aralia_fixed_components'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}
		$raw = trim( sanitize_text_field( wp_unslash( $_POST['aralia_fixed_components'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $raw ) {
			$product->delete_meta_data( '_ara_components' );
			return;
		}
		$ids = array_map( 'trim', explode( ',', $raw ) );
		if ( ! self::valid( $ids, $product->get_id() ) ) {
			\WC_Admin_Meta_Boxes::add_error( 'No se guardó la composición. Cada ID debe corresponder a otra pieza del catálogo con una sola marca, distinta de las demás.' );
			return;
		}
		$product->update_meta_data( '_ara_components', array_map( 'intval', $ids ) );
	}

	/**
	 * Comprueba que las piezas existen y tienen exactamente una marca distinta.
	 *
	 * @param array<int,mixed> $ids Piezas.
	 * @param int              $set_id Producto armado.
	 */
	public static function valid( array $ids, int $set_id ): bool {
		$seen = array();
		foreach ( $ids as $id ) {
			if ( ! is_scalar( $id ) || ! ctype_digit( (string) $id ) || (int) $id === $set_id || 'product' !== get_post_type( (int) $id ) ) {
				return false;
			}
			$brands = wp_get_object_terms( (int) $id, 'product_brand', array( 'fields' => 'ids' ) );
			if ( is_wp_error( $brands ) || 1 !== count( $brands ) || isset( $seen[ $brands[0] ] ) ) {
				return false;
			}
			$seen[ $brands[0] ] = true;
		}
		return ! empty( $ids );
	}
}

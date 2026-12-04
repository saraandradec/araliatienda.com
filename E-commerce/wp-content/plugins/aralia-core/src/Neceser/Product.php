<?php
/**
 * Producto simple y opciones de fabricación del Neceser Aralía.
 *
 * @package Aralia
 */

namespace Aralia\Neceser;

defined( 'ABSPATH' ) || exit;

final class Product {

	/** Opciones del neceser en la pestaña General del editor de WooCommerce. */
	public static function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save' ) );
	}

	/** Reutiliza el producto existente, incluso si sigue en borrador. */
	public static function ensure_draft(): int {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'meta_key'       => '_ara_kind', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Solo en el setup.
				'meta_value'     => 'neceser', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		if ( $ids ) {
			return (int) $ids[0];
		}
		$product = new \WC_Product_Simple();
		$product->set_name( 'Neceser Aralía' );
		$product->set_status( 'draft' );
		$product->set_stock_status( 'outofstock' );
		$product->update_meta_data( '_ara_kind', 'neceser' );
		$product->update_meta_data( '_ara_neceser_sizes', array( 'unico' ) );
		return $product->save();
	}

	/** Muestra los campos solo al editar el producto personalizable. */
	public static function fields(): void {
		global $post;
		if ( ! $post || 'neceser' !== get_post_meta( $post->ID, '_ara_kind', true ) ) {
			return;
		}
		foreach ( array(
			'colors' => 'Colores del vinilo',
			'sizes'  => 'Tamaños del neceser',
		) as $key => $label ) {
			$meta   = '_ara_neceser_' . $key;
			$values = get_post_meta( $post->ID, $meta, true );
			woocommerce_wp_text_input(
				array(
					'id'          => $meta,
					'label'       => $label,
					'value'       => is_array( $values ) ? implode( ', ', $values ) : '',
					'description' => 'Separa las opciones disponibles con comas.',
				)
			);
		}
	}

	/**
	 * Guarda las opciones desde el editor autenticado de producto.
	 *
	 * @param \WC_Product $product Producto.
	 */
	public static function save( $product ): void {
		if ( 'neceser' !== $product->get_meta( '_ara_kind' ) ) {
			return;
		}
		foreach ( array( '_ara_neceser_colors', '_ara_neceser_sizes' ) as $key ) {
			if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifica el formulario.
				$raw = sanitize_text_field( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$product->update_meta_data( $key, array_values( array_unique( array_filter( array_map( 'trim', explode( ',', $raw ) ), static fn( string $option ): bool => '' !== $option ) ) ) );
			}
		}
	}
}

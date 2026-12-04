<?php
/**
 * Recomendación para piezas que se agotan antes de pagar (T088).
 *
 * @package Aralia
 */

namespace Aralia\Cart;

use Aralia\Catalog\Alternatives;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;

defined( 'ABSPATH' ) || exit;

final class SideCart {

	/** Registra la información de reposición en las líneas de la Store API. */
	public static function register(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! class_exists( CartItemSchema::class ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartItemSchema::IDENTIFIER,
				'namespace'       => 'aralia_side_cart',
				'data_callback'   => array( self::class, 'line' ),
				'schema_callback' => static fn(): array => array(
					'group_id'    => array(
						'type'     => 'string',
						'readonly' => true,
					),
					'set_title'   => array(
						'type'     => 'string',
						'readonly' => true,
					),
					'unavailable' => array(
						'type'     => 'boolean',
						'readonly' => true,
					),
					'alternative' => array(
						'type'       => 'object',
						'readonly'   => true,
						'properties' => array(
							'name' => array( 'type' => 'string' ),
							'url'  => array( 'type' => 'string' ),
						),
					),
				),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Solo busca una alternativa si WooCommerce indica que falta stock.
	 *
	 * @param array<string,mixed> $item Línea de WooCommerce.
	 * @return array<string,mixed>
	 */
	public static function line( array $item ): array {
		$group = array();
		if ( ! empty( $item['_ara_group_id'] ) && ( ! empty( $item['_ara_set_id'] ) || ! empty( $item['_ara_fullface_brand'] ) ) ) {
			$group = array(
				'group_id'  => $item['_ara_group_id'],
				'set_title' => $item['_ara_set_title'] ?? \Aralia\Orders\ItemDisplay::title( (int) $item['_ara_set_id'] ),
			);
		}
		$product = $item['data'] ?? null;
		if ( ! $product instanceof \WC_Product || ( $product->is_in_stock() && $product->has_enough_stock( (int) ( $item['quantity'] ?? 1 ) ) ) ) {
			return $group + array( 'unavailable' => false );
		}
		foreach ( Alternatives::for_product( $product, 2 ) as $choice ) {
			$id    = $choice['variation_id'] > 0 ? $choice['variation_id'] : $choice['product_id'];
			$piece = wc_get_product( $id );
			if ( ! $piece instanceof \WC_Product || '' !== get_post_field( 'post_password', $id, 'raw' ) || '' !== get_post_field( 'post_password', $choice['product_id'], 'raw' ) ) {
				continue;
			}
			return $group + array(
				'unavailable' => true,
				'alternative' => array(
					'name' => $piece->get_name(),
					'url'  => $piece->get_permalink(),
				),
			);
		}
		return $group + array( 'unavailable' => true );
	}
}

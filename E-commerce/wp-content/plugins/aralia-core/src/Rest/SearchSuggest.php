<?php
/**
 * Sugerencias públicas del buscador.
 *
 * @package Aralia
 */

namespace Aralia\Rest;

use Aralia\Search\SuggestionIndex;

defined( 'ABSPATH' ) || exit;

final class SearchSuggest {

	/** Registra la ruta de sugerencias. */
	public static function register(): void {
		add_action(
			'rest_api_init',
			static function (): void {
				register_rest_route(
					'aralia/v1',
					'/search/suggest',
					array(
						'methods'             => \WP_REST_Server::READABLE,
						'callback'            => array( self::class, 'get' ),
						'permission_callback' => '__return_true',
					)
				);
			}
		);
	}

	/**
	 * Sugiere categorías y productos publicados.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get( \WP_REST_Request $request ) {
		$limited = OrderAccess::limit( 'search-suggest', OrderAccess::ip(), 30 );
		if ( null !== $limited ) {
			$limited->header( 'Cache-Control', 'no-store' );
			return $limited;
		}
		$raw = $request->get_query_params()['q'] ?? null;
		if ( ! is_string( $raw ) || ! preg_match( '/^[^\p{C}]{2,60}$/uD', trim( $raw ) ) ) {
			return new \WP_Error( 'aralia_search_query', 'Escribe entre 2 y 60 caracteres.', array( 'status' => 400 ) );
		}

		$query      = SuggestionIndex::normalize( $raw );
		$index      = SuggestionIndex::entries();
		$categories = array();
		$products   = array();
		foreach ( array_slice( SuggestionIndex::rank( $index['categories'], $query ), 0, 3 ) as $id ) {
			$term = get_term( $id, 'product_cat' );
			if ( $term instanceof \WP_Term ) {
				$url = get_term_link( $term );
				if ( is_string( $url ) ) {
					$categories[] = array(
						'name' => $term->name,
						'url'  => $url,
					);
				}
			}
		}
		foreach ( SuggestionIndex::rank( $index['products'], $query ) as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
				continue;
			}
			$product = wc_get_product( $id );
			if ( ! $product instanceof \WC_Product || ! in_array( $product->get_catalog_visibility(), array( 'visible', 'search' ), true ) ) {
				continue;
			}
			$brands     = wp_get_post_terms( $id, 'product_brand', array( 'fields' => 'names' ) );
			$image      = wp_get_attachment_image_url( (int) $product->get_image_id(), 'woocommerce_thumbnail' );
			$products[] = array(
				'id'    => $id,
				'name'  => $product->get_name(),
				'brand' => is_wp_error( $brands ) ? '' : ( $brands[0] ?? '' ),
				'price' => $product->get_price(),
				'image' => is_string( $image ) ? $image : '',
				'url'   => $product->get_permalink(),
			);
			if ( count( $products ) >= 6 ) {
				break;
			}
		}

		do_action( 'litespeed_tag_add', 'ara_shop' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- API de LiteSpeed.
		$response = new \WP_REST_Response(
			array(
				'categories' => $categories,
				'products'   => $products,
			)
		);
		$response->header( 'Cache-Control', 'public, max-age=0, s-maxage=60' );
		return $response;
	}
}

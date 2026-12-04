<?php
/**
 * Disponibilidad pública del catálogo (T082).
 *
 * @package Aralia
 */

namespace Aralia\Rest;

defined( 'ABSPATH' ) || exit;

final class Availability {

	public const LOW_STOCK    = 3;
	private const MAX_PER_MIN = 120;

	/**
	 * Registra la ruta REST del catálogo.
	 */
	public static function register(): void {
		add_action(
			'rest_api_init',
			static function (): void {
				register_rest_route(
					'aralia/v1',
					'/availability',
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
	 * Devuelve los indicadores de inventario para IDs de catálogo públicos.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get( \WP_REST_Request $request ) {
		$limited = OrderAccess::limit( 'availability', OrderAccess::ip(), self::MAX_PER_MIN );
		if ( null !== $limited ) {
			$limited->header( 'Cache-Control', 'no-store' );
			return $limited;
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			return new \WP_Error( 'aralia_availability_unavailable', 'La disponibilidad no se puede consultar en este momento.', array( 'status' => 503 ) );
		}
		$raw = $request->get_query_params()['ids'] ?? null;
		if ( ! is_string( $raw ) || ! preg_match( '/^[1-9][0-9]{0,17}(?:,[1-9][0-9]{0,17}){0,47}$/D', $raw ) ) {
			return new \WP_Error( 'aralia_availability_ids', 'Envía entre 1 y 48 IDs separados por comas.', array( 'status' => 400 ) );
		}

		$ids       = array_unique( explode( ',', $raw ) );
		$items     = array();
		$tags      = array();
		$threshold = max( 1, min( self::LOW_STOCK, (int) get_option( 'aralia_low_stock_label', self::LOW_STOCK ) ) );
		foreach ( $ids as $id ) {
			if ( ! self::public_product( (int) $id ) ) {
				continue;
			}
			$product = wc_get_product( (int) $id );
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$parent = $product->get_parent_id();
			if ( $parent > 0 && ! self::public_product( $parent ) ) {
				continue;
			}
			$quantity     = $product->get_stock_quantity();
			$in_stock     = $product->is_in_stock();
			$items[ $id ] = array(
				'in_stock' => $in_stock,
				'low'      => $in_stock && $product->managing_stock() && null !== $quantity && $quantity > 0 && $quantity <= $threshold,
			);
			$tags[]       = 'ara_p_' . ( $parent > 0 ? $parent : $id );
		}

		$response = new \WP_REST_Response( (object) $items );
		if ( count( $items ) !== count( $ids ) ) {
			$response->header( 'Cache-Control', 'no-store' );
			return $response;
		}
		foreach ( array_unique( $tags ) as $tag ) {
			do_action( 'litespeed_tag_add', $tag ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- acción de LiteSpeed Cache.
		}
		$response->header( 'Cache-Control', 'public, max-age=0, s-maxage=60' );
		return $response;
	}

	/**
	 * Comprueba si la entrada es un producto o variación publicada sin contraseña.
	 *
	 * @param int $id ID de la entrada.
	 * @return bool
	 */
	private static function public_product( int $id ): bool {
		$post = get_post( $id );
		return $post instanceof \WP_Post && 'publish' === $post->post_status && '' === $post->post_password
			&& in_array( $post->post_type, array( 'product', 'product_variation' ), true );
	}
}

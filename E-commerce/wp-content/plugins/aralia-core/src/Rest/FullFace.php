<?php
/**
 * Lectura pública de los looks Full face.
 *
 * @package Aralia
 */

namespace Aralia\Rest;

use Aralia\FullFace\Builder;
use Aralia\FullFace\Routes;

defined( 'ABSPATH' ) || exit;

final class FullFace {

	/** Registra la colección y el detalle por marca. */
	public static function register(): void {
		foreach ( array( '/fullface', '/fullface/(?P<brand_slug>[^/]+)' ) as $route ) {
			register_rest_route(
				'aralia/v1',
				$route,
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'get' ),
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	/**
	 * Expone los pasos comprables con el mismo precio que la ficha.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get( $request ) {
		$limited = OrderAccess::limit( 'fullface', OrderAccess::ip(), 120 );
		if ( $limited ) {
			$limited->header( 'Cache-Control', 'no-store' );
			return $limited;
		}
		$slug  = $request->get_url_params()['brand_slug'] ?? '';
		$looks = array();
		foreach ( Routes::brands() as $brand ) {
			if ( '' !== $slug && $brand->slug !== $slug ) {
				continue;
			}
			$look  = Builder::for_brand( $brand->term_id );
			$steps = array();
			foreach ( $look['steps'] as $key => $line ) {
				if ( $line['product_id'] ) {
					$steps[] = array(
						'step'          => $key,
						'product_id'    => $line['product_id'],
						'name'          => get_the_title( $line['product_id'] ),
						'price'         => $line['price'],
						'requires_tone' => $line['variation_required'],
					);
				}
			}
			$image   = wp_get_attachment_image_url( (int) get_term_meta( $brand->term_id, '_ara_ff_image_id', true ), 'medium' );
			$looks[] = array(
				'brand' => array(
					'slug' => $brand->slug,
					'name' => $brand->name,
				),
				'url'   => home_url( '/full-face/' . $brand->slug . '/' ),
				'image' => $image ? $image : '',
				'steps' => $steps,
				'total' => $look['total'],
			);
		}
		if ( '' !== $slug && ! $looks ) {
			return new \WP_Error( 'fullface_unavailable', 'Este look no está disponible.', array( 'status' => 404 ) );
		}
		$response = new \WP_REST_Response(
			'' !== $slug ? $looks[0] : array(
				'visible' => count( $looks ) >= 2,
				'looks'   => $looks,
			)
		);
		do_action( 'litespeed_tag_add', 'ara_shop' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed.
		$response->header( 'Cache-Control', 'public, max-age=0, s-maxage=60' );
		return $response;
	}
}

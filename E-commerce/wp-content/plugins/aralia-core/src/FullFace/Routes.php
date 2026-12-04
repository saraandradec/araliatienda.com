<?php
/**
 * Páginas públicas del catálogo Full face.
 *
 * @package Aralia
 */

namespace Aralia\FullFace;

use Aralia\Cache\CacheInvalidator;

defined( 'ABSPATH' ) || exit;

final class Routes {

	/**
	 * Marcas visibles en orden editorial, con al menos el mínimo de pasos.
	 *
	 * @return array<int,\WP_Term>
	 */
	public static function brands(): array {
		$key = CacheInvalidator::transient_key( 'ff_brands' );
		$ids = get_transient( $key );
		if ( ! is_array( $ids ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => 'product_brand',
					'hide_empty' => true,
				)
			);
			$ids   = array();
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$id = $term->term_id;
				if ( metadata_exists( 'term', $id, '_ara_ff_visible' ) && ! rest_sanitize_boolean( (string) get_term_meta( $id, '_ara_ff_visible', true ) ) ) {
					continue;
				}
				if ( Builder::for_brand( $id )['eligible'] ) {
					$ids[ $id ] = (int) get_term_meta( $id, '_ara_ff_order', true );
				}
			}
			asort( $ids, SORT_NUMERIC );
			$ids = array_keys( $ids );
			set_transient( $key, $ids, HOUR_IN_SECONDS );
		}
		$brands = array();
		foreach ( $ids as $id ) {
			$term = get_term( $id, 'product_brand' );
			if ( $term instanceof \WP_Term ) {
				$brands[ $id ] = $term;
			}
		}
		return $brands;
	}

	/** Atiende las dos rutas desde la petición relativa a la instalación de WordPress. */
	public static function serve(): void {
		global $wp, $wp_query;
		if ( ! preg_match( '~^full-face(?:/([^/]+))?/?$~D', $wp->request, $match ) ) {
			return;
		}
		$brands = self::brands();
		$slug   = $match[1] ?? '';
		if ( '' !== $slug ) {
			$brands = array_filter( $brands, static fn( $term ): bool => $term->slug === $slug );
		}
		if ( ! $brands || ( '' === $slug && count( $brands ) < 2 ) ) {
			$wp_query->set_404();
			status_header( 404 );
			remove_action( 'template_redirect', 'redirect_canonical' );
			return;
		}
		$wp_query->is_404 = false;
		status_header( 200 );
		$title = '' === $slug ? 'Full face' : 'Full face con ' . reset( $brands )->name;
		add_filter( 'pre_get_document_title', static fn(): string => $title . ' · ' . get_bloginfo( 'name' ) );
		do_action( 'litespeed_tag_add', 'ara_shop' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed.
		require get_theme_file_path( 'templates/full-face.php' );
		exit;
	}
}

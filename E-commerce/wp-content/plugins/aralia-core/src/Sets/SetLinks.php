<?php
/**
 * Enlaces públicos desde la portada y el catálogo a los sets de una sección.
 *
 * @package Aralia
 */

namespace Aralia\Sets;

defined( 'ABSPATH' ) || exit;

final class SetLinks {

	/**
	 * Obtiene la primera tarjeta publicada de una sección para la portada.
	 *
	 * @param string $slug Sección editorial.
	 * @param bool   $fixed Buscar un set fijo.
	 * @return array{url:string,image:int}|null
	 */
	public static function section_card( string $slug, bool $fixed ): ?array {
		$term = get_term_by( 'slug', $slug, 'aralia_seccion' );
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		$url = get_term_link( $term );
		if ( ! is_string( $url ) ) {
			return null;
		}
		foreach ( self::published( $term->term_id ) as $id ) {
			$definition = get_post_meta( $id, SetPostType::META, true );
			$is_fixed   = 'fixed' === ( $definition['kind'] ?? '' );
			if ( ! is_array( $definition ) || $fixed !== $is_fixed ) {
				continue;
			}
			$image = (int) get_post_thumbnail_id( $id );
			if ( $fixed && ! $image && ! empty( $definition['fixed_product_id'] ) ) {
				$image = (int) get_post_thumbnail_id( $definition['fixed_product_id'] );
			}
			return array(
				'url'   => $fixed ? $url . '#set-' . $id : $url,
				'image' => $image,
			);
		}
		return null;
	}

	/**
	 * Sets publicados sin contraseña, opcionalmente de una sección.
	 *
	 * @param int $term_id Sección.
	 * @return int[]
	 */
	private static function published( int $term_id = 0 ): array {
		$args = array(
			'post_type'      => SetPostType::TYPE,
			'post_status'    => 'publish',
			'has_password'   => false,
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => array(
				'title' => 'ASC',
				'ID'    => 'ASC',
			),
		);
		if ( $term_id ) {
			$args['tax_query'] = array(
				array(
					'taxonomy' => 'aralia_seccion',
					'terms'    => $term_id,
				),
			); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		}
		return get_posts( $args );
	}

	/** Enlaces directos a los sets que incluyen el producto de esta ficha. */
	public static function product_links(): string {
		if ( ! is_product() ) {
			return '';
		}
		$product_id = get_queried_object_id();
		$links      = '';
		foreach ( self::published() as $id ) {
			$definition = get_post_meta( $id, SetPostType::META, true );
			if ( ! is_array( $definition ) ) {
				continue;
			}
			$fixed  = (int) ( $definition['fixed_product_id'] ?? 0 );
			$pieces = $fixed ? array_merge( array( $fixed ), (array) get_post_meta( $fixed, '_ara_components', true ) ) : array();
			foreach ( $definition['steps'] ?? array() as $step ) {
				$pieces   = array_merge( $pieces, $step['alternatives'] );
				$pieces[] = $step['default_product_id'];
			}
			if ( ! in_array( $product_id, array_map( 'intval', $pieces ), true ) ) {
				continue;
			}
			$terms = get_the_terms( $id, 'aralia_seccion' );
			if ( ! is_array( $terms ) || ! $terms ) {
				continue;
			}
			$url = get_term_link( reset( $terms ) );
			if ( is_string( $url ) ) {
				$links .= '<li><a href="' . esc_url( $url . '#set-' . $id ) . '">' . esc_html( get_the_title( $id ) ) . '</a></li>';
			}
		}
		return '' === $links ? '' : '<section><h2>Aparece en estos sets</h2><ul>' . $links . '</ul></section>';
	}
}

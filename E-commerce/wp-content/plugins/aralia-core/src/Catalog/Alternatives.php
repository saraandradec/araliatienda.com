<?php
/**
 * Alternativas «del mismo tipo» de una pieza agotada (T087, FR-046, FR-028, FR-057, research R-07).
 *
 * @package Aralia
 */

namespace Aralia\Catalog;

use Aralia\Tone\ToneRules;

defined( 'ABSPATH' ) || exit;

/**
 * «Del mismo tipo»: comparte la subcategoría (la categoría más específica asignada) y, si la pieza tiene color, al menos un color; con stock; ordenadas por
 * ventas (`total_sales`) y, ante un empate, por menor precio. Para resolver un pedido `ara-nostock` (`$same_or_cheaper`) el precio es igual o menor. Una pieza
 * que depende del tono se ofrece SIEMPRE como una VARIACIÓN concreta (la del mismo tono que la agotada): ofrecer el producto padre haría fallar «Agregar» con
 * `aralia_tone_required` (contrato de T079). `rank()` es la parte pura; `for_product()` lee WooCommerce.
 */
final class Alternatives {

	public const LIMIT      = 3;
	public const CANDIDATES = 60;

	/**
	 * Filtra y ordena candidatas (función pura).
	 *
	 * @param array{id:int,leaf:int[],colors:string[],price:float} $subject    La pieza agotada.
	 * @param array<int,array<string,mixed>>                      $candidates Cada una: `id`, `leaf`, `colors`, `in_stock`, `sales`, `price` (y lo que quiera conservar).
	 * @param int                                                 $limit      Máximo de alternativas.
	 * @param bool                                                $same_or_cheaper Solo con precio igual o menor (resolver un `ara-nostock`).
	 * @return array<int,array<string,mixed>>
	 */
	public static function rank( array $subject, array $candidates, int $limit = self::LIMIT, bool $same_or_cheaper = false ): array {
		$leaf   = array_map( 'intval', (array) ( $subject['leaf'] ?? array() ) );
		$colors = array_map( 'strval', (array) ( $subject['colors'] ?? array() ) );
		if ( array() === $leaf ) {
			return array(); // Sin categoría no se puede decir qué es «del mismo tipo».
		}
		$kept = array();
		foreach ( $candidates as $candidate ) {
			if ( ! is_array( $candidate ) || (int) ( $candidate['id'] ?? 0 ) === (int) ( $subject['id'] ?? -1 ) || empty( $candidate['in_stock'] ) ) {
				continue;
			}
			if ( array() === array_intersect( $leaf, array_map( 'intval', (array) ( $candidate['leaf'] ?? array() ) ) ) ) {
				continue;
			}
			if ( array() !== $colors && array() === array_intersect( $colors, array_map( 'strval', (array) ( $candidate['colors'] ?? array() ) ) ) ) {
				continue;
			}
			if ( $same_or_cheaper && (float) ( $candidate['price'] ?? 0 ) > (float) ( $subject['price'] ?? 0 ) + 0.5 ) {
				continue;
			}
			$kept[] = $candidate;
		}
		usort(
			$kept,
			static function ( array $a, array $b ): int {
				$by_sales = (int) ( $b['sales'] ?? 0 ) <=> (int) ( $a['sales'] ?? 0 );
				if ( 0 !== $by_sales ) {
					return $by_sales;
				}
				$by_price = (float) ( $a['price'] ?? 0 ) <=> (float) ( $b['price'] ?? 0 );
				return 0 !== $by_price ? $by_price : (int) ( $a['id'] ?? 0 ) <=> (int) ( $b['id'] ?? 0 );
			}
		);
		return array_slice( $kept, 0, max( 0, $limit ) );
	}

	/**
	 * Alternativas de una pieza (producto o variación) para ofrecer en el carrito o en un pedido `ara-nostock`.
	 *
	 * @param \WC_Product $subject         Pieza agotada (puede ser una variación: de ella se toma el tono).
	 * @param int         $limit           Máximo de alternativas.
	 * @param bool        $same_or_cheaper Precio igual o menor.
	 * @return array<int,array{product_id:int,variation_id:int}> `variation_id` > 0 cuando la pieza depende del tono (hay que ofrecer esa variación).
	 */
	public static function for_product( \WC_Product $subject, int $limit = self::LIMIT, bool $same_or_cheaper = false ): array {
		$parent_id = $subject->is_type( 'variation' ) ? $subject->get_parent_id() : $subject->get_id();
		$parent    = $subject->is_type( 'variation' ) ? wc_get_product( $parent_id ) : $subject;
		if ( ! $parent instanceof \WC_Product ) {
			return array();
		}
		$tone  = $subject->is_type( 'variation' ) ? (string) get_post_meta( $subject->get_id(), 'attribute_pa_tono', true ) : '';
		$leaf  = self::leaf_categories( $parent );
		$slugs = array();
		foreach ( $leaf as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );
			if ( $term instanceof \WP_Term ) {
				$slugs[] = $term->slug;
			}
		}
		if ( array() === $slugs ) {
			return array();
		}
		$candidates = array();
		foreach ( wc_get_products(
			array(
				'status'       => 'publish',
				'limit'        => self::CANDIDATES,
				'category'     => $slugs,
				'stock_status' => 'instock',
				'orderby'      => 'popularity',
				'order'        => 'DESC',
				'exclude'      => array( $parent_id ),
				'return'       => 'objects',
			)
		) as $product ) {
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$pick = self::pick( $product, $tone );
			if ( null === $pick ) {
				continue; // Depende del tono y no hay una variación con stock del mismo tono: no se puede ofrecer.
			}
			$candidates[] = array(
				'id'           => $product->get_id(),
				'variation_id' => $pick['variation_id'],
				'leaf'         => self::leaf_categories( $product ),
				'colors'       => self::colors( $product->get_id() ),
				'in_stock'     => true,
				'sales'        => (int) $product->get_total_sales(),
				'price'        => $pick['price'],
			);
		}
		$ranked = self::rank(
			array(
				'id'     => $parent_id,
				'leaf'   => $leaf,
				'colors' => self::colors( $parent_id ),
				'price'  => (float) $subject->get_price( 'edit' ),
			),
			$candidates,
			$limit,
			$same_or_cheaper
		);
		return array_map(
			static fn( array $c ): array => array(
				'product_id'   => (int) $c['id'],
				'variation_id' => (int) $c['variation_id'],
			),
			$ranked
		);
	}

	/**
	 * Qué se ofrecería de la candidata: ella misma (si no depende del tono) o su variación con stock del mismo tono.
	 *
	 * @param \WC_Product $product Candidata.
	 * @param string      $tone    Slug del tono de la pieza agotada ('' si no tenía).
	 * @return array{variation_id:int,price:float}|null Null si no se puede ofrecer.
	 */
	private static function pick( \WC_Product $product, string $tone ): ?array {
		if ( ! ToneRules::is_tone_dependent( $product->get_id() ) ) {
			return $product->is_in_stock() ? array(
				'variation_id' => 0,
				'price'        => (float) $product->get_price( 'edit' ),
			) : null;
		}
		if ( '' === $tone || ! $product->is_type( 'variable' ) ) {
			return null;
		}
		foreach ( $product->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( $variation instanceof \WC_Product_Variation && $variation->is_in_stock() && ToneRules::variation_has_tone( $child_id ) && (string) get_post_meta( $child_id, 'attribute_pa_tono', true ) === $tone ) {
				return array(
					'variation_id' => $child_id,
					'price'        => (float) $variation->get_price( 'edit' ),
				);
			}
		}
		return null;
	}

	/**
	 * Subcategorías de un producto: las categorías asignadas que no son ancestro de otra asignada (la más específica de cada rama).
	 *
	 * @param \WC_Product $product Producto.
	 * @return int[]
	 */
	private static function leaf_categories( \WC_Product $product ): array {
		$default   = (int) get_option( 'default_product_cat', 0 );
		$assigned  = array_values(
			array_filter(
				array_map( 'intval', $product->get_category_ids() ),
				static fn( int $id ): bool => $id > 0 && $id !== $default
			)
		);
		$ancestors = array();
		foreach ( $assigned as $id ) {
			$ancestors = array_merge( $ancestors, array_map( 'intval', get_ancestors( $id, 'product_cat', 'taxonomy' ) ) );
		}
		return array_values( array_diff( $assigned, $ancestors ) );
	}

	/**
	 * Colores (`pa_color`) de un producto.
	 *
	 * @param int $product_id Producto.
	 * @return string[]
	 */
	private static function colors( int $product_id ): array {
		$terms = taxonomy_exists( 'pa_color' ) ? wp_get_post_terms( $product_id, 'pa_color', array( 'fields' => 'slugs' ) ) : array();
		return is_wp_error( $terms ) ? array() : array_map( 'strval', $terms );
	}
}

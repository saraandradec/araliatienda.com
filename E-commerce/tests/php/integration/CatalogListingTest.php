<?php
/**
 * Orden recomendado sobre el conjunto completo antes de paginar.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Tests\Support\IsolatedTestCase;
use WP_Query;

final class CatalogListingTest extends IsolatedTestCase {

	/** @var int[] */
	private array $products = array();

	protected function tear_down() {
		foreach ( $this->products as $id ) {
			wp_delete_post( $id, true );
		}
		$this->products = array();
		parent::tear_down();
	}

	public function test_rank_orders_in_stock_first_then_sales_across_pages(): void {
		$least_sold = $this->product( 1, true );
		$sold_out   = $this->product( 90, false );
		$most_sold  = $this->product( 20, true );
		$middle     = $this->product( 10, true );

		$this->assertSame( array( $most_sold, $middle ), $this->page( 1 ) );
		$this->assertSame( array( $least_sold, $sold_out ), $this->page( 2 ) );
	}

	public function test_parent_tone_without_a_public_matching_variation_has_no_affinity(): void {
		$registered = taxonomy_exists( 'pa_tono' );
		if ( ! $registered ) {
			register_taxonomy( 'pa_tono', 'product' );
		}
		$tone = wp_insert_term( 'Tono catálogo test', 'pa_tono', array( 'slug' => 'tono-catalogo-test' ) );
		$this->assertIsArray( $tone );
		try {
			$_GET['tono'] = 'tono-catalogo-test';
			$unmatched    = $this->variable( $tone['term_id'], 'other-tone' );
			$matched      = $this->variable( $tone['term_id'], 'tono-catalogo-test' );
			$this->assertSame( array( $matched, $unmatched ), $this->page( 1 ) );
		} finally {
			wp_delete_term( $tone['term_id'], 'pa_tono' );
			if ( ! $registered ) {
				unregister_taxonomy( 'pa_tono' );
			}
		}
	}

	private function page( int $page ): array {
		return ( new WP_Query(
			array(
				'post_type'           => 'product',
				'post_status'         => 'publish',
				'post__in'            => $this->products,
				'fields'              => 'ids',
				'posts_per_page'      => 2,
				'paged'               => $page,
				'aralia_catalog_rank' => true,
			)
		) )->posts;
	}

	private function product( int $sales, bool $available ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Pieza de catálogo' );
		$product->set_regular_price( '30000' );
		$product->set_total_sales( $sales );
		$product->set_stock_status( $available ? 'instock' : 'outofstock' );
		return $this->publish( $product->save() );
	}

	private function variable( int $term, string $slug ): int {
		$product = new \WC_Product_Variable();
		$product->set_name( 'Pieza variable de catálogo' );
		$id = $this->publish( $product->save() );
		wp_set_object_terms( $id, $term, 'pa_tono' );

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $id );
		$variation->set_regular_price( '30000' );
		$variation->set_attributes( array( 'pa_tono' => $slug ) );
		$this->products[] = $variation->save();
		return $id;
	}

	private function publish( int $id ): int {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $id );
		$this->products[] = $id;
		return $id;
	}
}

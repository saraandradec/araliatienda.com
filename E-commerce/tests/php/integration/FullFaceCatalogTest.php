<?php
/**
 * Catálogo Full face y purga de la selección de una marca.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Cache\CacheInvalidator;
use Aralia\FullFace\Builder;
use Aralia\Tests\Support\IsolatedTestCase;

final class FullFaceCatalogTest extends IsolatedTestCase {

	public function test_catalog_is_scoped_to_brand_and_refreshes_on_pin_or_stock_change(): void {
		$invalidator = new CacheInvalidator();
		$invalidator->register();
		$brand = wp_insert_term( wp_generate_uuid4(), 'product_brand' )['term_id'];
		$other = wp_insert_term( wp_generate_uuid4(), 'product_brand' )['term_id'];
		$ids   = array();
		foreach ( array( $brand, $brand, $other ) as $index => $term ) {
			$product = new \WC_Product_Simple();
			$product->set_name( 'Prueba Full face ' . $index );
			$product->set_regular_price( '10000' );
			$product->set_total_sales( $index + 1 );
			$id = $product->save();
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) );
			clean_post_cache( $id );
			wc_delete_product_transients( $id );
			wp_set_object_terms( $id, array( (int) $term ), 'product_brand' );
			wp_set_object_terms( $id, 'labios', 'aralia_paso' );
			$ids[] = $id;
		}
		$invalidator->flush();
		$this->assertSame( $ids[1], Builder::for_brand( $brand )['steps']['labios']['product_id'] );
		update_term_meta( $brand, '_ara_ff_pins', array( 'labios' => $ids[0] ) );
		$invalidator->flush();
		$this->assertSame( $ids[0], Builder::for_brand( $brand )['steps']['labios']['product_id'] );
		wc_update_product_stock_status( $ids[0], 'outofstock' );
		$invalidator->flush();
		$this->assertSame( $ids[1], Builder::for_brand( $brand )['steps']['labios']['product_id'] );
		$this->assertSame( $ids[2], Builder::for_brand( $other )['steps']['labios']['product_id'] );
	}
}

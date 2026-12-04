<?php
/**
 * Cotización de sets y aviso al editar el catálogo.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Sets\Pricing;
use Aralia\Sets\SetPostType;
use Aralia\Tests\Support\IsolatedTestCase;

final class SetCatalogPricingTest extends IsolatedTestCase {

	public function test_repricing_marks_related_sets_and_recalculates_their_price(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Pieza de prueba' );
		$product->set_regular_price( '15000' );
		$product->save();

		$id         = wp_insert_post(
			array(
				'post_type'  => SetPostType::TYPE,
				'post_title' => 'Set de prueba',
			)
		);
		$empty      = wp_insert_post(
			array(
				'post_type'  => SetPostType::TYPE,
				'post_title' => 'Set de prueba',
			)
		);
		$definition = array(
			'steps'            => array(
				array(
					'default_product_id' => $product->get_id(),
					'alternatives'       => array(),
				),
			),
			'price_adjustment' => -1000,
		);
		update_post_meta( $id, SetPostType::META, $definition );
		$this->assertSame( 14000, Pricing::catalog_quote( $definition )['total'] );
		$this->assertNull( Pricing::catalog_quote( array() ) );

		$product->set_regular_price( '17000' );
		$product->save();
		$this->assertSame( 16000, Pricing::catalog_quote( $definition )['total'] );
		$this->assertContains( 'Revisar precio', SetPostType::price_state( array(), get_post( $id ) ) );
		$this->assertSame( array(), SetPostType::price_state( array(), get_post( $empty ) ) );
	}

	public function test_fixed_set_keeps_its_own_price_and_checks_component_brands(): void {
		$ids = array();
		foreach ( array( '18000', '10000', '12000' ) as $price ) {
			$product = new \WC_Product_Simple();
			$product->set_name( 'Pieza ' . $price );
			$product->set_regular_price( $price );
			$ids[] = $product->save();
		}
		list( $fixed, $first, $second ) = $ids;
		wp_set_object_terms( $first, 'Marca A', 'product_brand' );
		wp_set_object_terms( $second, 'Marca B', 'product_brand' );
		$components = array( $first, $second );
		$definition = array( 'kind' => 'fixed', 'fixed_product_id' => $fixed );
		update_post_meta( $fixed, '_ara_components', $components );
		$quote = Pricing::catalog_quote( $definition );
		$this->assertSame( 18000, $quote['total'] );
		$this->assertSame( 22000, $quote['subtotal'] );
		$this->assertTrue( $quote['show_value'] );

		wp_set_object_terms( $second, 'Marca A', 'product_brand' );
		$this->assertFalse( \Aralia\Sets\FixedSets::valid( $components, $fixed ) );
		$this->assertFalse( Pricing::catalog_quote( $definition )['show_value'] );
		$this->assertFalse( \Aralia\Sets\FixedSets::valid( array( $fixed ), $fixed ) );
	}
}

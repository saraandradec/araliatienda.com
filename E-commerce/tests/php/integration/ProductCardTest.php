<?php
/**
 * Renderizado público de tarjeta de producto (T083).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Support\Clock;
use Aralia\Tests\Support\IsolatedTestCase;
use WP_Block;

final class ProductCardTest extends IsolatedTestCase {

	/** @var int[] */
	private array $products = array();

	protected function tear_down() {
		Clock::reset();
		foreach ( array_reverse( $this->products ) as $id ) {
			wp_delete_post( $id, true );
		}
		$this->products = array();
		parent::tear_down();
	}

	public function test_card_strikes_only_a_price_that_lasted_fourteen_days_and_tags_the_product(): void {
		Clock::reset();
		$product = $this->product();
		$id      = $product->get_id();
		$tags    = array();
		$record  = static function ( string $tag ) use ( &$tags ): void {
			$tags[] = $tag;
		};
		add_action( 'litespeed_tag_add', $record );
		try {
			$card = $this->render( $id );
			$this->assertStringContainsString( 'Nuevo', $card );
			$this->assertStringNotContainsString( '<del', $card );
			$this->assertContains( 'ara_p_' . $id, $tags );

			Clock::advance( 14 * DAY_IN_SECONDS );
			$product = wc_get_product( $id );
			$product->set_regular_price( '40000' );
			$product->save();
			$this->assertStringContainsString( '<del', $this->render( $id ) );
		} finally {
			remove_action( 'litespeed_tag_add', $record );
		}
	}

	public function test_card_does_not_render_a_password_protected_product(): void {
		$product = $this->product();
		wp_update_post( array( 'ID' => $product->get_id(), 'post_password' => 'fixture' ) );
		$this->assertSame( '', $this->render( $product->get_id() ) );
	}

	public function test_password_protected_variations_do_not_affect_the_public_price_range(): void {
		$product = new \WC_Product_Variable();
		$product->set_name( 'Pieza con variaciones' );
		$id = $product->save();
		$this->publish( $id );

		foreach ( array( '40000', '90000' ) as $price ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $id );
			$variation->set_regular_price( $price );
			$variation_id = $variation->save();
			$this->products[] = $variation_id;
			if ( '90000' === $price ) {
				wp_update_post( array( 'ID' => $variation_id, 'post_password' => 'fixture' ) );
			}
		}
		$card = html_entity_decode( wp_strip_all_tags( $this->render( $id ) ) );
		$this->assertStringContainsString( html_entity_decode( wp_strip_all_tags( wc_price( 40000 ) ) ), $card );
		$this->assertStringNotContainsString( html_entity_decode( wp_strip_all_tags( wc_price( 90000 ) ) ), $card );
	}

	private function render( int $id ): string {
		return trim( ( new WP_Block( array( 'blockName' => 'aralia/product-card' ), array( 'postId' => $id ) ) )->render() );
	}

	private function product(): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Pieza para tarjeta' );
		$product->set_regular_price( '50000' );
		$this->publish( $product->save() );
		return $product;
	}

	private function publish( int $id ): void {
		// La prueba usa una pieza publicada sin depender de los datos de importación.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $id );
		$this->products[] = $id;
	}
}

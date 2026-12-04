<?php
/**
 * Carrito nativo y grupos de sets.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Sets\SetPostType;
use Aralia\Tests\Support\IsolatedTestCase;

final class AddGroupSetTest extends IsolatedTestCase {

	/** @var int[] */
	private array $posts = array();

	/** @var \WC_Order[] */
	private array $orders = array();

	protected function tear_down() {
		foreach ( $this->orders as $order ) {
			$order->remove_order_items();
			$order->save();
			$order->delete( true );
		}
		$this->orders = array();
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
		}
		$this->posts = array();
		parent::tear_down();
	}

	private function request( array $data ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/extensions' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'namespace' => 'aralia',
				'data'      => $data,
			)
		);
		return rest_do_request( $request );
	}

	public function test_fixed_set_uses_catalog_price_and_invalid_swap_keeps_cart(): void {
		global $wpdb;
		WC()->cart->empty_cart();
		$product = new \WC_Product_Simple();
		$product->set_name( 'Set armado' );
		$product->set_regular_price( '15000' );
		$id            = $product->save();
		$this->posts[] = $id;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		wc_delete_product_transients( $id );
		$set           = wp_insert_post(
			array(
				'post_type'   => SetPostType::TYPE,
				'post_title'  => 'Cejas',
				'post_status' => 'publish',
			)
		);
		$this->posts[] = (int) $set;
		update_post_meta( $set, SetPostType::META, array( 'kind' => 'fixed', 'fixed_product_id' => $id ) );
		$data     = array( 'source' => 'set', 'source_id' => $set, 'price' => 1 );
		$response = $this->request( $data );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$result = json_decode( wp_json_encode( $response->get_data()['extensions'] ), true )['aralia'];
		$this->assertSame( 1, $result['lines_added'] );
		$this->assertTrue( wp_is_uuid( $result['group_id'] ) );
		$this->assertSame( 15000.0, (float) WC()->cart->get_subtotal() );
		$item_data = json_decode( wp_json_encode( $response->get_data()['items'][0]['extensions'] ), true );
		$this->assertSame( $result['group_id'], $item_data['aralia_side_cart']['group_id'] );
		$this->assertSame( 'Cejas', $item_data['aralia_side_cart']['set_title'] );
		$order          = wc_create_order();
		$this->orders[] = $order;
		$item_id = $order->add_product( $product );
		$item = $order->get_item( $item_id );
		$lines = WC()->cart->get_cart();
		do_action( 'woocommerce_checkout_create_order_line_item', $item, array_key_first( $lines ), reset( $lines ), $order );
		$item->save();
		wp_update_post( array( 'ID' => $set, 'post_title' => 'Otro nombre' ) );
		ob_start();
		do_action( 'woocommerce_order_item_meta_start', $item_id, $item, wc_get_order( $order->get_id() ), false );
		$this->assertStringContainsString( 'Set 1 · Cejas', ob_get_clean() );
		$before = WC()->cart->get_cart_hash();
		$error  = $this->request( $data + array( 'swaps' => array( 'cejas' => $id ) ) );
		$this->assertSame( 422, $error->get_status() );
		$this->assertSame( 'invalid_swap', $error->get_data()['code'] );
		$this->assertSame( $before, WC()->cart->get_cart_hash() );
		WC()->cart->empty_cart();
	}

	public function test_loose_set_rolls_back_then_applies_the_server_adjustment(): void {
		global $wpdb;
		$cart = WC()->cart;
		$cart->empty_cart();
		$steps = array();
		foreach ( array( 'ojos', 'labios' ) as $step ) {
			$product = new \WC_Product_Simple();
			$product->set_name( $step );
			$product->set_regular_price( '10000' );
			$id            = $product->save();
			$this->posts[] = $id;
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) );
			clean_post_cache( $id );
			wc_delete_product_transients( $id );
			$steps[] = array( 'step_key' => $step, 'default_product_id' => $id, 'alternatives' => array() );
		}
		$set           = wp_insert_post( array( 'post_type' => SetPostType::TYPE, 'post_title' => 'Set suelto', 'post_status' => 'publish' ) );
		$this->posts[] = (int) $set;
		update_post_meta( $set, SetPostType::META, array( 'kind' => 'loose', 'steps' => $steps, 'price_adjustment' => -2000 ) );
		$data = array( 'source' => 'set', 'source_id' => $set );
		update_post_meta( $id, '_ara_tone_dependent', true );
		$this->assertSame( 'tone_required', $this->request( $data )->get_data()['code'] );
		delete_post_meta( $id, '_ara_tone_dependent' );
		$cart->add_to_cart( $id, 3 );
		$before = $cart->get_cart_hash();
		$this->assertSame( 409, $this->request( $data )->get_status() );
		$this->assertSame( $before, $cart->get_cart_hash() );
		$cart->empty_cart();
		$this->assertSame( 200, $this->request( $data )->get_status() );
		$this->assertSame( 18000.0, (float) $cart->get_subtotal() );
		$cart->remove_cart_item( array_key_first( $cart->get_cart() ) );
		$cart->calculate_totals();
		$this->assertSame( 9000.0, (float) $cart->get_subtotal() );
		$cart->empty_cart();

		wp_set_object_terms( $id, 'ojos', 'aralia_paso' );
		$steps[0]['alternatives'] = array( $id );
		update_post_meta( $set, SetPostType::META, array( 'kind' => 'loose', 'steps' => $steps ) );
		$soldout = wc_get_product( $steps[0]['default_product_id'] );
		$soldout->set_stock_status( 'outofstock' );
		$soldout->save();
		$response = $this->request( $data );
		$this->assertSame( 200, $response->get_status() );
		$result = json_decode( wp_json_encode( $response->get_data()['extensions'] ), true )['aralia'];
		$this->assertSame( 1, $result['lines_added'] );
		$this->assertSame( $id, $result['skipped'][0]['alternative_id'] );
		$cart->empty_cart();
	}
}

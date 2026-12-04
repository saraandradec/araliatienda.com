<?php
/**
 * Contrato público de disponibilidad de catálogo.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use WP_REST_Request;
use Aralia\Tests\Support\SecurityTestCase;

final class AvailabilityTest extends SecurityTestCase {

	public function test_availability_reports_only_public_inventory_flags(): void {
		$low      = $this->product( 3 );
		$normal   = $this->product( 4 );
		$sold_out = $this->product( 0 );
		$draft    = $this->product( 2, 'draft' );

		$request = new WP_REST_Request( 'GET', '/aralia/v1/availability' );
		$request->set_query_params( array( 'ids' => implode( ',', array( $low, $normal, $sold_out ) ) ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'public, max-age=0, s-maxage=60', $response->get_headers()['Cache-Control'] );
		$this->assertSame(
			array(
				$low      => array( 'in_stock' => true, 'low' => true ),
				$normal   => array( 'in_stock' => true, 'low' => false ),
				$sold_out => array( 'in_stock' => false, 'low' => false ),
			),
			(array) $response->get_data()
		);

		$request->set_query_params( array( 'ids' => "$low,$draft" ) );
		$partial = rest_do_request( $request );
		$this->assertSame( 'no-store', $partial->get_headers()['Cache-Control'] );
		$this->assertSame( array( $low => array( 'in_stock' => true, 'low' => true ) ), (array) $partial->get_data() );
	}

	public function test_availability_limits_input_to_48_positive_ids(): void {
		$request = new WP_REST_Request( 'GET', '/aralia/v1/availability' );
		foreach ( array( '0', '1,', array( 1 ), implode( ',', range( 1, 49 ) ) ) as $ids ) {
			$request->set_query_params( array( 'ids' => $ids ) );
			$this->assertSame( 400, rest_do_request( $request )->get_status() );
		}
	}

	public function test_availability_rate_limit_returns_an_uncacheable_retry_response(): void {
		$request = new WP_REST_Request( 'GET', '/aralia/v1/availability' );
		$request->set_query_params( array( 'ids' => '999999' ) );
		for ( $attempt = 0; $attempt <= 120; ++$attempt ) {
			$response = rest_do_request( $request );
		}
		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( '60', $response->get_headers()['Retry-After'] );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
	}

	private function product( int $quantity, string $status = 'publish' ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Inventario de prueba' );
		$product->set_status( $status );
		$product->set_regular_price( '30000' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $quantity );
		$product->set_stock_status( $quantity > 0 ? 'instock' : 'outofstock' );
		$id = $product->save();

		// Los datos de prueba no pasan por la validación editorial de publicación.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $id );
		return $id;
	}
}

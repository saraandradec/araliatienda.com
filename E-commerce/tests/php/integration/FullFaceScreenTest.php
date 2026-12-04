<?php
/**
 * Edición del merchandising por marca.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Admin\FullFaceScreen;
use Aralia\Tests\Support\IsolatedTestCase;

final class FullFaceScreenTest extends IsolatedTestCase {

	public function test_featured_limit_and_invalid_pin_preserve_previous_settings(): void {
		$data = array( 'visible' => true, 'order' => 4, 'featured' => true );
		$brands = array();
		for ( $i = 0; $i < 4; ++$i ) {
			$brands[] = wp_insert_term( wp_generate_uuid4(), 'product_brand' )['term_id'];
		}
		foreach ( array_slice( $brands, 0, 3 ) as $id ) {
			$this->assertTrue( FullFaceScreen::apply( $id, $data ) );
		}
		$this->assertSame( 'featured_limit', FullFaceScreen::apply( $brands[3], $data )->get_error_code() );
		$this->assertFalse( metadata_exists( 'term', $brands[3], '_ara_ff_order' ) );
		$data['featured'] = false;
		$this->assertTrue( FullFaceScreen::apply( $brands[0], $data ) );
		$data['featured'] = true;
		$this->assertTrue( FullFaceScreen::apply( $brands[3], $data ) );
		$data['order'] = 8;
		$data['pins'] = array( 'labios' => 99999999 );
		$this->assertSame( 'invalid_pin', FullFaceScreen::apply( $brands[3], $data )->get_error_code() );
		$this->assertSame( '4', get_term_meta( $brands[3], '_ara_ff_order', true ) );
	}
}

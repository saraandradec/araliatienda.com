<?php
/**
 * Selección de looks por marca y disponibilidad de tonos.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Unit;

use Aralia\FullFace\Builder;
use PHPUnit\Framework\TestCase;

final class FullFaceBuilderTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
	}

	private function piece( int $id, int $sales = 0 ): array {
		return array( 'id' => $id, 'sales' => $sales, 'price' => 1000, 'requires_tone' => false, 'in_stock' => true, 'tones' => array() );
	}

	public function test_four_distinct_steps_and_two_eligible_brands_are_required(): void {
		$rows = array( 'ojos' => array( $this->piece( 1 ) ), 'cejas' => array( $this->piece( 2 ) ), 'labios' => array( $this->piece( 3 ) ) );
		$short = Builder::look( 1, $rows );
		$this->assertFalse( $short['eligible'] );
		$rows['pestanas'] = array( $this->piece( 4 ) );
		$first = Builder::look( 2, $rows );
		$this->assertTrue( $first['eligible'] );
		$this->assertSame( 4000, $first['total'] );
		$this->assertNull( $first['steps']['piel-polvo']['product_id'] );
		$this->assertFalse( Builder::section_visible( array( $short, $first, $first ) ) );
		$this->assertTrue( Builder::section_visible( array( $first, Builder::look( 3, $rows ) ) ) );
	}

	public function test_best_seller_pin_tie_and_unavailable_pin(): void {
		$rows = array( 'labios' => array( $this->piece( 8, 12 ), $this->piece( 3, 12 ), $this->piece( 5, 2 ) ) );
		$this->assertSame( 3, Builder::look( 1, $rows )['steps']['labios']['product_id'] );
		$this->assertSame( 5, Builder::look( 1, $rows, array( 'labios' => 5 ) )['steps']['labios']['product_id'] );
		$rows['labios'][2]['in_stock'] = false;
		$this->assertSame( 3, Builder::look( 1, $rows, array( 'labios' => 5 ) )['steps']['labios']['product_id'] );
	}

	public function test_tone_dependent_piece_needs_at_least_one_available_tone(): void {
		$piece = $this->piece( 9 );
		$piece['requires_tone'] = true;
		$this->assertNull( Builder::look( 2, array( 'cejas' => array( $piece ) ) )['steps']['cejas']['product_id'] );
		$piece['tones'] = array( 'miel' );
		$this->assertTrue( Builder::look( 2, array( 'cejas' => array( $piece ) ) )['steps']['cejas']['variation_required'] );
	}
}

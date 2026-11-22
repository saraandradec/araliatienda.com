<?php
/**
 * Alternativas «del mismo tipo»: misma subcategoría, un color en común, con stock, por ventas (T087, FR-046).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Unit;

use Aralia\Catalog\Alternatives;
use PHPUnit\Framework\TestCase;

final class AlternativesTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
	}

	private function subject( array $over = array() ): array {
		return array_merge(
			array(
				'id'     => 1,
				'leaf'   => array( 10 ),
				'colors' => array( 'rosa', 'nude' ),
				'price'  => 40000.0,
			),
			$over
		);
	}

	private function cand( int $id, array $over = array() ): array {
		return array_merge(
			array(
				'id'       => $id,
				'leaf'     => array( 10 ),
				'colors'   => array( 'rosa' ),
				'in_stock' => true,
				'sales'    => 0,
				'price'    => 40000.0,
			),
			$over
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $ranked Resultado.
	 * @return int[]
	 */
	private function ids( array $ranked ): array {
		return array_column( $ranked, 'id' );
	}

	public function test_only_pieces_of_the_same_subcategory_with_a_shared_color_and_stock_qualify(): void {
		$candidates = array(
			$this->cand( 2 ),
			$this->cand( 3, array( 'leaf' => array( 11 ) ) ),            // Otra subcategoría.
			$this->cand( 4, array( 'colors' => array( 'azul' ) ) ),      // Sin color en común.
			$this->cand( 5, array( 'in_stock' => false ) ),              // Agotada.
			$this->cand( 6, array( 'colors' => array( 'nude', 'azul' ) ) ),
			$this->cand( 1 ),                                           // Ella misma.
		);
		$this->assertSame( array( 2, 6 ), $this->ids( Alternatives::rank( $this->subject(), $candidates ) ) );
	}

	public function test_the_best_sellers_come_first_then_the_cheaper_then_the_lower_id(): void {
		$candidates = array(
			$this->cand(
				2,
				array(
					'sales' => 5,
					'price' => 30000.0,
				)
			),
			$this->cand( 3, array( 'sales' => 90 ) ),
			$this->cand(
				4,
				array(
					'sales' => 5,
					'price' => 20000.0,
				)
			),
			$this->cand(
				5,
				array(
					'sales' => 5,
					'price' => 20000.0,
				)
			),
		);
		$this->assertSame( array( 3, 4, 5, 2 ), $this->ids( Alternatives::rank( $this->subject(), $candidates, 10 ) ) );
	}

	public function test_a_nostock_resolution_only_accepts_the_same_price_or_less_and_the_limit_is_respected(): void {
		$candidates = array(
			$this->cand(
				2,
				array(
					'price' => 45000.0,
					'sales' => 99,
				)
			),
			$this->cand(
				3,
				array(
					'price' => 40000.0,
					'sales' => 10,
				)
			),
			$this->cand(
				4,
				array(
					'price' => 35000.0,
					'sales' => 5,
				)
			),
			$this->cand(
				5,
				array(
					'price' => 39000.0,
					'sales' => 1,
				)
			),
		);
		$this->assertSame( array( 3, 4 ), $this->ids( Alternatives::rank( $this->subject(), $candidates, 2, true ) ) );
		$this->assertSame( array( 2, 3, 4 ), $this->ids( Alternatives::rank( $this->subject(), $candidates ) ), 'Sin restricción de precio, el máximo por defecto es 3' );
	}

	public function test_a_piece_without_color_only_needs_the_subcategory_and_without_category_nothing_is_offered(): void {
		$colorless = $this->subject( array( 'colors' => array() ) );
		$this->assertSame( array( 2, 3 ), $this->ids( Alternatives::rank( $colorless, array( $this->cand( 2, array( 'colors' => array() ) ), $this->cand( 3, array( 'colors' => array( 'azul' ) ) ) ) ) ) );
		$this->assertSame( array(), Alternatives::rank( $this->subject( array( 'leaf' => array() ) ), array( $this->cand( 2 ) ) ), 'Sin categoría no se sabe qué es del mismo tipo' );
		$this->assertSame( array(), Alternatives::rank( $this->subject(), array() ) );
		$this->assertSame( array(), Alternatives::rank( $this->subject(), array( 'basura', $this->cand( 2 ) ), 0 ) );
	}
}

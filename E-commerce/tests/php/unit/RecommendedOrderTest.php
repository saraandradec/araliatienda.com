<?php
/**
 * Orden recomendado: afinidad de tono y look → disponible → más vendido (T077, T080, FR-005).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Unit;

use Aralia\Catalog\RecommendedOrder;
use PHPUnit\Framework\TestCase;

final class RecommendedOrderTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
	}

	/**
	 * @param int                  $id   Producto.
	 * @param array<string,mixed>  $over Cambios.
	 * @return array<string,mixed>
	 */
	private function item( int $id, array $over = array() ): array {
		return array_merge(
			array(
				'id'       => $id,
				'tone'     => false,
				'look'     => false,
				'in_stock' => true,
				'sales'    => 0,
			),
			$over
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $items Piezas.
	 * @return int[]
	 */
	private function ids( array $items ): array {
		return array_column( RecommendedOrder::sort( $items ), 'id' );
	}

	public function test_without_affinity_available_pieces_come_first_and_then_the_best_sellers(): void {
		$items = array(
			$this->item(
				1,
				array(
					'in_stock' => false,
					'sales'    => 500,
				)
			),
			$this->item( 2, array( 'sales' => 10 ) ),
			$this->item( 3, array( 'sales' => 90 ) ),
		);
		$this->assertSame( array( 3, 2, 1 ), $this->ids( $items ) );
	}

	public function test_tone_and_look_affinity_beat_availability_and_sales(): void {
		$items = array(
			$this->item( 1, array( 'sales' => 1000 ) ),
			$this->item(
				2,
				array(
					'tone'     => true,
					'in_stock' => false,
				)
			),
			$this->item(
				3,
				array(
					'look'  => true,
					'sales' => 5,
				)
			),
			$this->item(
				4,
				array(
					'tone'     => true,
					'look'     => true,
					'in_stock' => false,
				)
			),
		);
		$this->assertSame( array( 4, 2, 3, 1 ), $this->ids( $items ), 'Tono y look > solo tono > solo look > sin afinidad' );
	}

	public function test_ties_keep_the_original_order_so_the_list_does_not_jump_between_visits(): void {
		$items = array( $this->item( 7 ), $this->item( 3 ), $this->item( 9 ) );
		$this->assertSame( array( 7, 3, 9 ), $this->ids( $items ) );
	}

	public function test_an_empty_list_and_missing_fields_are_handled(): void {
		$this->assertSame( array(), RecommendedOrder::sort( array() ) );
		$this->assertSame(
			array( 2, 1 ),
			$this->ids(
				array(
					array( 'id' => 1 ),
					array(
						'id'    => 2,
						'sales' => 4,
					),
				)
			)
		);
	}

	public function test_the_tone_param_is_normalised_to_a_known_family_or_nothing(): void {
		$this->assertSame( 'rosa-fria', RecommendedOrder::tone_param( 'Rosa-Fria', array( 'rosa-fria', 'beige' ) ) );
		$this->assertNull( RecommendedOrder::tone_param( 'desconocido', array( 'rosa-fria' ) ) );
		$this->assertNull( RecommendedOrder::tone_param( '<script>', array( 'rosa-fria' ) ) );
		$this->assertNull( RecommendedOrder::tone_param( '', array( 'rosa-fria' ) ) );
		$this->assertNull( RecommendedOrder::tone_param( array( 'x' ), array( 'x' ) ) );
	}
}

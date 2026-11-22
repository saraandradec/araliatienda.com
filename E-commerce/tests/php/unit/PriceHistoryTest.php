<?php
/**
 * Precio tachado con historial de 14 días o más (T077, T081, FR-061, RN-05).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Unit;

use Aralia\Catalog\PriceHistory;
use PHPUnit\Framework\TestCase;

final class PriceHistoryTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
	}

	private const NOW = 1800000000;

	/**
	 * @param int $days_ago Días atrás.
	 * @return string
	 */
	private function ago( int $days_ago ): string {
		return gmdate( 'Y-m-d H:i:s', self::NOW - $days_ago * 86400 );
	}

	public function test_a_previous_higher_price_that_lasted_at_least_14_days_is_shown(): void {
		$history = array(
			array(
				'price' => 50000,
				'since' => $this->ago( 60 ),
			),
			array(
				'price' => 40000,
				'since' => $this->ago( 30 ),
			), // El anterior duró 30 días.
		);
		$this->assertSame( 50000.0, PriceHistory::strike_price( $history, 40000.0, self::NOW ) );
	}

	public function test_a_previous_price_that_lasted_less_than_14_days_is_not_shown(): void {
		$history = array(
			array(
				'price' => 50000,
				'since' => $this->ago( 20 ),
			),
			array(
				'price' => 40000,
				'since' => $this->ago( 10 ),
			), // El anterior duró 10 días.
		);
		$this->assertNull( PriceHistory::strike_price( $history, 40000.0, self::NOW ) );
	}

	public function test_exactly_14_days_counts_and_13_days_23_hours_does_not(): void {
		$on_the_line = array(
			array(
				'price' => 50000,
				'since' => $this->ago( 24 ),
			),
			array(
				'price' => 40000,
				'since' => $this->ago( 10 ),
			),
		);
		$this->assertSame( 50000.0, PriceHistory::strike_price( $on_the_line, 40000.0, self::NOW ) );
		$short = array(
			array(
				'price' => 50000,
				'since' => gmdate( 'Y-m-d H:i:s', self::NOW - 24 * 86400 + 3600 ),
			),
			array(
				'price' => 40000,
				'since' => gmdate( 'Y-m-d H:i:s', self::NOW - 10 * 86400 ),
			),
		);
		$this->assertNull( PriceHistory::strike_price( $short, 40000.0, self::NOW ), '13 días y 23 horas no bastan' );
	}

	public function test_a_lower_or_equal_previous_price_never_produces_a_strike(): void {
		$history = array(
			array(
				'price' => 30000,
				'since' => $this->ago( 90 ),
			),
			array(
				'price' => 40000,
				'since' => $this->ago( 40 ),
			),
		);
		$this->assertNull( PriceHistory::strike_price( $history, 40000.0, self::NOW ), 'Subió de precio: no hay tachado' );
		$this->assertNull( PriceHistory::strike_price( array(), 40000.0, self::NOW ) );
		$this->assertNull(
			PriceHistory::strike_price(
				array(
					array(
						'price' => 40000,
						'since' => $this->ago( 5 ),
					),
				),
				40000.0,
				self::NOW
			)
		);
	}

	public function test_only_the_immediately_previous_price_can_be_struck_not_an_older_one_over_a_lower_intermediate(): void {
		$history = array(
			array(
				'price' => 100000,
				'since' => $this->ago( 100 ),
			),
			array(
				'price' => 80000,
				'since' => $this->ago( 60 ),
			),  // Duró 60 días.
			array(
				'price' => 90000,
				'since' => $this->ago( 2 ),
			),   // Actual: sube a 90.000 hace 2 días.
		);
		$this->assertNull( PriceHistory::strike_price( $history, 90000, self::NOW ), 'El anterior (80.000) es más bajo: no se rescata el 100.000' );
		$short = array(
			array(
				'price' => 60000,
				'since' => $this->ago( 100 ),
			),
			array(
				'price' => 70000,
				'since' => $this->ago( 30 ),
			),  // Duró 3 días.
			array(
				'price' => 40000,
				'since' => $this->ago( 27 ),
			),
		);
		$this->assertNull( PriceHistory::strike_price( $short, 40000, self::NOW ), 'El anterior duró solo 3 días y no se salta para tachar uno más viejo' );
	}

	public function test_a_history_whose_last_entry_is_not_the_current_price_shows_nothing(): void {
		$history = array(
			array(
				'price' => 50000,
				'since' => $this->ago( 60 ),
			),
			array(
				'price' => 40000,
				'since' => $this->ago( 30 ),
			),
		);
		$this->assertNull( PriceHistory::strike_price( $history, 35000.0, self::NOW ), 'El precio cambió sin registrarse: no se inventa un tachado' );
	}

	public function test_malformed_entries_are_ignored_and_the_order_does_not_matter(): void {
		$history = array(
			array(
				'price' => 40000,
				'since' => $this->ago( 30 ),
			),
			'basura',
			array(
				'price' => 'x',
				'since' => 'nunca',
			),
			array(
				'price' => 50000,
				'since' => $this->ago( 60 ),
			),
		);
		$this->assertSame( 50000.0, PriceHistory::strike_price( $history, 40000.0, self::NOW ) );
	}

	public function test_decimal_prices_round_like_the_importer_and_never_make_two_entries_for_the_same_price(): void {
		$h = PriceHistory::record( array(), 49999.6, self::NOW - 40 * 86400 );
		$this->assertSame( 50000, $h[0]['price'] );
		$this->assertCount( 1, PriceHistory::record( $h, 50000.0, self::NOW ), '49999.6 y 50000 son el mismo precio COP' );
		$this->assertCount( 1, PriceHistory::record( $h, 49999.9, self::NOW ) );
		$this->assertSame(
			50000,
			PriceHistory::record(
				array(
					array(
						'price' => 49999.5,
						'since' => $this->ago( 3 ),
					),
				),
				50000.0,
				self::NOW
			)[0]['price']
		);
	}

	public function test_record_appends_only_real_price_changes_and_caps_the_list(): void {
		$h = PriceHistory::record( array(), 50000.0, self::NOW - 40 * 86400 );
		$this->assertCount( 1, $h );
		$same = PriceHistory::record( $h, 50000.0, self::NOW );
		$this->assertCount( 1, $same, 'Mismo precio: no se añade' );
		$changed = PriceHistory::record( $h, 40000.0, self::NOW - 10 * 86400 );
		$this->assertCount( 2, $changed );
		$this->assertSame( 40000, $changed[1]['price'] );
		$this->assertSame( 50000.0, PriceHistory::strike_price( $changed, 40000.0, self::NOW ) );
		$this->assertSame( array(), PriceHistory::record( array(), 0.0, self::NOW ), 'Un precio de cero o negativo no es un precio' );

		$big = array();
		for ( $i = 0; $i < PriceHistory::MAX + 5; $i++ ) {
			$big = PriceHistory::record( $big, 1000.0 + $i, self::NOW - ( 200 - $i ) * 86400 );
		}
		$this->assertCount( PriceHistory::MAX, $big );
		$this->assertSame( 1000 + PriceHistory::MAX + 4, $big[ PriceHistory::MAX - 1 ]['price'], 'Se conserva lo más reciente' );
	}
}

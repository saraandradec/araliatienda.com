<?php
/**
 * Casos de precio, ahorro y reparto de ajustes para un set.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Unit;

use Aralia\Sets\Pricing;
use PHPUnit\Framework\TestCase;

final class SetPricingTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
	}

	public function test_discount_remainder_goes_to_the_most_expensive_line(): void {
		$quote = Pricing::quote(
			array(
				'pencil' => 30000,
				'gel'    => 20000,
			),
			-3333
		);

		$this->assertSame( 50000, $quote['subtotal'] );
		$this->assertSame( 46667, $quote['total'] );
		$this->assertTrue( $quote['show_value'] );
		$this->assertSame( array( 'pencil' => 28000, 'gel' => 18667 ), $quote['lines'] );
		$this->assertSame( $quote['total'], array_sum( $quote['lines'] ) );
	}

	public function test_equal_and_higher_prices_do_not_show_savings(): void {
		$this->assertFalse( Pricing::quote( array( 1000, 2000 ) )['show_value'] );
		$quote = Pricing::quote( array( 1000, 2000 ), 100 );
		$this->assertFalse( $quote['show_value'] );
		$this->assertSame( array( 1033, 2067 ), $quote['lines'] );
	}

	public function test_rounding_never_reduces_a_line_below_zero(): void {
		$quote = Pricing::quote( array( 1, 1, 1 ), -2 );
		$this->assertSame( array( 0, 0, 1 ), $quote['lines'] );
		$this->assertSame( 1, $quote['total'] );
	}

	public function test_an_adjustment_that_would_make_the_set_negative_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		Pricing::quote( array( 1000, 2000 ), -3001 );
	}
}

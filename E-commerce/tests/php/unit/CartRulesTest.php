<?php
/**
 * Reglas del carrito: tope de unidades iguales y sesión de 30 días (T086).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Unit;

use Aralia\Cart\CartRules;
use PHPUnit\Framework\TestCase;

final class CartRulesTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 );
		}
	}

	public function test_three_equal_units_are_allowed_and_four_are_not(): void {
		$this->assertFalse( CartRules::exceeds_limit( 1 ) );
		$this->assertFalse( CartRules::exceeds_limit( 3 ) );
		$this->assertTrue( CartRules::exceeds_limit( 4 ) );
		$this->assertTrue( CartRules::exceeds_limit( 999 ) );
	}

	public function test_remaining_units_for_a_line_never_go_negative(): void {
		$this->assertSame( 3, CartRules::remaining( 0 ) );
		$this->assertSame( 1, CartRules::remaining( 2 ) );
		$this->assertSame( 0, CartRules::remaining( 3 ) );
		$this->assertSame( 0, CartRules::remaining( 10 ) );
		$this->assertSame( 3, CartRules::remaining( -5 ) );
	}

	public function test_the_quantity_cap_lowers_larger_limits_and_keeps_smaller_stock_limits(): void {
		$this->assertSame( 3, CartRules::quantity_max( -1 ), 'Sin límite: pasa a 3' );
		$this->assertSame( 3, CartRules::quantity_max( 50 ) );
		$this->assertSame( 3, CartRules::quantity_max( '' ) );
		$this->assertSame( 2, CartRules::quantity_max( 2 ), 'Quedan 2 en stock: no se sube a 3' );
		$this->assertSame( 0, CartRules::quantity_max( 0 ) );
	}

	public function test_the_session_lasts_30_days_and_renews_before_expiring(): void {
		$this->assertSame( 30 * 86400, CartRules::session_expiration( 172800 ) );
		$this->assertSame( 29 * 86400, CartRules::session_expiring( 169200 ) );
		$this->assertLessThan( CartRules::session_expiration( 0 ), CartRules::session_expiring( 0 ), 'WooCommerce exige que el aviso sea menor que la duración' );
	}
}

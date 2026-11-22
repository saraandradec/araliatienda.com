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

	public function test_units_are_counted_per_piece_adding_all_its_lines(): void {
		$lines  = array(
			'a' => array(
				'product_id'   => 10,
				'variation_id' => 0,
				'quantity'     => 2,
			),
			'b' => array(
				'product_id'   => 10,
				'variation_id' => 0,
				'quantity'     => 2,
			), // Otra línea de la misma pieza (otro grupo del set).
			'c' => array(
				'product_id'   => 10,
				'variation_id' => 55,
				'quantity'     => 3,
			), // Otro tono: otra pieza.
			'd' => 'basura',
		);
		$totals = CartRules::piece_quantities( $lines );
		$this->assertSame( 4, $totals['10:0'] );
		$this->assertSame( 3, $totals['10:55'] );
		$this->assertSame( array(), CartRules::piece_quantities( array() ) );
	}

	public function test_the_coupon_route_pattern_covers_both_routes_with_and_without_version_and_nothing_else(): void {
		foreach ( array( '/wc/store/v1/cart/apply-coupon', '/wc/store/cart/apply-coupon', '/wc/store/v1/cart/coupons', '/wc/store/cart/coupons/', '/wc/store/v2/cart/coupons' ) as $route ) {
			$this->assertSame( 1, preg_match( CartRules::COUPON_ROUTES, $route ), $route );
		}
		foreach ( array( '/wc/store/v1/cart', '/wc/store/v1/cart/items', '/wc/store/v1/cart/coupons/EXTRA', '/aralia/v1/order-status', '/wc/v3/coupons' ) as $route ) {
			$this->assertSame( 0, preg_match( CartRules::COUPON_ROUTES, $route ), $route );
		}
	}

	public function test_the_session_cookie_gets_samesite_lax_and_other_cookies_are_untouched(): void {
		$this->assertSame( 'Lax', CartRules::cookie_options( array( 'secure' => true ), 'wp_woocommerce_session_abc' )['samesite'] );
		$this->assertArrayNotHasKey( 'samesite', CartRules::cookie_options( array( 'secure' => true ), 'woocommerce_cart_hash' ) );
		$this->assertSame( array( 'samesite' => 'Lax' ), CartRules::cookie_options( 'no-es-arreglo', 'wp_woocommerce_session_abc' ) );
	}

	public function test_the_quantity_cap_lowers_larger_limits_and_keeps_smaller_stock_limits(): void {
		$this->assertSame( 3, CartRules::quantity_max( -1 ), 'Sin límite: pasa a 3' );
		$this->assertSame( 3, CartRules::quantity_max( 50 ) );
		$this->assertSame( 3, CartRules::quantity_max( '' ) );
		$this->assertSame( 2, CartRules::quantity_max( 2 ), 'Quedan 2 en stock: no se sube a 3' );
		$this->assertSame( 0, CartRules::quantity_max( 0 ) );
	}
}

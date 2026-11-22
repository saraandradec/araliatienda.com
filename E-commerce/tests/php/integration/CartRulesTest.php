<?php
/**
 * Reglas del carrito en WooCommerce real (T086): precio del catálogo, tope de unidades, sesión de 30 días y límite de intentos de cupón.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Cart\CartRules;
use Aralia\Security\AbuseLimits;
use Aralia\Security\RateLimiter;
use Aralia\Tests\Support\SecurityTestCase;

final class CartRulesTest extends SecurityTestCase {

	/**
	 * @var int[]
	 */
	private array $products = array();

	/**
	 * @var callable|null
	 */
	private $previous_factory = null;

	protected function set_up() {
		parent::set_up();
		$this->previous_factory = CartRules::abuse_factory();
		wc_clear_notices();
	}

	protected function tear_down() {
		CartRules::abuse_factory( $this->previous_factory );
		foreach ( $this->products as $id ) {
			wp_delete_post( $id, true );
		}
		$this->products = array();
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
		wc_clear_notices();
		global $wpdb;
		$wpdb->query( 'DELETE FROM `' . \Aralia\Database\Migrator::tables()['rate_limits'] . "` WHERE bucket LIKE 'coupon%'" ); // phpcs:ignore WordPress.DB
		parent::tear_down();
	}

	private function product( string $price = '20000', int $stock = 10 ): \WC_Product_Simple {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Pieza ' . wp_rand() );
		$p->set_regular_price( $price );
		$p->set_manage_stock( true );
		$p->set_stock_quantity( $stock );
		$p->save();
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $p->get_id() ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $p->get_id() );
		wc_delete_product_transients( $p->get_id() );
		$this->products[] = $p->get_id();
		return $p;
	}

	public function test_a_line_always_charges_the_catalog_price_whatever_the_line_data_says(): void {
		$p    = $this->product( '20000' );
		$cart = WC()->cart;
		$cart->empty_cart();
		$key = $cart->add_to_cart( $p->get_id(), 1 );
		$this->assertNotFalse( $key );
		$cart->cart_contents[ $key ]['data']->set_price( '1' ); // Un plugin, un dato de la línea o código ajeno intenta cambiar el precio.
		$cart->calculate_totals();
		$this->assertSame( 20000.0, (float) $cart->get_cart()[ $key ]['data']->get_price() );
		$this->assertSame( 20000.0, (float) $cart->get_subtotal() );
	}

	public function test_the_fourth_equal_unit_cannot_be_added_and_the_line_keeps_its_three(): void {
		$p    = $this->product();
		$cart = WC()->cart;
		$cart->empty_cart();
		$this->assertNotFalse( $cart->add_to_cart( $p->get_id(), 3 ) );
		wc_clear_notices();
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $p->get_id(), 0, 0, array() ), 'Agregar cero no rompe nada' );
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $p->get_id(), 1, 0, array() ), 'La suma con lo que ya hay pasa de 3' );
		$this->assertNotEmpty( wc_get_notices( 'error' ) );
		$this->assertSame( 3, array_values( $cart->get_cart() )[0]['quantity'] );
		$this->expectException( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException::class );
		( new \Automattic\WooCommerce\StoreApi\Utilities\CartController() )->add_to_cart(
			array(
				'id'        => $p->get_id(),
				'quantity'  => 1,
				'variation' => array(),
			)
		); // La ruta real de la Store API (carrito lateral y bloques).
	}

	public function test_a_single_add_of_four_and_a_quantity_update_to_four_are_rejected(): void {
		$p    = $this->product();
		$cart = WC()->cart;
		$cart->empty_cart();
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $p->get_id(), 4, 0, array() ) );
		$this->assertFalse( apply_filters( 'woocommerce_update_cart_validation', true, 'k', array(), 4 ) );
		$this->assertTrue( apply_filters( 'woocommerce_update_cart_validation', true, 'k', array(), 3 ) );
		$this->assertFalse( apply_filters( 'woocommerce_update_cart_validation', false, 'k', array(), 1 ), 'No levanta una validación ajena que ya falló' );
	}

	public function test_the_cart_review_blocks_a_line_over_the_cap_even_if_it_got_there_another_way(): void {
		$p    = $this->product();
		$cart = WC()->cart;
		$cart->empty_cart();
		$key = $cart->add_to_cart( $p->get_id(), 2 );
		$cart->set_quantity( $key, 5 ); // Por una vía que no valida (sesión vieja, otro plugin).
		$errors = new \WP_Error();
		CartRules::cart_errors( $errors, $cart );
		$this->assertContains( 'aralia_max_units', $errors->get_error_codes() );
		$this->assertSame( array( 'cart_item_key' => (string) $key ), $errors->get_error_data( 'aralia_max_units' ) );
		CartRules::check_cart();
		CartRules::check_cart();
		$this->assertCount( 1, wc_get_notices( 'error' ), 'Un solo aviso aunque la revisión corra dos veces' );
	}

	public function test_the_quantity_limit_the_store_api_and_the_product_page_see_is_three_or_the_remaining_stock(): void {
		$plenty = $this->product( '20000', 50 );
		$few    = $this->product( '20000', 2 );
		$this->assertSame( 3, (int) wc_get_quantity_input_args( array(), $plenty )['max_value'] );
		$this->assertSame( 2, (int) wc_get_quantity_input_args( array(), $few )['max_value'], 'Con 2 en stock no se ofrece 3' );
		$limits = ( new \Automattic\WooCommerce\StoreApi\Utilities\QuantityLimits() )->get_add_to_cart_limits( $plenty );
		$this->assertSame( 3, (int) $limits['maximum'] );
	}

	public function test_the_guest_session_lasts_30_days(): void {
		$this->assertSame( 30 * DAY_IN_SECONDS, (int) apply_filters( 'wc_session_expiration', 2 * DAY_IN_SECONDS ) );
		$this->assertSame( 29 * DAY_IN_SECONDS, (int) apply_filters( 'wc_session_expiring', 47 * HOUR_IN_SECONDS ) );
	}

	private function apply_coupon_request(): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/apply-coupon' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'code' => 'NOEXISTE' ) ) );
		$request->set_body_params( array( 'code' => 'NOEXISTE' ) );
		return rest_do_request( $request );
	}

	public function test_coupon_attempts_through_the_store_api_are_limited_with_a_429(): void {
		$crypto = $this->crypto();
		CartRules::abuse_factory( static fn() => new AbuseLimits( new RateLimiter(), $crypto ) );
		$statuses = array();
		for ( $i = 0; $i < AbuseLimits::COUPON_ATTEMPTS + 2; $i++ ) {
			$statuses[] = $this->apply_coupon_request()->get_status();
		}
		$this->assertNotContains( 429, array_slice( $statuses, 0, AbuseLimits::COUPON_ATTEMPTS ), 'Dentro del tope se procesa (y WooCommerce dice que el código no existe)' );
		$this->assertSame( 429, $statuses[ AbuseLimits::COUPON_ATTEMPTS ], 'Pasado el tope se rechaza' );
		$this->assertSame( 429, end( $statuses ) );
	}

	public function test_without_privacy_keys_coupon_attempts_fail_closed_and_other_store_api_routes_are_untouched(): void {
		CartRules::abuse_factory( static fn() => null );
		$this->assertSame( 429, $this->apply_coupon_request()->get_status() );
		$other = rest_do_request( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		$this->assertNotSame( 429, $other->get_status() );
	}
}

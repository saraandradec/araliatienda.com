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

	/**
	 * @var array<string,mixed>
	 */
	private array $server = array();

	protected function set_up() {
		parent::set_up();
		$this->server           = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
		$this->previous_factory = CartRules::abuse_factory();
		$this->clean_limiter();
		wc_clear_notices();
	}

	private function clean_limiter(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM `' . \Aralia\Database\Migrator::tables()['rate_limits'] . "` WHERE bucket LIKE 'coupon%'" ); // phpcs:ignore WordPress.DB
	}

	private function limiter_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . \Aralia\Database\Migrator::tables()['rate_limits'] . "` WHERE bucket LIKE 'coupon%'" ); // phpcs:ignore WordPress.DB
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
		$this->clean_limiter();
		$_SERVER = $this->server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		unset( $_POST['apply_coupon'], $_POST['coupon_code'] );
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
		try {
			( new \Automattic\WooCommerce\StoreApi\Utilities\CartController() )->add_to_cart(
				array(
					'id'        => $p->get_id(),
					'quantity'  => 1,
					'variation' => array(),
				)
			); // La ruta real de la Store API (carrito lateral y bloques).
			$this->fail( 'Debía rechazar la cuarta unidad' );
		} catch ( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e ) {
			$this->assertStringContainsString( 'unidades iguales', $e->getMessage(), 'El carrito lateral recibe el mensaje legible, no «no está disponible»' );
		}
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

	public function test_the_guest_session_lasts_30_days_renews_with_use_and_logged_in_customers_keep_the_default(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 30 * DAY_IN_SECONDS, (int) apply_filters( 'wc_session_expiration', 2 * DAY_IN_SECONDS ) );
		$this->assertSame( DAY_IN_SECONDS, (int) apply_filters( 'wc_session_expiring', 47 * HOUR_IN_SECONDS ), 'Pasado un día, cada visita la extiende otros 30' );
		$user = self::factory_user();
		wp_set_current_user( $user );
		$this->assertSame( 2 * DAY_IN_SECONDS, (int) apply_filters( 'wc_session_expiration', 2 * DAY_IN_SECONDS ), 'Con cuenta: lo de WooCommerce' );
		$this->assertSame( 47 * HOUR_IN_SECONDS, (int) apply_filters( 'wc_session_expiring', 47 * HOUR_IN_SECONDS ) );
		wp_set_current_user( 0 );
		wp_delete_user( $user );
	}

	private static function factory_user(): int {
		return (int) wp_insert_user(
			array(
				'user_login' => 'cr' . wp_rand(),
				'user_pass'  => wp_generate_password(),
				'user_email' => 'cr' . wp_rand() . '@example.com',
				'role'       => 'customer',
			)
		);
	}

	public function test_two_lines_of_the_same_piece_add_up_for_the_cap_in_the_review_and_in_updates(): void {
		$p    = $this->product();
		$cart = WC()->cart;
		$cart->empty_cart();
		$a = $cart->add_to_cart( $p->get_id(), 2, 0, array(), array( 'grupo' => 'a' ) ); // Líneas distintas de la misma pieza (p. ej. dos grupos de un set).
		$b = $cart->add_to_cart( $p->get_id(), 2, 0, array(), array( 'grupo' => 'b' ) );
		$this->assertNotSame( $a, $b );
		$errors = new \WP_Error();
		CartRules::cart_errors( $errors, $cart );
		$this->assertCount( 2, $errors->get_error_data( 'aralia_max_units' ) === null ? array() : $errors->get_error_messages( 'aralia_max_units' ), 'Las dos líneas de una pieza que pasa de 3 se marcan' );
		wc_clear_notices();
		$this->assertFalse( apply_filters( 'woocommerce_update_cart_validation', true, $a, $cart->get_cart()[ $a ], 2 ), '2 + las 2 de la otra línea = 4' );
		$this->assertTrue( apply_filters( 'woocommerce_update_cart_validation', true, $a, $cart->get_cart()[ $a ], 1 ), '1 + 2 = 3' );
	}

	public function test_a_product_without_a_catalog_price_is_left_without_a_price_instead_of_keeping_a_foreign_one(): void {
		$p    = $this->product( '20000' );
		$cart = WC()->cart;
		$cart->empty_cart();
		$key = $cart->add_to_cart( $p->get_id(), 1 );
		$this->assertNotFalse( $key );
		update_post_meta( $p->get_id(), '_price', '' );
		wp_cache_delete( $p->get_id(), 'post_meta' );
		$cart->cart_contents[ $key ]['data']->set_price( '1' );
		CartRules::catalog_prices( $cart );
		$this->assertSame( '', (string) $cart->get_cart()[ $key ]['data']->get_price( 'edit' ) );
	}

	private function coupon_request( string $route = '/wc/store/v1/cart/apply-coupon', string $method = 'POST' ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'code' => 'NOEXISTE' ) ) );
		$request->set_body_params( array( 'code' => 'NOEXISTE' ) );
		return rest_do_request( $request );
	}

	private function use_real_limits(): void {
		$crypto = $this->crypto();
		CartRules::abuse_factory( static fn() => new AbuseLimits( new RateLimiter(), $crypto ) );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function coupon_routes(): array {
		return array(
			'apply-coupon v1'          => array( '/wc/store/v1/cart/apply-coupon' ),
			'apply-coupon sin versión' => array( '/wc/store/cart/apply-coupon' ),
			'coupons v1'               => array( '/wc/store/v1/cart/coupons' ),
			'coupons sin versión'      => array( '/wc/store/cart/coupons' ),
			'mayúsculas'               => array( '/wc/store/v1/Cart/Apply-Coupon' ),
		);
	}

	/**
	 * @dataProvider coupon_routes
	 * @param string $route Ruta.
	 */
	public function test_every_store_api_route_that_applies_a_coupon_is_limited_with_a_429_and_retry_after( string $route ): void {
		$this->use_real_limits();
		$last = null;
		for ( $i = 0; $i < AbuseLimits::COUPON_ATTEMPTS + 2; $i++ ) {
			$last = $this->coupon_request( $route );
		}
		$this->assertSame( 429, $last->get_status(), $route );
		// `rest_post_dispatch` lo aplica el servidor al servir la respuesta (no `rest_do_request`): se llama aquí como lo haría él.
		$served = CartRules::add_retry_after( $last );
		$this->assertSame( (string) AbuseLimits::WINDOW, $served->get_headers()['Retry-After'] ?? '' );
	}

	public function test_a_flood_of_requests_without_a_session_cookie_writes_two_rows_not_one_per_request_and_is_capped_at_ten(): void {
		$this->use_real_limits();
		$statuses = array();
		for ( $i = 0; $i < 60; $i++ ) {
			$statuses[] = $this->coupon_request()->get_status();
		}
		$this->assertLessThanOrEqual( 2, $this->limiter_rows(), 'Sin cookie solo cuentan la IP y la cubeta anónima: las filas no crecen con las peticiones' );
		$this->assertNotContains( 429, array_slice( $statuses, 0, AbuseLimits::COUPON_ATTEMPTS ) );
		$this->assertSame( 429, $statuses[ AbuseLimits::COUPON_ATTEMPTS ], 'Quitar la cookie no da más intentos que tenerla: el 11.º se rechaza' );
	}

	/**
	 * Fija una cookie de sesión de WooCommerce con la firma real.
	 *
	 * @param string $customer_id Id de cliente de la sesión.
	 * @return void
	 */
	private function with_session( string $customer_id ): void {
		$handler          = new \WC_Session_Handler();
		$exp              = time() + DAY_IN_SECONDS;
		$hash             = ( new \ReflectionMethod( $handler, 'hash' ) )->invoke( $handler, $customer_id . '|' . $exp );
		$name             = (string) apply_filters( 'woocommerce_cookie', 'wp_woocommerce_session_' . COOKIEHASH );
		$_COOKIE[ $name ] = implode( '|', array( $customer_id, (string) $exp, (string) ( $exp - HOUR_IN_SECONDS ), $hash ) );
	}

	private function forget_session_cookie(): void {
		unset( $_COOKIE[ (string) apply_filters( 'woocommerce_cookie', 'wp_woocommerce_session_' . COOKIEHASH ) ] );
	}

	public function test_with_a_valid_session_cookie_the_per_session_cap_of_ten_applies_in_the_store_api_not_just_the_ip_cap(): void {
		$this->use_real_limits();
		$this->with_session( 'guest-abc' );
		$seen     = CartRules::valid_session_id();
		$statuses = array();
		for ( $i = 0; $i < AbuseLimits::COUPON_ATTEMPTS + 1; $i++ ) {
			$statuses[] = $this->coupon_request()->get_status();
		}
		$this->assertSame( 'guest-abc', $seen, 'La sesión válida se reconoce antes de que WooCommerce cargue el carrito' );
		$this->forget_session_cookie();
		$this->assertSame( 429, end( $statuses ), 'El 11.º con la misma sesión se rechaza aunque la IP lleve solo 11 de 30' );
		$this->assertNotContains( 429, array_slice( $statuses, 0, AbuseLimits::COUPON_ATTEMPTS ) );
	}

	public function test_a_garbage_session_cookie_is_not_a_session_it_counts_as_anonymous_and_cannot_rotate_counters(): void {
		$this->use_real_limits();
		$name = (string) apply_filters( 'woocommerce_cookie', 'wp_woocommerce_session_' . COOKIEHASH );
		$last = 0;
		for ( $i = 0; $i < AbuseLimits::COUPON_ATTEMPTS + 2; $i++ ) {
			$_COOKIE[ $name ] = 'basura-' . $i . '||123||456||no-es-hash';
			$last             = $this->coupon_request()->get_status();
		}
		$this->forget_session_cookie();
		$this->assertSame( '', CartRules::valid_session_id() );
		$this->assertSame( 429, $last );
		$this->assertLessThanOrEqual( 2, $this->limiter_rows(), 'Una cookie distinta en cada petición no crea contadores nuevos' );
	}

	public function test_coupon_attempts_inside_a_store_api_batch_are_counted_one_by_one(): void {
		$this->use_real_limits();
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/batch' );
		$request->set_header( 'Content-Type', 'application/json' );
		$sub = array();
		for ( $i = 0; $i < AbuseLimits::COUPON_ATTEMPTS + 2; $i++ ) {
			$sub[] = array(
				'path'   => '/wc/store/v1/cart/apply-coupon',
				'method' => 'POST',
				'body'   => array( 'code' => 'NOEXISTE' ),
			);
		}
		$request->set_body( (string) wp_json_encode( array( 'requests' => $sub ) ) );
		$request->set_body_params( array( 'requests' => $sub ) );
		$response  = rest_do_request( $request );
		$responses = (array) ( $response->get_data()['responses'] ?? array() );
		$this->assertCount( AbuseLimits::COUPON_ATTEMPTS + 2, $responses );
		$this->assertSame( 429, (int) end( $responses )['status'], 'La última subpetición del batch pasa del tope' );
	}

	public function test_the_session_filters_exist_before_woocommerce_starts_the_session_and_a_new_guest_session_lasts_30_days(): void {
		$this->assertNotFalse( has_filter( 'wc_session_expiration', array( CartRules::class, 'session_expiration' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_set_cookie_options', array( CartRules::class, 'cookie_options' ) ) );
		wp_set_current_user( 0 );
		$handler = new \WC_Session_Handler();
		$handler->set_session_expiration();
		$prop = new \ReflectionProperty( $handler, '_session_expiration' );
		$prop->setAccessible( true );
		$this->assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, (int) $prop->getValue( $handler ), 5, 'El manejador real calcula 30 días con los filtros ya puestos' );
	}

	public function test_get_requests_to_the_coupon_routes_do_not_burn_attempts(): void {
		$this->use_real_limits();
		for ( $i = 0; $i < 40; $i++ ) {
			$this->coupon_request( '/wc/store/v1/cart/coupons', 'GET' );
		}
		$this->assertSame( 0, $this->limiter_rows() );
	}

	public function test_without_privacy_keys_coupon_attempts_fail_closed_and_other_store_api_routes_are_untouched(): void {
		CartRules::abuse_factory( static fn() => null );
		$this->assertSame( 429, $this->coupon_request()->get_status() );
		$other = rest_do_request( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		$this->assertNotSame( 429, $other->get_status() );
	}

	public function test_the_classic_cart_form_and_the_ajax_entries_are_limited_too(): void {
		$this->use_real_limits();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		for ( $i = 0; $i < AbuseLimits::COUPON_ATTEMPTS; $i++ ) {
			$_POST['apply_coupon'] = 'Aplicar';
			$_POST['coupon_code']  = 'X' . $i;
			CartRules::limit_coupon_form();
			$this->assertArrayHasKey( 'coupon_code', $_POST, 'Dentro del tope el formulario sigue su curso' );
		}
		$_POST['apply_coupon'] = 'Aplicar';
		$_POST['coupon_code']  = 'DEMASIADOS';
		CartRules::limit_coupon_form();
		$this->assertArrayNotHasKey( 'coupon_code', $_POST, 'Pasado el tope WooCommerce ya no recibe el código' );
		$this->assertArrayNotHasKey( 'apply_coupon', $_POST );

		$died = false;
		add_filter(
			'wp_die_handler',
			static function () use ( &$died ) {
				return static function () use ( &$died ): void {
					$died = true;
					throw new \RuntimeException( 'wp_die' );
				};
			}
		);
		ob_start();
		try {
			CartRules::limit_coupon_ajax();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		}
		$printed = (string) ob_get_clean();
		$this->assertTrue( $died, 'wc-ajax y admin-ajax cortan pasado el tope, con el aviso en el cuerpo (200, para que el JS del carrito lo pinte)' );
		$this->assertStringContainsString( 'role="alert"', $printed, 'Los avisos conservan su rol de accesibilidad' );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$died                      = false;
		CartRules::limit_coupon_ajax();
		$this->assertFalse( $died, 'Un GET no cuenta ni corta' );
	}

	public function test_the_hourly_purge_removes_coupon_counters_after_two_hours_not_seven_days(): void {
		global $wpdb;
		$table = \Aralia\Database\Migrator::tables()['rate_limits'];
		$old   = hash( 'sha256', 'old' );
		$fresh = hash( 'sha256', 'fresh' );
		$other = hash( 'sha256', 'other' );
		foreach ( array( array( $old, 'coupon', 3 * HOUR_IN_SECONDS ), array( $fresh, 'coupon_ip', 30 * MINUTE_IN_SECONDS ), array( $other, 'sms', 3 * HOUR_IN_SECONDS ) ) as [ $key, $bucket, $age ] ) {
			$wpdb->replace(
				$table,
				array(
					'key_hash'     => $key,
					'bucket'       => $bucket,
					'count'        => 1,
					'window_start' => gmdate( 'Y-m-d H:i:s', time() - $age ),
				)
			); // phpcs:ignore WordPress.DB
		}
		$deleted = ( new RateLimiter() )->purge_buckets( array( 'coupon', 'coupon_ip' ), 2 * HOUR_IN_SECONDS );
		$this->assertSame( 1, $deleted );
		$remaining = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE key_hash IN (%s, %s)", $fresh, $other ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 2, $remaining, 'No toca lo vigente ni otras cubetas' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE key_hash IN (%s, %s, %s)", $old, $fresh, $other ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 0, ( new RateLimiter() )->purge_buckets( array( 'no valida!' ), HOUR_IN_SECONDS ), 'Un nombre de cubeta raro no se acepta' );
	}
}

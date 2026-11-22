<?php
/**
 * POST /aralia/v1/order-again (T065): «Volver a mi carrito».
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Orders\Expiry;
use Aralia\Orders\StateMachine;
use Aralia\Orders\StockOnCreate;
use Aralia\Rest\OrderAccess;
use Aralia\Rest\OrderAgain;
use Aralia\Tests\Support\IsolatedTestCase;

final class OrderAgainTest extends IsolatedTestCase {

	/**
	 * @var int[]
	 */
	private array $orders = array();

	/**
	 * @var int[]
	 */
	private array $products = array();

	/**
	 * @var mixed
	 */
	private $session_before;

	protected function set_up() {
		parent::set_up();
		$this->session_before = WC()->session;
		$this->reset_limits();
		do_action( 'rest_api_init' );
	}

	protected function tear_down() {
		foreach ( $this->orders as $id ) {
			delete_option( 'aralia_exp_lock_' . $id );
			as_unschedule_all_actions( Expiry::HOOK, array( $id ), Expiry::GROUP );
			$o = wc_get_order( $id );
			if ( $o ) {
				$o->delete( true );
			}
		}
		foreach ( $this->products as $id ) {
			wp_delete_post( $id, true );
		}
		$this->reset_limits();
		WC()->session = $this->session_before;
		$cookie       = (string) apply_filters( 'woocommerce_cookie', 'wp_woocommerce_session_' . COOKIEHASH );
		unset( $_COOKIE[ $cookie ] );
		if ( WC()->cart instanceof \WC_Cart ) {
			WC()->cart->empty_cart();
		}
		$this->orders   = array();
		$this->products = array();
		parent::tear_down();
	}

	private function reset_limits(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'aralia_rate_limits';
		$wpdb->query( "DELETE FROM {$t} WHERE bucket LIKE 'rest_%'" ); // phpcs:ignore WordPress.DB
	}

	private function product( int $stock = 5 ): \WC_Product {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Pieza ' . wp_rand() );
		$p->set_sku( 'OA-' . strtoupper( substr( uniqid( '', true ), -8 ) ) . wp_rand( 10, 99 ) );
		$p->set_regular_price( '35000' );
		$p->set_manage_stock( true );
		$p->set_stock_quantity( $stock );
		$p->save();
		// La regla del catálogo revierte a borrador lo que no tiene foto: aquí se publica directo en la base de datos (no es lo que se prueba).
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $p->get_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $p->get_id() );
		wc_delete_product_transients( $p->get_id() );
		$this->products[] = $p->get_id();
		return wc_get_product( $p->get_id() );
	}

	/**
	 * @param array<int,array<string,mixed>> $attempts Intentos.
	 */
	private function order( array $attempts, ?\WC_Product $product = null, int $qty = 1 ): \WC_Order {
		$product = $product ?? $this->product();
		$order   = wc_create_order();
		$order->add_product( $product, $qty );
		$order->set_payment_method( 'wompi' );
		$order->calculate_totals();
		$rows = array();
		foreach ( $attempts as $a ) {
			$a['reference'] = $order->get_id() . '-' . $a['n'];
			$rows[]         = $a;
		}
		$order->update_meta_data( '_ara_attempts', $rows );
		$order->update_meta_data( '_ara_session_hash', OrderAccess::session_hash( 'guest-123' ) );
		$order->save();
		$this->orders[] = $order->get_id();
		StockOnCreate::handle( $order );
		return wc_get_order( $order->get_id() );
	}

	private function post( array $body ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/aralia/v1/order-again' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	private function with_session( string $customer_id ): void {
		$handler = new \WC_Session_Handler();
		$exp     = time() + DAY_IN_SECONDS;
		$hash    = ( new \ReflectionMethod( $handler, 'hash' ) )->invoke( $handler, $customer_id . '|' . $exp );
		$name    = (string) apply_filters( 'woocommerce_cookie', 'wp_woocommerce_session_' . COOKIEHASH );
		$_COOKIE[ $name ] = implode( '|', array( $customer_id, (string) $exp, (string) ( $exp - HOUR_IN_SECONDS ), $hash ) );
	}

	private function cancel( \WC_Order $o ): void {
		StateMachine::run_as(
			StateMachine::SYSTEM,
			static function () use ( $o ): void {
				$o->update_status( 'cancelled' );
			}
		);
	}

	private function body( \WC_Order $o ): array {
		return array( 'order_id' => $o->get_id(), 'order_key' => $o->get_order_key() );
	}

	public function test_a_declined_pending_order_is_cancelled_stock_is_restored_and_the_cart_is_rebuilt(): void {
		$p = $this->product( 5 );
		$o = $this->order( array( array( 'n' => 1, 'status' => 'DECLINED' ) ), $p, 2 );
		$this->assertSame( 3, wc_get_product( $p->get_id() )->get_stock_quantity(), 'La reserva descontó 2' );
		$this->with_session( 'guest-123' );
		$res = $this->post( $this->body( $o ) );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( 1, $data['count'] );
		$this->assertSame( $p->get_id(), $data['cart'][0]['product_id'] );
		$this->assertSame( 2, $data['cart'][0]['quantity'] );
		$this->assertSame( array(), $data['skipped'] );
		$this->assertSame( 'cancelled', StateMachine::stored_status( $o->get_id() ), 'Primero se cancela el pedido' );
		$this->assertSame( 5, wc_get_product( $p->get_id() )->get_stock_quantity(), 'Y se restaura el stock' );
		$this->assertCount( 1, WC()->cart->get_cart() );
		$this->assertStringContainsString( 'no-store', (string) $res->get_headers()['Cache-Control'] );
	}

	public function test_a_cancelled_order_rebuilds_the_cart_without_duplicating_what_was_already_there(): void {
		$p = $this->product( 5 );
		$o = $this->order( array( array( 'n' => 1, 'status' => 'OPENED' ) ), $p, 1 );
		$this->cancel( $o );
		$this->with_session( 'guest-123' );
		$this->assertSame( 200, $this->post( $this->body( $o ) )->get_status() );
		$this->assertSame( 200, $this->post( $this->body( $o ) )->get_status(), 'Repetirlo no duplica las piezas' );
		$this->assertSame( 1, WC()->cart->get_cart_contents_count() );
	}

	public function test_orders_that_may_have_a_payment_in_flight_or_are_paid_are_never_cancelled(): void {
		$cases = array(
			'attempt PENDING'      => array( array( array( 'n' => 1, 'status' => 'PENDING', 'transaction_id' => 'TX-P' ) ) ),
			'attempt APPROVED'     => array( array( array( 'n' => 1, 'status' => 'APPROVED', 'transaction_id' => 'TX-A' ) ) ),
			'hint without verify'  => array( array( array( 'n' => 1, 'status' => 'DECLINED' ), array( 'n' => 2, 'status' => 'DECLINED', 'hint_transaction_ids' => array( 'H' ) ) ) ),
			'last attempt opened'  => array( array( array( 'n' => 1, 'status' => 'DECLINED' ), array( 'n' => 2, 'status' => 'OPENED' ) ) ),
			'earlier PENDING'      => array( array( array( 'n' => 1, 'status' => 'PENDING', 'transaction_id' => 'TX-P' ), array( 'n' => 2, 'status' => 'DECLINED' ) ) ),
			'no attempts at all'   => array( array() ),
		);
		$this->with_session( 'guest-123' );
		foreach ( $cases as $label => $case ) {
			$o   = $this->order( $case[0] );
			$res = $this->post( $this->body( $o ) );
			$this->assertSame( 409, $res->get_status(), $label );
			$this->assertSame( 'pending', StateMachine::stored_status( $o->get_id() ), $label . ': el pedido no se toca' );
		}
		$paid = $this->order( array( array( 'n' => 1, 'status' => 'APPROVED', 'transaction_id' => 'TX-A' ) ) );
		StateMachine::run_as(
			StateMachine::PAYMENT,
			static function () use ( $paid ): void {
				$paid->payment_complete( 'TX-A' );
			}
		);
		$res = $this->post( $this->body( $paid ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'processing', StateMachine::stored_status( $paid->get_id() ) );
	}

	public function test_wrong_key_wrong_session_and_other_payment_methods_get_the_same_uniform_denial(): void {
		$o = $this->order( array( array( 'n' => 1, 'status' => 'DECLINED' ) ) );
		$this->with_session( 'guest-123' );
		$bad = $this->post( array( 'order_id' => $o->get_id(), 'order_key' => 'wc_order_nope' ) );
		$this->assertSame( 403, $bad->get_status() );

		$this->with_session( 'someone-else' ); // Tiene la clave (enlace reenviado) pero no la sesión.
		$other = $this->post( $this->body( $o ) );
		$this->assertSame( 403, $other->get_status() );
		$this->assertSame( $bad->get_data()['message'], $other->get_data()['message'], 'Mismo mensaje: no revela cuál falló' );
		$this->assertSame( 'pending', StateMachine::stored_status( $o->get_id() ) );

		$name = (string) apply_filters( 'woocommerce_cookie', 'wp_woocommerce_session_' . COOKIEHASH );
		unset( $_COOKIE[ $name ] );
		$this->assertSame( 403, $this->post( $this->body( $o ) )->get_status(), 'Sin cookie de sesión' );

		$o->set_payment_method( 'cod' );
		$o->save();
		$this->with_session( 'guest-123' );
		$this->assertSame( 403, $this->post( $this->body( $o ) )->get_status() );
	}

	public function test_unavailable_pieces_are_reported_and_quantities_are_capped_to_current_stock(): void {
		$p = $this->product( 5 );
		$o = $this->order( array( array( 'n' => 1, 'status' => 'DECLINED' ) ), $p, 3 );
		$this->cancel( $o ); // Restaura el stock a 5.
		$p2 = wc_get_product( $p->get_id() );
		$p2->set_stock_quantity( 2 ); // Entretanto otra clienta compró y quedan 2.
		$p2->save();
		$this->with_session( 'guest-123' );
		$data = $this->post( $this->body( $o ) )->get_data();
		$this->assertSame( 2, $data['cart'][0]['quantity'], 'Se ajusta al stock actual' );

		$p3 = wc_get_product( $p->get_id() );
		$p3->set_stock_quantity( 0 );
		$p3->save();
		$data = $this->post( $this->body( $o ) )->get_data();
		$this->assertSame( 0, $data['count'] );
		$this->assertSame( 'unavailable', $data['skipped'][0]['reason'] );
	}

	public function test_the_endpoint_is_rate_limited_per_order_only_after_a_valid_key_and_session(): void {
		$o = $this->order( array( array( 'n' => 1, 'status' => 'OPENED' ) ) );
		$this->cancel( $o );
		$this->with_session( 'guest-123' );
		$last = 0;
		for ( $i = 0; $i < OrderAgain::MAX_PER_MIN + 2; $i++ ) {
			$last = $this->post( $this->body( $o ) )->get_status();
		}
		$this->assertSame( 429, $last );
		$this->assertSame( 'cancelled', StateMachine::stored_status( $o->get_id() ) );
	}

	public function test_the_pending_rules_fail_closed_on_any_attempt_without_a_final_result(): void {
		$old = gmdate( 'c', time() - 3 * HOUR_IN_SECONDS );
		$now = gmdate( 'c' );
		$this->with_session( 'guest-123' );
		$refuse = array(
			'OPENED reciente + rechazado' => array( array( 'n' => 1, 'status' => 'OPENED', 'at' => $now ), array( 'n' => 2, 'status' => 'DECLINED' ) ),
			'id sin estado'               => array( array( 'n' => 1, 'transaction_id' => 'TX-X' ), array( 'n' => 2, 'status' => 'DECLINED' ) ),
			'OPENED con id'               => array( array( 'n' => 1, 'status' => 'OPENED', 'at' => $old, 'transaction_id' => 'TX-Y' ), array( 'n' => 2, 'status' => 'DECLINED' ) ),
			'OPENED sin fecha'            => array( array( 'n' => 1, 'status' => 'OPENED' ), array( 'n' => 2, 'status' => 'DECLINED' ) ),
		);
		foreach ( $refuse as $label => $attempts ) {
			$o = $this->order( $attempts );
			$this->assertSame( 409, $this->post( $this->body( $o ) )->get_status(), $label );
			$this->assertSame( 'pending', StateMachine::stored_status( $o->get_id() ), $label );
		}
		$abandoned = $this->order( array( array( 'n' => 1, 'status' => 'OPENED', 'at' => $old ), array( 'n' => 2, 'status' => 'DECLINED' ) ) );
		$this->assertSame( 200, $this->post( $this->body( $abandoned ) )->get_status(), 'Un OPENED abandonado hace más de 2 h no impide volver' );
		$this->assertSame( 'order_again', (string) wc_get_order( $abandoned->get_id() )->get_meta( '_ara_cancel_reason', true ), 'T070: el motivo de la cancelación' );

		$fresh_decline = $this->order( array( array( 'n' => 1, 'status' => 'DECLINED', 'at' => gmdate( 'c' ) ) ) );
		$data          = $this->post( $this->body( $fresh_decline ) )->get_data();
		$this->assertTrue( $data['payment_may_arrive'], 'Un rechazo reciente: otra transacción con la misma referencia podría seguir en curso' );
	}

	public function test_a_cancelled_order_with_a_payment_that_may_arrive_is_not_reopened_and_a_recent_widget_is_flagged(): void {
		$this->with_session( 'guest-123' );
		$cases = array(
			'PENDING'  => array( array( 'n' => 1, 'status' => 'PENDING', 'transaction_id' => 'TX-P' ) ),
			'APPROVED' => array( array( 'n' => 1, 'status' => 'APPROVED', 'transaction_id' => 'TX-A' ) ),
			'pistas'   => array( array( 'n' => 1, 'status' => 'OPENED', 'hint_transaction_ids' => array( 'H' ) ) ),
			'id sin estado final' => array( array( 'n' => 1, 'transaction_id' => 'TX-Z' ) ),
		);
		foreach ( $cases as $label => $attempts ) {
			$o = $this->order( $attempts );
			$this->cancel( $o );
			$this->assertSame( 409, $this->post( $this->body( $o ) )->get_status(), $label );
		}
		$recent = $this->order( array( array( 'n' => 1, 'status' => 'OPENED', 'at' => gmdate( 'c' ) ) ) );
		$this->cancel( $recent );
		$data = $this->post( $this->body( $recent ) )->get_data();
		$this->assertTrue( $data['payment_may_arrive'], 'Widget abierto hace poco: el front avisa' );
		$this->assertNotSame( '', (string) wc_get_order( $recent->get_id() )->get_meta( '_ara_order_again_at', true ) );

		$stale = $this->order( array( array( 'n' => 1, 'status' => 'OPENED', 'at' => gmdate( 'c', time() - 3 * HOUR_IN_SECONDS ) ) ) );
		$this->cancel( $stale );
		$this->assertFalse( $this->post( $this->body( $stale ) )->get_data()['payment_may_arrive'] );
	}

	public function test_a_registered_customer_cookie_without_the_rest_user_is_refused_before_touching_the_order(): void {
		$o = $this->order( array( array( 'n' => 1, 'status' => 'DECLINED' ) ) );
		$f = \Aralia\Orders\OrderStore::fresh( $o->get_id() );
		$f->update_meta_data( '_ara_session_hash', OrderAccess::session_hash( '77' ) ); // Id numérico: clienta registrada.
		$f->save();
		$this->with_session( '77' );
		$res = $this->post( $this->body( $o ) );
		$this->assertSame( 401, $res->get_status() );
		$this->assertSame( 'pending', StateMachine::stored_status( $o->get_id() ), 'No se cancela nada' );
	}

	public function test_a_busy_lock_answers_503_and_missing_fields_are_a_validation_error(): void {
		global $wpdb;
		$o = $this->order( array( array( 'n' => 1, 'status' => 'DECLINED' ) ) );
		$this->with_session( 'guest-123' );
		$key = 'aralia_exp_lock_' . $o->get_id();
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, time() . ':otro' ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 503, $this->post( $this->body( $o ) )->get_status() );
		$wpdb->delete( $wpdb->options, array( 'option_name' => $key ) ); // phpcs:ignore WordPress.DB
		wp_cache_delete( $key, 'options' );
		$this->assertSame( 'pending', StateMachine::stored_status( $o->get_id() ) );
		$this->assertSame( 400, $this->post( array( 'order_key' => 'x' ) )->get_status() );
		$this->assertSame( 403, $this->post( array( 'order_id' => 0, 'order_key' => 'x' ) )->get_status(), 'Un id inexistente recibe la misma negativa uniforme' );
	}

	public function test_reduced_quantities_are_reported_and_html_in_names_is_stripped(): void {
		$p = $this->product( 5 );
		$p->set_name( 'Rubor <img src=x onerror=alert(1)> suave' );
		$p->save();
		clean_post_cache( $p->get_id() );
		$o = $this->order( array( array( 'n' => 1, 'status' => 'OPENED' ) ), wc_get_product( $p->get_id() ), 3 );
		$this->cancel( $o );
		$q = wc_get_product( $p->get_id() );
		$q->set_stock_quantity( 1 );
		$q->save();
		$this->with_session( 'guest-123' );
		$data = $this->post( $this->body( $o ) )->get_data();
		$this->assertSame( array( array( 'product_id' => $p->get_id(), 'requested' => 3, 'quantity' => 1 ) ), $data['adjusted'] );
		$this->assertStringNotContainsString( '<img', $data['cart'][0]['name'] );
	}

	public function test_the_cancel_reason_is_already_visible_to_a_synchronous_status_hook(): void {
		$o       = $this->order( array( array( 'n' => 1, 'status' => 'DECLINED' ) ) );
		$seen    = array();
		$capture = static function ( $id, $order = null ) use ( &$seen ): void {
			$o2     = $order instanceof \WC_Order ? $order : wc_get_order( $id );
			$seen[] = $o2 ? (string) $o2->get_meta( '_ara_cancel_reason', true ) : '';
		};
		add_action( 'woocommerce_order_status_cancelled', $capture, 10, 2 );
		$this->with_session( 'guest-123' );
		$this->assertSame( 200, $this->post( $this->body( $o ) )->get_status() );
		remove_action( 'woocommerce_order_status_cancelled', $capture, 10 );
		$this->assertSame( array( 'order_again' ), $seen, 'T070: el correo «Reserva vencida» puede leer el motivo dentro del gancho' );
	}
}

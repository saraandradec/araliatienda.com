<?php
/**
 * Doble cobro (T064): registro idempotente por transacción, una sola alerta, resolución con constancia.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Orders\DoubleCharge;
use Aralia\Orders\StateMachine;
use Aralia\Orders\StockOnCreate;
use Aralia\Tests\Support\IsolatedTestCase;

final class DoubleChargeTest extends IsolatedTestCase {

	/**
	 * @var int[]
	 */
	private array $orders = array();

	/**
	 * @var int[]
	 */
	private array $products = array();

	/**
	 * @var array<int,array{0:string,1:string}>
	 */
	private array $alerts = array();

	protected function set_up() {
		parent::set_up();
		remove_all_actions( 'aralia_alert' );
		$this->alerts = array();
		add_action(
			'aralia_alert',
			function ( $event, $ref ): void {
				$this->alerts[] = array( (string) $event, (string) $ref );
			},
			10,
			2
		);
	}

	protected function tear_down() {
		foreach ( $this->orders as $id ) {
			delete_option( 'aralia_exp_lock_' . $id );
			$o = wc_get_order( $id );
			if ( $o ) {
				$o->delete( true );
			}
		}
		foreach ( $this->products as $id ) {
			wp_delete_post( $id, true );
		}
		$this->orders   = array();
		$this->products = array();
		parent::tear_down();
	}

	private function paid_order(): \WC_Order {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Pieza ' . wp_rand() );
		$p->set_sku( 'DC-' . strtoupper( substr( uniqid( '', true ), -8 ) ) . wp_rand( 10, 99 ) );
		$p->set_regular_price( '35000' );
		$p->set_manage_stock( true );
		$p->set_stock_quantity( 5 );
		$p->save();
		$this->products[] = $p->get_id();
		$order            = wc_create_order();
		$order->add_product( $p, 1 );
		$order->set_payment_method( 'wompi' );
		$order->calculate_totals();
		$order->save();
		$this->orders[] = $order->get_id();
		StockOnCreate::handle( $order );
		StateMachine::run_as(
			StateMachine::PAYMENT,
			static function () use ( $order ): void {
				$order->payment_complete( 'TX-PAID' );
			}
		);
		return wc_get_order( $order->get_id() );
	}

	public function test_each_extra_transaction_is_recorded_and_alerted_once(): void {
		$o = $this->paid_order();
		DoubleCharge::handle( $o->get_id(), 'TX-EXTRA' );
		DoubleCharge::handle( $o->get_id(), 'TX-EXTRA' ); // El mismo cobro por el evento y por la conciliación.
		$fresh = wc_get_order( $o->get_id() );
		$this->assertCount( 1, DoubleCharge::for_order( $fresh ) );
		$this->assertTrue( DoubleCharge::has_open( $fresh ) );
		$this->assertCount( 1, array_filter( $this->alerts, static fn( $a ) => 'duplicate_charge' === $a[0] ), 'Una sola alerta por transacción' );
		$notes = array_map( static fn( $n ) => $n->content, wc_get_order_notes( array( 'order_id' => $o->get_id() ) ) );
		$this->assertNotEmpty( array_filter( $notes, static fn( $c ) => str_contains( $c, 'Posible doble cobro' ) && str_contains( $c, 'TX-EXTRA' ) ) );

		DoubleCharge::handle( $o->get_id(), 'TX-EXTRA-2' );
		$this->assertCount( 2, DoubleCharge::for_order( wc_get_order( $o->get_id() ) ), 'Otra transacción distinta es otro cobro de más' );
		$this->assertCount( 2, array_filter( $this->alerts, static fn( $a ) => 'duplicate_charge' === $a[0] ) );
	}

	public function test_resolving_leaves_a_record_and_only_once_and_never_changes_the_order_state(): void {
		$o = $this->paid_order();
		DoubleCharge::handle( $o->get_id(), 'TX-EXTRA' );
		$this->assertFalse( DoubleCharge::resolve( $o->get_id(), 'TX-NOPE', 'x' ), 'No existe' );
		$this->assertTrue( DoubleCharge::resolve( $o->get_id(), 'TX-EXTRA', 'Reembolsado en Wompi <b>hoy</b>' ) );
		$this->assertFalse( DoubleCharge::resolve( $o->get_id(), 'TX-EXTRA', 'otra vez' ), 'Ya estaba resuelto' );
		$fresh = wc_get_order( $o->get_id() );
		$this->assertFalse( DoubleCharge::has_open( $fresh ) );
		$entry = DoubleCharge::for_order( $fresh )[0];
		$this->assertNotEmpty( $entry['resolved_at'] );
		$this->assertStringNotContainsString( '<b>', $entry['resolution'] );
		$this->assertContains( StateMachine::stored_status( $o->get_id() ), array( 'processing' ), 'El estado del pedido no cambia' );
	}

	public function test_bad_input_and_a_busy_lock_do_not_break_and_still_alert(): void {
		global $wpdb;
		DoubleCharge::handle( 0, 'TX' );
		DoubleCharge::handle( 5, '' );
		$this->assertSame( array(), $this->alerts );
		$o   = $this->paid_order();
		$key = 'aralia_exp_lock_' . $o->get_id();
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, time() . ':otro' ) ); // phpcs:ignore WordPress.DB
		DoubleCharge::handle( $o->get_id(), 'TX-BUSY' );
		$wpdb->delete( $wpdb->options, array( 'option_name' => $key ) ); // phpcs:ignore WordPress.DB
		wp_cache_delete( $key, 'options' );
		$this->assertNotEmpty( array_filter( $this->alerts, static fn( $a ) => 'duplicate_charge' === $a[0] ), 'Con el candado ocupado no se registra, pero Sara se entera' );
		$this->assertSame( array(), DoubleCharge::for_order( wc_get_order( $o->get_id() ) ) );
	}

	public function test_the_list_is_capped_and_long_ids_are_deduplicated(): void {
		$o = $this->paid_order();
		DoubleCharge::handle( $o->get_id(), str_repeat( 'X', 80 ) );
		DoubleCharge::handle( $o->get_id(), str_repeat( 'X', 80 ) );
		$this->assertCount( 1, DoubleCharge::for_order( wc_get_order( $o->get_id() ) ), 'Un id largo se trunca y se deduplica' );
		for ( $i = 0; $i < DoubleCharge::MAX + 5; $i++ ) {
			DoubleCharge::handle( $o->get_id(), 'T' . $i );
		}
		$this->assertLessThanOrEqual( DoubleCharge::MAX, count( DoubleCharge::for_order( wc_get_order( $o->get_id() ) ) ) );
	}

	public function test_a_failed_alert_is_emitted_again_on_the_retry_instead_of_being_lost(): void {
		$o     = $this->paid_order();
		$boom  = static function () {
			throw new \RuntimeException( 'canal caído' );
		};
		remove_all_actions( 'aralia_alert' );
		add_action( 'aralia_alert', $boom );
		try {
			DoubleCharge::handle( $o->get_id(), 'TX-EXTRA' );
			$this->fail( 'Debía propagar el fallo del canal' );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		remove_action( 'aralia_alert', $boom );
		add_action(
			'aralia_alert',
			function ( $event, $ref ): void {
				$this->alerts[] = array( (string) $event, (string) $ref );
			},
			10,
			2
		);
		$this->assertCount( 1, DoubleCharge::for_order( wc_get_order( $o->get_id() ) ), 'La entrada quedó registrada' );
		DoubleCharge::handle( $o->get_id(), 'TX-EXTRA' ); // Reintento.
		$this->assertCount( 1, array_filter( $this->alerts, static fn( $a ) => 'duplicate_charge' === $a[0] ), 'La alerta que falló se emite en el reintento' );
		DoubleCharge::handle( $o->get_id(), 'TX-EXTRA' );
		$this->assertCount( 1, array_filter( $this->alerts, static fn( $a ) => 'duplicate_charge' === $a[0] ), 'Y no se repite después' );
	}

	public function test_an_alert_swallowed_by_the_real_listener_is_retried(): void {
		$o       = $this->paid_order();
		$calls   = 0;
		$swallow = static function () use ( &$calls ): void {
			++$calls;
			do_action( 'aralia_alert_failed', 'duplicate_charge', '' ); // Lo que hace el oyente de Plugin al capturar la excepción.
		};
		remove_all_actions( 'aralia_alert' );
		add_action( 'aralia_alert', $swallow );
		DoubleCharge::handle( $o->get_id(), 'TX-SWALLOWED' );
		$entries = DoubleCharge::for_order( wc_get_order( $o->get_id() ) );
		$this->assertEmpty( $entries[0]['alerted_at'] ?? '', 'Una alerta no entregada no se marca como entregada' );
		remove_action( 'aralia_alert', $swallow );
		add_action(
			'aralia_alert',
			function ( $event, $ref ): void {
				$this->alerts[] = array( (string) $event, (string) $ref );
			},
			10,
			2
		);
		DoubleCharge::handle( $o->get_id(), 'TX-SWALLOWED' );
		$this->assertCount( 1, array_filter( $this->alerts, static fn( $a ) => 'duplicate_charge' === $a[0] ) );
		$this->assertNotEmpty( DoubleCharge::for_order( wc_get_order( $o->get_id() ) )[0]['alerted_at'] );
	}

	public function test_the_cap_drops_resolved_entries_before_open_ones(): void {
		$o = $this->paid_order();
		DoubleCharge::handle( $o->get_id(), 'OPEN-OLDEST' );
		for ( $i = 0; $i < DoubleCharge::MAX; $i++ ) {
			DoubleCharge::handle( $o->get_id(), 'R' . $i );
			DoubleCharge::resolve( $o->get_id(), 'R' . $i, 'prueba' );
		}
		$order = wc_get_order( $o->get_id() );
		$this->assertLessThanOrEqual( DoubleCharge::MAX, count( DoubleCharge::for_order( $order ) ) );
		$this->assertTrue( DoubleCharge::is_extra( $order, 'OPEN-OLDEST' ), 'La entrada abierta más antigua sobrevive al tope' );
		$this->assertSame( 'ab-c_1.2script', DoubleCharge::clean( "ab-c_1.2<script>\n" ), 'El id se sanea a los caracteres de un id de Wompi' );
	}
}

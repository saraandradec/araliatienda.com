<?php
/**
 * El candado del pedido no es reentrante y lo dice en voz alta (deuda M3 del bloque K).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Orders\Expiry;
use Aralia\Orders\OrderLock;
use Aralia\Tests\Support\IsolatedTestCase;

final class OrderLockTest extends IsolatedTestCase {

	private const ID = 987654;

	protected function tear_down() {
		Expiry::unlock( self::ID );
		delete_option( 'aralia_exp_lock_' . self::ID );
		parent::tear_down();
	}

	public function test_taking_the_lock_twice_in_the_same_process_fails_loudly_instead_of_waiting_and_reporting_busy(): void {
		$this->assertTrue( OrderLock::acquire( self::ID ) );
		$this->assertTrue( Expiry::held_here( self::ID ) );
		$this->expectException( \LogicException::class );
		try {
			OrderLock::acquire( self::ID );
		} finally {
			OrderLock::release( self::ID );
		}
	}

	public function test_a_hook_that_takes_the_lock_inside_a_locked_section_is_caught_and_the_lock_is_still_released(): void {
		$caught = false;
		try {
			OrderLock::run(
				self::ID,
				static function (): void {
					OrderLock::run( self::ID, static fn() => null ); // Lo que haría un gancho de transición mal escrito.
				}
			);
		} catch ( \LogicException $e ) {
			unset( $e );
			$caught = true;
		}
		$this->assertTrue( $caught );
		$this->assertFalse( Expiry::held_here( self::ID ), 'El `finally` suelta el candado aunque el código de dentro falle' );
		$this->assertTrue( OrderLock::acquire( self::ID ), 'Y queda libre para el siguiente' );
		OrderLock::release( self::ID );
	}

	public function test_the_lock_can_be_taken_again_after_release_and_a_foreign_holder_still_means_busy(): void {
		global $wpdb;
		$this->assertTrue( OrderLock::acquire( self::ID ) );
		OrderLock::release( self::ID );
		$this->assertFalse( Expiry::held_here( self::ID ) );
		$this->assertTrue( OrderLock::acquire( self::ID ) );
		OrderLock::release( self::ID );

		$key = 'aralia_exp_lock_' . self::ID;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, time() . ':otro' ) ); // phpcs:ignore WordPress.DB
		$this->assertFalse( OrderLock::acquire( self::ID, 1 ), 'Otro proceso lo tiene: es «ocupado», no un error de programación' );
	}

	public function test_the_expiry_run_with_the_lock_already_held_here_is_rescheduled_instead_of_throwing(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Pieza' );
		$product->set_regular_price( '10000' );
		$product->save();
		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->set_payment_method( 'wompi' );
		$order->calculate_totals();
		$order->save();
		$id = $order->get_id();
		$this->assertTrue( OrderLock::acquire( $id ) );
		try {
			Expiry::run( $id ); // No debe lanzar: el candado «ya lo tengo yo» se trata como ocupado.
			$this->assertNotFalse( as_next_scheduled_action( Expiry::HOOK, array( $id ), Expiry::GROUP ), 'Se reprograma, no se pierde el vencimiento' );
		} finally {
			OrderLock::release( $id );
			as_unschedule_all_actions( Expiry::HOOK, array( $id ), Expiry::GROUP );
			$order->delete( true );
			wp_delete_post( $product->get_id(), true );
		}
	}
}

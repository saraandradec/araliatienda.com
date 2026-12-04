<?php
/**
 * Regalos: límite de la tarjeta y hoja de empaque.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Checkout\GiftFields;
use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Aralia\Orders\PackingSlip;
use Aralia\Orders\StateMachine;
use Aralia\Tests\Support\IsolatedTestCase;

final class GiftFieldsTest extends IsolatedTestCase {

	/** @var \WC_Order[] */
	private array $orders = array();

	protected function tear_down() {
		foreach ( $this->orders as $order ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( \Aralia\Analytics\OrderEvents::HOOK, array( $order->get_id(), 'gift_mode_on' ), 'aralia' );
			}
			$order->remove_order_items();
			$order->save();
			$order->delete( true );
		}
		$this->orders = array();
		parent::tear_down();
	}

	private function new_order(): \WC_Order {
		$order          = wc_create_order();
		$this->orders[] = $order;
		return $order;
	}

	public function test_gift_event_requires_both_authorization_and_analytics_attribution(): void {
		$order = $this->new_order();
		$args  = array( $order->get_id(), 'gift_mode_on' );
		$hook  = \Aralia\Analytics\OrderEvents::HOOK;
		as_unschedule_all_actions( $hook, $args, 'aralia' );
		$order->update_meta_data( '_wc_other/aralia/is-gift', '1' );
		$order->update_meta_data( '_wc_other/aralia/gift-auth', '1' );
		\Aralia\Analytics\OrderEvents::checkout( $order );
		$this->assertFalse( as_has_scheduled_action( $hook, $args, 'aralia' ) );
		$order->update_meta_data( \Aralia\Analytics\OrderAttribution::META, array( 'client_id' => '123.456' ) );
		$order->delete_meta_data( '_wc_other/aralia/gift-auth' );
		\Aralia\Analytics\OrderEvents::checkout( $order );
		$this->assertFalse( as_has_scheduled_action( $hook, $args, 'aralia' ) );
		$order->update_meta_data( '_wc_other/aralia/gift-auth', '1' );
		\Aralia\Analytics\OrderEvents::checkout( $order );
		$this->assertTrue( as_has_scheduled_action( $hook, $args, 'aralia' ) );
	}

	public function test_card_length_counts_unicode_characters(): void {
		$this->assertNull( GiftFields::validate_message( str_repeat( 'á', 90 ) ) );
		$this->assertInstanceOf( \WP_Error::class, GiftFields::validate_message( str_repeat( 'á', 91 ) ) );
	}

	public function test_checkout_requires_authorization_and_clears_recipient_if_gift_is_disabled(): void {
		$checkout = wc_get_container()->get( CheckoutFields::class );
		$values = array( 'aralia/is-gift' => true, 'aralia/gift-recipient' => 'Ana', 'aralia/gift-phone' => '3000000000' );
		$this->assertContains( 'gift_authorization', $checkout->validate_fields_for_location( $values, 'order' )->get_error_codes() );
		$values['aralia/gift-auth'] = true;
		$this->assertFalse( $checkout->validate_fields_for_location( $values, 'order' )->has_errors() );
		$order = $this->new_order();
		foreach ( $values as $key => $value ) {
			$checkout->persist_field_for_order( $key, $value, $order, 'other', false );
		}
		$checkout->persist_field_for_order( 'aralia/is-gift', false, $order, 'other', false );
		GiftFields::clear_unused( $order );
		$order->save();
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_wc_other/aralia/gift-phone' ) );
	}

	public function test_packing_slip_preserves_literal_message_only_for_authorized_gifts(): void {
		$order = $this->new_order();
		$message = 'Con cariño <b>Ana</b> & Luis';
		foreach ( array( 'is-gift' => '1', 'gift-recipient' => 'Ana', 'gift-phone' => '3000000000', 'gift-message' => $message, 'gift-date' => '2026-12-20' ) as $key => $value ) {
			$checkout = wc_get_container()->get( CheckoutFields::class );
			$checkout->persist_field_for_order( 'aralia/' . $key, $checkout->sanitize_field( 'aralia/' . $key, $value ), $order, 'other', false );
		}
		$this->assertStringNotContainsString( '3000000000', PackingSlip::render( PackingSlip::from_order( $order ) ) );
		$order->update_meta_data( '_wc_other/aralia/gift-auth', '1' );
		$order->save();
		StateMachine::run_as( StateMachine::PAYMENT, static fn() => $order->update_status( 'processing' ) );
		$this->assertTrue( $order->is_paid() );
		$html = PackingSlip::render( PackingSlip::from_order( wc_get_order( $order->get_id() ) ) );
		$this->assertStringContainsString( 'Empaque sin precios', $html );
		$this->assertStringContainsString( 'Con cariño &lt;b&gt;Ana&lt;/b&gt; &amp; Luis', $html );
		$this->assertStringContainsString( '3000000000', $html );
		$this->assertStringContainsString( '2026-12-20', $html );
	}
}

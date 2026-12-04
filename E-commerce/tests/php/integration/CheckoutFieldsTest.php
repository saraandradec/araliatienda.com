<?php
/**
 * Contrato de los campos adicionales del checkout (T089).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Checkout\Fields;
use Aralia\Checkout\Municipalities;
use Aralia\Checkout\PostPurchaseAccount;
use Aralia\Rest\OrderAccess;
use Aralia\Tests\Support\IsolatedTestCase;
use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;

final class CheckoutFieldsTest extends IsolatedTestCase {

	public function test_terms_are_required_and_news_is_optional(): void {
		$checkout = wc_get_container()->get( CheckoutFields::class );
		$fields = $checkout->get_additional_fields();
		$this->assertTrue( $fields[ Fields::TERMS ]['required'] );
		$this->assertTrue( $checkout->validate_field( $fields[ Fields::TERMS ], false )->has_errors() );
		$this->assertFalse( $checkout->validate_field( $fields[ Fields::TERMS ], true )->has_errors() );
		$this->assertFalse( $fields[ Fields::NEWS ]['required'] );
		$this->assertFalse( $checkout->validate_field( $fields[ Fields::NEWS ], false )->has_errors() );
	}

	public function test_divipola_disambiguates_municipalities_by_department(): void {
		$this->assertSame( '05001', Municipalities::code( 'medellin', 'CO-ANT' ) );
		$this->assertSame( '05079', Municipalities::code( 'Barbosa', 'CO-ANT' ) );
		$this->assertSame( '68077', Municipalities::code( 'Barbosa', 'CO-SAN' ) );
		$this->assertSame( '11001', Municipalities::code( 'Bogotá', 'CO-DC' ) );
		$this->assertNull( Municipalities::code( 'Medellín', 'CO-SAN' ) );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_param( 'shipping_address', array( 'country' => 'CO', 'state' => 'CO-SAN', 'city' => 'Medellín' ) );
		$this->assertSame( 'aralia_checkout_municipality', Municipalities::validate_checkout( null, null, $request )->get_error_code() );
		$request->set_method( 'PUT' );
		$this->assertNull( Municipalities::validate_checkout( null, null, $request ) );
	}

	public function test_post_purchase_account_requires_a_paid_guest_order_and_its_original_session(): void {
		$order = new \WC_Order();
		$order->set_order_key( 'wc_order_t092_fixture' );
		$order->update_meta_data( '_ara_session_hash', OrderAccess::session_hash( 'guest-t092' ) );
		$cookie = 'wp_woocommerce_session_' . COOKIEHASH;
		$previous = $_COOKIE[ $cookie ] ?? null;
		try {
			unset( $_COOKIE[ $cookie ] );
			$order->set_status( 'processing' );
			$this->assertFalse( PostPurchaseAccount::eligible( $order, $order->get_order_key() ) );
			$value = 'guest-t092|' . ( time() + 600 );
			$_COOKIE[ $cookie ] = $value . '|0|' . hash_hmac( 'md5', $value, wp_hash( $value ) );
			$this->assertTrue( PostPurchaseAccount::eligible( $order, $order->get_order_key() ) );
			$this->assertFalse( PostPurchaseAccount::eligible( $order, 'incorrecta' ) );
			$order->set_status( 'pending' );
			$this->assertFalse( PostPurchaseAccount::eligible( $order, $order->get_order_key() ) );
		} finally {
			if ( null === $previous ) {
				unset( $_COOKIE[ $cookie ] );
			} else {
				$_COOKIE[ $cookie ] = $previous;
			}
		}
	}

	public function test_instructions_are_order_only_plain_text_and_bounded(): void {
		$checkout = wc_get_container()->get( CheckoutFields::class );
		$field = $checkout->get_additional_fields()[ Fields::INSTRUCTIONS ];
		$this->assertSame( 'order', $field['location'] );
		$this->assertFalse( $field['show_in_order_confirmation'] );
		$this->assertSame( 'Portería 2', $checkout->sanitize_field( Fields::INSTRUCTIONS, '<b>Portería</b> 2' ) );
		$this->assertFalse( $checkout->validate_field( $field, str_repeat( 'á', 250 ) )->has_errors() );
		$this->assertTrue( $checkout->validate_field( $field, str_repeat( 'á', 251 ) )->has_errors() );
	}
}

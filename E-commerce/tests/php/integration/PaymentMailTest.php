<?php
/**
 * Correos y SMS del pago (T070, FR-062, FR-063, FR-064, FR-084).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Notifications\BrevoClient;
use Aralia\Notifications\Emails\Templates;
use Aralia\Notifications\PaymentMail;
use Aralia\Notifications\SmsUnsubscribe;
use Aralia\Orders\StateMachine;
use Aralia\Privacy\Consents;
use Aralia\Security\RateLimiter;
use Aralia\Tests\Support\SecurityTestCase;

final class PaymentMailTest extends SecurityTestCase {

	/**
	 * @var int[]
	 */
	private array $orders = array();

	/**
	 * @var array<int,array<string,mixed>>
	 */
	private array $calls = array();

	/**
	 * @var array<int,array{0:string,1:string}>
	 */
	private array $alerts = array();

	protected function set_up() {
		parent::set_up();
		$this->calls  = array();
		$this->alerts = array();
		remove_all_actions( 'aralia_alert' );
		add_action(
			'aralia_alert',
			function ( $event, $ref = '' ) {
				$this->alerts[] = array( (string) $event, (string) $ref );
			},
			10,
			2
		);
	}

	protected function tear_down() {
		SmsUnsubscribe::use_consents( null );
		as_unschedule_all_actions( PaymentMail::HOOK );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", PaymentMail::CLAIM_PREFIX . '%' ) ); // phpcs:ignore WordPress.DB
		foreach ( $this->orders as $id ) {
			$o = wc_get_order( $id );
			if ( $o ) {
				$o->delete( true );
			}
		}
		$this->orders = array();
		parent::tear_down();
	}

	private function order( string $method = 'wompi', string $phone = '3001234567' ): \WC_Order {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Labial Rosa' );
		$p->set_regular_price( '10000' );
		$p->save();
		$order = wc_create_order();
		$order->add_product( $p, 2 );
		$order->set_payment_method( $method );
		$order->set_billing_first_name( 'Ana' );
		$order->set_billing_email( 'ana@example.com' );
		$order->set_billing_phone( $phone );
		$order->calculate_totals();
		$order->save();
		$this->orders[] = $order->get_id();
		return $order;
	}

	private function mail( int $status = 201, bool $consent = false ): PaymentMail {
		$crypto   = $this->crypto();
		$consents = new Consents( $crypto );
		if ( $consent ) {
			$consents->grant( 'phone', '3001234567', 'sms', 'v1', 'checkout', '203.0.113.7' );
		}
		return new PaymentMail( new BrevoClient( 'k', $this->fake_http( $this->http_response( $status, '{}' ), $this->calls ), new RateLimiter(), $crypto ), $consents );
	}

	private function to_status( \WC_Order $order, string $status, string $actor = StateMachine::SYSTEM ): void {
		StateMachine::run_as( $actor, static fn() => wc_get_order( $order->get_id() )->update_status( $status ) );
	}

	private function bodies( string $url ): array {
		$out = array();
		foreach ( $this->calls as $c ) {
			if ( $c['url'] === $url ) {
				$out[] = json_decode( (string) $c['args']['body'], true );
			}
		}
		return $out;
	}

	public function test_every_template_has_one_action_brand_tone_and_escapes_what_it_prints(): void {
		foreach ( Templates::KINDS as $kind ) {
			$mail = Templates::render( $kind, array( 'name' => '<script>x</script>', 'number' => '15', 'total' => '$20.000', 'lines' => array( 'Labial <b>Rosa</b> × 2' ), 'cta_url' => 'https://tienda.test/pagar/?a=1&b=2' ) );
			$this->assertNotNull( $mail, $kind );
			$this->assertSame( 1, substr_count( $mail['html'], '<a ' ), $kind . ': una sola acción principal' );
			$this->assertStringNotContainsString( '<script>', $mail['html'], $kind . ': escapa el nombre' );
			$this->assertStringNotContainsString( '<b>', $mail['html'] );
			foreach ( array( $mail['subject'], str_replace( '<!doctype', '<doctype', $mail['html'] ), $mail['text'] ) as $text ) {
				$this->assertStringNotContainsString( '!', $text, $kind . ': sin signos de exclamación' );
				$this->assertDoesNotMatchRegularExpression( '/colombian|\bsets?\b/iu', $text, $kind );
			}
			$this->assertStringContainsString( 'https://tienda.test/pagar/?a=1&b=2', $mail['text'] );
		}
		$this->assertNull( Templates::render( 'received', array( 'cta_url' => '' ) ), 'Sin enlace de acción no hay correo' );
		$this->assertNull( Templates::render( 'received', array( 'cta_url' => 'javascript:alert(1)' ) ) );
		$this->assertNull( Templates::render( 'nope', array( 'cta_url' => 'https://tienda.test/' ) ) );
	}

	public function test_transition_hooks_only_enqueue_and_never_call_brevo(): void {
		$order = $this->order();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$this->assertNotFalse( as_next_scheduled_action( PaymentMail::HOOK, array( $order->get_id(), 'received', '', 1 ), PaymentMail::GROUP ) );
		$this->assertSame( array(), $this->calls, 'Los ganchos corren con el candado del pedido: sin HTTP síncrono' );
	}

	public function test_received_email_is_sent_once_with_the_pay_link(): void {
		$order = $this->order();
		$mail  = $this->mail();
		$mail->deliver( $order->get_id(), 'received', '', 1 );
		$mail->deliver( $order->get_id(), 'received', '', 1 );
		$sent = $this->bodies( BrevoClient::EMAIL_URL );
		$this->assertCount( 1, $sent, 'Idempotente por pedido y tipo' );
		$this->assertSame( array( array( 'email' => 'ana@example.com' ) ), $sent[0]['to'] );
		$this->assertStringContainsString( 'order-pay', $sent[0]['textContent'] );
		$this->assertStringContainsString( 'Labial Rosa × 2', $sent[0]['textContent'] );
	}

	public function test_nothing_is_sent_for_other_gateways_or_when_the_order_changed_state(): void {
		$other = $this->order( 'cod' );
		$this->mail()->deliver( $other->get_id(), 'received', '', 1 );
		$cancelled = $this->order();
		$this->to_status( $cancelled, 'cancelled' );
		$this->mail()->deliver( $cancelled->get_id(), 'received', '', 1 );
		$this->mail()->deliver( $cancelled->get_id(), 'approved', '', 1 );
		$this->assertSame( array(), $this->calls );
	}

	public function test_approved_sends_the_email_and_the_sms_only_with_consent_and_an_unsubscribe_link(): void {
		$with = $this->order();
		$this->to_status( $with, 'processing', StateMachine::PAYMENT );
		$this->mail( 201, true )->deliver( $with->get_id(), 'approved', '', 1 );
		$this->assertCount( 1, $this->bodies( BrevoClient::EMAIL_URL ) );
		$sms = $this->bodies( BrevoClient::SMS_URL );
		$this->assertCount( 1, $sms );
		$this->assertStringContainsString( SmsUnsubscribe::url( $with->get_id() ), $sms[0]['content'], 'Cada SMS ofrece la baja (FR-063)' );

		$this->calls = array();
		$without     = $this->order( 'wompi', '3109876543' );
		$this->to_status( $without, 'processing', StateMachine::PAYMENT );
		$this->mail( 201, false )->deliver( $without->get_id(), 'approved', '', 1 );
		$this->assertCount( 1, $this->bodies( BrevoClient::EMAIL_URL ) );
		$this->assertSame( array(), $this->bodies( BrevoClient::SMS_URL ), 'Sin consentimiento no hay SMS' );
	}

	public function test_declined_goes_once_per_attempt_and_only_while_the_order_is_pending(): void {
		$order = $this->order();
		$mail  = $this->mail();
		$mail->deliver( $order->get_id(), 'declined', '1-1', 1 );
		$mail->deliver( $order->get_id(), 'declined', '1-1', 1 );
		$mail->deliver( $order->get_id(), 'declined', '1-2', 1 );
		$this->assertCount( 2, $this->bodies( BrevoClient::EMAIL_URL ), 'Un correo por intento rechazado' );
		$this->calls = array();
		$this->to_status( $order, 'cancelled' );
		$mail->deliver( $order->get_id(), 'declined', '1-3', 1 );
		$this->assertSame( array(), $this->calls, 'Ya no tiene sentido reintentar el pago de un pedido cancelado' );
	}

	public function test_expired_is_sent_unless_the_customer_herself_returned_to_the_cart(): void {
		$expired = $this->order();
		$this->to_status( $expired, 'cancelled' );
		$this->mail()->deliver( $expired->get_id(), 'expired', '', 1 );
		$sent = $this->bodies( BrevoClient::EMAIL_URL );
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'volver-a-mi-carrito', $sent[0]['textContent'] );

		$this->calls = array();
		$again       = $this->order();
		$again->update_meta_data( '_ara_cancel_reason', 'order_again' );
		$again->save();
		$this->to_status( $again, 'cancelled' );
		$this->mail()->deliver( $again->get_id(), 'expired', '', 1 );
		$this->assertSame( array(), $this->calls, 'No se avisa de lo que la clienta pidió' );
	}

	public function test_a_brevo_failure_retries_later_and_a_soft_mail_failed_notice_follows_the_last_attempt(): void {
		$order = $this->order();
		$mail  = $this->mail( 500 );
		$mail->deliver( $order->get_id(), 'received', '', 1 );
		$this->assertNotFalse( as_next_scheduled_action( PaymentMail::HOOK, array( $order->get_id(), 'received', '', 2 ), PaymentMail::GROUP ), 'Se reintenta' );
		$this->assertSame( array(), $this->alerts );
		$mail->deliver( $order->get_id(), 'received', '', PaymentMail::MAX_ATTEMPTS );
		$this->assertNotEmpty( array_filter( $this->alerts, static fn( $a ) => 'mail_failed' === $a[0] ), 'Tras el último intento Sara se entera' );
		$this->assertEmpty( array_filter( $this->alerts, static fn( $a ) => 'payment_mismatch' === $a[0] ), 'Sin confundirlo con un fallo de conciliación de pagos' );
	}

	public function test_a_permanent_failure_is_not_retried(): void {
		$order = $this->order();
		$order->set_billing_email( '' );
		$order->save();
		$this->mail()->deliver( $order->get_id(), 'received', '', 1 );
		$this->assertFalse( as_next_scheduled_action( PaymentMail::HOOK, array( $order->get_id(), 'received', '', 2 ), PaymentMail::GROUP ) );
		$this->assertNotEmpty( array_filter( $this->alerts, static fn( $a ) => 'mail_failed' === $a[0] ) );

		$this->alerts = array();
		$second       = $this->order();
		$no_key       = new PaymentMail( new BrevoClient( '', $this->fake_http( $this->http_response( 201, '{}' ), $this->calls ) ), null );
		$no_key->deliver( $second->get_id(), 'received', '', 1 );
		$this->assertFalse( as_next_scheduled_action( PaymentMail::HOOK, array( $second->get_id(), 'received', '', 2 ), PaymentMail::GROUP ), 'Sin llave de Brevo reintentar no sirve' );
		$this->assertNotEmpty( array_filter( $this->alerts, static fn( $a ) => 'mail_failed' === $a[0] ) );
	}

	public function test_an_exception_while_delivering_is_retried_instead_of_failing_the_queue_action(): void {
		$order = $this->order();
		$crypto = $this->crypto();
		$boom   = static function () {
			throw new \RuntimeException( 'boom' );
		};
		$mail = new PaymentMail( new BrevoClient( 'k', $boom, new RateLimiter(), $crypto ), null );
		$mail->deliver( $order->get_id(), 'received', '', 1 );
		$this->assertNotFalse( as_next_scheduled_action( PaymentMail::HOOK, array( $order->get_id(), 'received', '', 2 ), PaymentMail::GROUP ) );
	}

	public function test_a_second_delivery_of_the_same_mail_cannot_send_while_the_first_holds_the_reservation(): void {
		global $wpdb;
		$order = $this->order();
		$name  = PaymentMail::claim_name( $order->get_id(), 'received' );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, 'p:' . time() ) ); // phpcs:ignore WordPress.DB
		$this->mail()->deliver( $order->get_id(), 'received', '', 2 );
		$this->assertSame( array(), $this->calls, 'Otra entrega ya tiene la reserva' );

		$wpdb->update( $wpdb->options, array( 'option_value' => 'p:' . ( time() - PaymentMail::CLAIM_TTL - 5 ) ), array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB
		wp_cache_delete( $name, 'options' );
		$this->mail()->deliver( $order->get_id(), 'received', '', 2 );
		$this->assertCount( 1, $this->bodies( BrevoClient::EMAIL_URL ), 'Una reserva vencida (proceso muerto) se retoma' );
	}

	public function test_a_failed_sms_is_retried_without_resending_the_email(): void {
		$order = $this->order();
		$this->to_status( $order, 'processing', StateMachine::PAYMENT );
		$crypto   = $this->crypto();
		$consents = new Consents( $crypto );
		$consents->grant( 'phone', '3001234567', 'sms', 'v1', 'checkout', '203.0.113.7' );
		$calls = &$this->calls;
		$http  = function ( string $url, array $args ) use ( &$calls ) {
			$calls[] = array( 'url' => $url, 'args' => $args );
			return $this->http_response( BrevoClient::SMS_URL === $url ? 500 : 201, '{}' );
		};
		$mail = new PaymentMail( new BrevoClient( 'k', $http, new RateLimiter(), $crypto ), $consents );
		$mail->deliver( $order->get_id(), 'approved', '', 1 );
		$this->assertNotFalse( as_next_scheduled_action( PaymentMail::HOOK, array( $order->get_id(), 'approved', '', 2 ), PaymentMail::GROUP ), 'El SMS fallido se reintenta' );
		$mail->deliver( $order->get_id(), 'approved', '', 2 );
		$this->assertCount( 1, $this->bodies( BrevoClient::EMAIL_URL ), 'El correo no se repite' );
		$this->assertCount( 2, $this->bodies( BrevoClient::SMS_URL ), 'El SMS se intentó dos veces' );
	}

	public function test_received_is_skipped_when_the_order_was_already_paid(): void {
		$order = $this->order();
		$this->to_status( $order, 'processing', StateMachine::PAYMENT );
		$this->mail()->deliver( $order->get_id(), 'received', '', 1 );
		$this->assertSame( array(), $this->calls );
	}

	public function test_the_real_transition_hooks_enqueue_without_calling_brevo(): void {
		$order = $this->order();
		$id    = $order->get_id();
		do_action( 'woocommerce_store_api_checkout_order_processed', wc_get_order( $id ) );
		$this->to_status( $order, 'processing', StateMachine::PAYMENT );
		do_action( 'aralia_payment_declined', $id, '1-1' );
		do_action( 'aralia_order_expired', $id );
		foreach ( array( array( 'received', '' ), array( 'approved', '' ), array( 'declined', '1-1' ), array( 'expired', '' ) ) as [ $kind, $ref ] ) {
			$this->assertNotFalse( as_next_scheduled_action( PaymentMail::HOOK, array( $id, $kind, $ref, 1 ), PaymentMail::GROUP ), $kind );
		}
		do_action( 'woocommerce_checkout_order_processed', $id, array(), $order ); // Repetido: no duplica la acción en cola.
		$this->assertSame( array(), $this->calls );
	}

	public function test_the_unsubscribe_link_revokes_only_with_a_valid_signature(): void {
		$order    = $this->order();
		$consents = new Consents( $this->crypto() );
		$consents->grant( 'phone', '3001234567', 'sms', 'v1', 'checkout', '203.0.113.7' );
		SmsUnsubscribe::use_consents( fn() => $consents );

		$bad = new \WP_REST_Request( 'GET', '/aralia/v1/sms-unsubscribe' );
		$bad->set_param( 'o', $order->get_id() );
		$bad->set_param( 't', str_repeat( '0', 32 ) );
		$denied = SmsUnsubscribe::handle( $bad );
		$this->assertInstanceOf( \WP_REST_Response::class, $denied );
		$this->assertSame( 403, $denied->get_status() );
		$this->assertSame( 'no-store', $denied->get_headers()['Cache-Control'], 'Ni los errores se cachean' );
		$this->assertTrue( $consents->is_active( 'phone', '3001234567', 'sms' ) );

		$ok = new \WP_REST_Request( 'GET', '/aralia/v1/sms-unsubscribe' );
		$ok->set_param( 'o', $order->get_id() );
		$ok->set_param( 't', SmsUnsubscribe::token( $order->get_id() ) );
		$response = SmsUnsubscribe::handle( $ok );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $consents->is_active( 'phone', '3001234567', 'sms' ) );

		$blank = $this->order( 'wompi', '' );
		$req   = new \WP_REST_Request( 'GET', '/aralia/v1/sms-unsubscribe' );
		$req->set_param( 'o', $blank->get_id() );
		$req->set_param( 't', SmsUnsubscribe::token( $blank->get_id() ) );
		$this->assertSame( 200, SmsUnsubscribe::handle( $req )->get_status(), 'Un pedido sin celular válido no tiene nada que revocar: no se pide reintentar' );
	}
}

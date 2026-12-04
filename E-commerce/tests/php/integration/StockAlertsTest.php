<?php
/**
 * «Avísame cuando vuelva»: registro, doble confirmación, topes y privacidad (T094, FR-008, FR-063, R-09).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Database\Migrator;
use Aralia\Notifications\BrevoClient;
use Aralia\Notifications\StockAlerts;
use Aralia\Privacy\Consents;
use Aralia\Rest\StockAlert;
use Aralia\Security\RateLimiter;
use Aralia\Security\Turnstile;
use Aralia\Tests\Support\SecurityTestCase;

final class StockAlertsTest extends SecurityTestCase {

	private const IP = '203.0.113.77';

	/**
	 * @var int[]
	 */
	private array $products = array();

	/**
	 * @var array<int,array<string,mixed>>
	 */
	private array $calls = array();

	/**
	 * @var array{0:?callable,1:?callable}
	 */
	private array $factories = array( null, null );

	protected function set_up() {
		parent::set_up();
		$this->calls     = array();
		$this->factories = StockAlert::factories();
		remove_all_actions( 'aralia_alert' );
	}

	protected function tear_down() {
		StockAlert::factories( $this->factories[0], $this->factories[1] );
		foreach ( $this->products as $id ) {
			wp_delete_post( $id, true );
		}
		$this->products = array();
		parent::tear_down();
	}

	private function service(): StockAlerts {
		$crypto = $this->crypto();
		return new StockAlerts( $crypto, new RateLimiter(), new BrevoClient( 'k', $this->fake_http( $this->http_response( 201, '{}' ), $this->calls ), new RateLimiter(), $crypto ), new Consents( $crypto ) );
	}

	private function piece( bool $in_stock = false, string $status = 'publish' ): \WC_Product_Simple {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Labial Rosa ' . wp_rand() );
		$p->set_regular_price( '30000' );
		$p->set_manage_stock( false );
		$p->set_stock_status( $in_stock ? 'instock' : 'outofstock' );
		$p->save();
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $p->get_id() ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $p->get_id() );
		$this->products[] = $p->get_id();
		return wc_get_product( $p->get_id() );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function sent( string $url ): array {
		$out = array();
		foreach ( $this->calls as $c ) {
			if ( $c['url'] === $url ) {
				$out[] = json_decode( (string) $c['args']['body'], true );
			}
		}
		return $out;
	}

	private function rows(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM `' . Migrator::tables()['stock_alerts'] . '`', ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	private function token_from_email(): string {
		$mail = $this->sent( BrevoClient::EMAIL_URL )[0];
		$this->assertSame( 1, preg_match( '/[?&]t=([a-f0-9]{48})/', (string) $mail['textContent'], $m ), 'El correo lleva el enlace con el token' );
		return $m[1];
	}

	public function test_an_email_request_stores_an_unconfirmed_alert_sends_a_link_and_confirms_once(): void {
		$p = $this->piece();
		$this->assertSame( 'ok', $this->service()->request( $p->get_id(), 0, 'email', ' Ana@Example.com ', self::IP ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertNull( $rows[0]['confirmed_at'], 'Sin confirmar no se notifica a nadie' );
		$this->assertSame( 64, strlen( (string) $rows[0]['confirm_hash'] ) );
		$this->assertNotEmpty( $rows[0]['consent_id'] );
		$token = $this->token_from_email();
		$this->assertStringNotContainsString( $token, wp_json_encode( $rows ), 'Solo se guarda el HMAC del enlace, nunca el valor' );
		$this->assertStringNotContainsString( 'ana@example.com', wp_json_encode( $rows ), 'El contacto va cifrado' );

		$service = $this->service();
		$this->assertFalse( $service->confirm_email( ( 'a' === $token[0] ? 'b' : 'a' ) . substr( $token, 1 ) ), 'Un token distinto no sirve' );
		$this->assertTrue( $service->confirm_email( $token ) );
		$this->assertFalse( $service->confirm_email( $token ), 'Un solo uso' );
		$this->assertNotNull( $this->rows()[0]['confirmed_at'] );
		$this->assertTrue( ( new Consents( $this->crypto() ) )->is_active( 'email', 'ana@example.com', 'stock_alert' ), 'El consentimiento quedó registrado' );
	}

	public function test_a_repeated_request_never_reveals_it_and_a_confirmed_one_sends_nothing_more(): void {
		$p = $this->piece();
		$this->assertSame( 'ok', $this->service()->request( $p->get_id(), 0, 'email', 'ana@example.com', self::IP ) );
		$this->assertTrue( $this->service()->confirm_email( $this->token_from_email() ) );
		$before = count( $this->sent( BrevoClient::EMAIL_URL ) );
		$this->assertSame( 'ok', $this->service()->request( $p->get_id(), 0, 'email', 'ana@example.com', self::IP ), 'La misma respuesta' );
		$this->assertCount( $before, $this->sent( BrevoClient::EMAIL_URL ), 'Ya confirmado: ningún correo más' );
		$this->assertCount( 1, $this->rows(), 'Y ninguna fila más' );
	}

	public function test_it_rejects_bad_contacts_pieces_that_are_in_stock_missing_or_unpublished(): void {
		$sold = $this->piece();
		$s    = $this->service();
		$this->assertSame( 'invalid_contact', $s->request( $sold->get_id(), 0, 'email', 'no-es-correo', self::IP ) );
		$this->assertSame( 'invalid_contact', $s->request( $sold->get_id(), 0, 'sms', 'ana@example.com', self::IP ) );
		$this->assertSame( 'invalid_contact', $s->request( $sold->get_id(), 0, 'sms', '12345', self::IP ) );
		$this->assertSame( 'invalid_contact', $s->request( $sold->get_id(), 0, 'fax', '3001234567', self::IP ) );
		$this->assertSame( 'in_stock', $s->request( $this->piece( true )->get_id(), 0, 'email', 'ana@example.com', self::IP ) );
		$this->assertSame( 'invalid_product', $s->request( 999999, 0, 'email', 'ana@example.com', self::IP ) );
		$this->assertSame( 'invalid_product', $s->request( $this->piece( false, 'draft' )->get_id(), 0, 'email', 'ana@example.com', self::IP ) );
		$this->assertSame( 'invalid_product', $s->request( $sold->get_id(), $sold->get_id(), 'email', 'ana@example.com', self::IP ), 'Una variación que no es de la pieza' );
		$this->assertSame( array(), $this->rows() );
		$this->assertSame( array(), $this->calls, 'Nada se manda ante una petición inválida' );
	}

	public function test_sms_sends_a_six_digit_code_first_with_capped_attempts_and_a_resend_resets_them(): void {
		$p = $this->piece();
		$this->assertSame( 'ok', $this->service()->request( $p->get_id(), 0, 'sms', '300 123 4567', self::IP ) );
		$this->assertSame( 1, preg_match( '/(\d{6})/', (string) $this->sent( BrevoClient::SMS_URL )[0]['content'], $m ) );
		$code = $m[1];
		$this->assertSame( array(), $this->sent( BrevoClient::EMAIL_URL ) );
		$s     = $this->service();
		$wrong = '000000' === $code ? '111111' : '000000';
		for ( $i = 0; $i < StockAlerts::MAX_ATTEMPTS; $i++ ) {
			$this->assertFalse( $s->confirm_sms( $p->get_id(), 0, '3001234567', $wrong ) );
		}
		$this->assertFalse( $s->confirm_sms( $p->get_id(), 0, '3001234567', $code ), 'Pasados los intentos fallidos ni el código bueno sirve' );
		$this->assertNull( $this->rows()[0]['confirmed_at'] );

		$this->assertSame( 'ok', $this->service()->request( $p->get_id(), 0, 'sms', '3001234567', self::IP ) ); // Reenvío: código nuevo e intentos a cero.
		$this->assertSame( 1, preg_match( '/(\d{6})/', (string) $this->sent( BrevoClient::SMS_URL )[1]['content'], $m2 ) );
		$this->assertTrue( $s->confirm_sms( $p->get_id(), 0, '300 123 4567', $m2[1] ) );
		$this->assertNotNull( $this->rows()[0]['confirmed_at'] );
		$this->assertFalse( $s->confirm_sms( $p->get_id(), 0, '3001234567', $m2[1] ), 'Un código usado no sirve otra vez' );
	}

	public function test_sms_unsubscribe_only_cancels_the_notice_named_in_the_link(): void {
		$first  = $this->piece();
		$second = $this->piece();
		$s      = $this->service();
		$this->assertSame( 'ok', $s->request( $first->get_id(), 0, 'sms', '3001234567', self::IP ) );
		$this->assertSame( 'ok', $s->request( $second->get_id(), 0, 'sms', '3001234567', self::IP ) );
		$sms = $this->sent( BrevoClient::SMS_URL );
		$this->assertSame( 1, preg_match( '/[?&]u=([0-9]+\.[a-f0-9]{64})/', (string) $sms[0]['content'], $match ) );

		StockAlert::factories( fn() => $s, $this->turnstile( true ) );
		$link = new \WP_REST_Request( 'GET', '/aralia/v1/stock-alert/confirm' );
		$link->set_query_params( array( 'u' => $match[1] ) );
		$this->assertSame( 200, rest_do_request( $link )->get_status() );
		$this->assertCount( 2, $this->rows() );
		$post = new \WP_REST_Request( 'POST', '/aralia/v1/stock-alert/confirm' );
		$post->set_body_params( array( 'u' => $match[1] ) );
		$this->assertSame( 200, rest_do_request( $post )->get_status() );
		$this->assertCount( 1, $this->rows() );
		$this->assertSame( $second->get_id(), (int) $this->rows()[0]['product_id'] );
		$this->assertSame( 200, rest_do_request( $post )->get_status() );
	}

	public function test_the_form_cannot_be_used_to_flood_a_third_party_or_from_one_ip(): void {
		$p = $this->piece();
		$s = $this->service();
		for ( $i = 0; $i < StockAlerts::CONTACT_PER_DAY; $i++ ) {
			$this->assertSame( 'ok', $s->request( $p->get_id(), 0, 'email', 'victima@example.com', '203.0.113.' . ( 10 + $i ) ) );
		}
		$this->assertSame( 'rate_limited', $s->request( $p->get_id(), 0, 'email', 'victima@example.com', '203.0.113.99' ), 'Tope diario por destinatario aunque cambie la IP' );
		$this->assertCount( StockAlerts::CONTACT_PER_DAY, $this->sent( BrevoClient::EMAIL_URL ) );

		$other = $this->piece();
		for ( $i = 0; $i < StockAlerts::IP_PER_HOUR; $i++ ) {
			$this->assertSame( 'ok', $s->request( $other->get_id(), 0, 'email', "c{$i}@example.com", '198.51.100.5' ) );
		}
		$this->assertSame( 'rate_limited', $s->request( $other->get_id(), 0, 'email', 'otra@example.com', '198.51.100.5' ), 'Tope por hora por IP' );
	}

	public function test_unconfirmed_alerts_expire_after_seven_days_and_their_consent_is_revoked(): void {
		global $wpdb;
		$p = $this->piece();
		$this->service()->request( $p->get_id(), 0, 'email', 'ana@example.com', self::IP );
		$consents = new Consents( $this->crypto() );
		$this->assertTrue( $consents->is_active( 'email', 'ana@example.com', 'stock_alert' ) );
		$this->assertSame( 0, StockAlerts::purge_unconfirmed(), 'Recién creado no se purga' );
		$wpdb->query( 'UPDATE `' . Migrator::tables()['stock_alerts'] . '` SET created_at = UTC_TIMESTAMP() - INTERVAL 8 DAY' ); // phpcs:ignore WordPress.DB
		$this->assertSame( 1, StockAlerts::purge_unconfirmed() );
		$this->assertSame( array(), $this->rows() );
		$this->assertFalse( $consents->is_active( 'email', 'ana@example.com', 'stock_alert' ), 'Sin confirmar no hay consentimiento vigente' );
	}

	private function rest_post( array $body ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/aralia/v1/stock-alert' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	private function turnstile( bool $ok ): callable {
		$http = $this->http_response( 200, (string) wp_json_encode( array( 'success' => $ok ) ) );
		return static fn() => new Turnstile( '1x0000000000000000000000000000000AA', static fn() => $http );
	}

	public function test_the_endpoint_requires_consent_and_turnstile_and_answers_the_same_whether_or_not_it_existed(): void {
		$p = $this->piece();
		StockAlert::factories( fn() => $this->service(), $this->turnstile( true ) );
		$body = array(
			'product_id'      => $p->get_id(),
			'channel'         => 'email',
			'contact'         => 'ana@example.com',
			'consent'         => true,
			'turnstile_token' => 'tok',
		);
		$this->assertSame( 400, $this->rest_post( array_merge( $body, array( 'consent' => false ) ) )->get_status(), 'Sin consentimiento expreso no se registra' );
		$this->assertSame( 400, $this->rest_post( array_merge( $body, array( 'channel' => 'paloma' ) ) )->get_status() );
		$first  = $this->rest_post( $body );
		$second = $this->rest_post( $body );
		$this->assertSame( 202, $first->get_status() );
		$this->assertSame( $first->get_data(), $second->get_data(), 'No revela si el aviso ya existía' );
		$this->assertSame( 'no-store', $first->get_headers()['Cache-Control'] );

		StockAlert::factories( fn() => $this->service(), $this->turnstile( false ) );
		$this->assertSame( 403, $this->rest_post( $body )->get_status(), 'Sin Turnstile válido no se manda nada' );
		StockAlert::factories( static fn() => null, $this->turnstile( true ) );
		$this->assertSame( 503, $this->rest_post( $body )->get_status(), 'Sin llaves de privacidad no hay servicio' );
	}

	public function test_the_confirmation_link_and_code_endpoints_work_and_never_leak(): void {
		$p = $this->piece();
		StockAlert::factories( fn() => $this->service(), $this->turnstile( true ) );
		$this->rest_post(
			array(
				'product_id'      => $p->get_id(),
				'channel'         => 'email',
				'contact'         => 'ana@example.com',
				'consent'         => true,
				'turnstile_token' => 't',
			)
		);
		$token = $this->token_from_email();
		$bad   = new \WP_REST_Request( 'GET', '/aralia/v1/stock-alert/confirm' );
		$bad->set_query_params( array( 't' => 'invalid' ) );
		$this->assertSame( 400, rest_do_request( $bad )->get_status() );
		$ok = new \WP_REST_Request( 'GET', '/aralia/v1/stock-alert/confirm' );
		$ok->set_query_params( array( 't' => $token ) );
		$res = rest_do_request( $ok );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'no-store', $res->get_headers()['Cache-Control'] );
		$this->assertSame( 'no-referrer', $res->get_headers()['Referrer-Policy'] );
		$post = new \WP_REST_Request( 'POST', '/aralia/v1/stock-alert/confirm' );
		$post->set_body_params( array( 't' => $token ) );
		$this->assertSame( 200, rest_do_request( $post )->get_status(), 'El GET no consume la credencial' );
		$this->assertSame( 400, rest_do_request( $post )->get_status(), 'El POST consume la credencial' );

		$this->rest_post(
			array(
				'product_id'      => $p->get_id(),
				'channel'         => 'sms',
				'contact'         => '3001234567',
				'consent'         => true,
				'turnstile_token' => 't',
			)
		);
		$this->assertSame( 1, preg_match( '/(\d{6})/', (string) $this->sent( BrevoClient::SMS_URL )[0]['content'], $m ) );
		$confirm = static function ( string $code ) use ( $p ): \WP_REST_Response {
			$r    = new \WP_REST_Request( 'POST', '/aralia/v1/stock-alert/confirm' );
			$body = array(
				'product_id' => $p->get_id(),
				'contact'    => '3001234567',
				'code'       => $code,
			);
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( (string) wp_json_encode( $body ) );
			$r->set_body_params( $body );
			return rest_do_request( $r );
		};
		$this->assertSame( 400, $confirm( '000000' === $m[1] ? '111111' : '000000' )->get_status() );
		$this->assertSame( 200, $confirm( $m[1] )->get_status() );
	}
}

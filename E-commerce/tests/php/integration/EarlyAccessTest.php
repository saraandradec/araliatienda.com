<?php
/**
 * Registro y confirmación del acceso anticipado.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Database\Migrator;
use Aralia\Notifications\BrevoClient;
use Aralia\Notifications\EarlyAccess;
use Aralia\Rest\EarlyAccess as Route;
use Aralia\Security\RateLimiter;
use Aralia\Tests\Support\SecurityTestCase;

final class EarlyAccessTest extends SecurityTestCase {

	public function test_email_confirmation_requires_post_and_emits_one_event(): void {
		$calls   = array();
		$brevo   = new BrevoClient( 'fixture', $this->fake_http( $this->http_response( 201, '{}' ), $calls ) );
		$service = new EarlyAccess( $this->crypto(), new RateLimiter(), $brevo, 42 );
		$this->assertSame( 'ok', $service->request( 'cliente@example.com', '', '203.0.113.101' ) );
		$body = json_decode( $calls[0]['args']['body'], true );
		$this->assertSame( 1, preg_match( '/[?&]t=([0-9]+\.[0-9]+\.[a-f0-9]{64})/', $body['textContent'], $matches ) );
		$token = $matches[1];

		global $wpdb;
		$table = Migrator::tables()['early_access'];
		$id    = (int) explode( '.', $token )[0];
		$row   = static fn() => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertStringNotContainsString( 'cliente@example.com', wp_json_encode( $row() ) );
		$this->assertNull( $row()['email_confirmed_at'] );

		$get = new \WP_REST_Request( 'GET', '/aralia/v1/early-access/confirm' );
		$get->set_query_params( array( 't' => $token ) );
		$this->assertSame( 200, Route::confirm( $get, $service )->get_status() );
		$this->assertNull( $row()['email_confirmed_at'] );
		$this->assertFalse( $service->confirm( substr( $token, 0, -1 ) . ( str_ends_with( $token, '0' ) ? '1' : '0' ) ) );

		$events = did_action( 'aralia_join_early_access' );
		$post   = new \WP_REST_Request( 'POST', '/aralia/v1/early-access/confirm' );
		$post->set_body_params( array( 't' => $token ) );
		$this->assertSame( 200, Route::confirm( $post, $service )->get_status() );
		$this->assertNotNull( $row()['email_confirmed_at'] );
		$this->assertSame( 200, Route::confirm( $post, $service )->get_status() );
		$this->assertSame( $events + 1, did_action( 'aralia_join_early_access' ) );
		$this->assertSame( 'ok', $service->request( 'cliente@example.com', '', '203.0.113.101' ) );
		$this->assertCount( 1, $calls );
		$service->sync( $id, 0 );
		$this->assertCount( 2, $calls );
		$this->assertSame( 'https://api.brevo.com/v3/contacts', $calls[1]['url'] );
		$this->assertSame(
			array(
				'email'         => 'cliente@example.com',
				'listIds'       => array( 42 ),
				'updateEnabled' => true,
			),
			json_decode( $calls[1]['args']['body'], true )
		);
		$this->assertNotNull( $row()['brevo_synced_at'] );
		$service->sync( $id, 0 );
		$this->assertCount( 2, $calls );
	}

	public function test_phone_only_remains_pending_without_sending_sms(): void {
		$calls   = array();
		$service = new EarlyAccess( $this->crypto(), new RateLimiter(), new BrevoClient( 'fixture', $this->fake_http( $this->http_response( 201, '{}' ), $calls ) ) );
		$this->assertSame( 'ok', $service->request( '', '3001234567', '203.0.113.102' ) );
		$this->assertSame( 'ok', $service->request( '', '3001234567', '203.0.113.102' ) );
		$this->assertEmpty( $calls );
	}
}

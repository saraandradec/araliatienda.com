<?php
/**
 * Eventos de sets consentidos, enviados fuera de la petición del carrito.
 *
 * @package Aralia
 */

namespace Aralia\Analytics;

defined( 'ABSPATH' ) || exit;

final class ServerEvents {

	public const HOOK = 'aralia_send_set_event';

	/** Registra el productor y el trabajador. */
	public static function register(): void {
		add_action( 'aralia_added_set', array( self::class, 'enqueue' ), 10, 4 );
		add_action( self::HOOK, array( self::class, 'send' ) );
	}

	/**
	 * Guarda temporalmente la atribución; el trabajo solo contiene el identificador del grupo.
	 *
	 * @param string $group Grupo.
	 * @param int    $set Set publicado.
	 * @param int[]  $ids Piezas agregadas.
	 * @param string $source Origen del grupo.
	 */
	public static function enqueue( string $group, int $set, array $ids, string $source = 'set' ): void {
		$user = OrderAttribution::current();
		if ( ! $user || ! $ids || ! wp_is_uuid( $group ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		$key = 'aralia_set_event_' . $group;
		set_transient(
			$key,
			array(
				'user'   => $user,
				'agent'  => substr( wc_get_user_agent(), 0, 512 ),
				'set'    => $set,
				'source' => $source,
				'ids'    => $ids,
				'time'   => time(),
			),
			DAY_IN_SECONDS
		);
		as_enqueue_async_action( self::HOOK, array( $group ), 'aralia', true );
	}

	/**
	 * Consume el evento una vez y utiliza únicamente destinos configurados.
	 *
	 * @param string $group Grupo.
	 */
	public static function send( string $group ): void {
		if ( ! wp_is_uuid( $group ) ) {
			return;
		}
		$key   = 'aralia_set_event_' . $group;
		$event = get_transient( $key );
		if ( ! is_array( $event ) || ! delete_transient( $key ) ) {
			return;
		}
		$id     = 'ara-set-' . $group;
		$params = array(
			'source'    => $event['source'] ?? 'set',
			'source_id' => $event['set'],
		);
		$items  = array();
		foreach ( array_count_values( $event['ids'] ) as $piece => $qty ) {
			$items[] = array(
				'item_id'  => (string) $piece,
				'quantity' => $qty,
			);
		}
		$ga     = self::setting( 'ARALIA_GA4_MEASUREMENT_ID' );
		$secret = self::setting( 'ARALIA_GA4_MP_API_SECRET' );
		if ( '' !== $ga && '' !== $secret && isset( $event['user']['client_id'] ) ) {
			self::post(
				add_query_arg(
					array(
						'measurement_id' => $ga,
						'api_secret'     => $secret,
					),
					'https://www.google-analytics.com/mp/collect'
				),
				array(
					'client_id' => $event['user']['client_id'],
					'events'    => array(
						array(
							'name'   => 'add_set',
							'params' => $params + array(
								'event_id' => $id,
								'items'    => $items,
							),
						),
					),
				)
			);
		}
		$pixel = self::setting( 'ARALIA_META_PIXEL_ID' );
		$token = self::setting( 'ARALIA_META_CAPI_TOKEN' );
		$user  = array_intersect_key( $event['user'], array_flip( array( 'fbp', 'fbc' ) ) );
		if ( $user && '' !== $event['agent'] && '' !== $token && preg_match( '/^[0-9]{5,24}$/D', $pixel ) ) {
			self::post(
				'https://graph.facebook.com/v25.0/' . $pixel . '/events',
				array(
					'data' => array(
						array(
							'event_name'       => 'add_set',
							'event_id'         => $id,
							'event_time'       => $event['time'],
							'action_source'    => 'website',
							'event_source_url' => home_url( '/' ),
							'user_data'        => $user + array( 'client_user_agent' => $event['agent'] ),
							'custom_data'      => $params + array(
								'content_ids'  => array_column( $items, 'item_id' ),
								'content_type' => 'product',
							),
						),
					),
				),
				array( 'Authorization' => 'Bearer ' . $token )
			);
		}
	}

	/**
	 * @param string               $url Destino del proveedor.
	 * @param array<string,mixed>  $body Evento.
	 * @param array<string,string> $headers Cabeceras.
	 */
	private static function post( string $url, array $body, array $headers = array() ): void {
		wp_remote_post(
			$url,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'headers'     => $headers + array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( $body ),
			)
		);
	}

	/**
	 * @param string $name Constante del entorno.
	 */
	private static function setting( string $name ): string {
		return defined( $name ) ? (string) constant( $name ) : '';
	}
}

<?php
/**
 * Migración 0002: índice `(bucket, window_start)` del limitador (data-model §4).
 *
 * La purga por cubeta (`RateLimiter::purge_buckets`) filtra por `bucket` y por la antigüedad de la ventana; con solo `window_start` indexado
 * recorría y descartaba filas de otras cubetas en cada lote. La 0001 queda congelada: los cambios de esquema van en migraciones nuevas.
 *
 * @package Aralia
 */

defined( 'ABSPATH' ) || exit;

return array(
	'version' => 2,
	'tables'  => array( 'rate_limits' ),
	'up'      => static function ( \wpdb $wpdb ): void {
		$table = $wpdb->prefix . 'aralia_rate_limits';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- DDL con prefijo interno.
		$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(1) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = %s AND index_name = 'bucket_window'", $table ) );
		if ( 0 === $exists ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD KEY bucket_window (bucket, window_start)" );
		}
		// phpcs:enable
	},
);

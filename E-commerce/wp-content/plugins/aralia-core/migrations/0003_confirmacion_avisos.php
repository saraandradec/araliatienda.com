<?php
/**
 * Migración 0003: confirmación de «Avísame cuando vuelva» (T094, FR-008, data-model §4).
 *
 * El aviso se guarda sin confirmar y solo se notifica tras la doble confirmación: por correo con un enlace de un solo uso, por celular con un código de
 * 6 dígitos. Se guarda solo el HMAC del enlace o del código (nunca el valor), su vencimiento y los intentos fallidos. La 0001 queda congelada.
 *
 * @package Aralia
 */

defined( 'ABSPATH' ) || exit;

return array(
	'version' => 3,
	'tables'  => array( 'stock_alerts' ),
	'up'      => static function ( \wpdb $wpdb ): void {
		$table = $wpdb->prefix . 'aralia_stock_alerts';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- DDL con prefijo interno.
		$has = static function ( string $column ) use ( $wpdb, $table ): bool {
			return 0 < (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(1) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s', $table, $column ) );
		};
		if ( ! $has( 'confirmed_at' ) ) {
			$result = $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN confirmed_at datetime DEFAULT NULL, ADD COLUMN confirm_hash char(64) DEFAULT NULL, ADD COLUMN confirm_expires_at datetime DEFAULT NULL, ADD COLUMN confirm_attempts tinyint(3) unsigned NOT NULL DEFAULT 0, ADD KEY confirm_hash (confirm_hash), ADD KEY confirmed_at (confirmed_at)" );
			if ( false === $result ) {
				throw new \RuntimeException( 'No se pudo migrar el esquema de avisos de stock.' );
			}
		}
		foreach ( array( 'confirmed_at', 'confirm_hash', 'confirm_expires_at', 'confirm_attempts' ) as $column ) {
			if ( ! $has( $column ) ) {
				throw new \RuntimeException( 'El esquema de confirmación de avisos está incompleto.' );
			}
		}
		// phpcs:enable
	},
);

<?php
/**
 * Transacción breve para escrituras relacionadas.
 *
 * @package Aralia
 */

namespace Aralia\Database;

defined( 'ABSPATH' ) || exit;

final class AtomicWrite {

	/**
	 * Ejecuta escrituras que deben confirmarse juntas. Un resultado cero deshace las escrituras.
	 *
	 * @param callable(): int $write Operación sobre la conexión de WordPress.
	 * @return int
	 */
	public static function write( callable $write ): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Transacción de escrituras propias.
		$autocommit = $wpdb->get_var( 'SELECT @@session.autocommit' );
		if ( null === $autocommit ) {
			return 0;
		}
		$nested = '0' === (string) $autocommit;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Ambas ramas de cada consulta son comandos SQL literales.
		if ( false === $wpdb->query( $nested ? 'SAVEPOINT aralia_atomic_write' : 'START TRANSACTION' ) ) {
			return 0;
		}
		try {
			$result = $write();
			if ( $result > 0 && false !== $wpdb->query( $nested ? 'RELEASE SAVEPOINT aralia_atomic_write' : 'COMMIT' ) ) {
				return $result;
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$wpdb->query( $nested ? 'ROLLBACK TO SAVEPOINT aralia_atomic_write' : 'ROLLBACK' );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		if ( $nested ) {
			$wpdb->query( 'RELEASE SAVEPOINT aralia_atomic_write' );
		}
		// phpcs:enable
		return 0;
	}
}

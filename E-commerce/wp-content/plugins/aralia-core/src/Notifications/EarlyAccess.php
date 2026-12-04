<?php
/**
 * Lista de acceso anticipado con confirmación por correo.
 *
 * @package Aralia
 */

namespace Aralia\Notifications;

use Aralia\Database\Migrator;
use Aralia\Privacy\Consents;
use Aralia\Privacy\Crypto;
use Aralia\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class EarlyAccess {

	public const SYNC_HOOK = 'aralia_sync_early_access';

	/**
	 * Dependencias del registro.
	 *
	 * @param Crypto      $crypto Cifrado y huellas.
	 * @param RateLimiter $limiter Topes.
	 * @param BrevoClient $brevo Cliente de correo y contactos.
	 * @param int|null    $list_id Lista de Brevo; por defecto, la de la instalación.
	 */
	public function __construct( private Crypto $crypto, private RateLimiter $limiter, private BrevoClient $brevo, private ?int $list_id = null ) {}

	/**
	 * Guarda la solicitud y envía el enlace para verificar el correo.
	 *
	 * @param string $email Correo opcional.
	 * @param string $phone Celular opcional.
	 * @param string $ip Origen de la solicitud.
	 * @return string
	 */
	public function request( string $email, string $phone, string $ip ): string {
		try {
			$email = '' === $email ? '' : Crypto::normalize_email( $email );
			$phone = '' === $phone ? '' : Crypto::normalize_phone( $phone );
		} catch ( \InvalidArgumentException $e ) {
			return 'invalid';
		}
		if ( ( '' === $email && '' === $phone ) || ( '' !== $email && ! is_email( $email ) ) ) {
			return 'invalid';
		}
		if ( '' !== $email && ! $this->brevo->is_configured() ) {
			return 'unavailable';
		}

		$subject = '' === $email ? $this->crypto->phone_hash( $phone ) : $this->crypto->email_hash( $email );
		try {
			$recipient = '' === $email ? $subject : $this->crypto->email_limit_hash( $email );
			if ( $this->limiter->hit( $recipient, 'early_access_contact', DAY_IN_SECONDS ) > 3 ) {
				return 'ok';
			}
			$row = $this->find( 'subject_hash', $subject );
			if ( null === $row ) {
				$this->save( $subject, $email, $phone, $ip );
				$row = $this->find( 'subject_hash', $subject );
			}
			if ( null === $row ) {
				return 'unavailable';
			}
			if ( '' !== $email && null === $row['email_confirmed_at'] ) {
				$payload = $row['id'] . '.' . ( time() + DAY_IN_SECONDS );
				$token   = $payload . '.' . $this->crypto->key_hash( 'early-access-confirm', $payload . '.' . $subject );
				$url     = add_query_arg( 't', $token, rest_url( 'aralia/v1/early-access/confirm' ) );
				$this->brevo->send_email( $email, 'Confirma tu registro en Aralía', '<p><a href="' . esc_url( $url ) . '">Confirmar acceso anticipado</a></p>', 'Confirma tu acceso anticipado: ' . $url );
			}
		} catch ( \RuntimeException $e ) {
			return 'unavailable';
		}
		return 'ok';
	}

	/**
	 * Confirma el correo una sola vez.
	 *
	 * @param string $token Credencial del enlace.
	 * @return bool
	 */
	public function confirm( string $token ): bool {
		global $wpdb;
		if ( 1 !== preg_match( '/^([1-9][0-9]{0,17})\.([0-9]{10})\.([a-f0-9]{64})$/D', $token, $parts ) || (int) $parts[2] < time() ) {
			return false;
		}
		$id  = (int) $parts[1];
		$row = $this->find( 'id', $parts[1] );
		if ( null === $row || empty( $row['email_enc'] ) || ! hash_equals( $this->crypto->key_hash( 'early-access-confirm', $parts[1] . '.' . $parts[2] . '.' . $row['subject_hash'] ), $parts[3] ) ) {
			return false;
		}
		$tables = Migrator::tables();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tablas propias y parámetros preparados.
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$tables['early_access']}` AS e INNER JOIN `{$tables['consents']}` AS c ON e.consent_id = c.id
				SET e.email_confirmed_at = UTC_TIMESTAMP(), e.phone_hash = NULL, e.phone_enc = NULL WHERE e.id = %d AND e.email_confirmed_at IS NULL AND e.phone_confirmed_at IS NULL AND c.revoked_at IS NULL",
				$id
			)
		);
		// phpcs:enable
		if ( 1 === $changed ) {
			do_action( 'aralia_join_early_access', $id );
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::SYNC_HOOK, array( $id, 0 ), 'aralia', true );
			}
		}
		return false !== $changed && ( 1 === $changed || null !== ( $this->find( 'id', $parts[1] )['email_confirmed_at'] ?? null ) );
	}

	/**
	 * Replica un correo confirmado en la lista de Brevo.
	 *
	 * @param int $id Registro.
	 * @param int $attempt Intento actual.
	 */
	public function sync( int $id, int $attempt ): void {
		global $wpdb;
		$list = $this->list_id ?? ( defined( 'ARALIA_BREVO_EARLY_ACCESS_LIST_ID' ) ? (int) constant( 'ARALIA_BREVO_EARLY_ACCESS_LIST_ID' ) : 0 );
		$row  = $this->find( 'id', (string) $id );
		if ( null === $row || empty( $row['email_confirmed_at'] ) || ! empty( $row['brevo_synced_at'] ) || empty( $row['email_enc'] ) ) {
			return;
		}
		try {
			$email = $this->crypto->decrypt( $row['email_enc'] );
			if ( ! ( new Consents( $this->crypto ) )->is_active( 'email', $email, 'early_access' ) ) {
				return;
			}
			if ( $this->brevo->add_to_list( $email, $list ) ) {
				$wpdb->update( Migrator::tables()['early_access'], array( 'brevo_synced_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Tabla propia.
				return;
			}
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		if ( $attempt < 5 && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + HOUR_IN_SECONDS * ( $attempt + 1 ), self::SYNC_HOOK, array( $id, $attempt + 1 ), 'aralia', true );
		}
	}

	/**
	 * Lee un registro por una de sus dos claves.
	 *
	 * @param string $key Clave.
	 * @param string $value Valor.
	 * @return array<string,string|null>|null
	 */
	private function find( string $key, string $value ): ?array {
		global $wpdb;
		$table = Migrator::tables()['early_access'];
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tabla propia y clave de lista cerrada.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE %i = %s", 'id' === $key ? 'id' : 'subject_hash', $value ), ARRAY_A );
		// phpcs:enable
	}

	/**
	 * Guarda el permiso y la solicitud, descartando permisos de intentos duplicados.
	 *
	 * @param string $subject Huella.
	 * @param string $email Correo.
	 * @param string $phone Celular.
	 * @param string $ip IP.
	 */
	private function save( string $subject, string $email, string $phone, string $ip ): void {
		\Aralia\Database\AtomicWrite::write(
			function () use ( $subject, $email, $phone, $ip ): int {
				global $wpdb;
				$tables  = Migrator::tables();
				$consent = ( new Consents( $this->crypto ) )->grant( '' === $email ? 'phone' : 'email', '' === $email ? $phone : $email, 'early_access', 'v1', 'portada', $ip );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tablas propias y parámetros preparados.
				return (int) $wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO `{$tables['early_access']}` (subject_hash, phone_hash, email_enc, phone_enc, consent_id, created_at)
						VALUES (%s, NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''), %d, UTC_TIMESTAMP())",
						$subject,
						'' === $phone ? '' : $this->crypto->phone_hash( $phone ),
						'' === $email ? '' : $this->crypto->encrypt( $email ),
						'' === $phone ? '' : $this->crypto->encrypt( $phone ),
						$consent
					)
				);
				// phpcs:enable
			}
		);
	}

	/** Elimina solicitudes sin confirmar después de siete días y conserva la prueba del consentimiento. */
	public static function purge_unconfirmed(): int {
		global $wpdb;
		$tables = Migrator::tables();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tablas propias sin caché.
		$revoked = $wpdb->query(
			"UPDATE `{$tables['consents']}` AS c INNER JOIN `{$tables['early_access']}` AS e ON e.consent_id = c.id
			SET c.revoked_at = COALESCE(c.revoked_at, UTC_TIMESTAMP()), c.contact_enc = NULL
			WHERE e.email_confirmed_at IS NULL AND e.phone_confirmed_at IS NULL AND e.created_at < UTC_TIMESTAMP() - INTERVAL 7 DAY"
		);
		if ( false === $revoked ) {
			return 0;
		}
		return (int) $wpdb->query(
			"DELETE e FROM `{$tables['early_access']}` AS e INNER JOIN `{$tables['consents']}` AS c ON e.consent_id = c.id
			WHERE c.revoked_at IS NOT NULL AND e.email_confirmed_at IS NULL AND e.phone_confirmed_at IS NULL AND e.created_at < UTC_TIMESTAMP() - INTERVAL 7 DAY"
		);
		// phpcs:enable
	}
}

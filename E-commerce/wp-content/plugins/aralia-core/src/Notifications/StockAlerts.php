<?php
/**
 * «Avísame cuando vuelva»: registro y doble confirmación (T094, FR-008, FR-063, R-09, R-12).
 *
 * @package Aralia
 */

namespace Aralia\Notifications;

use Aralia\Database\Migrator;
use Aralia\Notifications\Emails\Templates;
use Aralia\Privacy\Consents;
use Aralia\Privacy\Crypto;
use Aralia\Security\RateLimiter;
use Aralia\Security\RateLimitUnavailable;

defined( 'ABSPATH' ) || exit;

/**
 * El aviso se guarda SIN confirmar y solo se notificará (T132) cuando el contacto lo confirme: por correo con un enlace de un solo uso y por celular con
 * un código de 6 dígitos que se manda ANTES de cualquier otro SMS. De las credenciales solo se guarda su HMAC. La respuesta no revela si el aviso ya
 * existía. Como un formulario público puede usarse para mandar correos o SMS a un tercero, hay topes por IP, por destinatario y por intentos del código.
 */
final class StockAlerts {

	public const CONSENT_VERSION = 'v1';
	public const EMAIL_TTL       = DAY_IN_SECONDS;
	public const SMS_TTL         = 10 * MINUTE_IN_SECONDS;
	public const MAX_ATTEMPTS    = 5;
	public const IP_PER_HOUR     = 10;
	public const CONTACT_PER_DAY = 3;
	public const UNCONFIRMED_TTL = 7 * DAY_IN_SECONDS;

	/**
	 * Cripto.
	 *
	 * @var Crypto
	 */
	private Crypto $crypto;

	/**
	 * Limitador.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

	/**
	 * Cliente de Brevo.
	 *
	 * @var BrevoClient
	 */
	private BrevoClient $brevo;

	/**
	 * Consentimientos.
	 *
	 * @var Consents
	 */
	private Consents $consents;

	/**
	 * Constructor.
	 *
	 * @param Crypto      $crypto   Cripto.
	 * @param RateLimiter $limiter  Limitador.
	 * @param BrevoClient $brevo    Cliente de correo y SMS.
	 * @param Consents    $consents Consentimientos.
	 */
	public function __construct( Crypto $crypto, RateLimiter $limiter, BrevoClient $brevo, Consents $consents ) {
		$this->crypto   = $crypto;
		$this->limiter  = $limiter;
		$this->brevo    = $brevo;
		$this->consents = $consents;
	}

	/**
	 * Registra el aviso y manda el enlace o el código de confirmación.
	 *
	 * @param int    $product_id   Producto.
	 * @param int    $variation_id Variación (0 si no hay).
	 * @param string $channel      `email` | `sms`.
	 * @param string $contact      Correo o celular.
	 * @param string $ip           IP de quien lo pide.
	 * @return string `ok` | `invalid_contact` | `invalid_product` | `in_stock` | `rate_limited` | `unavailable`.
	 */
	public function request( int $product_id, int $variation_id, string $channel, string $contact, string $ip ): string {
		if ( ! in_array( $channel, array( 'email', 'sms' ), true ) ) {
			return 'invalid_contact';
		}
		try {
			$normalized = 'email' === $channel ? Crypto::normalize_email( $contact ) : Crypto::normalize_phone( $contact );
			$subject    = 'email' === $channel ? $this->crypto->email_hash( $normalized ) : $this->crypto->phone_hash( $normalized );
		} catch ( \InvalidArgumentException $e ) {
			unset( $e );
			return 'invalid_contact';
		}
		if ( 'email' === $channel && ! is_email( $normalized ) ) {
			return 'invalid_contact';
		}
		$piece = $this->sold_out_piece( $product_id, $variation_id );
		if ( is_string( $piece ) ) {
			return $piece;
		}
		try {
			// Tope por IP y por destinatario: el formulario no sirve para llenar de mensajes a un tercero.
			if ( $this->limiter->hit( $this->crypto->ip_key( $ip ), 'stock_alert', HOUR_IN_SECONDS ) > self::IP_PER_HOUR
				|| $this->limiter->hit( $this->crypto->key_hash( 'alert-contact', $subject ), 'stock_alert_c', DAY_IN_SECONDS ) > self::CONTACT_PER_DAY ) {
				return 'rate_limited';
			}
		} catch ( \InvalidArgumentException | RateLimitUnavailable $e ) {
			unset( $e );
			return 'unavailable'; // Falla cerrado: sin contadores no se manda nada.
		}
		$row = $this->find( $product_id, $variation_id, $subject );
		if ( null !== $row && null !== $row['confirmed_at'] ) {
			return 'ok'; // Ya confirmado: sin mensajes y sin revelarlo.
		}
		$row_id = $row['id'] ?? 0;
		if ( null === $row ) {
			$row_id = \Aralia\Database\AtomicWrite::write(
				function () use ( $product_id, $variation_id, $subject, $channel, $normalized, $ip ): int {
					$consent_id = $this->consents->grant( 'email' === $channel ? 'email' : 'phone', $normalized, 'stock_alert', self::CONSENT_VERSION, 'ficha', $ip );
					return $this->insert( $product_id, $variation_id, $subject, $channel, $normalized, $consent_id );
				}
			);
			if ( 0 === $row_id ) {
				// Si otra solicitud lo registró mientras tanto, se deshizo nuestro consentimiento.
				$row    = $this->find( $product_id, $variation_id, $subject );
				$row_id = $row['id'] ?? 0;
			}
		}
		if ( $row_id <= 0 ) {
			return 'unavailable';
		}
		$this->send_confirmation( $row_id, $channel, $normalized, $subject, $piece );
		return 'ok';
	}

	/**
	 * Confirma por el enlace del correo (un solo uso).
	 *
	 * @param string $token Valor del enlace.
	 * @return bool
	 */
	public function confirm_email( string $token ): bool {
		global $wpdb;
		if ( 1 !== preg_match( '/^[a-f0-9]{48}$/', $token ) ) {
			return false;
		}
		$table = Migrator::tables()['stock_alerts'];
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET confirmed_at = UTC_TIMESTAMP(), confirm_hash = NULL, confirm_expires_at = NULL WHERE channel = 'email' AND confirmed_at IS NULL AND confirm_hash = %s AND confirm_expires_at > UTC_TIMESTAMP()",
				$this->crypto->key_hash( 'alert-token', $token )
			)
		);
		// phpcs:enable
		return 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * Confirma con el código del SMS (con tope de intentos fallidos).
	 *
	 * @param int    $product_id   Producto.
	 * @param int    $variation_id Variación.
	 * @param string $phone        Celular.
	 * @param string $code         Código de 6 dígitos.
	 * @return bool
	 */
	public function confirm_sms( int $product_id, int $variation_id, string $phone, string $code ): bool {
		global $wpdb;
		if ( 1 !== preg_match( '/^\d{6}$/', $code ) ) {
			return false;
		}
		try {
			$subject = $this->crypto->phone_hash( $phone );
		} catch ( \InvalidArgumentException $e ) {
			unset( $e );
			return false;
		}
		$row = $this->find( $product_id, $variation_id, $subject );
		if ( null === $row || 'sms' !== $row['channel'] || null !== $row['confirmed_at'] || null === $row['confirm_hash'] ) {
			return false;
		}
		$table = Migrator::tables()['stock_alerts'];
		// El intento se cuenta ANTES de comparar y de forma atómica: nadie adivina el código en paralelo.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET confirm_attempts = confirm_attempts + 1 WHERE id = %d AND confirmed_at IS NULL AND confirm_hash = %s AND confirm_expires_at > UTC_TIMESTAMP() AND confirm_attempts < %d", $row['id'], $row['confirm_hash'], self::MAX_ATTEMPTS ) );
		if ( 1 !== (int) $wpdb->rows_affected ) {
			return false;
		}
		if ( ! hash_equals( (string) $row['confirm_hash'], $this->crypto->key_hash( 'alert-code', $subject . '|' . $code ) ) ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET confirmed_at = UTC_TIMESTAMP(), confirm_hash = NULL, confirm_expires_at = NULL WHERE id = %d AND confirmed_at IS NULL AND confirm_hash = %s AND confirm_expires_at > UTC_TIMESTAMP()", $row['id'], $row['confirm_hash'] ) );
		// phpcs:enable
		return 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * Cancela únicamente el aviso SMS identificado por su enlace firmado.
	 *
	 * @param string $token Identificador y firma del aviso.
	 * @return bool
	 */
	public function unsubscribe_sms( string $token ): bool {
		global $wpdb;
		if ( 1 !== preg_match( '/^([1-9][0-9]{0,17})\.([a-f0-9]{64})$/D', $token, $parts )
			|| ! hash_equals( $this->crypto->key_hash( 'alert-sms-unsubscribe', $parts[1] ), $parts[2] ) ) {
			return false;
		}
		$id     = (int) $parts[1];
		$tables = Migrator::tables();
		return 1 === \Aralia\Database\AtomicWrite::write(
			static function () use ( $wpdb, $id, $tables ): int {
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$consent = $wpdb->get_var( $wpdb->prepare( "SELECT consent_id FROM `{$tables['stock_alerts']}` WHERE id = %d AND channel = 'sms' FOR UPDATE", $id ) );
				if ( null === $consent ) {
					return '' === $wpdb->last_error ? 1 : 0;
				}
				if ( false === $wpdb->query( $wpdb->prepare( "UPDATE `{$tables['consents']}` SET revoked_at = UTC_TIMESTAMP() WHERE id = %d AND revoked_at IS NULL", (int) $consent ) ) ) {
					return 0;
				}
				return 1 === $wpdb->query( $wpdb->prepare( "DELETE FROM `{$tables['stock_alerts']}` WHERE id = %d", $id ) ) ? 1 : 0;
				// phpcs:enable
			}
		);
	}

	/**
	 * Limpieza diaria: los avisos sin confirmar tras 7 días se borran y su consentimiento se revoca (los notificados ya los purga `Maintenance` a los 90).
	 *
	 * @return int Filas borradas.
	 */
	public static function purge_unconfirmed(): int {
		global $wpdb;
		$table    = Migrator::tables()['stock_alerts'];
		$consents = Migrator::tables()['consents'];
		return \Aralia\Database\AtomicWrite::write(
			static function () use ( $wpdb, $table, $consents ): int {
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, consent_id FROM `{$table}` WHERE confirmed_at IS NULL AND notified_at IS NULL AND created_at < UTC_TIMESTAMP() - INTERVAL %d SECOND ORDER BY created_at, id LIMIT 1000 FOR UPDATE", self::UNCONFIRMED_TTL ), ARRAY_A );
				if ( ! $rows ) {
					return 0;
				}
				$alert_ids   = implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) );
				$consent_ids = implode( ',', array_map( 'intval', array_column( $rows, 'consent_id' ) ) );
				if ( false === $wpdb->query( "UPDATE `{$consents}` SET revoked_at = UTC_TIMESTAMP() WHERE id IN ({$consent_ids}) AND revoked_at IS NULL" ) ) {
					return 0;
				}
				$deleted = $wpdb->query( "DELETE FROM `{$table}` WHERE id IN ({$alert_ids})" );
				// phpcs:enable
				return count( $rows ) === $deleted ? $deleted : 0;
			}
		);
	}

	/**
	 * La pieza pedida, si existe, está publicada y está agotada; si no, el motivo.
	 *
	 * @param int $product_id   Producto.
	 * @param int $variation_id Variación.
	 * @return \WC_Product|string
	 */
	private function sold_out_piece( int $product_id, int $variation_id ) {
		$product = wc_get_product( $variation_id > 0 ? $variation_id : $product_id );
		$parent  = $variation_id > 0 ? wc_get_product( $product_id ) : $product;
		if ( ! $product instanceof \WC_Product || ! $parent instanceof \WC_Product || 'publish' !== get_post_status( $product_id )
			|| ( $variation_id > 0 && ( ! $product instanceof \WC_Product_Variation || $product->get_parent_id() !== $product_id ) ) ) {
			return 'invalid_product';
		}
		if ( $product->is_in_stock() ) {
			return 'in_stock';
		}
		return $parent;
	}

	/**
	 * Fila del aviso.
	 *
	 * @param int    $product_id   Producto.
	 * @param int    $variation_id Variación.
	 * @param string $subject      Huella del contacto.
	 * @return array{id:int,channel:string,confirmed_at:?string,confirm_hash:?string,confirm_expires_at:?string}|null
	 */
	private function find( int $product_id, int $variation_id, string $subject ): ?array {
		global $wpdb;
		$table = Migrator::tables()['stock_alerts'];
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, channel, confirmed_at, confirm_hash, confirm_expires_at FROM `{$table}` WHERE product_id = %d AND variation_id = %d AND subject_hash = %s", $product_id, $variation_id, $subject ), ARRAY_A );
		// phpcs:enable
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'id'                 => (int) $row['id'],
			'channel'            => (string) $row['channel'],
			'confirmed_at'       => null === $row['confirmed_at'] ? null : (string) $row['confirmed_at'],
			'confirm_hash'       => null === $row['confirm_hash'] ? null : (string) $row['confirm_hash'],
			'confirm_expires_at' => null === $row['confirm_expires_at'] ? null : (string) $row['confirm_expires_at'],
		);
	}

	/**
	 * Inserta el aviso sin confirmar.
	 *
	 * @param int    $product_id   Producto.
	 * @param int    $variation_id Variación.
	 * @param string $subject      Huella.
	 * @param string $channel      Canal.
	 * @param string $contact      Contacto normalizado (se cifra).
	 * @param int    $consent_id   Consentimiento.
	 * @return int Id de la fila (0 si no se pudo).
	 */
	private function insert( int $product_id, int $variation_id, string $subject, string $channel, string $contact, int $consent_id ): int {
		global $wpdb;
		$table = Migrator::tables()['stock_alerts'];
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO `{$table}` (product_id, variation_id, subject_hash, channel, contact_enc, consent_id, created_at) VALUES (%d, %d, %s, %s, %s, %d, UTC_TIMESTAMP())",
				$product_id,
				$variation_id,
				$subject,
				$channel,
				$this->crypto->encrypt( $contact ),
				$consent_id
			)
		);
		// phpcs:enable
		return 1 === $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Genera una credencial nueva (invalida la anterior) y la manda.
	 *
	 * @param int         $row_id  Fila.
	 * @param string      $channel Canal.
	 * @param string      $contact Contacto normalizado.
	 * @param string      $subject Huella.
	 * @param \WC_Product $piece   Pieza (para el texto).
	 * @return void
	 */
	private function send_confirmation( int $row_id, string $channel, string $contact, string $subject, \WC_Product $piece ): void {
		global $wpdb;
		$table = Migrator::tables()['stock_alerts'];
		if ( 'email' === $channel ) {
			$secret = bin2hex( random_bytes( 24 ) );
			$hash   = $this->crypto->key_hash( 'alert-token', $secret );
			$ttl    = self::EMAIL_TTL;
		} else {
			$secret = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
			$hash   = $this->crypto->key_hash( 'alert-code', $subject . '|' . $secret );
			$ttl    = self::SMS_TTL;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET confirm_hash = %s, confirm_expires_at = UTC_TIMESTAMP() + INTERVAL %d SECOND, confirm_attempts = 0 WHERE id = %d AND confirmed_at IS NULL", $hash, $ttl, $row_id ) );
		// phpcs:enable
		if ( 1 !== (int) $wpdb->rows_affected ) {
			return;
		}
		if ( 'email' === $channel ) {
			$mail = Templates::render(
				'stock_alert_confirm',
				array(
					'piece'   => wp_strip_all_tags( $piece->get_name() ),
					'cta_url' => add_query_arg( 't', $secret, rest_url( 'aralia/v1/stock-alert/confirm' ) ),
				)
			);
			$sent = null !== $mail && $this->brevo->send_email( $contact, $mail['subject'], $mail['html'], $mail['text'] );
		} else {
			$unsubscribe = add_query_arg( 'u', $row_id . '.' . $this->crypto->key_hash( 'alert-sms-unsubscribe', (string) $row_id ), rest_url( 'aralia/v1/stock-alert/confirm' ) );
			$sent        = $this->brevo->send_sms( $contact, 'Aralía: tu código para el aviso es ' . $secret . '. Vence en 10 minutos. Baja de este aviso: ' . $unsubscribe );
		}
		if ( ! $sent ) {
			do_action( 'aralia_alert', 'mail_failed', 'aviso de stock sin confirmar ' . $row_id );
		}
	}
}

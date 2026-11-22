<?php
/**
 * Correos (y SMS) del pago: Pedido recibido, Pago aprobado, Pago rechazado y Reserva vencida (T070, FR-062, FR-063).
 *
 * @package Aralia
 */

namespace Aralia\Notifications;

use Aralia\Notifications\Emails\Templates;
use Aralia\Orders\StateMachine;
use Aralia\Orders\Statuses;
use Aralia\Privacy\Consents;

defined( 'ABSPATH' ) || exit;

/**
 * Los ganchos de transición SOLO encolan (Action Scheduler): corren con el candado del pedido tomado, así que aquí no hay `OrderLock` ni HTTP
 * síncrono. El envío ocurre en `aralia_send_order_mail`, que vuelve a comprobar el estado del pedido (un correo en cola no debe salir si el pedido
 * cambió), es idempotente por pedido y tipo con una RESERVA atómica antes de enviar (fila en `wp_options`: `INSERT IGNORE`; dos entregas simultáneas no
 * duplican ni el correo ni el SMS) y se reintenta hasta 3 veces solo ante fallos transitorios (Brevo caído); un fallo permanente (sin llave,
 * correo inválido, plantilla sin enlace) no se reintenta y avisa con `mail_failed`. Entrega «al menos una vez»: si el proceso cae entre el envío y la
 * marca, el reintento puede repetir ese correo.
 */
final class PaymentMail {

	public const HOOK         = 'aralia_send_order_mail';
	public const GROUP        = 'aralia';
	public const CLAIM_PREFIX = 'aralia_mail_';
	public const CLAIM_TTL    = 600;
	public const MAX_ATTEMPTS = 3;

	/**
	 * Cliente de Brevo.
	 *
	 * @var BrevoClient
	 */
	private BrevoClient $brevo;

	/**
	 * Consentimientos (null si faltan las llaves de privacidad: entonces nunca se envían SMS).
	 *
	 * @var Consents|null
	 */
	private ?Consents $consents;

	/**
	 * Constructor.
	 *
	 * @param BrevoClient   $brevo    Cliente.
	 * @param Consents|null $consents Consentimientos.
	 */
	public function __construct( BrevoClient $brevo, ?Consents $consents ) {
		$this->brevo    = $brevo;
		$this->consents = $consents;
	}

	/**
	 * Engancha los disparadores y el envío.
	 *
	 * @return void
	 */
	public function register(): void {
		// Prioridad 20: después de StockOnCreate (5), así el correo nunca sale de un pedido que no pudo reservar stock.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_created' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_created_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_paid' ), 20, 1 );
		add_action( 'aralia_payment_declined', array( $this, 'on_declined' ), 10, 2 );
		add_action( 'aralia_order_expired', array( $this, 'on_expired' ), 10, 1 );
		add_action( self::HOOK, array( $this, 'deliver' ), 10, 4 );
	}

	/**
	 * Checkout clásico.
	 *
	 * @param mixed $order_id Pedido.
	 * @return void
	 */
	public function on_created( $order_id ): void {
		$this->enqueue( (int) $order_id, 'received' );
	}

	/**
	 * Store API.
	 *
	 * @param mixed $order Pedido.
	 * @return void
	 */
	public function on_created_order( $order ): void {
		if ( $order instanceof \WC_Order ) {
			$this->enqueue( $order->get_id(), 'received' );
		}
	}

	/**
	 * Pedido pagado (también el aprobado tardío que vuelve a `processing`).
	 *
	 * @param mixed $order_id Pedido.
	 * @return void
	 */
	public function on_paid( $order_id ): void {
		$this->enqueue( (int) $order_id, 'approved' );
	}

	/**
	 * Intento rechazado: un correo por referencia (cada intento rechazado es uno distinto).
	 *
	 * @param mixed $order_id  Pedido.
	 * @param mixed $reference Referencia del intento.
	 * @return void
	 */
	public function on_declined( $order_id, $reference = '' ): void {
		$this->enqueue( (int) $order_id, 'declined', (string) $reference );
	}

	/**
	 * Reserva vencida.
	 *
	 * @param mixed $order_id Pedido.
	 * @return void
	 */
	public function on_expired( $order_id ): void {
		$this->enqueue( (int) $order_id, 'expired' );
	}

	/**
	 * Encola el envío (nunca envía aquí).
	 *
	 * @param int    $order_id Pedido.
	 * @param string $kind     Tipo.
	 * @param string $ref      Referencia del intento (solo `declined`).
	 * @return void
	 */
	private function enqueue( int $order_id, string $kind, string $ref = '' ): void {
		if ( $order_id <= 0 || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		$ref = substr( preg_replace( '/[^A-Za-z0-9_-]/', '', $ref ) ?? '', 0, 32 );
		try {
			// La reserva atómica de `deliver` hace inofensivo un duplicado; esta comprobación solo evita llenar la cola.
			foreach ( range( 1, self::MAX_ATTEMPTS ) as $attempt ) {
				if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, array( $order_id, $kind, $ref, $attempt ), self::GROUP ) ) {
					return;
				}
			}
			as_enqueue_async_action( self::HOOK, array( $order_id, $kind, $ref, 1 ), self::GROUP );
		} catch ( \Throwable $e ) {
			// Un fallo al encolar nunca debe romper la transición del pago que lo dispara (el guard respondería 500 y WooCommerce solo deja una nota).
			error_log( '[aralia] correo no encolado: ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			do_action( 'aralia_alert', 'mail_failed', 'pedido ' . $order_id . ' sin encolar' );
		}
	}

	/**
	 * Envía el correo (y el SMS de «Pago aprobado» si la clienta lo aceptó). Callback de Action Scheduler.
	 *
	 * @param mixed $order_id Pedido.
	 * @param mixed $kind     Tipo.
	 * @param mixed $ref      Referencia (solo `declined`).
	 * @param mixed $attempt  Intento (1 a MAX_ATTEMPTS).
	 * @return void
	 */
	public function deliver( $order_id, $kind = '', $ref = '', $attempt = 1 ): void {
		$order_id = (int) $order_id;
		$kind     = (string) $kind;
		$ref      = (string) $ref;
		$attempt  = max( 1, (int) $attempt );
		try {
			$this->process( $order_id, $kind, $ref, $attempt );
		} catch ( \Throwable $e ) {
			// Una excepción es un fallo transitorio más: se libera lo reservado, se reintenta y, al agotar, se avisa (Action Scheduler no reintenta solo).
			error_log( '[aralia] correo con error: ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$this->fail( $order_id, $kind, $ref, $attempt, true );
		}
	}

	/**
	 * Cuerpo de `deliver`.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $kind     Tipo.
	 * @param string $ref      Referencia.
	 * @param int    $attempt  Intento.
	 * @return void
	 */
	private function process( int $order_id, string $kind, string $ref, int $attempt ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! in_array( $kind, Templates::KINDS, true ) || ! $this->is_wompi( $order ) || ! $this->still_applies( $order, $kind ) ) {
			return;
		}
		$key = 'declined' === $kind ? 'declined:' . $ref : $kind;
		if ( $this->claim( $order_id, $key ) ) {
			$result = $this->send_email( $order, $kind );
			if ( 'sent' !== $result ) {
				$this->release( $order_id, $key );
				$this->fail( $order_id, $kind, $ref, $attempt, 'transient' === $result );
				return; // El SMS espera a que el correo salga.
			}
			$this->mark_sent( $order_id, $key );
		}
		if ( 'approved' === $kind && $this->claim( $order_id, 'approved_sms' ) ) {
			$sms = $this->send_sms( $order );
			if ( 'sent' === $sms ) {
				$this->mark_sent( $order_id, 'approved_sms' );
			} else {
				$this->release( $order_id, 'approved_sms' );
				if ( 'failed' === $sms ) {
					$this->fail( $order_id, $kind, $ref, $attempt, true ); // Sin consentimiento (`skip`) no es un fallo: simplemente no hay SMS.
				}
			}
		}
	}

	/**
	 * Fallo de envío: reintenta si es transitorio y queda intentos; si no, avisa una vez por hora (`mail_failed`).
	 *
	 * @param int    $order_id  Pedido.
	 * @param string $kind      Tipo.
	 * @param string $ref       Referencia.
	 * @param int    $attempt   Intento actual.
	 * @param bool   $transient ¿Puede arreglarse reintentando?
	 * @return void
	 */
	private function fail( int $order_id, string $kind, string $ref, int $attempt, bool $transient ): void {
		if ( $transient && $attempt < self::MAX_ATTEMPTS ) {
			$this->retry( $order_id, $kind, $ref, $attempt + 1 );
			return;
		}
		do_action( 'aralia_alert', 'mail_failed', 'pedido ' . $order_id . ' ' . substr( preg_replace( '/[^a-z_]/', '', $kind ) ?? '', 0, 12 ) );
	}

	/**
	 * ¿Sigue teniendo sentido el correo con el estado ACTUAL del pedido?
	 *
	 * @param \WC_Order $order Pedido.
	 * @param string    $kind  Tipo.
	 * @return bool
	 */
	private function still_applies( \WC_Order $order, string $kind ): bool {
		$status = StateMachine::stored_status( $order->get_id() );
		switch ( $kind ) {
			case 'received':
			case 'declined':
				return 'pending' === $status;
			case 'approved':
				return in_array( $status, Statuses::PAID, true );
			case 'expired':
				// «Volver a mi carrito» ya canceló el pedido a petición de la clienta: no se le avisa de lo que ella misma hizo.
				return 'cancelled' === $status && 'order_again' !== (string) $order->get_meta( '_ara_cancel_reason', true );
		}
		return false;
	}

	/**
	 * Arma y envía el correo.
	 *
	 * @param \WC_Order $order Pedido.
	 * @param string    $kind  Tipo.
	 * @return string `sent` | `permanent` (no se arregla reintentando) | `transient`.
	 */
	private function send_email( \WC_Order $order, string $kind ): string {
		$to = (string) $order->get_billing_email();
		if ( ! is_email( $to ) || ! $this->brevo->is_configured() ) {
			return 'permanent';
		}
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$lines[] = wp_strip_all_tags( $item->get_name() ) . ' × ' . (int) $item->get_quantity();
			}
		}
		$mail = Templates::render(
			$kind,
			array(
				'name'    => $order->get_billing_first_name(),
				'number'  => $order->get_order_number(),
				'total'   => wp_strip_all_tags( html_entity_decode( wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ), ENT_QUOTES ) ),
				'lines'   => $lines,
				'cta_url' => $this->cta_url( $order, $kind ),
			)
		);
		if ( null === $mail ) {
			return 'permanent'; // Plantilla o enlace inválido.
		}
		return $this->brevo->send_email( $to, $mail['subject'], $mail['html'], $mail['text'] ) ? 'sent' : 'transient';
	}

	/**
	 * Enlace de la acción principal de cada correo.
	 *
	 * @param \WC_Order $order Pedido.
	 * @param string    $kind  Tipo.
	 * @return string
	 */
	private function cta_url( \WC_Order $order, string $kind ): string {
		switch ( $kind ) {
			case 'approved':
				return $order->get_checkout_order_received_url();
			case 'expired':
				// La página «Volver a mi carrito» llega con T091; el filtro permite apuntarla sin tocar esta clase.
				return (string) apply_filters(
					'aralia_order_again_url',
					add_query_arg(
						array(
							'pedido' => $order->get_id(),
							'key'    => $order->get_order_key(),
						),
						home_url( '/volver-a-mi-carrito/' )
					),
					$order
				);
			default:
				return remove_query_arg( 'pay_for_order', $order->get_checkout_payment_url( true ) ); // Igual que OrderPay::receipt_url().
		}
	}

	/**
	 * SMS de «Pago aprobado»: solo con consentimiento `sms` vigente y con enlace de baja (FR-063).
	 *
	 * @param \WC_Order $order Pedido.
	 * @return string `sent` | `skip` (sin consentimiento: no es un fallo) | `failed`.
	 */
	private function send_sms( \WC_Order $order ): string {
		$phone = (string) $order->get_billing_phone();
		if ( null === $this->consents || '' === $phone ) {
			return 'skip';
		}
		try {
			if ( ! $this->consents->is_active( 'phone', $phone, 'sms' ) ) {
				return 'skip';
			}
		} catch ( \Throwable $e ) {
			unset( $e );
			return 'skip'; // Celular inválido o sin llaves: sin prueba de consentimiento no hay SMS.
		}
		$text = 'Aralía: tu pago del pedido #' . $order->get_order_number() . ' fue aprobado. Baja de SMS: ' . SmsUnsubscribe::url( $order->get_id() );
		return $this->brevo->send_sms( $phone, $text ) ? 'sent' : 'failed';
	}

	/**
	 * Reintenta más tarde.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $kind     Tipo.
	 * @param string $ref      Referencia.
	 * @param int    $attempt  Número del próximo intento.
	 * @return void
	 */
	private function retry( int $order_id, string $kind, string $ref, int $attempt ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 5 * MINUTE_IN_SECONDS * $attempt, self::HOOK, array( $order_id, $kind, $ref, $attempt ), self::GROUP );
		}
	}

	/**
	 * ¿Es un pedido de Wompi?
	 *
	 * @param \WC_Order $order Pedido.
	 * @return bool
	 */
	private function is_wompi( \WC_Order $order ): bool {
		return 'wompi' === (string) $order->get_payment_method();
	}

	/**
	 * Reserva atómica del envío: solo una entrega gana (`INSERT IGNORE`); una reserva sin terminar se roba pasado CLAIM_TTL (el proceso murió).
	 * Una clave ya enviada (`sent`) nunca se vuelve a reservar.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key      Clave del envío.
	 * @return bool
	 */
	private function claim( int $order_id, string $key ): bool {
		global $wpdb;
		$name  = self::claim_name( $order_id, $key );
		$value = 'p:' . time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
		$got = 1 === (int) $wpdb->rows_affected;
		if ( ! $got ) {
			$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( 0 === strpos( $held, 'p:' ) && time() - (int) substr( $held, 2 ) > self::CLAIM_TTL ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $name, $held ) );
				$got = 1 === (int) $wpdb->rows_affected;
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( $name, 'options' );
		return $got;
	}

	/**
	 * Marca el envío como hecho.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key      Clave del envío.
	 * @return void
	 */
	private function mark_sent( int $order_id, string $key ): void {
		global $wpdb;
		$name = self::claim_name( $order_id, $key );
		$wpdb->update( $wpdb->options, array( 'option_value' => 'sent:' . time() ), array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Suelta una reserva que no llegó a enviar (para que el reintento la tome).
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key      Clave del envío.
	 * @return void
	 */
	private function release( int $order_id, string $key ): void {
		global $wpdb;
		$name = self::claim_name( $order_id, $key );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", $name, 'p:%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Nombre de la fila de reserva (acotado: el nombre de una opción admite 191 caracteres).
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key      Clave del envío.
	 * @return string
	 */
	public static function claim_name( int $order_id, string $key ): string {
		return self::CLAIM_PREFIX . $order_id . '_' . substr( md5( $key ), 0, 16 );
	}
}

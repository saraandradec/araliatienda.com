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
 * cambió), es idempotente por pedido y tipo (`_ara_mail_sent`) y se reintenta hasta 3 veces si Brevo falla.
 */
final class PaymentMail {

	public const HOOK         = 'aralia_send_order_mail';
	public const GROUP        = 'aralia';
	public const META_SENT    = '_ara_mail_sent';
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
		$ref  = substr( preg_replace( '/[^A-Za-z0-9_-]/', '', $ref ) ?? '', 0, 32 );
		$args = array( $order_id, $kind, $ref, 1 );
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
			return;
		}
		as_enqueue_async_action( self::HOOK, $args, self::GROUP );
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
		$order    = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! in_array( $kind, Templates::KINDS, true ) || ! $this->is_wompi( $order ) || ! $this->still_applies( $order, $kind ) ) {
			return;
		}
		$key = 'declined' === $kind ? 'declined:' . $ref : $kind;
		if ( ! $this->was_sent( $order, $key ) ) {
			if ( $this->send_email( $order, $kind ) ) {
				$this->mark_sent( $order, $key );
			} elseif ( $attempt < self::MAX_ATTEMPTS ) {
				$this->retry( $order_id, $kind, $ref, $attempt + 1 );
				return; // El SMS espera a que el correo salga.
			} else {
				do_action( 'aralia_alert', 'payment_mismatch', 'correo no enviado: pedido ' . $order_id );
				return;
			}
		}
		if ( 'approved' === $kind && ! $this->was_sent( $order, 'approved_sms' ) && $this->send_sms( $order ) ) {
			$this->mark_sent( $order, 'approved_sms' );
		}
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
	 * @return bool
	 */
	private function send_email( \WC_Order $order, string $kind ): bool {
		$to = (string) $order->get_billing_email();
		if ( ! is_email( $to ) ) {
			return false;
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
		return null !== $mail && $this->brevo->send_email( $to, $mail['subject'], $mail['html'], $mail['text'] );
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
	 * @return bool
	 */
	private function send_sms( \WC_Order $order ): bool {
		$phone = (string) $order->get_billing_phone();
		if ( null === $this->consents || '' === $phone ) {
			return false;
		}
		try {
			if ( ! $this->consents->is_active( 'phone', $phone, 'sms' ) ) {
				return false;
			}
		} catch ( \Throwable $e ) {
			unset( $e );
			return false; // Celular inválido o sin llaves: sin prueba de consentimiento no hay SMS.
		}
		$text = 'Aralía: tu pago del pedido #' . $order->get_order_number() . ' fue aprobado. Baja de SMS: ' . SmsUnsubscribe::url( $order->get_id() );
		return $this->brevo->send_sms( $phone, $text );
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
		return 0 === strpos( (string) $order->get_payment_method(), 'wompi' );
	}

	/**
	 * ¿Ya se envió este correo?
	 *
	 * @param \WC_Order $order Pedido.
	 * @param string    $key   Clave del envío.
	 * @return bool
	 */
	private function was_sent( \WC_Order $order, string $key ): bool {
		$sent = $order->get_meta( self::META_SENT, true );
		return is_array( $sent ) && in_array( $key, $sent, true );
	}

	/**
	 * Marca el envío (sobre el pedido recargado, para no pisar otros cambios).
	 *
	 * @param \WC_Order $order Pedido.
	 * @param string    $key   Clave del envío.
	 * @return void
	 */
	private function mark_sent( \WC_Order $order, string $key ): void {
		$fresh = wc_get_order( $order->get_id() );
		$order = $fresh instanceof \WC_Order ? $fresh : $order;
		$sent  = $order->get_meta( self::META_SENT, true );
		$sent  = is_array( $sent ) ? $sent : array();
		if ( ! in_array( $key, $sent, true ) ) {
			$sent[] = $key;
			$order->update_meta_data( self::META_SENT, array_slice( $sent, -60 ) );
			$order->save();
		}
	}
}

<?php
/**
 * Escenarios de stock y reloj de la reserva (T068, contracts/wompi-integration.md §6, research R-06).
 *
 * T-STOCK-DOUBLECOUNT, T-STOCK-FLAGS, T-STOCK-RACE (secuencial: la concurrencia real va en E2E) y T-HOLD-TIMING con el pedido modificado.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration\Wompi;

use Aralia\Orders\Expiry;
use Aralia\Orders\PartialStock;
use Aralia\Orders\StateMachine;
use Aralia\Orders\StockOnCreate;
use Aralia\Support\Clock;
use Aralia\Tests\Support\IsolatedTestCase;
use Automattic\WooCommerce\Checkout\Helpers\ReserveStock;
use Automattic\WooCommerce\Checkout\Helpers\ReserveStockException;

final class StockScenariosTest extends IsolatedTestCase {

	/**
	 * @var int[]
	 */
	private array $orders = array();

	/**
	 * @var int[]
	 */
	private array $products = array();

	protected function set_up() {
		parent::set_up();
		remove_all_actions( 'aralia_alert' );
		remove_all_filters( 'aralia_wompi_lookup' );
		Clock::reset();
	}

	protected function tear_down() {
		Clock::reset();
		foreach ( $this->orders as $id ) {
			as_unschedule_all_actions( Expiry::HOOK, array( $id ), Expiry::GROUP );
			delete_option( 'aralia_exp_lock_' . $id );
			$o = wc_get_order( $id );
			if ( $o ) {
				$o->delete( true );
			}
		}
		foreach ( $this->products as $id ) {
			wp_delete_post( $id, true );
		}
		$this->orders   = array();
		$this->products = array();
		parent::tear_down();
	}

	private function product( int $stock ): \WC_Product_Simple {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Pieza ' . wp_rand() );
		$p->set_sku( 'SC-' . strtoupper( substr( uniqid( '', true ), -8 ) ) . wp_rand( 10, 99 ) );
		$p->set_regular_price( '10000' );
		$p->set_manage_stock( true );
		$p->set_stock_quantity( $stock );
		$p->save();
		$this->products[] = $p->get_id();
		return $p;
	}

	private function order( \WC_Product $product, int $qty ): \WC_Order {
		$order = wc_create_order();
		$order->add_product( $product, $qty );
		$order->set_payment_method( 'wompi' );
		$order->update_meta_data( '_ara_attempts', array( array( 'n' => 1, 'reference' => '1-1', 'transaction_id' => 'tx-1', 'status' => 'PENDING' ) ) );
		$order->calculate_totals();
		$order->save();
		$this->orders[] = $order->get_id();
		return $order;
	}

	private function stock( \WC_Product $p ): int {
		return (int) wc_get_product( $p->get_id() )->get_stock_quantity();
	}

	private function status( \WC_Order $o ): string {
		return wc_get_order( $o->get_id() )->get_status();
	}

	private function reserved( \WC_Product $p, int $exclude = 0 ): int {
		return (int) ( new ReserveStock() )->get_reserved_stock( wc_get_product( $p->get_id() ), $exclude );
	}

	/**
	 * T-STOCK-DOUBLECOUNT: con la reserva nativa del checkout ya tomada, tras crear el pedido (clásico o bloques) el stock baja una vez y no queda fila reservada.
	 *
	 * @dataProvider routes
	 * @param string $route Ruta de creación.
	 */
	public function test_creating_the_order_deducts_once_and_leaves_no_native_reservation( string $route ): void {
		$product = $this->product( 5 );
		$order   = $this->order( $product, 2 );
		( new ReserveStock() )->reserve_stock_for_order( $order, 30 ); // Lo que hace WooCommerce al iniciar el pago.
		$this->assertSame( 2, $this->reserved( $product ), 'La reserva nativa existe antes de crear el pedido' );

		if ( 'classic' === $route ) {
			do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), wc_get_order( $order->get_id() ) );
		} else {
			do_action( 'woocommerce_store_api_checkout_order_processed', wc_get_order( $order->get_id() ) );
		}

		$this->assertSame( 3, $this->stock( $product ), 'El stock baja una sola vez' );
		$this->assertSame( 0, $this->reserved( $product ), 'No queda fila en wc_reserved_stock: no se cuenta dos veces' );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function routes(): array {
		return array(
			'checkout clásico' => array( 'classic' ),
			'checkout de bloques' => array( 'blocks' ),
		);
	}

	/**
	 * T-STOCK-FLAGS: crear → vencer → aprobado tardío parcial (por línea) → cancelar: el stock coincide en cada paso.
	 */
	public function test_stock_matches_at_every_step_of_create_expire_partial_late_and_cancel(): void {
		$short = $this->product( 5 );
		$ok    = $this->product( 5 );
		$order = $this->order( $short, 2 );
		$order->add_product( $ok, 1 );
		$order->calculate_totals();
		$order->save();

		StockOnCreate::handle( $order );
		$this->assertSame( 3, $this->stock( $short ), 'Crear descuenta 2' );
		$this->assertSame( 4, $this->stock( $ok ), 'Crear descuenta 1' );

		add_filter( 'aralia_wompi_lookup', static fn() => 'DECLINED' );
		Clock::advance( 31 * MINUTE_IN_SECONDS );
		Expiry::run( $order->get_id() );
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertSame( 5, $this->stock( $short ), 'Vencer devuelve 2' );
		$this->assertSame( 5, $this->stock( $ok ), 'Vencer devuelve 1' );

		wc_update_product_stock( $short, 1, 'set' ); // Se vendió casi todo de esa pieza mientras tanto.
		$this->assertSame( 'ara-nostock', PartialStock::settle_late( wc_get_order( $order->get_id() ) ) );
		$this->assertSame( 1, $this->stock( $short ), 'La línea sin stock completo no descuenta nada' );
		$this->assertSame( 4, $this->stock( $ok ), 'La línea disponible sí descuenta' );
		$this->assertSame( 'ara-nostock', PartialStock::settle_late( wc_get_order( $order->get_id() ) ), 'Repetirlo no descuenta de nuevo' );
		$this->assertSame( 4, $this->stock( $ok ) );

		// Reembolso total desde la tienda con devolución de stock (ara-nostock solo puede pasar a processing o refunded).
		wp_set_current_user( (int) wp_insert_user( array( 'user_login' => 'sm' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'sm' . wp_rand() . '@example.com', 'role' => 'shop_manager' ) ) );
		$fresh = wc_get_order( $order->get_id() );
		$lines = array();
		foreach ( $fresh->get_items() as $item_id => $item ) {
			$lines[ $item_id ] = array(
				'qty'          => $item->get_quantity(),
				'refund_total' => $item->get_total(),
			);
		}
		$refund = wc_create_refund(
			array(
				'order_id'       => $fresh->get_id(),
				'amount'         => $fresh->get_total(),
				'reason'         => 'prueba',
				'line_items'     => $lines,
				'restock_items'  => true,
			)
		);
		$this->assertNotInstanceOf( \WP_Error::class, $refund );
		$this->assertSame( 'refunded', $this->status( $order ) );
		$this->assertSame( 1, $this->stock( $short ), 'El reembolso no devuelve lo que nunca se descontó' );
		$this->assertSame( 5, $this->stock( $ok ), 'El reembolso restaura exactamente lo descontado' );
		wp_set_current_user( 0 );
	}

	/**
	 * T-STOCK-RACE (secuencial): dos pedidos por la última unidad; la reserva nativa deja pasar solo al primero. La concurrencia real
	 * (dos navegadores) se repite en el E2E de staging.
	 */
	public function test_only_the_first_checkout_gets_the_last_unit(): void {
		$product = $this->product( 1 );
		$first   = $this->order( $product, 1 );
		$second  = $this->order( $product, 1 );
		$reserve = new ReserveStock();

		$reserve->reserve_stock_for_order( $first, 30 );
		$threw = false;
		try {
			$reserve->reserve_stock_for_order( $second, 30 );
		} catch ( ReserveStockException $e ) {
			unset( $e );
			$threw = true;
		}
		$this->assertTrue( $threw, 'La segunda compradora no puede reservar la última unidad' );

		StockOnCreate::handle( $first );
		$this->assertSame( 0, $this->stock( $product ), 'Se vendió la última unidad una sola vez' );
	}

	/**
	 * T-HOLD-TIMING: aunque el pedido se modifique a los 20 min (lo que reiniciaría el reloj nativo), se cancela entre los 30 y los 35 min.
	 */
	public function test_a_modified_order_is_still_cancelled_between_30_and_35_minutes(): void {
		$product = $this->product( 5 );
		$order   = $this->order( $product, 1 );
		StockOnCreate::handle( $order );
		add_filter( 'aralia_wompi_lookup', static fn() => 'DECLINED' );

		Clock::advance( 20 * MINUTE_IN_SECONDS );
		$o = wc_get_order( $order->get_id() );
		$o->add_order_note( 'Nota que modifica el pedido' );
		$o->set_customer_note( 'cambio' );
		$o->save();

		Clock::advance( 5 * MINUTE_IN_SECONDS ); // 25 min.
		Expiry::run( $order->get_id() );
		$this->assertSame( 'pending', $this->status( $order ), 'Antes de los 30 min sigue reservado' );

		Clock::advance( 6 * MINUTE_IN_SECONDS ); // 31 min.
		Expiry::run( $order->get_id() );
		$this->assertSame( 'cancelled', $this->status( $order ), 'A los 31 min se cancela aunque se tocó a los 20' );
		$this->assertSame( 5, $this->stock( $product ) );
	}
}

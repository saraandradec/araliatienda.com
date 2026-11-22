<?php
/**
 * El historial de precios se registra al guardar y el tachado solo sale con 14 días o más (T081, FR-061).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Catalog\PriceHistory;
use Aralia\Support\Clock;
use Aralia\Tests\Support\IsolatedTestCase;

final class PriceHistoryHooksTest extends IsolatedTestCase {

	/**
	 * @var int[]
	 */
	private array $products = array();

	protected function set_up() {
		parent::set_up();
		Clock::reset();
	}

	protected function tear_down() {
		Clock::reset();
		foreach ( $this->products as $id ) {
			wp_delete_post( $id, true );
		}
		$this->products = array();
		parent::tear_down();
	}

	private function product( string $price ): \WC_Product_Simple {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Pieza ' . wp_rand() );
		$p->set_regular_price( $price );
		$p->save();
		$this->products[] = $p->get_id();
		return $p;
	}

	private function reprice( int $id, string $price ): \WC_Product {
		$p = wc_get_product( $id );
		$p->set_regular_price( $price );
		$p->save();
		return wc_get_product( $id );
	}

	public function test_the_first_save_records_the_price_and_a_resave_at_the_same_price_adds_nothing(): void {
		$p = $this->product( '50000' );
		$this->assertCount( 1, wc_get_product( $p->get_id() )->get_meta( PriceHistory::META, true ) );
		$again = $this->reprice( $p->get_id(), '50000' );
		$this->assertCount( 1, $again->get_meta( PriceHistory::META, true ) );
		$this->assertNull( PriceHistory::strike_for( $again ), 'Sin precio anterior no hay tachado' );
	}

	public function test_a_drop_after_14_days_shows_the_previous_price_and_a_drop_after_5_days_does_not(): void {
		$slow = $this->product( '50000' );
		Clock::advance( 20 * DAY_IN_SECONDS );
		$this->assertSame( 50000.0, PriceHistory::strike_for( $this->reprice( $slow->get_id(), '40000' ) ) );

		Clock::reset();
		$fast = $this->product( '50000' );
		Clock::advance( 5 * DAY_IN_SECONDS );
		$this->assertNull( PriceHistory::strike_for( $this->reprice( $fast->get_id(), '40000' ) ), 'El precio anterior duró solo 5 días' );
	}

	public function test_a_price_rise_never_strikes_and_variations_keep_their_own_history(): void {
		$p = $this->product( '40000' );
		Clock::advance( 30 * DAY_IN_SECONDS );
		$this->assertNull( PriceHistory::strike_for( $this->reprice( $p->get_id(), '45000' ) ) );

		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Variable ' . wp_rand() );
		$variable->save();
		$this->products[] = $variable->get_id();
		$var              = new \WC_Product_Variation();
		$var->set_parent_id( $variable->get_id() );
		$var->set_regular_price( '30000' );
		$var->save();
		$this->assertCount( 1, wc_get_product( $var->get_id() )->get_meta( PriceHistory::META, true ) );
	}

	public function test_woocommerce_never_marks_a_product_on_sale_in_the_shop_so_its_own_strike_is_off(): void {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Con oferta ' . wp_rand() );
		$p->set_regular_price( '50000' );
		$p->set_sale_price( '30000' );
		$p->save();
		$this->products[] = $p->get_id();
		$this->assertFalse( wc_get_product( $p->get_id() )->is_on_sale(), 'Un precio de oferta no verificado nunca se tacha' );
	}
}

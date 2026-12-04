<?php
/**
 * Nombres de set en el carrito y las líneas del pedido.
 *
 * @package Aralia
 */

namespace Aralia\Orders;

use Aralia\Sets\SetPostType;

defined( 'ABSPATH' ) || exit;

final class ItemDisplay {

	/** Nombre público del set, con respaldo para pedidos históricos. */
	public static function title( int $id ): string {
		if ( SetPostType::TYPE !== get_post_type( $id ) || 'publish' !== get_post_status( $id ) || '' !== get_post_field( 'post_password', $id ) ) {
			return 'Set';
		}
		$title = wp_strip_all_tags( get_post_field( 'post_title', $id, 'raw' ) );
		return '' === $title ? 'Set' : $title;
	}

	/**
	 * Presenta el nombre guardado en cada línea del grupo.
	 *
	 * @param int                    $item_id Línea actual.
	 * @param \WC_Order_Item_Product $item Línea.
	 * @param \WC_Order              $order Pedido.
	 * @param bool                   $plain Correo en texto plano.
	 */
	public static function heading( $item_id, $item, $order, $plain = false ): void {
		$group = $item->get_meta( '_ara_group_id' );
		if ( ! $group || ( ! $item->get_meta( '_ara_set_id' ) && ! $item->get_meta( '_ara_fullface_brand' ) ) ) {
			return;
		}
		$title = $item->get_meta( '_ara_set_title' );
		if ( '' === $title ) {
			$title = self::title( (int) $item->get_meta( '_ara_set_id' ) );
		}
		// El mismo set puede agregarse varias veces. Numera los grupos según su primera aparición.
		$groups = array();
		foreach ( $order->get_items() as $line ) {
			$key = $line->get_meta( '_ara_group_id' );
			if ( $key && ( $line->get_meta( '_ara_set_id' ) || $line->get_meta( '_ara_fullface_brand' ) ) && ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = count( $groups ) + 1;
			}
			if ( $line->get_id() === (int) $item_id ) {
				break;
			}
		}
		$label = sprintf( 'Set %1$d · %2$s', $groups[ $group ] ?? 1, $title );
		if ( $plain ) {
			echo "\n" . esc_html( $label ) . "\n";
		} else {
			echo '<div class="ara-order-set"><strong>' . esc_html( $label ) . '</strong></div>';
		}
	}
}

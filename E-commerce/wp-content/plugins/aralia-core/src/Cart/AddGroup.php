<?php
/**
 * Agregar un set fijo desde la Store API.
 *
 * @package Aralia
 */

namespace Aralia\Cart;

use Aralia\Sets\SetPostType;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;

defined( 'ABSPATH' ) || exit;

final class AddGroup {

	/** @var array<string,mixed> Resultado de la operación en la petición actual. */
	private static array $result = array();

	/** Registra la operación y su resultado en el carrito nativo de WooCommerce. */
	public static function register(): void {
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'aralia',
				'callback'  => array( self::class, 'add' ),
			)
		);
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartSchema::IDENTIFIER,
				'namespace'       => 'aralia',
				'data_callback'   => static fn(): array => self::$result,
				'schema_callback' => static fn(): array => array(
					'group_id'    => array( 'type' => 'string' ),
					'lines_added' => array( 'type' => 'integer' ),
					'skipped'     => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
				),
				'schema_type'     => ARRAY_A,
			)
		);
		add_action( 'woocommerce_checkout_create_order_line_item', array( self::class, 'order_meta' ), 10, 3 );
	}

	/**
	 * Guarda en el pedido la asociación asignada por el servidor.
	 *
	 * @param \WC_Order_Item_Product $item Línea.
	 * @param string                 $key Clave en el carrito.
	 * @param array<string,mixed>    $values Datos internos del carrito.
	 */
	public static function order_meta( $item, $key, $values ): void {
		if ( ! empty( $values['_ara_set_id'] ) && ! empty( $values['_ara_group_id'] ) ) {
			$item->add_meta_data( '_ara_set_title', \Aralia\Orders\ItemDisplay::title( (int) $values['_ara_set_id'] ), true );
		}
		foreach ( array( '_ara_group_id', '_ara_set_id', '_ara_fullface_brand', '_ara_set_title', '_ara_group_pieces', '_ara_group_adjustment' ) as $field ) {
			if ( isset( $values[ $field ] ) ) {
				$item->add_meta_data( $field, $values[ $field ], true );
			}
		}
	}

	/**
	 * Un set armado entra como una unidad de su producto simple.
	 *
	 * @param mixed $data Cuerpo de la extensión.
	 * @throws RouteException Si la solicitud no puede completarse.
	 */
	public static function add( $data ): void {
		self::$result = array();
		$id           = $data['source_id'] ?? null;
		if ( is_int( $id ) && $id > 0 && 'fullface' === ( $data['source'] ?? '' ) ) {
			$brands = \Aralia\FullFace\Routes::brands();
			if ( ! isset( $brands[ $id ] ) ) {
				throw new RouteException( 'invalid_set', 'Este look no está disponible.', 404 );
			}
			$look = \Aralia\FullFace\Builder::for_brand( $id );
			self::loose( $id, array( 'steps' => $look['composition'] ), $data );
			return;
		}
		if ( ! is_array( $data ) || 'set' !== ( $data['source'] ?? '' ) || ! is_int( $id ) || $id <= 0 || SetPostType::TYPE !== get_post_type( $id ) || 'publish' !== get_post_status( $id ) || '' !== get_post_field( 'post_password', $id ) ) {
			throw new RouteException( 'invalid_set', 'Este set no está disponible.', 404 );
		}
		$definition = get_post_meta( $id, SetPostType::META, true );
		if ( 'fixed' !== ( $definition['kind'] ?? '' ) ) {
			self::loose( $id, (array) $definition, $data );
			return;
		}
		if ( ! empty( $data['swaps'] ) || ! empty( $data['omit_steps'] ) ) {
			throw new RouteException( 'invalid_swap', 'Las piezas del set fijo se venden juntas.', 422 );
		}
		$product_id = (int) ( $definition['fixed_product_id'] ?? 0 );
		$product    = $product_id ? wc_get_product( $product_id ) : false;
		if ( ! $product instanceof \WC_Product_Simple || 'publish' !== $product->get_status() || '' !== get_post_field( 'post_password', $product_id ) || ! $product->is_purchasable() || 'instock' !== $product->get_stock_status() ) {
			throw new RouteException( 'soldout', 'El set está agotado.', 409 );
		}
		$cart = WC()->cart;
		$qty  = CartRules::piece_quantities( $cart->get_cart() )[ $product_id . ':0' ] ?? 0;
		if ( CartRules::exceeds_limit( $qty + 1 ) ) {
			throw new RouteException( 'aralia_max_units', 'Puedes llevar hasta tres unidades iguales.', 409 );
		}
		if ( ! apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1, 0 ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Validación nativa de WooCommerce.
			throw new RouteException( 'invalid_piece', 'El set no se pudo agregar al carrito.', 409 );
		}
		$group = wp_generate_uuid4();
		$key   = $cart->add_to_cart(
			$product_id,
			1,
			0,
			array(),
			array(
				'_ara_set_id'           => $id,
				'_ara_group_id'         => $group,
				'_ara_group_pieces'     => array( $product_id ),
				'_ara_group_adjustment' => 0,
			)
		);
		if ( ! $key ) {
			throw new RouteException( 'soldout', 'No hay unidades disponibles para agregar.', 409 );
		}
		self::$result = array(
			'group_id'    => $group,
			'lines_added' => 1,
			'skipped'     => array(),
		);
		do_action( 'aralia_added_set', $group, $id, array( $product_id ) );
	}

	/**
	 * Resuelve la composición en el servidor antes de modificar el carrito.
	 *
	 * @param int   $id Set publicado.
	 * @param array<string,mixed> $definition Composición del panel.
	 * @param array<string,mixed> $data Solicitud.
	 * @throws RouteException Si alguna pieza impide la operación.
	 */
	private static function loose( int $id, array $definition, array $data ): void {
		$steps = array_column( $definition['steps'] ?? array(), null, 'step_key' );
		$swaps = $data['swaps'] ?? array();
		$omit  = $data['omit_steps'] ?? array();
		$tone  = $data['tone'] ?? '';
		if ( ! is_array( $swaps ) || ! is_array( $omit ) || ! is_string( $tone ) || array_filter( $omit, static fn( $key ) => ! is_string( $key ) ) || array_diff( array_merge( array_keys( $swaps ), $omit ), array_keys( $steps ) ) ) {
			throw new RouteException( 'invalid_swap', 'Revisa los pasos elegidos.', 422 );
		}
		$pieces  = array();
		$skipped = array();
		$missing = array();
		foreach ( $steps as $key => $step ) {
			if ( in_array( $key, $omit, true ) ) {
				continue;
			}
			$piece = $swaps[ $key ] ?? $step['default_product_id'];
			if ( ! is_int( $piece ) || ( isset( $swaps[ $key ] ) && $piece !== $step['default_product_id'] && ( ! in_array( $piece, $step['alternatives'], true ) || ! has_term( $key, 'aralia_paso', $piece ) ) ) ) {
				throw new RouteException( 'invalid_swap', 'El cambio no corresponde a este paso.', 422 );
			}
			if ( 'fullface' === $data['source'] && ( ! has_term( $id, 'product_brand', $piece ) || ! has_term( $key, 'aralia_paso', $piece ) ) ) {
				throw new RouteException( 'invalid_swap', 'La pieza debe ser de la misma marca y paso.', 422 );
			}
			if ( \Aralia\Tone\ToneRules::is_tone_dependent( $piece ) && '' === $tone ) {
				$missing[] = $key;
				continue;
			}
			$product = self::resolve( $piece, $tone );
			if ( $product ) {
				$pieces[ $key ] = $product;
				continue;
			}
			$options = array();
			foreach ( $step['alternatives'] as $alternative ) {
				if ( has_term( $key, 'aralia_paso', $alternative ) && self::resolve( $alternative, $tone ) ) {
					$options[] = array( 'product_id' => $alternative );
				}
			}
			$variable = wc_get_product( $piece );
			if ( $variable instanceof \WC_Product_Variable && 'publish' === $variable->get_status() && '' === get_post_field( 'post_password', $piece ) ) {
				foreach ( $variable->get_visible_children() as $child ) {
					$variant = wc_get_product( $child );
					if ( $variant && '' === get_post_field( 'post_password', $child ) && 'instock' === $variant->get_stock_status() && $variant->is_purchasable() && \Aralia\Tone\ToneRules::variation_has_tone( $child ) ) {
						$options[] = array( 'variation_id' => $child );
					}
				}
			}
			if ( ! $options ) {
				throw new RouteException( 'soldout', 'No hay existencias para el paso ' . esc_html( $key ) . '.', 409 );
			}
			$skipped[] = array(
				'step'           => $key,
				'reason'         => $variable instanceof \WC_Product_Variable ? 'tone_soldout' : 'soldout',
				'alternative_id' => reset( $options[0] ),
				'alternatives'   => $options,
			);
		}
		if ( $missing ) {
			throw new RouteException( 'tone_required', 'Elige tu tono para ' . esc_html( implode( ', ', $missing ) ) . '.', 409, array( 'steps' => $missing ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Pasos estructurados de la respuesta JSON.
		}
		if ( ! $pieces && ! $skipped ) {
			throw new RouteException( 'soldout', 'El set no tiene piezas para agregar.', 409 );
		}
		$cart       = WC()->cart;
		$before     = $cart->get_cart();
		$notices    = wc_get_notices();
		$group      = wp_generate_uuid4();
		$ids        = array_map( static fn( $p ) => $p->get_id(), $pieces );
		$adjustment = (int) ( $definition['price_adjustment'] ?? 0 );
		try {
			if ( $pieces ) {
				\Aralia\Sets\Pricing::quote( array_map( static fn( $p ) => (int) round( (float) $p->get_price() ), $pieces ), $adjustment );
			}
			foreach ( $pieces as $step => $product ) {
				$variation = $product instanceof \WC_Product_Variation ? $product->get_id() : 0;
				$parent    = $variation ? $product->get_parent_id() : $product->get_id();
				$attrs     = $product instanceof \WC_Product_Variation ? $product->get_variation_attributes() : array();
				$meta      = array(
					'_ara_set_id'           => $id,
					'_ara_group_id'         => $group,
					'_ara_group_pieces'     => $ids,
					'_ara_group_adjustment' => $adjustment,
					'_ara_step'             => $step,
				);
				if ( 'fullface' === $data['source'] ) {
					unset( $meta['_ara_set_id'] );
					$meta['_ara_fullface_brand'] = $id;
					$meta['_ara_set_title']      = 'Full face con ' . get_term_field( 'name', $id, 'product_brand', 'raw' );
				}
				if ( ! apply_filters( 'woocommerce_add_to_cart_validation', true, $parent, 1, $variation ) || ! $cart->add_to_cart( $parent, 1, $variation, $attrs, $meta ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Validación nativa.
					throw new RouteException( 'soldout', 'No se pudo agregar el paso ' . $step . '.', 409 );
				}
			}
		} catch ( \Throwable $error ) {
			$cart->set_cart_contents( $before );
			$cart->calculate_totals();
			wc_set_notices( $notices );
			if ( $error instanceof \InvalidArgumentException ) {
				throw new RouteException( 'invalid_price', 'Revisa el precio del set.', 409 );
			}
			throw $error;
		}
		self::$result = array(
			'group_id'    => $group,
			'lines_added' => count( $pieces ),
			'skipped'     => $skipped,
		);
		if ( $pieces ) {
			do_action( 'aralia_added_set', $group, $id, array_values( $ids ), $data['source'] );
		}
	}

	/**
	 * Resuelve la pieza comprable con el tono solicitado.
	 *
	 * @param int    $id Producto.
	 * @param string $tone Tono.
	 */
	private static function resolve( int $id, string $tone ): ?\WC_Product {
		$product = $id ? wc_get_product( $id ) : false;
		if ( ! $product || 'publish' !== $product->get_status() || '' !== get_post_field( 'post_password', $id ) || 'instock' !== $product->get_stock_status() || ! $product->is_purchasable() ) {
			return null;
		}
		if ( $product instanceof \WC_Product_Variable ) {
			foreach ( $product->get_visible_children() as $child ) {
				$variant = wc_get_product( $child );
				if ( $variant && '' === get_post_field( 'post_password', $child ) && get_post_meta( $child, 'attribute_pa_tono', true ) === $tone && \Aralia\Tone\ToneRules::variation_has_tone( $child ) && 'instock' === $variant->get_stock_status() && $variant->is_purchasable() ) {
					return $variant;
				}
			}
			return null;
		}
		return $product instanceof \WC_Product_Simple && ! \Aralia\Tone\ToneRules::is_tone_dependent( $id ) ? $product : null;
	}
}

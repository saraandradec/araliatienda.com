<?php
/**
 * Edición de sets del catálogo.
 *
 * @package Aralia
 */

namespace Aralia\Sets;

use Aralia\Catalog\Taxonomies;

defined( 'ABSPATH' ) || exit;

final class SetPostType {

	public const TYPE = 'aralia_set';
	public const META = '_ara_set_definition';

	/** Registra el editor después de las taxonomías del catálogo. */
	public static function register(): void {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( Pricing::class, 'price_updated' ), 10, 3 );
		}
		add_filter( 'display_post_states', array( self::class, 'price_state' ), 10, 2 );
		add_action( 'init', array( self::class, 'post_type' ), 10 );
		add_action( 'add_meta_boxes_' . self::TYPE, array( self::class, 'add_box' ) );
		add_action( 'save_post_' . self::TYPE, array( self::class, 'save' ) );
	}

	/**
	 * Identifica los sets pendientes de revisión en el listado.
	 *
	 * @param string[] $states Estados visibles.
	 * @param \WP_Post $post Fila del listado.
	 * @return string[]
	 */
	public static function price_state( array $states, \WP_Post $post ): array {
		if ( self::TYPE === $post->post_type && get_post_meta( $post->ID, '_ara_review_price', true ) ) {
			$states[] = 'Revisar precio';
		}
		return $states;
	}

	/** El set se gestiona desde Productos y se consulta para construir las secciones. */
	public static function post_type(): void {
		register_post_type(
			self::TYPE,
			array(
				'labels'           => array(
					'name'          => 'Sets',
					'singular_name' => 'Set',
					'add_new_item'  => 'Añadir set',
					'edit_item'     => 'Editar set',
				),
				'public'           => false,
				'show_ui'          => true,
				'show_in_menu'     => 'edit.php?post_type=product',
				'capability_type'  => array( 'product', 'products' ),
				'map_meta_cap'     => true,
				'supports'         => array( 'title', 'thumbnail' ),
				'taxonomies'       => array( 'aralia_seccion' ),
				'delete_with_user' => false,
			)
		);
	}

	/** Agrega el formulario de composición al editor. */
	public static function add_box(): void {
		add_meta_box( 'aralia-set-definition', 'Composición del set', array( self::class, 'box' ), self::TYPE, 'normal', 'high' );
	}

	/**
	 * Muestra la composición guardada y los campos que se pueden completar más adelante.
	 *
	 * @param \WP_Post $post Set.
	 */
	public static function box( \WP_Post $post ): void {
		$definition = get_post_meta( $post->ID, self::META, true );
		$definition = is_array( $definition ) ? $definition : array();
		$steps      = array_column( $definition['steps'] ?? array(), null, 'step_key' );
		$labels     = array(
			'available'             => 'Disponible',
			'available_with_change' => 'Disponible con cambio',
			'soldout'               => 'Sin disponibilidad',
		);
		echo '<p>' . esc_html( $labels[ Pricing::availability( $definition ) ] ) . '</p>';
		$quote = Pricing::catalog_quote( $definition );
		if ( $quote ) {
			echo '<p>Precio del set: ' . wp_kses_post( wc_price( $quote['total'] ) ) . '</p>';
			if ( $quote['show_value'] ) {
				echo '<p>Piezas por separado: ' . wp_kses_post( wc_price( $quote['subtotal'] ) ) . '</p>';
			}
		} else {
			echo '<p>Precio pendiente de confirmar.</p>';
		}
		if ( get_post_meta( $post->ID, '_ara_review_price', true ) ) {
			echo '<p>Cambió un precio del catálogo. <label><input type="checkbox" name="aralia_set_price_reviewed" value="1"> Marcar como revisado al guardar</label></p>';
		}
		wp_nonce_field( 'aralia_set_save', 'aralia_set_nonce' );
		?>
		<p><label for="aralia-set-for-whom">Para quién es</label><br>
			<input class="widefat" id="aralia-set-for-whom" name="aralia_set[for_whom]" value="<?php echo esc_attr( $definition['for_whom'] ?? '' ); ?>"></p>
		<p><label for="aralia-set-kind">Tipo de set</label>
			<select id="aralia-set-kind" name="aralia_set[kind]">
				<option value="loose" <?php selected( $definition['kind'] ?? 'loose', 'loose' ); ?>>Piezas sueltas</option>
				<option value="fixed" <?php selected( $definition['kind'] ?? 'loose', 'fixed' ); ?>>Set fijo</option>
			</select></p>
		<p><label for="aralia-set-fixed">ID del producto simple (set fijo)</label>
			<input id="aralia-set-fixed" type="number" min="1" name="aralia_set[fixed_product_id]" value="<?php echo esc_attr( (string) ( $definition['fixed_product_id'] ?? '' ) ); ?>"></p>
		<p><label for="aralia-set-adjustment">Ajuste de precio en COP (piezas sueltas)</label>
			<input id="aralia-set-adjustment" type="number" step="1" name="aralia_set[price_adjustment]" value="<?php echo esc_attr( (string) ( $definition['price_adjustment'] ?? 0 ) ); ?>"></p>
		<p>Para piezas sueltas, indica el ID de la pieza principal y, si aplica, los IDs de las alternativas separados por comas.</p>
		<table class="widefat striped">
			<thead><tr><th scope="col">Paso</th><th scope="col">Pieza principal</th><th scope="col">Alternativas</th></tr></thead>
			<tbody>
			<?php foreach ( Taxonomies::STEPS as $key => $step ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $step[0] ); ?></th>
					<td><input type="number" min="1" aria-label="<?php echo esc_attr( $step[0] . ': pieza principal' ); ?>" name="aralia_set[steps][<?php echo esc_attr( $key ); ?>][default]" value="<?php echo esc_attr( (string) ( $steps[ $key ]['default_product_id'] ?? '' ) ); ?>"></td>
					<td><input type="text" aria-label="<?php echo esc_attr( $step[0] . ': alternativas' ); ?>" name="aralia_set[steps][<?php echo esc_attr( $key ); ?>][alternatives]" value="<?php echo esc_attr( implode( ', ', $steps[ $key ]['alternatives'] ?? array() ) ); ?>"></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Guarda únicamente el esquema previsto y reconoce los productos ya cargados.
	 *
	 * @param int $id Set.
	 */
	public static function save( int $id ): void {
		if ( ! current_user_can( 'edit_post', $id ) || wp_is_post_revision( $id ) || wp_is_post_autosave( $id )
			|| ! isset( $_POST['aralia_set_nonce'] ) || ! is_string( $_POST['aralia_set_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['aralia_set_nonce'] ) ), 'aralia_set_save' ) ) {
			return;
		}
		if ( isset( $_POST['aralia_set_price_reviewed'] ) && '1' === $_POST['aralia_set_price_reviewed'] ) {
			delete_post_meta( $id, '_ara_review_price' );
		}
		$raw   = isset( $_POST['aralia_set'] ) && is_array( $_POST['aralia_set'] ) ? wp_unslash( $_POST['aralia_set'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cada campo se valida antes de guardarse.
		$kind  = 'fixed' === ( $raw['kind'] ?? '' ) ? 'fixed' : 'loose';
		$fixed = 'fixed' === $kind ? wc_get_product( self::product_id( $raw['fixed_product_id'] ?? '' ) ) : false;
		$steps = array();
		if ( 'loose' === $kind && isset( $raw['steps'] ) && is_array( $raw['steps'] ) ) {
			foreach ( array_keys( Taxonomies::STEPS ) as $key ) {
				$entry = $raw['steps'][ $key ] ?? array();
				$piece = self::product_id( $entry['default'] ?? '' );
				if ( $piece <= 0 ) {
					continue;
				}
				$alternatives = wp_parse_id_list( is_string( $entry['alternatives'] ?? null ) ? $entry['alternatives'] : '' );
				$steps[]      = array(
					'step_key'           => $key,
					'default_product_id' => $piece,
					'alternatives'       => array_values( array_filter( $alternatives, static fn( int $alternative ): bool => $alternative !== $piece && self::product_id( (string) $alternative ) > 0 ) ),
				);
			}
		}
		$adjustment = $raw['price_adjustment'] ?? '';
		update_post_meta(
			$id,
			self::META,
			wp_slash(
				array(
					'for_whom'         => sanitize_text_field( is_string( $raw['for_whom'] ?? null ) ? $raw['for_whom'] : '' ),
					'kind'             => $kind,
					'fixed_product_id' => $fixed instanceof \WC_Product_Simple ? $fixed->get_id() : 0,
					'steps'            => $steps,
					'price_adjustment' => 'loose' === $kind && is_string( $adjustment ) && preg_match( '/^-?[0-9]{1,9}$/D', $adjustment ) ? (int) $adjustment : 0,
				)
			)
		);
	}

	/**
	 * Identifica una pieza principal del catálogo.
	 *
	 * @param mixed $raw ID introducido en el panel.
	 * @return int
	 */
	private static function product_id( $raw ): int {
		$id = is_string( $raw ) && preg_match( '/^[1-9][0-9]{0,17}$/D', $raw ) ? (int) $raw : 0;
		return $id > 0 && 'product' === get_post_type( $id ) ? $id : 0;
	}
}

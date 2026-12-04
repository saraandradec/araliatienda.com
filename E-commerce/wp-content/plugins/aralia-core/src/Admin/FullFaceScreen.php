<?php
/**
 * Edición de la selección Full face en la pantalla nativa de cada marca.
 *
 * @package Aralia
 */

namespace Aralia\Admin;

use Aralia\Catalog\Taxonomies;

defined( 'ABSPATH' ) || exit;

final class FullFaceScreen {

	/** Integra el editor en Productos → Marcas. */
	public static function register(): void {
		add_action( 'product_brand_edit_form_fields', array( self::class, 'fields' ) );
		add_action( 'edited_product_brand', array( self::class, 'save' ) );
		add_action( 'rest_api_init', array( self::class, 'admin_route' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	/** Registra la edición autenticada de una marca. */
	public static function admin_route(): void {
		register_rest_route(
			'aralia/v1',
			'/admin/fullface/(?P<brand>[^/]+)',
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn( $request ): bool => current_user_can( 'manage_woocommerce' ) && (bool) wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ),
				'callback'            => array( self::class, 'update' ),
				'args'                => array(
					'visible'  => array(
						'type'     => 'boolean',
						'required' => true,
					),
					'featured' => array(
						'type'     => 'boolean',
						'required' => true,
					),
					'order'    => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 0,
						'maximum'  => 9999,
					),
					'pins'     => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Actualiza la configuración editorial de una marca.
	 *
	 * @param \WP_REST_Request $request Petición autenticada.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function update( $request ) {
		$brand = get_term_by( 'slug', $request->get_url_params()['brand'], 'product_brand' );
		if ( ! $brand instanceof \WP_Term ) {
			return new \WP_Error( 'brand_missing', 'No se encontró la marca.', array( 'status' => 404 ) );
		}
		$data = array(
			'visible'  => rest_sanitize_boolean( (string) $request['visible'] ),
			'featured' => rest_sanitize_boolean( (string) $request['featured'] ),
			'order'    => $request['order'],
			'pins'     => $request['pins'],
		);
		$img  = (int) get_term_meta( $brand->term_id, '_ara_ff_image_id', true );
		if ( $img ) {
			$data['image_id'] = $img;
		}
		$result = self::apply( $brand->term_id, $data );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 'busy' === $result->get_error_code() ? 409 : 422 ) );
			return $result;
		}
		return new \WP_REST_Response( array( 'saved' => true ) );
	}

	/**
	 * Muestra la selección editorial para la marca.
	 *
	 * @param \WP_Term $term Marca.
	 */
	public static function fields( $term ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$id   = $term->term_id;
		$pins = get_term_meta( $id, '_ara_ff_pins', true );
		?>
		<tr class="form-field"><th scope="row">Full face</th><td>
		<?php wp_nonce_field( 'aralia_fullface_' . $id, 'aralia_ff_nonce' ); ?>
		<label><input type="checkbox" name="aralia_ff[visible]" value="1" <?php checked( ! metadata_exists( 'term', $id, '_ara_ff_visible' ) || (bool) get_term_meta( $id, '_ara_ff_visible', true ) ); ?>> Mostrar cuando cumpla el mínimo de pasos</label><br>
		<label><input type="checkbox" name="aralia_ff[featured]" value="1" <?php checked( (bool) get_term_meta( $id, '_ara_ff_featured', true ) ); ?>> Destacar en portada (máximo tres marcas)</label>
		<p><label>Orden <input type="number" name="aralia_ff[order]" min="0" max="9999" value="<?php echo esc_attr( (string) (int) get_term_meta( $id, '_ara_ff_order', true ) ); ?>"></label></p>
		<p><label>ID de la foto del look <input type="number" min="1" name="aralia_ff[image_id]" value="<?php echo esc_attr( (string) get_term_meta( $id, '_ara_ff_image_id', true ) ); ?>"></label></p>
		<fieldset><legend>Pieza fijada por paso (ID de producto). Deja el campo vacío para elegir por ventas.</legend>
		<?php foreach ( Taxonomies::STEPS as $key => $step ) : ?>
			<p><label><?php echo esc_html( $step[0] ); ?> <input type="number" min="1" name="aralia_ff[pins][<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( (string) ( $pins[ $key ] ?? '' ) ); ?>"></label></p>
		<?php endforeach; ?>
		</fieldset></td></tr>
		<?php
	}

	/**
	 * Valida la edición antes de modificar los metadatos.
	 *
	 * @param int $id Marca.
	 */
	public static function save( int $id ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_POST['aralia_ff_nonce'], $_POST['aralia_ff'] ) || ! is_string( $_POST['aralia_ff_nonce'] ) || ! is_array( $_POST['aralia_ff'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['aralia_ff_nonce'] ) ), 'aralia_fullface_' . $id ) ) {
			return;
		}
		$data  = map_deep( wp_unslash( $_POST['aralia_ff'] ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Se valida cada campo.
		$error = self::apply( $id, $data );
		if ( is_wp_error( $error ) ) {
			set_transient( 'aralia_ff_error_' . get_current_user_id(), $error->get_error_message(), MINUTE_IN_SECONDS );
		}
	}

	/** Muestra el error después de la redirección de WordPress. */
	public static function notice(): void {
		$key = 'aralia_ff_error_' . get_current_user_id();
		$msg = get_transient( $key );
		if ( is_string( $msg ) ) {
			delete_transient( $key );
			echo '<div class="notice notice-error"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}

	/**
	 * Guarda los campos Full face; el candado serializa el límite de destacadas.
	 *
	 * @param int                 $id Marca.
	 * @param array<string,mixed> $data Campos del formulario.
	 * @return true|\WP_Error
	 */
	public static function apply( int $id, array $data ) {
		global $wpdb;
		$pins = array();
		foreach ( (array) ( $data['pins'] ?? array() ) as $step => $value ) {
			if ( '' === $value ) {
				continue;
			}
			if ( ! isset( Taxonomies::STEPS[ $step ] ) || ! is_scalar( $value ) || ! ctype_digit( (string) $value ) || 'product' !== get_post_type( (int) $value ) || ! has_term( $id, 'product_brand', (int) $value ) || ! has_term( $step, 'aralia_paso', (int) $value ) ) {
				return new \WP_Error( 'invalid_pin', 'La pieza fijada debe pertenecer a esta marca y a ese paso.' );
			}
			$pins[ $step ] = (int) $value;
		}
		$image = $data['image_id'] ?? '';
		$order = $data['order'] ?? 0;
		if ( ! is_scalar( $order ) || ! ctype_digit( (string) $order ) || (int) $order > 9999 || ( '' !== $image && ( ! is_scalar( $image ) || ! ctype_digit( (string) $image ) || ! wp_attachment_is_image( (int) $image ) ) ) ) {
			return new \WP_Error( 'invalid_fields', 'Revisa el orden y el ID de la imagen.' );
		}
		$lock = 'ara_ff_' . md5( $wpdb->prefix );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $lock ) ) ) { // phpcs:ignore WordPress.DB
			return new \WP_Error( 'busy', 'Vuelve a guardar la marca en unos segundos.' );
		}
		try {
			$featured = ! empty( $data['featured'] );
			if ( $featured ) {
				$others = get_terms(
					array(
						'taxonomy'   => 'product_brand',
						'hide_empty' => false,
						'exclude'    => array( $id ),
						'fields'     => 'ids',
						'meta_key'   => '_ara_ff_featured',
						'meta_value' => '1',
					)
				); // phpcs:ignore WordPress.DB.SlowDBQuery
				if ( is_wp_error( $others ) || count( $others ) >= 3 ) {
					return new \WP_Error( 'featured_limit', 'Puedes destacar hasta tres marcas. Retira una antes de añadir otra.' );
				}
			}
			foreach ( array(
				'visible'  => (int) ! empty( $data['visible'] ),
				'featured' => (int) $featured,
				'order'    => (int) $order,
				'pins'     => $pins,
				'image_id' => (int) $image,
			) as $key => $value ) {
				update_term_meta( $id, '_ara_ff_' . $key, $value );
			}
			return true;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB
		}
	}
}

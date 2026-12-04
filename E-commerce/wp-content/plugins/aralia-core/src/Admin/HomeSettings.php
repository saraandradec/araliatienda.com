<?php
/**
 * Contenido editable de la portada.
 *
 * @package Aralia
 */

namespace Aralia\Admin;

use Aralia\Cache\CacheInvalidator;

defined( 'ABSPATH' ) || exit;

final class HomeSettings {

	private const OPTION = 'aralia_home';

	/** Registra el panel y la purga de la portada. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_init', array( self::class, 'settings' ) );
		add_action( 'add_option_' . self::OPTION, array( self::class, 'purge' ) );
		add_action( 'update_option_' . self::OPTION, array( self::class, 'purge' ) );
	}

	/** Purga la portada después de guardar cambios. */
	public static function purge(): void {
		( new CacheInvalidator() )->purge_tags( array( 'ara_home', 'ara_home_settings' ) );
	}

	/** Añade el menú de configuración. */
	public static function menu(): void {
		add_options_page( 'Portada Aralía', 'Portada Aralía', 'manage_options', 'aralia-home', array( self::class, 'page' ) );
	}

	/** Registra la opción. */
	public static function settings(): void {
		register_setting( 'aralia_home', self::OPTION, array( 'sanitize_callback' => array( self::class, 'sanitize' ) ) );
	}

	/**
	 * Tarjetas de portada que pueden completarse cuando esté listo el catálogo.
	 *
	 * @return array<string,string>
	 */
	public static function cards(): array {
		return array(
			'full_face_1' => 'Full face · Marca 1',
			'full_face_2' => 'Full face · Marca 2',
			'full_face_3' => 'Full face · Marca 3',
			'beginner'    => 'Para principiantes',
			'natural'     => 'Makeup no makeup',
			'brows_set'   => 'Set de Cejas',
			'lips_set'    => 'Set de Labios',
		);
	}

	/**
	 * Campos editables desde el panel.
	 *
	 * @return array<string,string>
	 */
	private static function labels(): array {
		$labels = array(
			'title'       => 'Título del hero',
			'description' => 'Texto del hero',
			'button'      => 'Texto del botón principal',
			'button_url'  => 'URL del botón principal',
			'banner'      => 'Mensaje de la barra superior',
			'gallery'     => 'IDs de fotos de pedidos, separados por coma',
			'payments'    => 'Medios de pago disponibles',
			'instagram'   => 'URL de Instagram',
			'tiktok'      => 'URL de TikTok',
		);
		foreach ( self::cards() as $key => $label ) {
			if ( str_starts_with( $key, 'full_face_' ) ) {
				$labels[ $key . '_name' ] = $label . ' · Nombre visible';
			}
			$labels[ $key . '_url' ]   = $label . ' · Enlace';
			$labels[ $key . '_image' ] = $label . ' · ID de la foto';
		}
		return $labels;
	}

	/**
	 * Limpia el contenido editable.
	 *
	 * @param mixed $input Campos de la portada.
	 * @return array<string,string>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$value = array();
		foreach ( self::labels() as $key => $label ) {
			$raw           = is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
			$value[ $key ] = str_ends_with( $key, '_url' ) || in_array( $key, array( 'instagram', 'tiktok' ), true )
				? esc_url_raw( $raw, array( 'https', 'http' ) )
				: sanitize_text_field( $raw );
		}
		$value['banner_on'] = empty( $input['banner_on'] ) ? '' : '1';
		return $value;
	}

	/**
	 * Lee los valores guardados con sus textos iniciales.
	 *
	 * @return array<string,string>
	 */
	public static function values(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge(
			array_fill_keys( array_keys( self::labels() ), '' ),
			array(
				'title'       => 'Esta será tu tienda favorita.',
				'description' => 'Todo tu maquillaje, en un solo lugar',
				'button'      => 'Explorar maquillaje',
				'button_url'  => '',
				'banner'      => '',
				'banner_on'   => '',
				'gallery'     => '',
				'payments'    => '',
				'instagram'   => '',
				'tiktok'      => '',
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/** Renderiza el formulario de Ajustes. */
	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$values = self::values();
		?>
		<div class="wrap">
			<h1>Portada Aralía</h1>
			<p>Completa las tarjetas cuando tengas sus enlaces y fotos. Las tarjetas sin enlace quedan ocultas.</p>
			<p>Las novedades y los más vendidos se alimentan de <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>">Productos</a>. Carga el catálogo desde <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=product&page=aralia-import' ) ); ?>">Importar inventario</a> y añade las imágenes desde <a href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=product_cat&post_type=product' ) ); ?>">Categorías</a>.</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'aralia_home' ); ?>
				<p><label><input type="checkbox" name="aralia_home[banner_on]" value="1" <?php checked( $values['banner_on'], '1' ); ?>> Mostrar la barra superior</label></p>
				<table class="form-table">
					<?php foreach ( self::labels() as $key => $label ) : ?>
						<tr>
							<th scope="row"><label for="aralia-home-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
							<td><input class="regular-text" type="text" id="aralia-home-<?php echo esc_attr( $key ); ?>" name="aralia_home[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $values[ $key ] ); ?>"></td>
						</tr>
					<?php endforeach; ?>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}

<?php
/**
 * Consentimiento y analítica en páginas públicas.
 *
 * @package Aralia
 */

namespace Aralia\Analytics;

defined( 'ABSPATH' ) || exit;

final class Browser {

	public const COOKIE = 'aralia_analytics_v1';

	/** Conecta los recursos y controles con el tema. */
	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_footer', array( self::class, 'render' ), 5 );
	}

	/** Limita la integración a páginas públicas del catálogo. */
	private static function eligible(): bool {
		return function_exists( 'is_woocommerce' )
			&& ! is_preview() && ! is_search() && ! is_checkout() && ! is_account_page() && ! is_wc_endpoint_url()
			&& ( is_front_page() || is_woocommerce() || is_cart() );
	}

	/** Carga solo recursos locales antes de obtener permiso. */
	public static function assets(): void {
		if ( ! self::eligible() ) {
			return;
		}
		wp_enqueue_script(
			'aralia-browser-analytics',
			plugins_url( 'assets/browser-analytics.js', ARALIA_CORE_FILE ),
			array(),
			ARALIA_CORE_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		wp_enqueue_style( 'aralia-browser-analytics', plugins_url( 'assets/browser-analytics.css', ARALIA_CORE_FILE ), array(), ARALIA_CORE_VERSION );
		wp_style_add_data( 'aralia-browser-analytics', 'path', plugin_dir_path( ARALIA_CORE_FILE ) . 'assets/browser-analytics.css' );
	}

	/** Imprime el control de privacidad y configuración pública sin datos de sesión. */
	public static function render(): void {
		if ( ! self::eligible() ) {
			return;
		}
		$ga4     = defined( 'ARALIA_GA4_MEASUREMENT_ID' ) ? (string) constant( 'ARALIA_GA4_MEASUREMENT_ID' ) : '';
		$pixel   = defined( 'ARALIA_META_PIXEL_ID' ) ? (string) constant( 'ARALIA_META_PIXEL_ID' ) : '';
		$product = is_product() && ! post_password_required() ? get_queried_object_id() : 0;
		?>
		<div class="aralia-privacy-control" data-aralia-privacy data-ga4="<?php echo esc_attr( preg_match( '/^G-[A-Z0-9]+$/D', $ga4 ) ? $ga4 : '' ); ?>" data-pixel="<?php echo esc_attr( preg_match( '/^[0-9]{5,24}$/D', $pixel ) ? $pixel : '' ); ?>" data-product="<?php echo esc_attr( (string) $product ); ?>" data-cart="<?php echo is_cart() ? '1' : '0'; ?>" data-cookie-path="<?php echo esc_attr( defined( 'COOKIEPATH' ) ? (string) constant( 'COOKIEPATH' ) : '/' ); ?>">
			<button type="button" aria-controls="aralia-privacy-options" aria-expanded="false" data-privacy-open hidden>Preferencias de privacidad</button>
			<section id="aralia-privacy-options" aria-labelledby="aralia-privacy-heading" data-privacy-options hidden>
				<h2 id="aralia-privacy-heading">Cookies opcionales</h2>
				<p>Con tu permiso usamos Google Analytics y Meta Pixel para medir las visitas y las compras. Puedes cambiar tu elección cuando quieras.</p>
				<button type="button" data-privacy-choice="allow">Aceptar cookies opcionales</button>
				<button type="button" data-privacy-choice="deny">Rechazar cookies opcionales</button>
			</section>
		</div>
		<?php
	}
}

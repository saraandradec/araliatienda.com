<?php
/**
 * Arranque de Aralía Core y registro de servicios.
 *
 * @package Aralia
 */

namespace Aralia;

use Aralia\Database\Migrator;

defined( 'ABSPATH' ) || exit;

/**
 * Punto de entrada: registra servicios, migraciones y comandos WP-CLI.
 */
final class Plugin {

	/**
	 * Instancia única.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Fábricas de servicios (id => callable).
	 *
	 * @var array<string, callable>
	 */
	private array $factories = array();

	/**
	 * Servicios ya construidos.
	 *
	 * @var array<string, object>
	 */
	private array $services = array();

	/**
	 * Evita arrancar dos veces.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Instancia única.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Solo para pruebas: descarta la instancia.
	 *
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$instance = null;
	}

	/**
	 * Activación: crea o actualiza las tablas.
	 *
	 * @return void
	 */
	public static function activate(): void {
		( new Migrator() )->run();
	}

	/**
	 * Engancha todo. Idempotente.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// En una petición web no se espera el candado (si otro proceso migra, se sigue sin esperar); en WP-CLI se esperan hasta 10 s.
		$this->register( 'migrator', static fn(): Migrator => new Migrator( null, ( defined( 'WP_CLI' ) && WP_CLI ) ? 10 : 0 ) );

		// El despliegue copia archivos (no activa el plugin): las migraciones también se aplican al cargar.
		add_action( 'plugins_loaded', array( $this, 'maybe_migrate' ), 5 );
		add_action( 'init', array( $this, 'register_security' ), 1 );
		add_action( 'init', array( \Aralia\Cart\AddGroup::class, 'register' ) );
		add_action( 'init', array( \Aralia\Cart\SideCart::class, 'register' ) );
		add_action( 'woocommerce_init', array( \Aralia\Checkout\Fields::class, 'register' ) );
		add_action( 'woocommerce_init', array( \Aralia\Checkout\GiftFields::class, 'register' ) );
		add_action( 'woocommerce_init', array( \Aralia\Checkout\Municipalities::class, 'register' ) );
		\Aralia\Setup\CityShipping::register();
		\Aralia\Checkout\ThankYou::register();
		\Aralia\Checkout\OrderAgainPage::register();
		\Aralia\Checkout\PostPurchaseAccount::register();
		add_action(
			'init',
			static function (): void {
				wp_register_script(
					'aralia-product-card-editor',
					plugins_url( 'blocks/product-card/editor.js', ARALIA_CORE_FILE ),
					array( 'wp-blocks', 'wp-block-editor', 'wp-element', 'wp-i18n' ),
					ARALIA_CORE_VERSION,
					true
				);
				register_block_type( ARALIA_CORE_DIR . 'blocks/product-card' );
				register_block_type( ARALIA_CORE_DIR . 'blocks/side-cart' );
				register_block_type( ARALIA_CORE_DIR . 'blocks/set-card' );
			}
		);
		// La sesión de WooCommerce se inicia en `init` 0: sus filtros de duración tienen que existir antes (T086).
		\Aralia\Cart\CartRules::register_session_filters();
		\Aralia\Catalog\Taxonomies::register();
		\Aralia\Sets\SetPostType::register();
		\Aralia\Sets\FixedSets::register();
		\Aralia\Neceser\Product::register();
		add_action( 'template_redirect', array( \Aralia\FullFace\Routes::class, 'serve' ), 2 );
		add_shortcode( 'aralia_product_sets', array( \Aralia\Sets\SetLinks::class, 'product_links' ) );
		add_action( 'woocommerce_order_item_meta_start', array( \Aralia\Orders\ItemDisplay::class, 'heading' ), 10, 4 );
		add_action( 'cli_init', array( $this, 'register_cli' ) );
	}

	/**
	 * Engancha la seguridad base (cabeceras, auditoría, CSP, Turnstile, caché y alertas).
	 *
	 * @return void
	 */
	public function register_security(): void {
		\Aralia\Security\Headers::register();
		\Aralia\Security\Csp::register();
		\Aralia\Cache\PaymentPages::register();
		( new \Aralia\Cache\CacheInvalidator() )->register();
		\Aralia\Catalog\CatalogListing::register();
		\Aralia\Admin\HomeSettings::register();
		\Aralia\Admin\FullFaceScreen::register();
		add_action( 'rest_api_init', array( \Aralia\Rest\FullFace::class, 'register' ) );
		\Aralia\Catalog\ProductMeta::register();
		\Aralia\Orders\PackingSlip::register();
		\Aralia\Setup\ProvisionalShipping::register();
		\Aralia\Catalog\PublishRule::register();
		\Aralia\Catalog\PriceHistory::register();
		\Aralia\Shipping\CityRateMethod::register();
		\Aralia\Tone\CartGuard::register();
		if ( is_admin() ) {
			\Aralia\Admin\IncompleteCatalog::register();
			\Aralia\Admin\ImportScreen::register();
			\Aralia\Admin\QuickProduct::register();
			\Aralia\Admin\ToneFamilies::register();
		}
		( new \Aralia\Support\Maintenance() )->register();
		( new \Aralia\Security\Turnstile() )->register();

		// Las alertas se registran SIEMPRE (aunque falten las llaves de privacidad): una acción encolada sin manejador se marcaría como hecha.
		$limiter = new \Aralia\Security\RateLimiter();
		try {
			$crypto = \Aralia\Privacy\Crypto::from_constants();
		} catch ( \RuntimeException $e ) {
			// Sin llaves de privacidad no hay huellas ni SMS con tope: `wp aralia baseline check` lo marca (privacy_keys).
			unset( $e );
			$crypto = null;
		}
		// Las alertas de identidad (admin_role_change) se entregan ya, sin cola: quien tenga una sesión robada podría borrar la acción pendiente.
		$alerts = new \Aralia\Security\Alerts( $limiter, $crypto, new \Aralia\Notifications\BrevoClient( null, null, $limiter, $crypto ) );
		$alerts->register();
		// Canal único para levantar alertas desde el código de pedidos y pagos: el gancho aralia_alert con (evento, referencia).
		add_action(
			'aralia_alert',
			static function ( $event, $ref = '' ) use ( $alerts ): void {
				try {
					$alerts->raise( (string) $event, (string) $ref );
				} catch ( \Throwable $e ) {
					// Una alerta mal escrita (evento fuera de la matriz) o un canal caído NUNCA debe impedir el cambio de estado de un pago que la
					// emite: se registra (sin datos del pedido) y se levanta la alerta general de pagos.
					error_log( '[aralia] alerta no entregada: ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					do_action( 'aralia_alert_failed', (string) $event, (string) $ref ); // Quien necesite saber si se entregó (p. ej. DoubleCharge) reintenta.
					if ( 'payment_mismatch' !== (string) $event ) {
						try {
							$alerts->raise( 'payment_mismatch', 'alerta no entregada: ' . substr( (string) $event, 0, 40 ) );
						} catch ( \Throwable $e2 ) {
							unset( $e2 );
						}
					}
				}
			},
			10,
			2
		);
		\Aralia\Orders\Statuses::register();
		\Aralia\Orders\StateMachine::register();
		\Aralia\Orders\StockOnCreate::register( static fn() => $crypto ? new \Aralia\Security\AbuseLimits( $limiter, $crypto ) : null );
		\Aralia\Cart\CartRules::register( static fn() => $crypto ? new \Aralia\Security\AbuseLimits( $limiter, $crypto ) : null );
		( new \Aralia\Checkout\AbuseGuard( static fn() => $crypto ? new \Aralia\Security\AbuseLimits( $limiter, $crypto ) : null ) )->register();
		\Aralia\Orders\Expiry::register();
		\Aralia\Rest\PaymentAttempt::register();
		\Aralia\Rest\OrderStatus::register();
		\Aralia\Rest\OrderAgain::register();
		\Aralia\Rest\Availability::register();
		\Aralia\Rest\SearchSuggest::register();
		\Aralia\Analytics\Browser::register();
		\Aralia\Analytics\OrderAttribution::register();
		\Aralia\Analytics\OrderEvents::register();
		\Aralia\Analytics\ServerEvents::register();
		\Aralia\Rest\EarlyAccess::register(
			$crypto ? new \Aralia\Notifications\EarlyAccess( $crypto, $limiter, new \Aralia\Notifications\BrevoClient() ) : null
		);
		// «Avísame cuando vuelva» (T094): sin llaves de privacidad no hay servicio (503), nunca se guardan contactos sin cifrar.
		\Aralia\Rest\StockAlert::register(
			static function () use ( $crypto, $limiter ): ?\Aralia\Notifications\StockAlerts {
				return $crypto ? new \Aralia\Notifications\StockAlerts( $crypto, $limiter, new \Aralia\Notifications\BrevoClient( null, null, $limiter, $crypto ), new \Aralia\Privacy\Consents( $crypto ) ) : null;
			}
		);
		\Aralia\Notifications\SmsUnsubscribe::register();
		// Correos del pago (T070): los ganchos solo encolan; el envío corre en Action Scheduler.
		( new \Aralia\Notifications\PaymentMail(
			new \Aralia\Notifications\BrevoClient( null, null, $limiter, $crypto ),
			null !== $crypto ? new \Aralia\Privacy\Consents( $crypto ) : null
		) )->register();
		\Aralia\Rest\OrderAccess::register_cors_guard();
		// La conciliación inmediata (`aralia_reconcile_order`) la atiende el guard (Reconciler, T063).
		( new \Aralia\Security\AuditLog( $crypto, $limiter, static fn( string $event, string $ref ) => $alerts->raise( $event, $ref, 'admin_role_change' === $event ) ) )->register_hooks();
	}

	/**
	 * Registra un servicio perezoso.
	 *
	 * @param string   $id      Identificador.
	 * @param callable $factory Fábrica sin argumentos.
	 * @return void
	 */
	public function register( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->services[ $id ] );
	}

	/**
	 * Obtiene un servicio (se construye una sola vez).
	 *
	 * @param string $id Identificador.
	 * @return object
	 * @throws \InvalidArgumentException Si el servicio no existe.
	 */
	public function get( string $id ): object {
		if ( ! isset( $this->services[ $id ] ) ) {
			if ( ! isset( $this->factories[ $id ] ) ) {
				throw new \InvalidArgumentException( 'Servicio no registrado: ' . esc_html( $id ) );
			}
			$this->services[ $id ] = ( $this->factories[ $id ] )();
		}
		return $this->services[ $id ];
	}

	/**
	 * Aplica las migraciones pendientes (barato: compara una opción).
	 *
	 * @return void
	 */
	public function maybe_migrate(): void {
		/**
		 * Servicio de migraciones.
		 *
		 * @var Migrator $migrator
		 */
		$migrator = $this->get( 'migrator' );
		if ( $migrator->is_pending() ) {
			// run() atrapa los errores de migración: una migración defectuosa no debe tumbar todas las peticiones.
			$migrator->run();
		}
	}

	/**
	 * Registra los comandos `wp aralia ...`.
	 *
	 * @return void
	 */
	public function register_cli(): void {
		if ( ! class_exists( 'WP_CLI' ) ) {
			return;
		}
		\WP_CLI::add_command( 'aralia', \Aralia\Cli\RootCommand::class );
		\WP_CLI::add_command( 'aralia setup', \Aralia\Cli\SetupCommand::class );
		\WP_CLI::add_command( 'aralia baseline', \Aralia\Cli\BaselineCommand::class );
		\WP_CLI::add_command( 'aralia catalog', \Aralia\Cli\CatalogCommand::class );
		\WP_CLI::add_command( 'aralia late-hold', \Aralia\Cli\LateHoldCommand::class );
		// Herramientas de prueba: no se registran en producción ni sin ARALIA_ENV (defensa adicional a la comprobación del comando).
		if ( \Aralia\Support\Environment::allows_replay() ) {
			\WP_CLI::add_command( 'aralia wompi replay', \Aralia\Cli\WompiReplayCommand::class );
		}
	}
}

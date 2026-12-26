<?php
/**
 * Wiring.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Parcelpoint\Admin\OrderList;
use Parcelpoint\Admin\OrderPanel;
use Parcelpoint\Admin\SettingsScreen;
use Parcelpoint\Carrier\Carrier;
use Parcelpoint\Carrier\NovaPoshta\Client;
use Parcelpoint\Carrier\NovaPoshta\NovaPoshta;
use Parcelpoint\Checkout\Assets;
use Parcelpoint\Checkout\BlockCheckout;
use Parcelpoint\Checkout\Checkout;
use Parcelpoint\Checkout\ClassicCheckout;
use Parcelpoint\Checkout\DirectoryRoutes;
use Parcelpoint\Checkout\Rates;
use Parcelpoint\Directory\Directory;
use Parcelpoint\Directory\Sync;
use Parcelpoint\Shipment\LabelService;
use Parcelpoint\Shipment\Shipments;
use Parcelpoint\Shipment\Tracker;
use Parcelpoint\Storage\Database;
use Parcelpoint\Storage\Schema;

/**
 * Builds the objects and connects them to WordPress.
 */
final class Plugin {

	private const JOBS_CHECKED = 'parcelpoint_jobs_checked';

	/**
	 * The one instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Carrier, once somebody needs it.
	 *
	 * @var Carrier|null
	 */
	private ?Carrier $carrier = null;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * Database.
	 *
	 * @var Database
	 */
	private readonly Database $db;

	/**
	 * Directory.
	 *
	 * @var Directory
	 */
	private readonly Directory $directory;

	/**
	 * Constructor.
	 */
	private function __construct() {
		global $wpdb;

		$this->settings  = new Settings();
		$this->db        = new Database( $wpdb );
		$this->directory = new Directory( $this->db );
	}

	/**
	 * The plugin.
	 */
	public static function instance(): self {
		self::$instance ??= new self();

		return self::$instance;
	}

	/**
	 * Adds the first hooks. The rest waits until WooCommerce is there.
	 */
	public function register(): void {
		add_action(
			'before_woocommerce_init',
			static function (): void {
				FeaturesUtil::declare_compatibility( 'custom_order_tables', PARCELPOINT_FILE );
				FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PARCELPOINT_FILE );
			}
		);
		add_action( 'woocommerce_loaded', array( $this, 'start' ) );
		add_action(
			'init',
			static function (): void {
				load_plugin_textdomain( 'parcelpoint', false, dirname( plugin_basename( PARCELPOINT_FILE ) ) . '/languages' );
			},
			0
		);
	}

	/**
	 * Adds the hooks that need WooCommerce.
	 */
	public function start(): void {
		$checkout = new Checkout( $this->directory, $this->settings );
		$assets   = new Assets();

		$checkout->register();
		$assets->register();
		( new ClassicCheckout( $checkout, $this->directory ) )->register();
		( new BlockCheckout( $checkout, $this->directory ) )->register();
		( new CustomerView( $this ) )->register();
		( new Privacy( $this ) )->register();

		if ( is_admin() ) {
			( new SettingsScreen( $this ) )->register();
			( new OrderPanel( $this ) )->register();
			( new OrderList( $this ) )->register();
		}

		add_action( 'rest_api_init', array( new DirectoryRoutes( $this->directory ), 'register' ) );
		add_action( 'action_scheduler_init', array( $this, 'install' ) );
		add_action( 'action_scheduler_ensure_recurring_actions', array( new Scheduler(), 'ensure' ) );

		add_action( Scheduler::SYNC_START, fn() => $this->sync()->start() );
		add_action( Scheduler::SYNC_NOW, fn() => $this->sync()->start() );
		add_action(
			Scheduler::SYNC_STEP,
			function (): void {
				$this->sync()->run();
			}
		);
		add_action( Scheduler::TRACK, fn() => $this->tracker()->run() );
		add_action( Scheduler::CREATE_LABEL, fn( $order_id, $attempt = 1 ) => $this->labels()->create_in_background( (int) $order_id, (int) $attempt ), 10, 2 );
		add_action( Scheduler::CHECK_LABEL, fn( $order_id, $attempt = 1 ) => $this->labels()->check_in_background( (int) $order_id, (int) $attempt ), 10, 2 );

		add_action( 'woocommerce_delete_order', fn( $order_id ) => $this->shipments()->remove( (int) $order_id ) );
		add_action(
			'deleted_post',
			function ( $post_id, $post ): void {
				if ( 'shop_order' === $post->post_type ) {
					$this->shipments()->remove( (int) $post_id );
				}
			},
			10,
			2
		);
	}

	/**
	 * Creates the tables and the jobs after an installation or an update. An activation hook would miss updates and new
	 * sites of a network.
	 *
	 * Now and then it also looks for repeating jobs that are gone: Action Scheduler plans the next run only after the last
	 * one has ended, so a killed process breaks the chain. Newer versions repair that on their own.
	 */
	public function install(): void {
		$schema = new Schema( $this->db );

		if ( ! $schema->is_outdated() ) {
			if ( ( is_admin() || wp_doing_cron() ) && false === get_transient( self::JOBS_CHECKED ) ) {
				set_transient( self::JOBS_CHECKED, 1, HOUR_IN_SECONDS );
				( new Scheduler() )->ensure();
			}

			return;
		}

		$schema->install();
		$scheduler = new Scheduler();
		$scheduler->ensure();

		if ( ! $this->directory->is_ready() ) {
			$scheduler->sync_now();
		}
	}

	/**
	 * Runs on deactivation. The data stays. The jobs come back with the next activation, because the schema counts as new.
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			( new Scheduler() )->clear();
		}

		delete_option( Schema::OPTION );
	}

	/**
	 * Settings.
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Directory.
	 */
	public function directory(): Directory {
		return $this->directory;
	}

	/**
	 * Carrier.
	 *
	 * @param bool $is_new Whether the API key has just changed.
	 */
	public function carrier( bool $is_new = false ): Carrier {
		if ( null === $this->carrier || $is_new ) {
			$carrier = new NovaPoshta( new Client( $this->settings->api_key(), $this->settings->api_url(), $this->settings->print_url(), new Logger() ) );

			/**
			 * Replaces the carrier.
			 *
			 * @param Carrier $carrier Nova Poshta.
			 */
			$this->carrier = apply_filters( 'parcelpoint_carrier', $carrier );
		}

		return $this->carrier;
	}

	/**
	 * Prices.
	 */
	public function rates(): Rates {
		return new Rates( $this->carrier() );
	}

	/**
	 * Directory download.
	 */
	public function sync(): Sync {
		return new Sync( $this->carrier(), $this->directory, new Scheduler(), new Logger() );
	}

	/**
	 * Shipments.
	 */
	public function shipments(): Shipments {
		return new Shipments( $this->db, $this->settings->site_id() );
	}

	/**
	 * Labels.
	 */
	public function labels(): LabelService {
		return new LabelService( $this->carrier(), $this->directory, $this->shipments(), $this->settings, new Scheduler() );
	}

	/**
	 * Tracking.
	 */
	public function tracker(): Tracker {
		return new Tracker( $this->carrier(), $this->shipments(), $this->settings, new Logger() );
	}
}

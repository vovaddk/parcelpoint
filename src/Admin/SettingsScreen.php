<?php
/**
 * Settings screen.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Admin;

use Parcelpoint\Carrier\CarrierException;
use Parcelpoint\Checkout\DirectoryRoutes;
use Parcelpoint\Directory\Sync;
use Parcelpoint\Domain\Phone;
use Parcelpoint\Plugin;
use Parcelpoint\Scheduler;
use Parcelpoint\Settings;

/**
 * Section under WooCommerce > Settings > Shipping.
 */
final class SettingsScreen {

	/**
	 * Not the identifier of the shipping method: WooCommerce would take the section for its settings and not save them.
	 */
	public const SECTION = 'parcelpoint-settings';

	private const SYNC_ACTION = 'parcelpoint_sync';

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( private readonly Plugin $plugin ) {}

	/**
	 * Address of the section.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=shipping&section=' . self::SECTION );
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_get_sections_shipping', array( $this, 'add_section' ) );
		add_filter( 'woocommerce_get_settings_shipping', array( $this, 'fields' ), 10, 2 );
		add_action( 'woocommerce_admin_field_parcelpoint_key', array( $this, 'show_key' ) );
		add_action( 'woocommerce_admin_field_parcelpoint_picker', array( $this, 'show_picker' ) );
		add_action( 'woocommerce_admin_field_parcelpoint_status', array( $this, 'show_status' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::API_KEY, array( $this, 'clean_key' ), 10, 3 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::SENDER_POINT, array( $this, 'clean_point' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::SENDER_PHONE, array( $this, 'clean_phone' ) );

		foreach ( array( Settings::ITEM_WEIGHT, Settings::BOX_LENGTH, Settings::BOX_WIDTH, Settings::BOX_HEIGHT ) as $option ) {
			add_filter( 'woocommerce_admin_settings_sanitize_option_' . $option, array( $this, 'clean_number' ), 10, 2 );
		}

		add_action( 'woocommerce_settings_saved', array( $this, 'load_senders' ) );
		add_action( 'admin_post_' . self::SYNC_ACTION, array( $this, 'start_sync' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PARCELPOINT_FILE ), array( $this, 'add_link' ) );
	}

	/**
	 * Adds the section.
	 *
	 * @param array<string, string> $sections Sections.
	 *
	 * @return array<string, string>
	 */
	public function add_section( array $sections ): array {
		$sections[ self::SECTION ] = __( 'Nova Poshta (Parcelpoint)', 'parcelpoint' );

		return $sections;
	}

	/**
	 * Adds a link on the plugins screen.
	 *
	 * @param array<int|string, string> $links Links.
	 *
	 * @return array<int|string, string>
	 */
	public function add_link( array $links ): array {
		return array( 'settings' => sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'parcelpoint' ) ) ) + $links;
	}

	/**
	 * Fields of the section.
	 *
	 * @param array<int, array<string, mixed>> $fields  Fields.
	 * @param string                           $section Section.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields( array $fields, string $section ): array {
		if ( self::SECTION !== $section ) {
			return $fields;
		}

		wp_enqueue_script( 'parcelpoint-admin' );
		wp_enqueue_style( 'parcelpoint-admin' );

		$senders  = array( '' => __( 'Save the API key to load the senders', 'parcelpoint' ) );
		$statuses = array( '' => __( 'Leave the order as it is', 'parcelpoint' ) );

		foreach ( $this->plugin->settings()->senders() as $key => $sender ) {
			unset( $senders[''] );
			$senders[ $key ] = $sender->name;
		}

		foreach ( wc_get_order_statuses() as $status => $label ) {
			$statuses[ substr( $status, 3 ) ] = $label;
		}

		return array(
			array(
				'type'  => 'title',
				'id'    => 'parcelpoint_account',
				'title' => __( 'Account', 'parcelpoint' ),
				'desc'  => __( 'Parcelpoint is an unofficial extension. It is not affiliated with Nova Poshta.', 'parcelpoint' ),
			),
			array(
				'type'     => 'parcelpoint_key',
				'id'       => Settings::API_KEY,
				'title'    => __( 'API key', 'parcelpoint' ),
				'autoload' => false,
			),
			array(
				'type'     => 'select',
				'id'       => Settings::SENDER,
				'title'    => __( 'Sender', 'parcelpoint' ),
				'options'  => $senders,
				'default'  => '',
				'autoload' => false,
			),
			array(
				'type'        => 'text',
				'id'          => Settings::SENDER_PHONE,
				'title'       => __( 'Phone of the sender', 'parcelpoint' ),
				'placeholder' => '067 123 45 67',
				'autoload'    => false,
			),
			array(
				'type'  => 'parcelpoint_picker',
				'id'    => Settings::SENDER_POINT,
				'title' => __( 'Branch you ship from', 'parcelpoint' ),
			),
			array(
				'type'     => 'select',
				'id'       => Settings::PAYMENT_METHOD,
				'title'    => __( 'You pay the carrier', 'parcelpoint' ),
				'desc_tip' => __( 'Without cash needs a contract with the carrier.', 'parcelpoint' ),
				'default'  => 'Cash',
				'options'  => array(
					'Cash'    => __( 'In cash', 'parcelpoint' ),
					'NonCash' => __( 'Without cash', 'parcelpoint' ),
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'parcelpoint_account',
			),
			array(
				'type'  => 'title',
				'id'    => 'parcelpoint_parcel',
				'title' => __( 'Parcel', 'parcelpoint' ),
				'desc'  => __( 'Used for products without weight or dimensions.', 'parcelpoint' ),
			),
			self::number( Settings::ITEM_WEIGHT, __( 'Weight of an item, kg', 'parcelpoint' ), '0.5' ),
			self::number( Settings::BOX_LENGTH, __( 'Box length, cm', 'parcelpoint' ), '30' ),
			self::number( Settings::BOX_WIDTH, __( 'Box width, cm', 'parcelpoint' ), '20' ),
			self::number( Settings::BOX_HEIGHT, __( 'Box height, cm', 'parcelpoint' ), '10' ),
			array(
				'type'              => 'text',
				'id'                => Settings::DESCRIPTION,
				'title'             => __( 'Contents on the label', 'parcelpoint' ),
				'default'           => 'Товари',
				'custom_attributes' => array( 'maxlength' => '36' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'parcelpoint_parcel',
			),
			array(
				'type'  => 'title',
				'id'    => 'parcelpoint_orders',
				'title' => __( 'Checkout and orders', 'parcelpoint' ),
			),
			array(
				'type'    => 'checkbox',
				'id'      => Settings::RELAX_ADDRESS,
				'title'   => __( 'Address', 'parcelpoint' ),
				'desc'    => __( 'Street, city, region and postcode are optional for addresses in Ukraine. Orders with another shipping method are still refused without them.', 'parcelpoint' ),
				'default' => 'yes',
			),
			array(
				'type'    => 'select',
				'id'      => Settings::DELIVERED_STATUS,
				'title'   => __( 'When the parcel was collected', 'parcelpoint' ),
				'default' => 'completed',
				'options' => $statuses,
			),
			array(
				'type'    => 'select',
				'id'      => Settings::REFUSED_STATUS,
				'title'   => __( 'When the parcel was refused', 'parcelpoint' ),
				'default' => 'on-hold',
				'options' => $statuses,
			),
			array(
				'type'  => 'parcelpoint_status',
				'id'    => 'parcelpoint_status',
				'title' => __( 'Branch directory', 'parcelpoint' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'parcelpoint_orders',
			),
		);
	}

	/**
	 * Prints the field for the key. The key itself is never printed, and the custom type keeps it out of the REST API of WooCommerce.
	 *
	 * @param array<string, mixed> $field Field.
	 */
	public function show_key( array $field ): void {
		$settings = $this->plugin->settings();
		$has_key  = '' !== $settings->api_key();
		?>
		<tr>
			<th scope="row" class="titledesc"><label for="<?php echo esc_attr( $field['id'] ); ?>"><?php echo esc_html( $field['title'] ); ?></label></th>
			<td class="forminp">
				<?php if ( $settings->has_key_constant() ) : ?>
					<input type="text" id="<?php echo esc_attr( $field['id'] ); ?>" value="<?php esc_attr_e( 'Set in wp-config.php', 'parcelpoint' ); ?>" disabled>
				<?php else : ?>
					<input type="password" id="<?php echo esc_attr( $field['id'] ); ?>" name="<?php echo esc_attr( $field['id'] ); ?>" value="" autocomplete="off"
						placeholder="<?php echo esc_attr( $has_key ? __( 'Saved. Type a new one to replace it', 'parcelpoint' ) : '' ); ?>">
					<?php if ( $has_key ) : ?>
						<p><label><input type="checkbox" name="parcelpoint_remove_key" value="1"> <?php esc_html_e( 'Remove the saved key', 'parcelpoint' ); ?></label></p>
					<?php endif; ?>
					<p class="description">
						<?php
						/* translators: %s: name of a PHP constant. */
						printf( esc_html__( 'Safer: define %s in wp-config.php. Then the key is not in the database.', 'parcelpoint' ), '<code>PARCELPOINT_API_KEY</code>' );
						?>
					</p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Prints the picker for the branch of the shop.
	 *
	 * @param array<string, mixed> $field Field.
	 */
	public function show_picker( array $field ): void {
		$point = $this->plugin->directory()->point_by_ref( $this->plugin->settings()->sender_point() );
		$city  = null === $point ? null : $this->plugin->directory()->city_by_ref( $point->city_ref );
		$state = array(
			'city'  => null === $city ? null : DirectoryRoutes::city( $city ),
			'point' => null === $point ? null : DirectoryRoutes::point( $point, null ),
		);
		?>
		<tr>
			<th scope="row" class="titledesc"><?php echo esc_html( $field['title'] ); ?></th>
			<td class="forminp">
				<?php if ( $this->plugin->directory()->is_ready() ) : ?>
					<div class="parcelpoint-admin-picker" data-state="<?php echo esc_attr( (string) wp_json_encode( $state ) ); ?>">
						<input type="hidden" name="<?php echo esc_attr( $field['id'] ); ?>" value="<?php echo esc_attr( $point->ref ?? '' ); ?>">
						<div class="parcelpoint-root"></div>
					</div>
				<?php else : ?>
					<p><?php esc_html_e( 'You can choose it as soon as the directory has been downloaded.', 'parcelpoint' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Prints how old the directory is and what is wrong with it.
	 *
	 * @param array<string, mixed> $field Field.
	 */
	public function show_status( array $field ): void {
		$active = $this->plugin->directory()->active();
		$sync   = Sync::state();
		$phone  = get_option( 'woocommerce_checkout_phone_field', 'optional' );
		?>
		<tr>
			<th scope="row" class="titledesc"><?php echo esc_html( $field['title'] ); ?></th>
			<td class="forminp" id="parcelpoint-directory">
				<p>
					<?php
					if ( $active['generation'] > 0 ) {
						/* translators: 1: number of cities, 2: number of points, 3: date and time. */
						echo esc_html( sprintf( __( '%1$s cities, %2$s points, updated %3$s.', 'parcelpoint' ), number_format_i18n( $active['cities'] ), number_format_i18n( $active['points'] ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $active['updated'] ) ) );
					} else {
						esc_html_e( 'Not downloaded yet. Until then the shipping method is not offered.', 'parcelpoint' );
					}
					?>
				</p>
				<?php if ( null !== $sync && '' !== $sync['error'] ) : ?>
					<p class="parcelpoint-problem">
						<?php
						/* translators: %s: message of the carrier. */
						echo esc_html( sprintf( __( 'The last download failed: %s', 'parcelpoint' ), $sync['error'] ) );
						?>
					</p>
				<?php elseif ( null !== $sync ) : ?>
					<p>
						<?php
						/* translators: %d: page number. */
						echo esc_html( sprintf( 'cities' === $sync['stage'] ? __( 'Downloading cities, page %d.', 'parcelpoint' ) : __( 'Downloading points, page %d.', 'parcelpoint' ), $sync['page'] ) );
						?>
					</p>
				<?php endif; ?>
				<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::SYNC_ACTION ), self::SYNC_ACTION ) ); ?>"><?php esc_html_e( 'Update now', 'parcelpoint' ); ?></a></p>
				<?php if ( 'required' !== $phone ) : ?>
					<p class="parcelpoint-problem"><?php esc_html_e( 'The carrier needs a phone number, but the phone field of your checkout is not required. Customers will learn that only when they place the order.', 'parcelpoint' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Keeps the saved key unless there is a new one or it should be removed.
	 *
	 * @param mixed                $value Value after the general clean-up.
	 * @param array<string, mixed> $field Field.
	 * @param mixed                $raw   Value from the form.
	 */
	public function clean_key( $value, array $field, $raw ): ?string {
		unset( $value, $field );
		$key = is_string( $raw ) ? trim( $raw ) : '';

		if ( '' !== $key && 1 === preg_match( '/^[0-9a-zA-Z]{10,64}$/', $key ) ) {
			return $key;
		}

		if ( '' !== $key ) {
			\WC_Admin_Settings::add_error( __( 'The API key was not saved: it consists of letters and digits only.', 'parcelpoint' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce has checked its nonce.
		return '' === $key && isset( $_POST['parcelpoint_remove_key'] ) ? '' : null;
	}

	/**
	 * Accepts only a point that exists. Null keeps the old value, also when the field was not shown.
	 *
	 * @param mixed $value Value.
	 */
	public function clean_point( $value ): ?string {
		return '' === $value || ( is_string( $value ) && null !== $this->plugin->directory()->point_by_ref( $value ) ) ? $value : null;
	}

	/**
	 * Accepts only a Ukrainian phone number. Null keeps the old value.
	 *
	 * @param mixed $value Value.
	 */
	public function clean_phone( $value ): ?string {
		$value = is_string( $value ) ? $value : '';

		if ( '' === $value || null !== Phone::normalize( $value ) ) {
			return $value;
		}

		\WC_Admin_Settings::add_error( __( 'The phone of the sender was not saved: it is not a Ukrainian number.', 'parcelpoint' ) );

		return null;
	}

	/**
	 * Accepts only positive numbers, with a comma too. Null keeps the old value.
	 *
	 * @param mixed                $value Value.
	 * @param array<string, mixed> $field Field.
	 */
	public function clean_number( $value, array $field ): ?string {
		$value = str_replace( ',', '.', is_string( $value ) ? trim( $value ) : '' );

		if ( is_numeric( $value ) && (float) $value > 0 && (float) $value < 1000 ) {
			return $value;
		}

		/* translators: %s: name of the field. */
		\WC_Admin_Settings::add_error( sprintf( __( '"%s" was not saved: it must be a number above 0.', 'parcelpoint' ), (string) ( $field['title'] ?? '' ) ) );

		return null;
	}

	/**
	 * Loads the senders after our section was saved. This also shows whether the key works.
	 */
	public function load_senders(): void {
		global $current_section;

		if ( self::SECTION !== $current_section ) {
			return;
		}

		$carrier = $this->plugin->carrier( true );

		if ( ! $carrier->is_configured() ) {
			$this->plugin->settings()->save_senders( array() );
			return;
		}

		try {
			$this->plugin->settings()->save_senders( $carrier->senders() );
		} catch ( CarrierException $error ) {
			/* translators: %s: message of the carrier. */
			\WC_Admin_Settings::add_error( sprintf( __( 'The senders could not be loaded: %s', 'parcelpoint' ), $error->getMessage() ) );
		}
	}

	/**
	 * Starts a download of the directory.
	 */
	public function start_sync(): void {
		check_admin_referer( self::SYNC_ACTION );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'parcelpoint' ), '', array( 'response' => 403 ) );
		}

		$this->plugin->sync()->start();
		( new Scheduler() )->ensure();
		wp_safe_redirect( self::url() . '#parcelpoint-directory' );
		exit;
	}

	/**
	 * A field for a number.
	 *
	 * @param string $id      Option.
	 * @param string $title   Title.
	 * @param string $initial Value before it is saved.
	 *
	 * @return array<string, mixed>
	 */
	private static function number( string $id, string $title, string $initial ): array {
		return array(
			'type'              => 'text',
			'id'                => $id,
			'title'             => $title,
			'default'           => $initial,
			'css'               => 'width: 6em;',
			'custom_attributes' => array( 'inputmode' => 'decimal' ),
		);
	}
}

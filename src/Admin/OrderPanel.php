<?php
/**
 * Panel on the order screen.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Admin;

use Parcelpoint\Carrier\CarrierException;
use Parcelpoint\Checkout\DirectoryRoutes;
use Parcelpoint\Domain\Parcel;
use Parcelpoint\OrderPoint;
use Parcelpoint\Plugin;
use Parcelpoint\Shipment\Draft;
use Parcelpoint\Shipment\LabelError;
use Parcelpoint\Shipment\Shipment;
use Parcelpoint\Shipment\State;

/**
 * Creates, checks, prints and deletes the label of one order.
 */
final class OrderPanel {

	private const AJAX_ACTION = 'parcelpoint_label';
	private const PDF_ACTION  = 'parcelpoint_pdf';

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( private readonly Plugin $plugin ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ), 10, 2 );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'answer' ) );
		add_action( 'admin_post_' . self::PDF_ACTION, array( $this, 'send_pdf' ) );
	}

	/**
	 * Adds the panel to orders that go to a point.
	 *
	 * @param string $screen Screen or post type.
	 * @param mixed  $post   Post with the old order storage, order with the new one.
	 */
	public function add( string $screen, $post ): void {
		if ( ! in_array( $screen, array( 'shop_order', wc_get_page_screen_id( 'shop-order' ) ), true ) ) {
			return;
		}

		$order = $post instanceof \WP_Post ? wc_get_order( $post->ID ) : $post;

		if ( ! $order instanceof \WC_Order || ( ! OrderPoint::is_ours( $order ) && null === $this->plugin->shipments()->find( $order->get_id() ) ) ) {
			return;
		}

		wp_enqueue_script( 'parcelpoint-admin' );
		wp_enqueue_style( 'parcelpoint-admin' );
		add_meta_box( 'parcelpoint', $this->plugin->carrier()->name(), fn() => $this->show( $order ), $screen, 'side', 'high' );
	}

	/**
	 * Prints the panel.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function show( \WC_Order $order ): void {
		printf(
			'<div class="parcelpoint-panel" data-url="%s" data-action="%s" data-order="%d" data-nonce="%s" data-failed="%s"><div class="parcelpoint-panel-body">%s</div><p class="parcelpoint-problem" role="alert"></p></div>',
			esc_url( admin_url( 'admin-ajax.php' ) ),
			esc_attr( self::AJAX_ACTION ),
			(int) $order->get_id(),
			esc_attr( wp_create_nonce( self::AJAX_ACTION . $order->get_id() ) ),
			esc_attr__( 'No answer from the shop. Please reload the page before you try again.', 'parcelpoint' ),
			$this->body( $order ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in body().
		);
	}

	/**
	 * Contents of the panel.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function body( \WC_Order $order ): string {
		$shipment = $this->plugin->shipments()->find( $order->get_id() );
		ob_start();
		printf( '<input type="hidden" data-field="seen" value="%s">', esc_attr( $shipment?->version() ?? '' ) );

		match ( $shipment?->state ) {
			State::Created                   => $this->show_label( $order, $shipment ),
			State::Sending, State::Uncertain => $this->show_doubt( $shipment ),
			default                          => $this->show_form( $order, $shipment ),
		};

		return (string) ob_get_clean();
	}

	/**
	 * Prints the form for a new label.
	 *
	 * @param \WC_Order     $order    Order.
	 * @param Shipment|null $shipment Earlier attempt.
	 */
	private function show_form( \WC_Order $order, ?Shipment $shipment ): void {
		$draft   = $this->plugin->labels()->draft( $order );
		$missing = $this->plugin->settings()->missing();
		$point   = $this->plugin->directory()->point_by_ref( $draft->point_ref );
		$city    = $this->plugin->directory()->city_by_ref( $point->city_ref ?? (string) $order->get_meta( OrderPoint::CITY ) );
		$state   = array(
			'city'   => null === $city ? null : DirectoryRoutes::city( $city ),
			'point'  => null === $point ? null : DirectoryRoutes::point( $point, $draft->parcel ),
			'parcel' => implode( 'x', array( $draft->parcel->weight, ...$draft->parcel->sides ) ),
		);

		if ( null !== $shipment && State::Failed === $shipment->state && '' !== $shipment->error ) {
			printf( '<p class="parcelpoint-problem">%s</p>', esc_html( $shipment->error ) );
		}

		if ( null !== $shipment && State::Failed === $shipment->state && $shipment->doubtful_since > 0 ) {
			printf( '<p>%s</p>', esc_html__( 'Before a new label is requested, the shop looks once more for one from the last request.', 'parcelpoint' ) );
			$this->show_forget();
		}

		if ( array() !== $missing ) {
			printf(
				'<p class="parcelpoint-problem">%s <a href="%s">%s</a></p>',
				/* translators: %s: list of settings. */
				esc_html( sprintf( __( 'Please complete the settings first: %s.', 'parcelpoint' ), implode( ', ', $missing ) ) ),
				esc_url( SettingsScreen::url() ),
				esc_html__( 'Settings', 'parcelpoint' )
			);
		}

		if ( 'cod' === $order->get_payment_method() ) {
			printf( '<p class="parcelpoint-problem">%s</p>', esc_html__( 'The customer pays on delivery. This extension does not ask the carrier to collect money, so please arrange that yourself.', 'parcelpoint' ) );
		}
		?>
		<div class="parcelpoint-admin-picker" data-state="<?php echo esc_attr( (string) wp_json_encode( $state ) ); ?>">
			<input type="hidden" data-field="point" value="<?php echo esc_attr( $draft->point_ref ); ?>">
			<div class="parcelpoint-root"></div>
		</div>
		<div class="parcelpoint-measures">
			<?php
			$this->show_number( 'weight', __( 'Weight, kg', 'parcelpoint' ), $draft->parcel->weight );
			$this->show_number( 'length', __( 'Length, cm', 'parcelpoint' ), $draft->parcel->sides[0] );
			$this->show_number( 'width', __( 'Width, cm', 'parcelpoint' ), $draft->parcel->sides[1] );
			$this->show_number( 'height', __( 'Height, cm', 'parcelpoint' ), $draft->parcel->sides[2] );
			$this->show_number( 'value', __( 'Declared value, UAH', 'parcelpoint' ), $draft->declared_value );
			?>
		</div>
		<p><button type="button" class="button button-primary" data-operation="create"><?php esc_html_e( 'Create label', 'parcelpoint' ); ?></button></p>
		<?php
	}

	/**
	 * Prints what is known about a label that may exist.
	 *
	 * @param Shipment $shipment Shipment.
	 */
	private function show_doubt( Shipment $shipment ): void {
		printf(
			'<p>%s</p>',
			State::Sending === $shipment->state
				? esc_html__( 'The label is being created.', 'parcelpoint' )
				: esc_html__( 'The carrier did not answer clearly, so the label may exist. The shop looks for it in the background. No second label is created before that is known.', 'parcelpoint' )
		);

		if ( '' !== $shipment->error ) {
			printf( '<p class="parcelpoint-problem">%s</p>', esc_html( $shipment->error ) );
		}

		printf( '<p><button type="button" class="button" data-operation="check">%s</button></p>', esc_html__( 'Check now', 'parcelpoint' ) );

		if ( State::Uncertain === $shipment->state ) {
			$this->show_forget();
		}
	}

	/**
	 * Prints the label data.
	 *
	 * @param \WC_Order $order    Order.
	 * @param Shipment  $shipment Shipment.
	 */
	private function show_label( \WC_Order $order, Shipment $shipment ): void {
		if ( null === $shipment->label ) {
			printf( '<p>%s</p>', esc_html__( 'The data of this parcel was erased.', 'parcelpoint' ) );
			return;
		}

		$label = $shipment->label;
		$rows  = array(
			__( 'Status', 'parcelpoint' )   => '' === $shipment->status_text ? __( 'Label created', 'parcelpoint' ) : $shipment->status_text,
			__( 'Cost', 'parcelpoint' )     => null === $label->cost ? '' : number_format_i18n( $label->cost, 2 ) . ' ₴',
			__( 'Expected', 'parcelpoint' ) => $label->delivery,
		);

		printf( '<p class="parcelpoint-number"><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p><dl>', esc_url( $this->plugin->carrier()->tracking_url( $label->number ) ), esc_html( $label->number ) );

		foreach ( array_filter( $rows ) as $name => $value ) {
			printf( '<dt>%s</dt><dd>%s</dd>', esc_html( $name ), esc_html( $value ) );
		}

		printf(
			'</dl><p><a class="button button-primary" href="%s" target="_blank">%s</a> <button type="button" class="button-link button-link-delete" data-operation="delete" data-confirm="%s">%s</button></p>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::PDF_ACTION . '&order=' . $order->get_id() ), self::PDF_ACTION . $order->get_id() ) ),
			esc_html__( 'Print label', 'parcelpoint' ),
			esc_attr__( 'Delete this label at the carrier? This cannot be undone.', 'parcelpoint' ),
			esc_html__( 'Delete label', 'parcelpoint' )
		);
		$this->show_forget();
	}

	/**
	 * Prints the way out for a person who knows better than the shop.
	 */
	private function show_forget(): void {
		printf(
			'<p><button type="button" class="button-link" data-operation="forget" data-confirm="%s">%s</button></p>',
			esc_attr__( 'Only go on if your business cabinet shows no label for this order. The shop forgets the label and lets you create a new one. Nothing is deleted at the carrier.', 'parcelpoint' ),
			esc_html__( 'The cabinet has no such label', 'parcelpoint' )
		);
	}

	/**
	 * Prints a field for a number.
	 *
	 * @param string    $name  Name.
	 * @param string    $label Label.
	 * @param float|int $value Value.
	 */
	private function show_number( string $name, string $label, float|int $value ): void {
		printf( '<label>%s<input type="text" inputmode="decimal" data-field="%s" value="%s"></label>', esc_html( $label ), esc_attr( $name ), esc_attr( (string) $value ) );
	}

	/**
	 * Answers the buttons of the panel.
	 */
	public function answer(): void {
		$order_id = isset( $_POST['order'] ) ? absint( $_POST['order'] ) : 0;
		check_ajax_referer( self::AJAX_ACTION . $order_id );

		$order = current_user_can( 'edit_shop_orders' ) ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'parcelpoint' ) ), 403 );
		}

		$message    = '';
		$operation  = isset( $_POST['operation'] ) ? sanitize_key( $_POST['operation'] ) : '';
		$parameters = array();

		foreach ( array( 'seen', 'point', 'weight', 'length', 'width', 'height', 'value' ) as $name ) {
			$parameters[ $name ] = isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
		}

		try {
			switch ( $operation ) {
				case 'create':
					$this->create( $order, $parameters );
					break;
				case 'check':
					$this->plugin->labels()->check( $order );
					break;
				case 'forget':
					$this->plugin->labels()->forget( $order, $parameters['seen'] );
					break;
				case 'delete':
					$this->plugin->labels()->delete( $order, $parameters['seen'] );
					break;
			}
		} catch ( LabelError $error ) {
			$message = $error->getMessage();
		}

		wp_send_json_success(
			array(
				'html'    => $this->body( $order ),
				'message' => $message,
				// The address form of the page is older and would be saved with the next "Update" of the order.
				'address' => array(
					'first_name' => $order->get_shipping_first_name( 'edit' ),
					'last_name'  => $order->get_shipping_last_name( 'edit' ),
					'address_1'  => $order->get_shipping_address_1( 'edit' ),
					'address_2'  => $order->get_shipping_address_2( 'edit' ),
					'city'       => $order->get_shipping_city( 'edit' ),
					'state'      => $order->get_shipping_state( 'edit' ),
					'postcode'   => $order->get_shipping_postcode( 'edit' ),
					'country'    => $order->get_shipping_country( 'edit' ),
				),
			)
		);
	}

	/**
	 * Creates the label with the data from the panel.
	 *
	 * @param \WC_Order             $order Order.
	 * @param array<string, string> $input Input.
	 *
	 * @throws LabelError When something is wrong with the data or the label.
	 */
	private function create( \WC_Order $order, array $input ): void {
		$number = static fn( string $name ): float => (float) str_replace( ',', '.', $input[ $name ] );

		try {
			$parcel = new Parcel( $number( 'weight' ), $number( 'length' ), $number( 'width' ), $number( 'height' ) );
		} catch ( \InvalidArgumentException ) {
			throw new LabelError( __( 'Weight and dimensions must be numbers above 0.', 'parcelpoint' ) );
		}

		$point = $this->plugin->directory()->point_by_ref( $input['point'] );
		$state = $this->plugin->shipments()->find( $order->get_id() )?->state;

		// Written first: if the answer of the carrier gets lost, the order already says where the parcel goes.
		if ( null !== $point && OrderPoint::ref( $order ) !== $point->ref && in_array( $state, array( null, State::Failed, State::Deleted ), true ) ) {
			OrderPoint::set( $order, $point, $this->plugin->directory()->city_by_ref( $point->city_ref ) );
			$order->save();
		}

		$this->plugin->labels()->create( $order, new Draft( $input['point'], $parcel, (int) round( $number( 'value' ) ) ) );
	}

	/**
	 * Sends the label as a PDF. The shop fetches it, because the address at the carrier contains the API key.
	 */
	public function send_pdf(): void {
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		check_admin_referer( self::PDF_ACTION . $order_id );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'parcelpoint' ), '', array( 'response' => 403 ) );
		}

		$label = $this->plugin->shipments()->find( $order_id )?->label;

		if ( null === $label ) {
			wp_die( esc_html__( 'This order has no label.', 'parcelpoint' ), '', array( 'response' => 404 ) );
		}

		try {
			$pdf = $this->plugin->carrier()->label_pdf( $label );
		} catch ( CarrierException $error ) {
			wp_die( esc_html( $error->getMessage() ), '', array( 'response' => 502 ) );
		}

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: inline; filename="label-' . preg_replace( '/\W/', '', $label->number ) . '.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A PDF file.
		exit;
	}
}

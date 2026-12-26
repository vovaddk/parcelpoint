<?php
/**
 * Classic checkout.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Checkout;

use Parcelpoint\Directory\Directory;
use Parcelpoint\OrderPoint;

/**
 * Point picker for the checkout shortcode.
 */
final class ClassicCheckout {

	/**
	 * Constructor.
	 *
	 * @param Checkout  $checkout  Rules.
	 * @param Directory $directory Directory.
	 */
	public function __construct( private readonly Checkout $checkout, private readonly Directory $directory ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_before_order_notes', array( $this, 'show' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'remember' ) );
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'add_state' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'write' ) );
	}

	/**
	 * Prints the place for the picker. It stays hidden until our shipping method is chosen.
	 */
	public function show(): void {
		if ( ! $this->directory->is_ready() || ! WC()->cart instanceof \WC_Cart || ! WC()->cart->needs_shipping() ) {
			return;
		}

		wp_enqueue_script( 'parcelpoint-classic' );
		wp_enqueue_style( Assets::PICKER );
		$choice = Choice::current();
		?>
		<div id="parcelpoint" hidden>
			<h3><?php esc_html_e( 'Delivery point', 'parcelpoint' ); ?></h3>
			<input type="hidden" name="parcelpoint_city" value="<?php echo esc_attr( $choice->city ); ?>">
			<input type="hidden" name="parcelpoint_point" value="<?php echo esc_attr( $choice->point ); ?>">
			<div class="parcelpoint-root"></div>
			<?php echo $this->state(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in state(). ?>
		</div>
		<?php
	}

	/**
	 * Remembers the choice before the prices are calculated. WooCommerce has checked its nonce.
	 *
	 * @param mixed $form Serialized checkout form.
	 */
	public function remember( $form ): void {
		parse_str( is_string( $form ) ? $form : '', $fields );

		if ( isset( $fields['parcelpoint_city'], $fields['parcelpoint_point'] ) ) {
			$this->checkout->choose( self::text( $fields['parcelpoint_city'] ), self::text( $fields['parcelpoint_point'] ) );
		}
	}

	/**
	 * Sends the state with every update of the checkout.
	 *
	 * @param array<string, string> $fragments Parts of the page.
	 *
	 * @return array<string, string>
	 */
	public function add_state( array $fragments ): array {
		$fragments['#parcelpoint-state'] = $this->state();

		return $fragments;
	}

	/**
	 * Checks the point before the order is made.
	 *
	 * @param array<string, mixed> $data   Fields of the checkout.
	 * @param \WP_Error            $errors Errors.
	 */
	public function validate( array $data, \WP_Error $errors ): void {
		if ( ! $this->is_chosen( (array) ( $data['shipping_method'] ?? array() ) ) || ! WC()->cart->needs_shipping() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- WooCommerce has checked its nonce, and text() cleans the value.
		$point   = self::text( wp_unslash( $_POST['parcelpoint_point'] ?? '' ) );
		$phone   = self::text( $data['shipping_phone'] ?? '' );
		$problem = $this->checkout->problem( $point, '' === $phone ? self::text( $data['billing_phone'] ?? '' ) : $phone, $this->checkout->parcel() );

		if ( null !== $problem ) {
			$errors->add( 'parcelpoint', $problem );
		}
	}

	/**
	 * Writes the point to the new order. WooCommerce saves it.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function write( \WC_Order $order ): void {
		$point = OrderPoint::is_ours( $order ) ? $this->directory->point_by_ref( Choice::current()->point ) : null;

		if ( null !== $point ) {
			OrderPoint::set( $order, $point, $this->directory->city_by_ref( $point->city_ref ) );
		}
	}

	/**
	 * State of the picker as an element that WooCommerce can replace.
	 */
	private function state(): string {
		return sprintf( '<div id="parcelpoint-state" data-state="%s" hidden></div>', esc_attr( (string) wp_json_encode( $this->checkout->picker_state() ) ) );
	}

	/**
	 * Whether one of the chosen rates is ours.
	 *
	 * @param array<int|string, mixed> $rates Rate identifiers such as "parcelpoint:3".
	 */
	private function is_chosen( array $rates ): bool {
		foreach ( $rates as $rate ) {
			if ( is_string( $rate ) && ShippingMethod::ID === strtok( $rate, ':' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Clean text from a form value.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}
}

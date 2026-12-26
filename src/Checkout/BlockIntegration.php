<?php
/**
 * Scripts of the Checkout block.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Checkout;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

/**
 * Tells the Checkout block which scripts to load.
 */
final class BlockIntegration implements IntegrationInterface {

	/**
	 * {@inheritDoc}
	 */
	public function get_name() {
		return 'parcelpoint';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function initialize() {
		add_action(
			'woocommerce_blocks_enqueue_checkout_block_scripts_before',
			static function (): void {
				wp_enqueue_style( Assets::PICKER );
			}
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string[]
	 */
	public function get_script_handles() {
		return array( 'parcelpoint-block' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles() {
		return array( 'parcelpoint-block-editor' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, mixed>
	 */
	public function get_script_data() {
		return array();
	}
}

/**
 * Connects the picker to the checkout shortcode. WooCommerce fires its events through jQuery.
 */
jQuery( function ( $ ) {
	'use strict';

	const box = document.getElementById( 'parcelpoint' );

	if ( ! box ) {
		return;
	}

	const cityInput = box.querySelector( '[name="parcelpoint_city"]' );
	const pointInput = box.querySelector( '[name="parcelpoint_point"]' );
	const readState = () => JSON.parse( document.getElementById( 'parcelpoint-state' ).dataset.state );
	let isWaiting = false;

	const picker = window.parcelpoint.createPicker( box.querySelector( '.parcelpoint-root' ), {
		...readState(),
		onChange( city, point ) {
			cityInput.value = city?.ref ?? '';
			pointInput.value = point?.ref ?? '';
			isWaiting = true;
			$( document.body ).trigger( 'update_checkout' );
		},
	} );

	function isOurs() {
		const fields = document.querySelectorAll( 'input[name^="shipping_method"]:checked, input[name^="shipping_method"][type="hidden"], select[name^="shipping_method"]' );

		return Array.from( fields ).some( ( field ) => field.value.split( ':' )[ 0 ] === 'parcelpoint' );
	}

	function refresh() {
		box.hidden = ! isOurs();
	}

	$( document.body )
		.on( 'updated_checkout', () => {
			refresh();
			const state = readState();

			// An answer to an older request must not undo what was chosen after it.
			if ( ! isWaiting || ( ( state.city?.ref ?? '' ) === cityInput.value && ( state.point?.ref ?? '' ) === pointInput.value ) ) {
				isWaiting = false;
				picker.update( state );
				cityInput.value = state.city?.ref ?? '';
				pointInput.value = state.point?.ref ?? '';
			}
		} )
		.on( 'checkout_error', () => {
			if ( isOurs() && ! pointInput.value ) {
				picker.setError( window.parcelpoint.text.required );
			}
		} )
		.on( 'change', '[name^="shipping_method"]', refresh );

	refresh();
} );

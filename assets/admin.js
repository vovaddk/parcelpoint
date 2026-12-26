/**
 * Pickers in the settings and the label panel of an order.
 */
( function () {
	'use strict';

	/**
	 * Fills all picker places inside an element.
	 *
	 * @param {ParentNode} parent Element.
	 */
	function addPickers( parent ) {
		for ( const box of parent.querySelectorAll( '.parcelpoint-admin-picker' ) ) {
			const input = box.querySelector( 'input[type="hidden"]' );

			window.parcelpoint.createPicker( box.querySelector( '.parcelpoint-root' ), {
				...JSON.parse( box.dataset.state ),
				onChange( city, point ) {
					input.value = point?.ref ?? '';
					// WooCommerce enables its save button on this event.
					input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				},
			} );
		}
	}

	async function run( panel, button ) {
		const body = panel.querySelector( '.parcelpoint-panel-body' );
		const problem = panel.querySelector( '[role="alert"]' );
		const data = new FormData();

		data.set( 'action', panel.dataset.action );
		data.set( '_ajax_nonce', panel.dataset.nonce );
		data.set( 'order', panel.dataset.order );
		data.set( 'operation', button.dataset.operation );

		for ( const field of body.querySelectorAll( '[data-field]' ) ) {
			data.set( field.dataset.field, field.value );
		}

		problem.textContent = '';
		body.inert = true;
		panel.setAttribute( 'aria-busy', 'true' );

		try {
			const response = await fetch( panel.dataset.url, { method: 'POST', body: data } );
			const answer = await response.json();

			if ( answer.data.html ) {
				body.innerHTML = answer.data.html;
				addPickers( body );
			}

			problem.textContent = answer.data.message ?? '';

			// The address form of the order screen would bring back the old point with the next "Update".
			for ( const [ name, value ] of Object.entries( answer.data.address ?? {} ) ) {
				const field = document.getElementById( `_shipping_${ name }` );

				if ( field ) {
					field.value = value;
				}
			}
		} catch {
			problem.textContent = panel.dataset.failed;
		}

		body.inert = false;
		panel.removeAttribute( 'aria-busy' );
		body.querySelector( 'a, button' )?.focus();
	}

	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '.parcelpoint-panel [data-operation]' );

		if ( button && ( ! button.dataset.confirm || window.confirm( button.dataset.confirm ) ) ) {
			run( button.closest( '.parcelpoint-panel' ), button );
		}
	} );

	document.addEventListener( 'DOMContentLoaded', () => addPickers( document ) );
}() );

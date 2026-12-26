/**
 * Connects the picker to the Checkout block. No JSX, so no build step.
 */
( function () {
	'use strict';

	const { createElement, useEffect, useRef } = window.wp.element;
	const { select: read, useDispatch, useSelect } = window.wp.data;
	const { extensionCartUpdate, registerCheckoutBlock } = window.wc.blocksCheckout;
	const NAME = 'parcelpoint';
	const { text } = window.parcelpoint;

	const readState = ( select ) => select( 'wc/store/cart' ).getCartData().extensions?.[ NAME ];

	function PointBlock() {
		const root = useRef( null );
		const picker = useRef( null );
		const unsaved = useRef( null );
		const { state, isOurs, error } = useSelect( ( select ) => {
			const cart = select( 'wc/store/cart' ).getCartData();

			return {
				state: readState( select ),
				isOurs: cart.shippingRates.some( ( parcel ) => parcel.shipping_rates.some( ( rate ) => rate.selected && rate.method_id === NAME ) ),
				error: select( 'wc/store/validation' ).getValidationError( NAME ),
			};
		}, [] );
		const { setValidationErrors, clearValidationError } = useDispatch( 'wc/store/validation' );
		const { disableCheckoutFor, setExtensionData } = useDispatch( 'wc/store/checkout' );
		const point = state?.point?.ref ?? '';
		let problem = '';

		if ( isOurs ) {
			problem = point ? state.point.problem : text.required;
		}

		useEffect( () => {
			if ( ! isOurs ) {
				return;
			}

			picker.current = window.parcelpoint.createPicker( root.current, {
				city: state?.city,
				point: state?.point,
				parcel: state?.parcel,
				onChange( city, chosen ) {
					const choice = { city: city?.ref ?? '', point: chosen?.ref ?? '' };
					const finish = ( problem ) => {
						// Only the last choice counts. After a failure the picker shows what the shop knows.
						if ( unsaved.current === choice ) {
							unsaved.current = null;
							picker.current?.update( readState( read ) ?? {} );

							if ( problem ) {
								picker.current?.setError( problem );
							}
						}
					};

					unsaved.current = choice;
					// Until the shop knows the point, "Place Order" would do nothing and not say why.
					disableCheckoutFor( () => extensionCartUpdate( { namespace: NAME, data: choice } ).then( () => finish( '' ), () => finish( text.notSaved ) ) );
				},
			} );

			return () => {
				picker.current.destroy();
				picker.current = null;
			};
			// The picker is made once and gets later states through update().
		}, [ isOurs ] );

		useEffect( () => {
			// WooCommerce sends requests of its own, for example with the address. Their answers do not know the new choice
			// yet and must not undo it.
			if ( state && ! unsaved.current ) {
				picker.current?.update( state );
			}
		}, [ state ] );

		useEffect( () => {
			setExtensionData( NAME, { point: isOurs ? point : '' } );
		}, [ isOurs, point, setExtensionData ] );

		useEffect( () => {
			if ( problem ) {
				setValidationErrors( { [ NAME ]: { message: problem, hidden: true } } );
			} else {
				clearValidationError( NAME );
			}

			return () => clearValidationError( NAME );
		}, [ problem, setValidationErrors, clearValidationError ] );

		// WooCommerce unhides the error when somebody tries to place the order.
		const message = error && ! error.hidden ? error.message : '';

		useEffect( () => {
			if ( message ) {
				picker.current?.setError( message );
			}
		}, [ message ] );

		return isOurs ? createElement( 'div', { ref: root } ) : null;
	}

	registerCheckoutBlock( {
		metadata: {
			name: 'parcelpoint/point',
			parent: [ 'woocommerce/checkout-shipping-methods-block' ],
			// Makes WooCommerce show the block on checkout pages that were saved before the plugin came.
			attributes: { lock: { type: 'object', default: { remove: true, move: true } } },
		},
		component: PointBlock,
	} );
}() );

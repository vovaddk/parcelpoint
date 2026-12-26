/**
 * Shows in the editor where the picker will be. There is nothing to set.
 */
( function () {
	'use strict';

	const { createElement } = window.wp.element;
	const { useBlockProps } = window.wp.blockEditor;
	const { __ } = window.wp.i18n;

	window.wp.blocks.registerBlockType( 'parcelpoint/point', {
		apiVersion: 3,
		title: __( 'Nova Poshta delivery point', 'parcelpoint' ),
		category: 'woocommerce',
		icon: 'location',
		parent: [ 'woocommerce/checkout-shipping-methods-block' ],
		supports: { html: false, align: false, multiple: false, reusable: false },
		attributes: { lock: { type: 'object', default: { remove: true, move: true } } },
		edit: () => createElement( 'p', useBlockProps(), __( 'Customers who choose Nova Poshta pick a branch or a parcel locker here.', 'parcelpoint' ) ),
		save: () => null,
	} );
}() );

/**
 * City and point picker, used by both checkouts and by the admin screens.
 *
 * Two comboboxes after the ARIA pattern "editable combobox with list autocomplete": focus stays in the text field, and
 * aria-activedescendant tells screen readers which entry the arrow keys have reached.
 */
( function () {
	'use strict';

	const { cities, points, text } = window.parcelpoint;
	const TYPING_PAUSE = 200;
	let lastId = 0;

	/**
	 * Creates an element.
	 *
	 * @param {string}                  tag        Tag name.
	 * @param {Object}                  attributes Attributes. Texts go through textContent, never through HTML.
	 * @param {...(HTMLElement|string)} children   Children.
	 * @return {HTMLElement} Element.
	 */
	function create( tag, attributes = {}, ...children ) {
		const element = document.createElement( tag );

		for ( const [ name, value ] of Object.entries( attributes ) ) {
			if ( value !== null && value !== false ) {
				element.setAttribute( name, value === true ? '' : value );
			}
		}

		element.append( ...children );
		return element;
	}

	/**
	 * Asks the shop.
	 *
	 * @param {string}      address Address of the route. With plain permalinks it already has a query.
	 * @param {Object}      query   Parameters.
	 * @param {AbortSignal} signal  Signal.
	 * @return {Promise<Object[]>} Rows.
	 */
	async function search( address, query, signal ) {
		const url = new URL( address, window.location.href );

		for ( const [ name, value ] of Object.entries( query ) ) {
			url.searchParams.set( name, value );
		}

		const response = await fetch( url, { signal, headers: { Accept: 'application/json' } } );

		if ( ! response.ok ) {
			throw new Error( `HTTP ${ response.status }` );
		}

		return response.json();
	}

	/**
	 * A text field with a list of search results.
	 *
	 * @param {Object}   options          Options.
	 * @param {string}   options.label    Label.
	 * @param {string}   options.hint     Hint below the field.
	 * @param {Function} options.load     Gets the text and a signal, returns a promise of entries.
	 * @param {Function} options.onChoose Gets the entry, or null when it was given up.
	 * @return {Object} Element and methods.
	 */
	function createCombobox( { label, hint, load, onChoose } ) {
		const id = `parcelpoint-${ ++lastId }`;
		const input = create( 'input', {
			id,
			type: 'text',
			class: 'parcelpoint-input',
			role: 'combobox',
			autocomplete: 'off',
			autocapitalize: 'none',
			autocorrect: 'off',
			spellcheck: 'false',
			'aria-autocomplete': 'list',
			'aria-expanded': 'false',
			'aria-controls': `${ id }-list`,
			'aria-describedby': `${ id }-hint ${ id }-error`,
			'aria-required': 'true',
		} );
		const list = create( 'ul', { id: `${ id }-list`, class: 'parcelpoint-list', role: 'listbox', 'aria-label': label, hidden: true } );
		const hintElement = create( 'p', { id: `${ id }-hint`, class: 'parcelpoint-hint' }, hint );
		const error = create( 'p', { id: `${ id }-error`, class: 'parcelpoint-error', hidden: true } );
		const status = create( 'p', { class: 'parcelpoint-status', role: 'status' } );
		const element = create(
			'div',
			{ class: 'parcelpoint-field' },
			create( 'label', { for: id }, label ),
			create( 'div', { class: 'parcelpoint-anchor' }, input, list ),
			hintElement,
			error,
			status
		);

		let chosen = null;
		let entries = [];
		let active = -1;
		let timer = 0;
		let request = null;

		const isOpen = () => ! list.hidden;

		function setError( message ) {
			error.textContent = message;
			error.hidden = ! message;
			element.classList.toggle( 'has-error', !! message );

			if ( message ) {
				input.setAttribute( 'aria-invalid', 'true' );
			} else {
				input.removeAttribute( 'aria-invalid' );
			}
		}

		function close() {
			window.clearTimeout( timer );
			request?.abort();
			request = null;
			list.hidden = true;
			active = -1;
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
			status.textContent = '';
		}

		function activate( index ) {
			list.children[ active ]?.classList.remove( 'is-active' );
			active = index;
			const option = list.children[ active ];
			option.classList.add( 'is-active' );
			option.scrollIntoView( { block: 'nearest' } );
			input.setAttribute( 'aria-activedescendant', option.id );
		}

		function showMessage( message ) {
			list.replaceChildren( create( 'li', { class: 'parcelpoint-message', role: 'presentation' }, message ) );
			status.textContent = message;
		}

		function show( rows ) {
			entries = rows;
			active = -1;
			input.removeAttribute( 'aria-activedescendant' );

			if ( ! rows.length ) {
				showMessage( text.nothing );
				return;
			}

			list.replaceChildren(
				...rows.map( ( entry, index ) => {
					const option = create(
						'li',
						{
							id: `${ id }-${ index }`,
							class: 'parcelpoint-option',
							role: 'option',
							'aria-selected': entry.ref === chosen?.ref ? 'true' : 'false',
							'aria-disabled': entry.problem ? 'true' : null,
						},
						entry.name
					);

					if ( entry.area || entry.problem ) {
						option.append( ' ', create( 'small', {}, entry.problem || entry.area ) );
					}

					option.addEventListener( 'click', () => choose( entry ) );
					return option;
				} )
			);
			status.textContent = text.found.replace( '%d', rows.length );
		}

		async function open( query ) {
			window.clearTimeout( timer );
			request?.abort();
			const current = new AbortController();
			request = current;
			list.hidden = false;
			input.setAttribute( 'aria-expanded', 'true' );

			if ( ! list.children.length ) {
				showMessage( text.loading );
			}

			try {
				const rows = await load( query, current.signal );

				if ( request === current ) {
					show( rows );
				}
			} catch {
				if ( request === current ) {
					entries = [];
					showMessage( text.failed );
				}
			}
		}

		function set( entry ) {
			chosen = entry;
			input.value = entry ? entry.name : '';
			list.replaceChildren();
			entries = [];
		}

		function choose( entry ) {
			if ( entry.problem ) {
				status.textContent = entry.problem;
				return;
			}

			const isNew = entry.ref !== chosen?.ref;
			close();
			set( entry );
			setError( '' );

			if ( isNew ) {
				onChoose( entry );
			}
		}

		function openAgain() {
			if ( ! isOpen() ) {
				// With an entry chosen its name is no search text: show the others too.
				open( chosen ? '' : input.value );
			}
		}

		input.addEventListener( 'focus', () => chosen && input.select() );
		input.addEventListener( 'click', openAgain );
		input.addEventListener( 'input', () => {
			if ( chosen ) {
				chosen = null;
				onChoose( null );
			}

			setError( '' );
			window.clearTimeout( timer );
			timer = window.setTimeout( () => open( input.value ), TYPING_PAUSE );
		} );
		input.addEventListener( 'keydown', ( event ) => {
			if ( event.isComposing || event.ctrlKey || event.metaKey ) {
				return;
			}

			switch ( event.key ) {
				case 'ArrowDown':
				case 'ArrowUp': {
					event.preventDefault();

					if ( ! isOpen() ) {
						openAgain();
					} else if ( entries.length ) {
						const step = event.key === 'ArrowDown' ? 1 : -1;
						activate( active < 0 && step < 0 ? entries.length - 1 : ( active + step + entries.length ) % entries.length );
					}

					break;
				}
				case 'Enter':
					// Never sends the checkout form from here.
					event.preventDefault();

					if ( isOpen() && entries[ active ] ) {
						choose( entries[ active ] );
					} else {
						openAgain();
					}

					break;
				case 'Escape':
					if ( isOpen() ) {
						event.preventDefault();
						event.stopPropagation();
						close();
					}

					break;
			}
		} );
		input.addEventListener( 'blur', () => {
			close();

			if ( ! chosen && input.value.trim() ) {
				setError( text.fromList );
			}
		} );
		// Keeps the focus in the field, so that a click on an entry does not count as leaving.
		list.addEventListener( 'mousedown', ( event ) => event.preventDefault() );

		return {
			element,
			set,
			setError,
			close,
			get chosen() {
				return chosen;
			},
			setDisabled( isDisabled, reason ) {
				input.disabled = isDisabled;
				hintElement.textContent = isDisabled ? reason : hint;
			},
			forget() {
				list.replaceChildren();
				entries = [];
			},
		};
	}

	/**
	 * Fills an element with the picker.
	 *
	 * @param {HTMLElement} root             Empty element.
	 * @param {Object}      options          Options.
	 * @param {Object|null} options.city     Chosen city.
	 * @param {Object|null} options.point    Chosen point.
	 * @param {string}      options.parcel   Weight and sides, "0.5x30x20x10". Empty: every point will do.
	 * @param {Function}    options.onChange Gets the city and the point, each an object or null.
	 * @return {Object} Methods.
	 */
	window.parcelpoint.createPicker = function ( root, { city = null, point = null, parcel = '', onChange = () => {} } ) {
		const name = `parcelpoint-kind-${ ++lastId }`;
		let kind = '';

		const cityBox = createCombobox( {
			label: text.city,
			hint: text.cityHint,
			load: ( query, signal ) => search( cities, { search: query }, signal ),
			onChoose( entry ) {
				pointBox.set( null );
				pointBox.setError( '' );
				lockPoint();
				onChange( entry, null );
			},
		} );
		const pointBox = createCombobox( {
			label: text.point,
			hint: text.pointHint,
			load: ( query, signal ) => search( points, { city: cityBox.chosen.ref, search: query, kind, parcel }, signal ),
			onChoose: ( entry ) => onChange( cityBox.chosen, entry ),
		} );
		const kinds = create(
			'fieldset',
			{ class: 'parcelpoint-kinds' },
			create( 'legend', {}, text.kind ),
			...[ [ '', text.all ], [ 'branch', text.branch ], [ 'locker', text.locker ] ].map( ( [ value, label ] ) => {
				const radio = create( 'input', { type: 'radio', name, value, checked: value === '' } );
				radio.addEventListener( 'change', () => {
					kind = value;
					pointBox.forget();
				} );
				return create( 'label', {}, radio, ' ', label );
			} )
		);

		function lockPoint() {
			pointBox.setDisabled( ! cityBox.chosen, text.pointLocked );
			kinds.disabled = ! cityBox.chosen;
		}

		function update( state ) {
			if ( ( state.city?.ref ?? '' ) !== ( cityBox.chosen?.ref ?? '' ) ) {
				cityBox.set( state.city ?? null );
			}

			if ( ( state.point?.ref ?? '' ) !== ( pointBox.chosen?.ref ?? '' ) ) {
				pointBox.set( state.point ?? null );
			}

			if ( state.parcel !== undefined && state.parcel !== parcel ) {
				parcel = state.parcel;
				pointBox.forget();
			}

			// The cart may have grown out of the point that was chosen earlier.
			if ( pointBox.chosen ) {
				pointBox.setError( state.point?.problem ?? '' );
			}

			lockPoint();
		}

		root.classList.add( 'parcelpoint-picker' );
		root.replaceChildren( cityBox.element, kinds, pointBox.element );
		update( { city, point } );

		return {
			update,
			/**
			 * Shows a message at the field that needs attention.
			 *
			 * @param {string} message Message, or an empty string to remove it.
			 */
			setError( message ) {
				cityBox.setError( cityBox.chosen ? '' : message );
				pointBox.setError( cityBox.chosen ? message : '' );
			},
			destroy() {
				cityBox.close();
				pointBox.close();
				root.replaceChildren();
			},
		};
	};
}() );

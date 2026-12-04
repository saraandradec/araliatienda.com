/* global MutationObserver */
( () => {
	const config = document.querySelector( '[data-aralia-municipalities]' );
	if ( ! config ) {
		return;
	}
	const checkout = document.querySelector( '.wp-block-woocommerce-checkout' );
	if ( checkout ) {
		const loadingTargets =
			'.wc-block-components-skeleton__element, .wc-block-components-order-summary';
		const statuses = new WeakSet();
		const updateStatusRoles = () => {
			for ( const element of checkout.querySelectorAll(
				loadingTargets
			) ) {
				if (
					element.hasAttribute( 'aria-live' ) &&
					element.hasAttribute( 'aria-label' )
				) {
					if ( ! element.hasAttribute( 'role' ) ) {
						element.setAttribute( 'role', 'status' );
						statuses.add( element );
					}
				} else if ( statuses.has( element ) ) {
					if ( element.getAttribute( 'role' ) === 'status' ) {
						element.removeAttribute( 'role' );
					}
					statuses.delete( element );
				}
			}
		};
		updateStatusRoles();
		new MutationObserver( updateStatusRoles ).observe( checkout, {
			childList: true,
			subtree: true,
			attributes: true,
			attributeFilter: [ 'aria-label', 'aria-live' ],
		} );
	}
	let catalog;
	const load = () => {
		catalog ||= fetch( config.dataset.araliaMunicipalities, {
			credentials: 'omit',
		} )
			.then( ( response ) => {
				if ( ! response.ok ) {
					throw new Error();
				}
				return response.json();
			} )
			.catch( () => {
				catalog = undefined;
				return {};
			} );
		return catalog;
	};

	const suggest = async ( group ) => {
		const city = document.getElementById( group + '-city' );
		const state = document.getElementById( group + '-state' );
		const country = document.getElementById( group + '-country' );
		if (
			! city ||
			! state ||
			( country && country.value !== 'CO' ) ||
			! state.value.startsWith( 'CO-' )
		) {
			city?.removeAttribute( 'list' );
			return;
		}

		const data = await load();
		if ( ! city.isConnected || ! state.isConnected ) {
			return;
		}
		const entries = data.states?.[ state.value ];
		if ( ! entries || ( country && country.value !== 'CO' ) ) {
			city.removeAttribute( 'list' );
			return;
		}
		const id = 'aralia-municipalities-' + group;
		let list = document.getElementById( id );
		if ( ! list ) {
			list = document.createElement( 'datalist' );
			list.id = id;
			config.after( list );
		}
		if ( list.dataset.state !== state.value ) {
			list.replaceChildren(
				...Object.entries( entries ).map( ( [ code, name ] ) => {
					const option = document.createElement( 'option' );
					option.value = name;
					option.dataset.code = code;
					return option;
				} )
			);
			list.dataset.state = state.value;
		}
		city.setAttribute( 'list', id );
	};

	for ( const event of [ 'focusin', 'change' ] ) {
		document.addEventListener( event, ( { target } ) => {
			const match = /^(shipping|billing)-(city|state|country)$/.exec(
				target.id || ''
			);
			if ( match ) {
				suggest( match[ 1 ] );
			}
		} );
	}
} )();

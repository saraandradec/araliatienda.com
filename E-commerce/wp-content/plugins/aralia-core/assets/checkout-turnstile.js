( () => {
	const section = document.querySelector(
		'[data-aralia-checkout-turnstile]'
	);
	if ( ! section ) {
		return;
	}

	const status = section.querySelector( '[role="status"]' );
	let token = '';
	let widget;
	const reset = () => {
		token = '';
		if ( widget !== undefined ) {
			window.turnstile.reset( widget );
		}
	};
	wp.apiFetch.use( ( options, next ) => {
		const target = new URL(
			options.path || options.url || '/',
			window.location.origin
		);
		const route =
			target.searchParams.get( 'rest_route' ) || target.pathname;
		if (
			target.origin !== window.location.origin ||
			( options.method || '' ).toUpperCase() !== 'POST' ||
			! /\/wc\/store\/v1\/checkout\/?$/.test( route )
		) {
			return next( options );
		}
		if ( ! token ) {
			status.textContent = 'Completa la verificación antes de pagar.';
			section.scrollIntoView( { block: 'center' } );
			return Promise.reject( {
				code: 'aralia_turnstile_required',
				message: status.textContent,
			} );
		}
		const current = token;
		token = '';
		const data = options.data || {};
		const extensions = data.extensions || {};
		return Promise.resolve(
			next( {
				...options,
				data: {
					...data,
					extensions: {
						...extensions,
						aralia: {
							...extensions.aralia,
							turnstile_token: current,
						},
					},
				},
			} )
		).then(
			( response ) => {
				if ( response?.ok === false ) {
					reset();
				}
				return response;
			},
			( error ) => {
				reset();
				throw error;
			}
		);
	} );

	if ( ! window.turnstile ) {
		status.textContent =
			'No pudimos cargar la verificación. Recarga la página.';
		return;
	}
	window.turnstile.ready( () => {
		widget = window.turnstile.render(
			section.querySelector( '[data-widget]' ),
			{
				sitekey: section.dataset.sitekey,
				action: 'checkout',
				callback: ( value ) => {
					token = value;
					status.textContent = '';
				},
				'expired-callback': () => reset(),
				'error-callback': () => {
					token = '';
					status.textContent =
						'No pudimos completar la verificación. Inténtalo de nuevo.';
				},
			}
		);
	} );
} )();

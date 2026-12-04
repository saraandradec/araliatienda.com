/* global location */
( () => {
	for ( const form of document.querySelectorAll(
		'form[data-aralia-suggest]'
	) ) {
		const input = form.querySelector( 'input[type="search"]' );
		if ( ! input ) {
			continue;
		}

		const panel = document.createElement( 'ul' );
		panel.className = 'aralia-search-suggestions';
		panel.setAttribute( 'aria-label', 'Sugerencias de búsqueda' );
		panel.hidden = true;
		form.append( panel );

		const status = document.createElement( 'span' );
		status.className = 'screen-reader-text';
		status.setAttribute( 'role', 'status' );
		form.append( status );

		let timer;
		let request;

		const close = () => {
			clearTimeout( timer );
			request?.abort();
			panel.hidden = true;
			panel.replaceChildren();
			status.textContent = '';
		};

		const render = ( data ) => {
			for ( const item of [ ...data.categories, ...data.products ] ) {
				const url = new URL( item.url, location.href );
				if ( url.origin !== location.origin ) {
					continue;
				}
				const link = document.createElement( 'a' );
				link.href = url.href;
				link.textContent = item.name;
				const row = document.createElement( 'li' );
				row.append( link );
				panel.append( row );
			}

			const count = panel.children.length;
			panel.hidden = count === 0;
			status.textContent =
				count === 1
					? '1 sugerencia disponible'
					: `${ count } sugerencias disponibles`;
		};

		input.addEventListener( 'input', () => {
			close();
			const query = input.value.trim();
			if ( [ ...query ].length < 2 || [ ...query ].length > 60 ) {
				return;
			}

			timer = setTimeout( async () => {
				const controller = new AbortController();
				request = controller;
				const endpoint = new URL(
					form.dataset.araliaSuggest,
					location.href
				);
				endpoint.searchParams.set( 'q', query );
				try {
					const response = await fetch( endpoint, {
						signal: controller.signal,
						credentials: 'omit',
					} );
					if ( ! response.ok ) {
						return;
					}
					const data = await response.json();
					if ( ! controller.signal.aborted ) {
						render( data );
					}
				} catch {
					// El formulario nativo sigue disponible.
				}
			}, 400 );
		} );

		form.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Escape' && ! panel.hidden ) {
				event.preventDefault();
				input.focus();
				close();
			}
			if (
				event.key === 'ArrowDown' &&
				event.target === input &&
				! panel.hidden
			) {
				event.preventDefault();
				panel.querySelector( 'a' )?.focus();
			}
		} );
		form.addEventListener( 'focusout', ( event ) => {
			if ( ! form.contains( event.relatedTarget ) ) {
				close();
			}
		} );
	}
} )();

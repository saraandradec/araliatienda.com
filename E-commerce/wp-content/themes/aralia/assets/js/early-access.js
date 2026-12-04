for ( const form of document.querySelectorAll( '[data-early-access]' ) ) {
	const message = form.nextElementSibling;
	const button = form.querySelector( 'button' );
	const challenge = form.querySelector( '[data-challenge]' );
	let token = '';
	let sending = false;
	const setToken = ( value = '' ) => {
		token = value;
		button.disabled = sending || ! value;
	};
	if ( ! window.turnstile ) {
		message.textContent =
			'No pudimos cargar la verificación. Recarga la página e inténtalo de nuevo.';
		continue;
	}
	window.turnstile.ready( () => {
		const widget = window.turnstile.render( challenge, {
			sitekey: form.dataset.sitekey,
			action: 'early-access',
			callback: setToken,
			'expired-callback': () => setToken(),
			'error-callback': () => {
				setToken();
				message.textContent =
					'No pudimos cargar la verificación. Inténtalo de nuevo.';
			},
		} );
		form.addEventListener( 'submit', async ( event ) => {
			event.preventDefault();
			if ( ! token || sending ) {
				return;
			}

			const fields = new FormData( form );
			const payload = {
				email: fields.get( 'email' ),
				consent_marketing: fields.has( 'consent_marketing' ),
				turnstile_token: token,
			};
			sending = true;
			setToken();
			message.textContent = '';
			try {
				const response = await fetch( form.dataset.earlyAccess, {
					method: 'POST',
					credentials: 'omit',
					cache: 'no-store',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( payload ),
				} );
				if ( response.status !== 202 ) {
					const result = await response.json();
					throw new Error(
						result.message || 'No pudimos completar el registro.'
					);
				}
				form.reset();
				form.hidden = true;
				message.textContent =
					'Revisa tu correo para confirmar tu registro.';
			} catch ( error ) {
				message.textContent =
					error.message ||
					'No pudimos completar el registro. Inténtalo de nuevo.';
			} finally {
				sending = false;
				if ( ! form.hidden ) {
					window.turnstile.reset( widget );
				}
			}
		} );
	} );
}

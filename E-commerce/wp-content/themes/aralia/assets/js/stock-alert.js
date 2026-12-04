let araliaStockTurnstile;
function araliaLoadStockTurnstile() {
	if ( window.turnstile ) {
		return Promise.resolve( window.turnstile );
	}
	if ( ! araliaStockTurnstile ) {
		araliaStockTurnstile = new Promise( ( resolve, reject ) => {
			const script = document.createElement( 'script' );
			script.src =
				'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
			script.async = true;
			script.defer = true;
			script.onload = () =>
				window.turnstile
					? resolve( window.turnstile )
					: reject( new Error( 'turnstile_unavailable' ) );
			script.onerror = () =>
				reject( new Error( 'turnstile_load_failed' ) );
			document.head.appendChild( script );
		} );
	}
	return araliaStockTurnstile;
}

for ( const panel of document.querySelectorAll( '[data-stock-alert]' ) ) {
	const request = panel.querySelector( '[data-request]' );
	const verification = panel.querySelector( '[data-verification]' );
	const message = panel.querySelector( '[data-message]' );
	const submit = request.querySelector( 'button' );
	const challenge = panel.querySelector( '[data-challenge]' );
	let widget;
	let token = '';
	let pending;
	let sending = false;

	const fail = (
		text = 'No pudimos completar la solicitud. Intenta de nuevo.'
	) => {
		message.textContent = text;
	};
	const post = async ( url, data ) => {
		const response = await fetch( url, {
			method: 'POST',
			cache: 'no-store',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( data ),
		} );
		const result = await response.json();
		return { response, result };
	};
	const setToken = ( value = '' ) => {
		token = value;
		submit.disabled = ! value || sending;
	};

	panel.addEventListener( 'toggle', async () => {
		if ( ! panel.open || widget !== undefined ) {
			return;
		}
		let turnstile;
		try {
			turnstile = await araliaLoadStockTurnstile();
		} catch {
			araliaStockTurnstile = undefined;
			fail(
				'No pudimos cargar la verificación. Recarga la página e inténtalo de nuevo.'
			);
			return;
		}
		turnstile.ready( () => {
			if ( widget !== undefined ) {
				return;
			}
			widget = turnstile.render( challenge, {
				sitekey: panel.dataset.sitekey,
				action: 'stock-alert',
				callback: setToken,
				'expired-callback': () => setToken(),
				'error-callback': () => {
					setToken();
					fail(
						'No pudimos completar la verificación. Inténtalo de nuevo.'
					);
				},
			} );
		} );
	} );

	request.elements.channel.addEventListener( 'change', () => {
		const sms = request.elements.channel.value === 'sms';
		panel.querySelector( '[data-email]' ).hidden = sms;
		panel.querySelector( '[data-phone]' ).hidden = ! sms;
		request.elements.email.disabled = sms;
		request.elements.email.required = ! sms;
		request.elements.phone.disabled = ! sms;
		request.elements.phone.required = sms;
	} );
	request.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		if ( ! token || sending ) {
			return;
		}
		const fields = new FormData( request );
		const channel = fields.get( 'channel' );
		const selection = {
			product_id: Number( panel.dataset.product ),
			variation_id: Number( fields.get( 'variation' ) || 0 ),
			contact: fields.get( channel === 'sms' ? 'phone' : 'email' ),
		};
		const currentToken = token;
		sending = true;
		setToken();
		message.textContent = '';
		try {
			const { response, result } = await post( panel.dataset.endpoint, {
				...selection,
				consent: fields.has( 'consent' ),
				channel,
				turnstile_token: currentToken,
			} );
			if ( response.status !== 202 ) {
				fail( result.message );
				return;
			}
			request.reset();
			request.hidden = true;
			if ( channel === 'sms' ) {
				pending = selection;
				verification.hidden = false;
				verification.elements.code.focus();
				message.textContent =
					'Escribe el código que recibiste por SMS.';
			} else {
				message.textContent =
					'Revisa tu correo para confirmar el aviso.';
			}
		} catch {
			fail();
		} finally {
			sending = false;
			if ( ! request.hidden && widget !== undefined ) {
				window.turnstile.reset( widget );
			}
		}
	} );
	verification.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		if ( ! pending || sending ) {
			return;
		}
		const button = verification.querySelector( 'button' );
		sending = true;
		button.disabled = true;
		try {
			const { response, result } = await post( panel.dataset.confirm, {
				...pending,
				code: verification.elements.code.value,
			} );
			if ( ! response.ok ) {
				fail( result.message );
				return;
			}
			pending = undefined;
			verification.reset();
			verification.hidden = true;
			message.textContent = 'Te avisaremos cuando la pieza vuelva.';
		} catch {
			fail();
		} finally {
			sending = false;
			button.disabled = false;
		}
	} );
}

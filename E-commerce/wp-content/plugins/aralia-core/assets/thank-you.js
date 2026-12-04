( () => {
	const panel = document.querySelector( '[data-order-confirmation]' );
	if ( ! panel ) {
		return;
	}
	const order = Number( panel.dataset.order );
	const address = new URL( window.location.href );
	const key = address.searchParams.get( 'key' );
	if ( ! Number.isSafeInteger( order ) || order <= 0 || ! key ) {
		return;
	}
	const status = panel.querySelector( '[role="status"]' );
	const refresh = panel.querySelector( '[data-refresh-order]' );
	const messages = {
		paid: 'Recibimos la confirmación del pago. Te enviaremos por correo las novedades del pedido.',
		declined_retry:
			'El pago no fue aprobado. Revisa tu correo para volver a intentarlo.',
		expired:
			'La reserva de estas piezas venció. Revisa tu correo para volver al carrito.',
		nostock:
			'Recibimos el pago y una pieza se agotó. Revisa tu correo para conocer los siguientes pasos.',
		payment_review:
			'Estamos revisando el pago. Te avisaremos por correo cuando haya novedades.',
	};
	let timer;
	let checking = false;
	const check = async ( attempt = 0 ) => {
		if ( checking ) {
			return;
		}
		checking = true;
		window.clearTimeout( timer );
		refresh.hidden = true;
		try {
			const response = await fetch( panel.dataset.statusUrl, {
				method: 'POST',
				credentials: 'same-origin',
				cache: 'no-store',
				referrerPolicy: 'no-referrer',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( { order, key } ),
			} );
			if ( response.status === 403 ) {
				status.textContent =
					'Consulta el estado desde el navegador donde hiciste el pedido o revisa tu correo.';
				return;
			}
			if ( ! response.ok ) {
				throw new Error();
			}
			const data = await response.json();
			if ( Object.hasOwn( messages, data.status ) ) {
				status.textContent = messages[ data.status ];
				return;
			}
			status.textContent =
				'Aún estamos confirmando el pago. Esto puede tardar unos minutos. También puedes revisar tu correo.';
			if ( attempt < 5 ) {
				timer = window.setTimeout( () => check( attempt + 1 ), 8000 );
			} else {
				refresh.hidden = false;
			}
		} catch {
			status.textContent =
				'Por ahora no pudimos consultar el pedido. Vuelve a intentarlo o revisa tu correo.';
			refresh.hidden = false;
		} finally {
			checking = false;
		}
	};
	refresh.addEventListener( 'click', () => check() );
	check();
} )();

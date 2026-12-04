( () => {
	const page = document.querySelector( '[data-order-again]' );
	if ( ! page ) {
		return;
	}
	const url = new URL( window.location.href );
	const order = Number( url.searchParams.get( 'pedido' ) );
	const key = url.searchParams.get( 'key' );
	const status = page.querySelector( '[data-restore-status]' );
	if ( ! key || ! Number.isSafeInteger( order ) || order <= 0 ) {
		status.textContent = 'Abre el enlace que recibiste en tu correo.';
		return;
	}
	const button = page.querySelector( '[data-restore-cart]' );
	button.hidden = false;
	button.addEventListener( 'click', async () => {
		button.disabled = true;
		status.textContent = 'Estamos recuperando tus piezas…';
		try {
			const response = await fetch( page.dataset.api, {
				method: 'POST',
				credentials: 'same-origin',
				cache: 'no-store',
				referrerPolicy: 'no-referrer',
				headers: {
					'Content-Type': 'application/json',
					...( page.dataset.nonce && {
						'X-WP-Nonce': page.dataset.nonce,
					} ),
				},
				body: JSON.stringify( { order_id: order, order_key: key } ),
			} );
			const data = await response.json();
			if ( ! response.ok ) {
				status.textContent =
					response.status === 403
						? 'Abre el enlace en el navegador donde hiciste el pedido.'
						: data.message ||
							'No pudimos recuperar las piezas. Intenta de nuevo.';
				button.disabled = false;
				return;
			}
			const list = page.querySelector( '[data-restore-items]' );
			list.replaceChildren(
				...( data.cart || [] ).map( ( piece ) => {
					const item = document.createElement( 'li' );
					item.textContent = piece.name + ' × ' + piece.quantity;
					return item;
				} )
			);
			list.hidden = ! list.children.length;
			const messages = [
				data.count
					? 'Recuperamos las piezas disponibles.'
					: 'Ya no hay piezas disponibles de ese pedido.',
			];
			if ( data.skipped?.length || data.adjusted?.length ) {
				messages.push(
					'Algunas piezas o cantidades cambiaron por disponibilidad.'
				);
			}
			if ( data.payment_may_arrive ) {
				messages.push(
					'Si el pago anterior se completa, ese pedido también quedará pagado.'
				);
			}
			status.textContent = messages.join( ' ' );
			button.hidden = true;
		} catch {
			status.textContent =
				'No pudimos consultar el pedido. Revisa tu carrito antes de intentarlo de nuevo.';
			button.disabled = false;
		}
	} );
} )();

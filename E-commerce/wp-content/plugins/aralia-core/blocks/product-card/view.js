let araliaCartRequest = Promise.resolve();

document.addEventListener( 'submit', ( event ) => {
	const form = event.target;
	if ( ! form.matches( '[data-aralia-card-cart]' ) ) {
		return;
	}
	event.preventDefault();

	const id = Number( new FormData( form ).get( 'variation_id' ) );
	if ( ! Number.isSafeInteger( id ) || id < 1 ) {
		return;
	}
	const button = form.querySelector( 'button' );
	const message = form.querySelector( '.ara-card-message' );
	button.disabled = true;
	message.textContent = '';

	araliaCartRequest = araliaCartRequest.then( async () => {
		try {
			const cart = await fetch( form.dataset.araliaCardCart, {
				cache: 'no-store',
			} );
			const nonce = cart.headers.get( 'Nonce' );
			if ( ! cart.ok || ! nonce ) {
				throw new Error();
			}
			const add = await fetch( form.dataset.araliaCardAdd, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', Nonce: nonce },
				body: JSON.stringify( { id, quantity: 1 } ),
			} );
			if ( ! add.ok ) {
				throw new Error();
			}
			message.textContent = form.dataset.araliaCardSuccess;
			form.querySelector( '.ara-card-cart-link' ).hidden = false;
			document.dispatchEvent(
				new CustomEvent( 'aralia_analytics_cart_add', {
					detail: { id },
				} )
			);
			document.body.dispatchEvent(
				new CustomEvent( 'wc-blocks_added_to_cart', { bubbles: true } )
			);
		} catch {
			message.textContent = form.dataset.araliaCardError;
		} finally {
			button.disabled = false;
		}
	} );
} );

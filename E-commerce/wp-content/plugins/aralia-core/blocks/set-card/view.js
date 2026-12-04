/* global Option */
for ( const form of document.querySelectorAll( 'form[data-set-id]' ) ) {
	const steps = Array.from( form.querySelectorAll( '[data-step]' ) );
	const tone = form.querySelector( '[name="tone"]' );
	const submit = form.querySelector( 'button' );
	const message = form.querySelector( '[role="status"]' );
	for ( const step of steps ) {
		if (
			! Array.from( step.options ).some(
				( option ) =>
					option.value === step.dataset.default && ! option.disabled
			)
		) {
			const placeholder = new Option(
				'Elige un cambio',
				'pending',
				true,
				true
			);
			placeholder.disabled = true;
			step.add( placeholder, 0 );
			step.value = 'pending';
		}
	}
	let pending = false;
	const update = () => {
		if ( tone ) {
			const required = steps.some(
				( step ) => step.selectedOptions[ 0 ]?.dataset.tone === '1'
			);
			tone.closest( 'label' ).hidden = ! required;
			tone.required = required;
			tone.disabled = ! required;
		}
		const quote = form
			.closest( 'article' )
			.querySelector( '[data-default-quote]' );
		if ( quote ) {
			quote.hidden = steps.some(
				( step ) => step.value !== step.dataset.default
			);
		}
		submit.disabled =
			pending ||
			steps.some( ( step ) => step.value === 'pending' ) ||
			form.dataset.state === 'soldout' ||
			( steps.length > 0 && steps.every( ( step ) => ! step.value ) );
	};
	form.addEventListener( 'change', update );
	update();
	form.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		if ( submit.disabled ) {
			return;
		}
		pending = true;
		update();
		message.textContent = '';
		try {
			const cart = await fetch( form.dataset.cartUrl, {
				cache: 'no-store',
			} );
			const nonce = cart.headers.get( 'Nonce' );
			if ( ! cart.ok || ! nonce ) {
				throw new Error( 'No se pudo abrir el carrito.' );
			}
			const data = {
				source: form.dataset.source || 'set',
				source_id: Number( form.dataset.setId ),
				omit_steps: [],
				swaps: {},
			};
			if ( tone && ! tone.disabled ) {
				data.tone = tone.value;
			}
			for ( const step of steps ) {
				if ( ! step.value ) {
					data.omit_steps.push( step.dataset.step );
				} else if ( step.value !== step.dataset.default ) {
					data.swaps[ step.dataset.step ] = Number( step.value );
				}
			}
			const response = await fetch( form.dataset.addUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', Nonce: nonce },
				body: JSON.stringify( { namespace: 'aralia', data } ),
			} );
			const body = await response.json();
			if ( ! response.ok ) {
				throw new Error( body.message || 'No se pudo agregar el set.' );
			}
			const result = body.extensions.aralia;
			message.textContent = result.skipped.length
				? 'Piezas agregadas: ' +
					result.lines_added +
					'. Pasos agotados: ' +
					result.skipped.map( ( item ) => item.step ).join( ', ' ) +
					'.'
				: 'Set agregado al carrito.';
			document.body.dispatchEvent(
				new CustomEvent( 'wc-blocks_added_to_cart', { bubbles: true } )
			);
		} catch ( error ) {
			message.textContent = error.message || 'No se pudo agregar el set.';
		} finally {
			pending = false;
			update();
		}
	} );
}

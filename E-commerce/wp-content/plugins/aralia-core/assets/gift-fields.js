/* global MutationObserver */
const checkout = document.querySelector( '.wp-block-woocommerce-checkout' );
if ( checkout ) {
	const update = () => {
		const field = checkout.querySelector(
			'input[id*="aralia-gift-message"]'
		);
		if ( ! field ) {
			document.getElementById( 'aralia-gift-count' )?.remove();
			return;
		}
		let hint = document.getElementById( 'aralia-gift-count' );
		if ( ! hint ) {
			hint = document.createElement( 'p' );
			hint.id = 'aralia-gift-count';
			field.parentElement.after( hint );
			field.setAttribute(
				'aria-describedby',
				[ field.getAttribute( 'aria-describedby' ), hint.id ]
					.filter( Boolean )
					.join( ' ' )
			);
		}
		const length = Array.from( field.value ).length;
		const text =
			'Llega empacada, lista para regalar. ' + length + '/90 caracteres.';
		if ( hint.textContent !== text ) {
			hint.textContent = text;
		}
		field.setCustomValidity(
			length > 90 ? 'El mensaje admite hasta 90 caracteres.' : ''
		);
	};
	checkout.addEventListener( 'input', update );
	new MutationObserver( update ).observe( checkout, {
		childList: true,
		subtree: true,
	} );
	update();
}

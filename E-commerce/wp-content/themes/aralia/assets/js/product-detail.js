/* global jQuery */
jQuery( () => {
	const form = document.querySelector( 'main form.cart' );
	const nativeBuy = form?.querySelector( '.single_add_to_cart_button' );
	const mobile = document.querySelector( '[data-mobile-purchase]' );
	const mobilePrice = mobile?.querySelector( '[data-mobile-price]' );
	const mobileBuy = mobile?.querySelector( '[data-mobile-buy]' );
	const startingPrice = mobilePrice?.textContent.trim();
	const select = form?.querySelector( 'select[name="attribute_pa_tono"]' );
	const swatches = form?.querySelector( '[data-tone-swatches]' );
	const toneLabel = form?.querySelector( '[data-tone-label]' );

	if ( select && swatches && toneLabel ) {
		const buttons = Array.from(
			swatches.querySelectorAll( '[data-tone]' )
		);
		const sync = () => {
			for ( const button of buttons ) {
				const option = Array.from( select.options ).find(
					( item ) => item.value === button.dataset.tone
				);
				button.disabled = ! option || option.disabled;
				button.setAttribute(
					'aria-pressed',
					String( select.value === button.dataset.tone )
				);
			}
			const selected = buttons.find(
				( button ) => button.dataset.tone === select.value
			);
			toneLabel.hidden = ! selected;
			toneLabel.textContent = selected
				? 'Tu tono: ' + selected.textContent.trim()
				: '';
		};
		swatches.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( 'button[data-tone]' );
			if ( button && ! button.disabled ) {
				select.value = button.dataset.tone;
				select.dispatchEvent(
					new Event( 'change', { bubbles: true } )
				);
			}
		} );
		jQuery( form ).on(
			'woocommerce_update_variation_values reset_data',
			sync
		);
		jQuery( select ).on( 'change', sync );
		jQuery( form ).on( 'show_variation', ( _event, variation ) => {
			if ( ! variation.attributes.attribute_pa_tono ) {
				return;
			}
			try {
				if (
					localStorage.getItem( 'aralia_tone' ) === select.value &&
					Number( localStorage.getItem( 'aralia_tone_expires' ) ) >
						Date.now()
				) {
					return;
				}
				localStorage.setItem( 'aralia_tone', select.value );
				localStorage.setItem(
					'aralia_tone_expires',
					String( Date.now() + 365 * 86400000 )
				);
			} catch {
				// La compra sigue disponible aunque el navegador bloquee el almacenamiento.
			}
		} );
		try {
			const saved = localStorage.getItem( 'aralia_tone' );
			const expires = Number(
				localStorage.getItem( 'aralia_tone_expires' )
			);
			if (
				! select.value &&
				saved &&
				( ! expires || expires > Date.now() ) &&
				Array.from( select.options ).some(
					( option ) => option.value === saved && ! option.disabled
				)
			) {
				jQuery( select ).val( saved ).trigger( 'change' );
			}
		} catch {
			// El tono guardado es opcional.
		}
		swatches.hidden = false;
		sync();
	}

	if ( mobile && mobileBuy && nativeBuy ) {
		const buyNow = () =>
			! nativeBuy.disabled &&
			! nativeBuy.classList.contains( 'disabled' );
		mobile.hidden = false;
		document.body.classList.add( 'ara-has-mobile-purchase' );
		mobileBuy.addEventListener( 'click', () => {
			if ( buyNow() ) {
				nativeBuy.click();
				return;
			}
			const firstChoice =
				swatches?.querySelector( 'button:not([disabled])' ) ??
				form.querySelector( 'select' );
			( firstChoice ?? nativeBuy ).focus();
			form.scrollIntoView( { block: 'center' } );
		} );
		jQuery( form ).on(
			'show_variation',
			( _event, variation, purchasable ) => {
				const price =
					form.querySelector(
						'.woocommerce-variation-price ins .amount'
					) ??
					form.querySelector(
						'.woocommerce-variation-price .amount'
					);
				mobilePrice.textContent =
					price?.textContent.trim() || startingPrice;
				mobileBuy.textContent =
					purchasable && variation.is_in_stock
						? 'Agregar'
						: 'Elegir opciones';
			}
		);
		jQuery( form ).on( 'reset_data', () => {
			mobilePrice.textContent = startingPrice;
			mobileBuy.textContent = 'Elegir opciones';
		} );
	}

	const share = document.querySelector( '[data-product-share]' );
	const shareStatus = document.querySelector( '[data-share-status]' );
	if ( share && ( navigator.share || navigator.clipboard?.writeText ) ) {
		share.hidden = false;
		share.addEventListener( 'click', async () => {
			try {
				if ( navigator.share ) {
					await navigator.share( {
						url: share.dataset.productShare,
					} );
				} else {
					await navigator.clipboard.writeText(
						share.dataset.productShare
					);
					shareStatus.textContent = 'Enlace copiado.';
				}
			} catch ( error ) {
				if ( error.name !== 'AbortError' ) {
					shareStatus.textContent = 'No pudimos compartir el enlace.';
				}
			}
		} );
	}

	const shipping = document.querySelector( '[data-shipping-threshold]' );
	if ( shipping ) {
		const refresh = async () => {
			try {
				const response = await fetch( shipping.dataset.cartUrl, {
					cache: 'no-store',
				} );
				if ( ! response.ok ) {
					throw new Error();
				}
				const { totals } = await response.json();
				const scale = 10 ** totals.currency_minor_unit;
				const subtotal =
					Math.max(
						0,
						Number( totals.total_items ) -
							Number( totals.total_discount )
					) / scale;
				const threshold = Number( shipping.dataset.shippingThreshold );
				if (
					! Number.isFinite( subtotal ) ||
					! Number.isFinite( threshold ) ||
					threshold <= 0
				) {
					throw new Error();
				}
				const amount = new Intl.NumberFormat( 'es-CO', {
					style: 'currency',
					currency: totals.currency_code,
					maximumFractionDigits: Number( totals.currency_minor_unit ),
				} );
				const remaining = Math.max( 0, threshold - subtotal );
				shipping.querySelector( 'progress' ).value = Math.min(
					100,
					( subtotal * 100 ) / threshold
				);
				shipping.querySelector( '[role="status"]' ).textContent =
					remaining
						? 'Te faltan ' +
							amount.format( remaining ) +
							' para el envío gratis.'
						: 'Alcanzaste el monto para envío gratis.';
				shipping.hidden = false;
			} catch {
				shipping.hidden = true;
			}
		};
		refresh();
		document.body.addEventListener( 'wc-blocks_added_to_cart', refresh );
		document.body.addEventListener(
			'wc-blocks_removed_from_cart',
			refresh
		);
		document.body.addEventListener( 'aralia_cart_updated', refresh );
	}
} );

let araliaCouponTurnstile;
function araliaLoadCouponTurnstile() {
	if ( window.turnstile ) {
		return Promise.resolve( window.turnstile );
	}
	if ( ! araliaCouponTurnstile ) {
		araliaCouponTurnstile = new Promise( ( resolve, reject ) => {
			const script = document.createElement( 'script' );
			script.src =
				'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
			script.addEventListener( 'load', () =>
				window.turnstile
					? resolve( window.turnstile )
					: reject( new Error() )
			);
			script.addEventListener( 'error', reject );
			document.head.append( script );
		} ).catch( ( error ) => {
			araliaCouponTurnstile = undefined;
			throw error;
		} );
	}
	return araliaCouponTurnstile;
}
for ( const root of document.querySelectorAll( '[data-side-cart]' ) ) {
	const dialog = root.querySelector( 'dialog' );
	const trigger = root.querySelector( '[data-cart-open]' );
	const status = root.querySelector( '[data-cart-status]' );
	const items = root.querySelector( '[data-cart-items]' );
	const checkout = root.querySelector( '[data-cart-checkout]' );
	const coupon = root.querySelector( '[data-cart-coupon]' );
	let requestQueue = Promise.resolve();
	let nonce = '';
	let updating = false;
	let challengeToken = '';
	let challengeWidget;
	const challenge = coupon?.querySelector( '[data-cart-coupon-challenge]' );
	const couponSubmit = coupon?.querySelector( 'button[type="submit"]' );
	const setChallengeToken = ( token = '' ) => {
		challengeToken = token;
		if ( couponSubmit ) {
			couponSubmit.disabled =
				! nonce || ( ! challenge.hidden && ! token );
		}
	};
	const showCouponChallenge = async () => {
		if ( ! challenge || ! coupon.dataset.sitekey ) {
			status.textContent =
				'La verificación del código no está disponible por ahora.';
			return;
		}
		challenge.hidden = false;
		setChallengeToken();
		try {
			const turnstile = await araliaLoadCouponTurnstile();
			turnstile.ready( () => {
				if ( challengeWidget === undefined ) {
					challengeWidget = turnstile.render( challenge, {
						sitekey: coupon.dataset.sitekey,
						action: 'cart-coupon',
						callback: setChallengeToken,
						'expired-callback': () => setChallengeToken(),
						'error-callback': () => {
							setChallengeToken();
							status.textContent =
								'No pudimos cargar la verificación del código.';
						},
					} );
				} else {
					turnstile.reset( challengeWidget );
				}
			} );
		} catch {
			challenge.hidden = true;
			setChallengeToken();
			status.textContent =
				'No pudimos cargar la verificación del código. Intenta de nuevo.';
		}
	};

	const create = ( tag, text = '' ) => {
		const element = document.createElement( tag );
		element.textContent = text;
		return element;
	};
	const button = ( text, click ) => {
		const element = create( 'button', text );
		element.type = 'button';
		element.addEventListener( 'click', click );
		return element;
	};
	const link = ( text, href ) => {
		if ( ! href ) {
			return create( 'span', text );
		}
		const element = create( 'a', text );
		try {
			const address = new URL( href, window.location.href );
			if (
				address.origin === window.location.origin &&
				/^https?:$/.test( address.protocol )
			) {
				element.href = address.href;
				return element;
			}
		} catch {
			// Los enlaces inválidos se muestran como texto.
		}
		return create( 'span', text );
	};
	const format = ( value, currency ) => {
		const unit = Number( currency.currency_minor_unit );
		return new Intl.NumberFormat( 'es-CO', {
			style: 'currency',
			currency: currency.currency_code,
			maximumFractionDigits: unit,
		} ).format( Number( value ) / 10 ** unit );
	};
	const send = async ( route = '', payload, token = '' ) => {
		const endpoint = new URL( root.dataset.api );
		if ( route ) {
			if ( endpoint.searchParams.has( 'rest_route' ) ) {
				endpoint.searchParams.set(
					'rest_route',
					endpoint.searchParams
						.get( 'rest_route' )
						.replace( /\/$/, '' ) + route
				);
			} else {
				endpoint.pathname =
					endpoint.pathname.replace( /\/$/, '' ) + route;
			}
		}
		const response = await fetch( endpoint, {
			cache: 'no-store',
			credentials: 'same-origin',
			...( payload && {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					Nonce: nonce,
					...( token && { 'X-Aralia-Coupon-Challenge': token } ),
				},
				body: JSON.stringify( payload ),
			} ),
		} );
		nonce = response.headers.get( 'Nonce' ) || nonce;
		const body = await response.json();
		if ( ! response.ok ) {
			const error = new Error(
				body.message || 'No pudimos actualizar el carrito.'
			);
			error.code = body.code;
			throw error;
		}
		return body;
	};
	const render = ( cart ) => {
		root.querySelector( '[data-cart-count]' ).textContent = cart.items_count
			? String( cart.items_count )
			: '';
		if ( ! dialog.open ) {
			return;
		}
		const lines = [];
		const groups = new Map();
		for ( const item of cart.items ) {
			const line = create( 'li' );
			const image = create( 'img' );
			const picture = item.images?.[ 0 ]?.thumbnail;
			let imageURL;
			try {
				imageURL = picture && new URL( picture, window.location.href );
			} catch {
				// Muestra la línea sin imagen.
			}
			if ( imageURL && /^https?:$/.test( imageURL.protocol ) ) {
				image.src = imageURL.href;
				image.alt = '';
			}
			const body = create( 'div' );
			body.append( link( item.name, item.permalink ) );
			if ( item.variation?.length ) {
				body.append(
					create(
						'p',
						item.variation
							.map(
								( entry ) =>
									entry.attribute + ': ' + entry.value
							)
							.join( ' · ' )
					)
				);
			}
			body.append(
				create( 'p', format( item.totals.line_total, item.totals ) )
			);
			const controls = create( 'form' );
			controls.method = 'post';
			const label = create( 'label', 'Cantidad' );
			const quantity = create( 'input' );
			quantity.type = 'number';
			quantity.min = String( item.quantity_limits.minimum );
			quantity.max = String(
				Math.min( 3, item.quantity_limits.maximum )
			);
			quantity.step = String( item.quantity_limits.multiple_of );
			quantity.value = String( item.quantity );
			quantity.required = true;
			quantity.disabled =
				! item.quantity_limits.editable ||
				Number( quantity.max ) < Number( quantity.min );
			quantity.setAttribute( 'aria-label', 'Cantidad de ' + item.name );
			label.append( quantity );
			const update = create( 'button', 'Actualizar' );
			update.disabled = quantity.disabled;
			controls.append(
				label,
				update,
				button( 'Quitar', () =>
					mutate(
						'/remove-item',
						{ key: item.key },
						'Pieza retirada.'
					)
				)
			);
			controls.addEventListener( 'submit', ( event ) => {
				event.preventDefault();
				mutate(
					'/update-item',
					{ key: item.key, quantity: quantity.valueAsNumber },
					'Cantidad actualizada.'
				);
			} );
			body.append( controls );
			const stock = item.extensions?.aralia_side_cart;
			if ( stock?.unavailable ) {
				body.append(
					create( 'p', 'Ya no hay stock suficiente de esta pieza.' )
				);
			}
			const alternative = stock?.alternative;
			if ( alternative?.url ) {
				const fallback = create( 'p', 'Alternativa disponible: ' );
				fallback.append( link( alternative.name, alternative.url ) );
				body.append( fallback );
			}
			line.append( imageURL ? image : create( 'span' ), body );
			line.className = 'ara-cart-line';
			if ( stock?.group_id ) {
				if ( ! groups.has( stock.group_id ) ) {
					const group = create( 'li' );
					const title =
						'Set ' + ( groups.size + 1 ) + ' · ' + stock.set_title;
					const list = create( 'ul' );
					list.setAttribute( 'aria-label', title );
					group.append( create( 'strong', title ), list );
					lines.push( group );
					groups.set( stock.group_id, list );
				}
				groups.get( stock.group_id ).append( line );
			} else {
				lines.push( line );
			}
		}
		items.replaceChildren( ...lines );

		const suggestions = root.querySelector( '[data-cart-suggestions]' );
		const choices = ( cart.cross_sells || [] )
			.filter(
				( product ) =>
					product.is_in_stock && ! product.is_password_protected
			)
			.slice( 0, 2 );
		suggestions.hidden = ! choices.length;
		suggestions.querySelector( 'ul' ).replaceChildren(
			...choices.map( ( product ) => {
				const row = create( 'li' );
				row.append( link( product.name, product.permalink ) );
				return row;
			} )
		);

		const shipping = root.querySelector( '[data-cart-shipping]' );
		const threshold = Number( root.dataset.threshold );
		shipping.hidden =
			! cart.items.length ||
			! Number.isFinite( threshold ) ||
			threshold <= 0;
		if ( ! shipping.hidden ) {
			const total = Math.max(
				0,
				Number( cart.totals.total_items ) -
					Number( cart.totals.total_discount )
			);
			const goal = threshold * 10 ** cart.totals.currency_minor_unit;
			const remaining = Math.max( 0, goal - total );
			shipping.querySelector( 'progress' ).value = Math.min(
				100,
				( 100 * total ) / goal
			);
			shipping.querySelector( 'p' ).textContent = remaining
				? 'Te faltan ' +
					format( remaining, cart.totals ) +
					' para el envío gratis.'
				: 'Alcanzaste el monto para envío gratis.';
		}

		if ( coupon ) {
			coupon.hidden = ! cart.items.length;
			setChallengeToken( challengeToken );
			coupon.querySelector( '[data-cart-coupons]' ).replaceChildren(
				...( cart.coupons || [] ).map( ( entry ) => {
					const row = create( 'li', entry.code + ' ' );
					const remove = button( 'Quitar código', () =>
						mutate(
							'/remove-coupon',
							{ code: entry.code },
							'Código retirado.'
						)
					);
					remove.setAttribute(
						'aria-label',
						'Quitar código ' + entry.code
					);
					row.append( remove );
					return row;
				} )
			);
		}
		const wompi = root.querySelector( '[data-cart-wompi]' );
		if ( wompi ) {
			wompi.hidden = ! cart.payment_methods?.includes( 'wompi' );
		}
		checkout.hidden =
			! cart.items.length ||
			Boolean( cart.errors?.length ) ||
			cart.items.some(
				( item ) => item.extensions?.aralia_side_cart?.unavailable
			);
		checkout.textContent =
			'Pagar · ' + format( cart.totals.total_price, cart.totals );
	};

	const queue = ( action ) => {
		requestQueue = requestQueue.then( action ).catch( ( error ) => {
			if ( dialog.open ) {
				status.textContent = error.message;
			}
		} );
	};
	const cartMessage = ( cart, otherwise = '' ) =>
		cart.errors?.map( ( error ) => error.message ).join( ' ' ) ||
		( cart.items.length ? otherwise : 'Tu carrito está vacío.' );
	const refresh = () =>
		queue( async () => {
			const cart = await send();
			render( cart );
			status.textContent = cartMessage( cart );
		} );
	const mutate = ( route, payload, message ) => {
		if ( updating ) {
			return;
		}
		updating = true;
		queue( async () => {
			status.textContent = 'Actualizando carrito…';
			try {
				if ( ! nonce ) {
					await send();
				}
				if ( ! nonce ) {
					throw new Error(
						'No pudimos verificar tu sesión. Vuelve a abrir el carrito.'
					);
				}
				const token = route === '/apply-coupon' ? challengeToken : '';
				if ( token ) {
					setChallengeToken();
				}
				let cart;
				try {
					cart = await send( route, payload, token );
				} catch ( error ) {
					if (
						route === '/apply-coupon' &&
						error.code !== 'aralia_coupon_rate_limited' &&
						( error.code === 'aralia_coupon_challenge' || token )
					) {
						status.textContent = error.message;
						await showCouponChallenge();
						return;
					}
					if (
						route === '/apply-coupon' &&
						error.code === 'aralia_coupon_rate_limited' &&
						challenge
					) {
						challenge.hidden = true;
						setChallengeToken();
						if ( challengeWidget !== undefined ) {
							window.turnstile.remove( challengeWidget );
							challengeWidget = undefined;
						}
					}
					throw error;
				}
				if ( route === '/apply-coupon' && challenge ) {
					challenge.hidden = true;
					setChallengeToken();
					if ( challengeWidget !== undefined ) {
						window.turnstile.remove( challengeWidget );
						challengeWidget = undefined;
					}
					coupon.querySelector( 'form' ).reset();
				}
				render( cart );
				status.textContent = cartMessage( cart, message );
				if ( dialog.open ) {
					status.focus( { preventScroll: true } );
				}
				document.body.dispatchEvent(
					new Event( 'aralia_cart_updated' )
				);
			} finally {
				updating = false;
			}
		} );
	};

	trigger.addEventListener( 'click', ( event ) => {
		if (
			! dialog.showModal ||
			event.metaKey ||
			event.ctrlKey ||
			event.shiftKey ||
			event.altKey
		) {
			return;
		}
		event.preventDefault();
		if ( ! dialog.open ) {
			dialog.showModal();
			status.textContent = 'Cargando carrito…';
			refresh();
		}
	} );
	root.querySelector( '[data-cart-close]' ).addEventListener( 'click', () =>
		dialog.close()
	);
	dialog.addEventListener( 'close', () => trigger.focus() );
	dialog.addEventListener( 'click', ( event ) => {
		if ( event.target === dialog ) {
			const bounds = dialog.getBoundingClientRect();
			if ( event.clientX < bounds.left || event.clientX > bounds.right ) {
				dialog.close();
			}
		}
	} );
	coupon?.querySelector( 'form' ).addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		const code = event.target.elements.code.value.trim();
		if ( code ) {
			mutate( '/apply-coupon', { code }, 'Código aplicado.' );
		}
	} );
	document.body.addEventListener( 'wc-blocks_added_to_cart', refresh );
	document.body.addEventListener( 'wc-blocks_removed_from_cart', refresh );
	refresh();
}

import { expect, test } from '@playwright/test';

test( 'el carrito lateral cambia la cantidad, conserva el tono y permite retirar la pieza', async ( {
	page,
} ) => {
	await page.goto( '/shop/' );
	const base = page
		.locator( 'article.wp-block-aralia-product-card' )
		.filter( { hasText: 'Base de ejemplo' } );
	await base.getByRole( 'combobox' ).selectOption( { label: 'Claro' } );
	await base.getByRole( 'button', { name: 'Agregar', exact: true } ).click();
	await expect(
		base.getByText( 'Pieza agregada al carrito.' )
	).toBeVisible();

	await page.locator( '[data-cart-open]' ).click();
	const cart = page.getByRole( 'dialog', { name: 'Tu carrito' } );
	await expect( cart ).toBeVisible();
	await expect( cart.getByText( /Tono: Claro/i ) ).toBeVisible();
	const quantity = cart.getByRole( 'spinbutton', {
		name: /Cantidad de Base de ejemplo/i,
	} );
	await expect( quantity ).toHaveValue( '1' );
	await quantity.fill( '2' );
	await cart.getByRole( 'button', { name: 'Actualizar' } ).click();
	await expect( cart.getByRole( 'status' ) ).toHaveText(
		'Cantidad actualizada.'
	);
	await expect( quantity ).toHaveValue( '2' );
	await expect(
		cart.getByRole( 'link', { name: /^Pagar/ } )
	).toHaveAttribute( 'href', /\/checkout\// );
	await expect( cart.locator( '[data-cart-shipping]' ) ).toBeHidden();
	await expect( cart.getByText( 'Código de descuento' ) ).toBeVisible();
	await cart.getByRole( 'button', { name: 'Quitar', exact: true } ).click();
	await expect( cart.getByRole( 'status' ) ).toHaveText(
		'Tu carrito está vacío.'
	);
	await expect( cart.getByRole( 'link', { name: /^Pagar/ } ) ).toBeHidden();
	await page.keyboard.press( 'Escape' );
	await expect( cart ).toBeHidden();
	await expect( page.locator( '[data-cart-open]' ) ).toBeFocused();
} );

test( 'el carrito renueva el desafío de cupón antes de reintentar', async ( {
	page,
} ) => {
	await page.addInitScript( () => {
		let attempt = 0;
		let complete: ( token: string ) => void;
		Reflect.set( window, 'turnstile', {
			ready: ( callback: () => void ) => callback(),
			render: (
				_mount: HTMLElement,
				options: { action: string; callback: ( token: string ) => void }
			) => {
				if ( options.action !== 'cart-coupon' ) {
					throw new Error( 'Acción incorrecta' );
				}
				complete = options.callback;
				complete( 'fixture-' + ++attempt );
				return 'widget';
			},
			reset: () => complete( 'fixture-' + ++attempt ),
			remove: () => {},
		} );
	} );
	const tokens: ( string | undefined )[] = [];
	await page.route(
		'**/wp-json/wc/store/v1/cart/apply-coupon',
		async ( route ) => {
			tokens.push(
				route.request().headers()[ 'x-aralia-coupon-challenge' ]
			);
			if ( tokens.length === 1 ) {
				await route.fulfill( {
					status: 403,
					json: {
						code: 'aralia_coupon_challenge',
						message: 'Completa la verificación.',
					},
				} );
			} else if ( tokens.length === 2 ) {
				await route.fulfill( {
					status: 400,
					json: {
						code: 'coupon_invalid',
						message: 'Código inválido.',
					},
				} );
			} else {
				await route.fulfill( {
					status: 429,
					json: {
						code: 'aralia_coupon_rate_limited',
						message: 'Se alcanzó el límite de sesión.',
					},
				} );
			}
		}
	);
	await page.goto( '/?add-to-cart=11' );
	await page
		.locator( '[data-cart-coupon]' )
		.evaluate( ( element ) =>
			element.setAttribute( 'data-sitekey', 'fixture' )
		);
	await page.locator( '[data-cart-open]' ).click();
	const cart = page.getByRole( 'dialog', { name: 'Tu carrito' } );
	await cart.getByText( 'Código de descuento' ).click();
	await cart
		.getByRole( 'textbox', { name: 'Código' } )
		.fill( 'codigo-de-prueba' );
	const apply = cart.getByRole( 'button', { name: 'Aplicar' } );
	await apply.click();
	await expect( cart.getByRole( 'status' ) ).toHaveText(
		'Completa la verificación.'
	);
	await apply.click();
	await expect( cart.getByRole( 'status' ) ).toHaveText( 'Código inválido.' );
	await apply.click();
	await expect( cart.getByRole( 'status' ) ).toHaveText(
		'Se alcanzó el límite de sesión.'
	);
	await expect( cart.locator( '[data-cart-coupon-challenge]' ) ).toBeHidden();
	expect( tokens ).toEqual( [ undefined, 'fixture-1', 'fixture-2' ] );
} );

test( 'el carrito reúne las piezas por grupo aunque dos sets tengan el mismo nombre', async ( {
	page,
} ) => {
	await page.route( '**/wp-json/wc/store/v1/cart', async ( route ) => {
		const response = await route.fetch();
		const cart = await response.json();
		const item = cart.items[ 0 ];
		if ( ! item ) {
			await route.fulfill( { response } );
			return;
		}
		cart.items = [ 'uno', 'dos', 'uno', '' ].map( ( group, index ) => ( {
			...item,
			name: 'Pieza ' + index,
			key: String( index ),
			extensions: {
				aralia_side_cart: { group_id: group, set_title: 'Cejas' },
			},
		} ) );
		await route.fulfill( { response, json: cart } );
	} );
	await page.goto( '/?add-to-cart=11' );
	await page.locator( '[data-cart-open]' ).click();
	const cart = page.getByRole( 'dialog', { name: 'Tu carrito' } );
	const first = cart.getByRole( 'list', { name: 'Set 1 · Cejas' } );
	await expect( first.getByRole( 'link' ) ).toHaveText( [
		'Pieza 0',
		'Pieza 2',
	] );
	await expect(
		cart.getByRole( 'list', { name: 'Set 2 · Cejas' } ).getByRole( 'link' )
	).toHaveText( 'Pieza 1' );
	await expect(
		cart.locator( '[data-cart-items] > .ara-cart-line' )
	).toContainText( 'Pieza 3' );
} );

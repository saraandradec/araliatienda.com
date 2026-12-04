import { expect, test } from '@playwright/test';

test( 'Gracias consulta el estado sin exponer la clave en el documento', async ( {
	page,
} ) => {
	const key = 'fixture-order-key';
	await page.route( '**/wp-json/aralia/v1/order-status', async ( route ) => {
		expect(
			new URL( route.request().url() ).searchParams.has( 'key' )
		).toBe( false );
		expect( route.request().postDataJSON() ).toEqual( {
			order: 999999,
			key,
		} );
		await route.fulfill( { json: { status: 'payment_review' } } );
	} );
	const response = await page.goto(
		'/checkout/order-received/999999/?key=' + key
	);
	expect( response?.headers()[ 'referrer-policy' ] ).toBe( 'no-referrer' );
	expect( response?.headers()[ 'cache-control' ] ).toContain( 'no-store' );
	await expect(
		page.locator( '[data-order-confirmation]' ).getByRole( 'status' )
	).toContainText( 'Estamos revisando el pago' );
	expect( await page.content() ).not.toContain( key );
} );

test( 'Gracias ofrece una salida cuando la sesión no permite consultar el pedido', async ( {
	page,
} ) => {
	await page.goto( '/checkout/order-received/999999/?key=fixture-invalido' );
	await expect(
		page.locator( '[data-order-confirmation]' ).getByRole( 'status' )
	).toContainText(
		'Consulta el estado desde el navegador donde hiciste el pedido'
	);
} );

test( 'el enlace del correo recupera el carrito solo tras una acción explícita', async ( {
	page,
} ) => {
	let requests = 0;
	await page.route( '**/wp-json/aralia/v1/order-again', async ( route ) => {
		++requests;
		expect( route.request().postDataJSON() ).toEqual( {
			order_id: 999999,
			order_key: 'fixture',
		} );
		await route.fulfill( {
			json: {
				cart: [ { name: 'Labial de ejemplo', quantity: 1 } ],
				count: 1,
				skipped: [ { product_id: 12 } ],
				payment_may_arrive: true,
			},
		} );
	} );
	const response = await page.goto(
		'/volver-a-mi-carrito/?pedido=999999&key=fixture'
	);
	expect( response?.headers()[ 'referrer-policy' ] ).toBe( 'no-referrer' );
	expect( response?.headers()[ 'cache-control' ] ).toContain( 'no-store' );
	await expect(
		page.getByText( /reemplazaremos tu carrito actual/ )
	).toBeVisible();
	expect( requests ).toBe( 0 );
	await page.getByRole( 'button', { name: 'Recuperar las piezas' } ).click();
	await expect( page.getByRole( 'status' ) ).toContainText(
		'Algunas piezas o cantidades cambiaron'
	);
	await expect( page.getByRole( 'status' ) ).toContainText(
		'Si el pago anterior se completa'
	);
	await expect( page.getByText( 'Labial de ejemplo × 1' ) ).toBeVisible();
	await expect(
		page.getByRole( 'link', { name: 'Ver mi carrito' } )
	).toHaveAttribute( 'href', /\/cart\// );
	expect( requests ).toBe( 1 );
} );

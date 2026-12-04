import { expect, test } from '@playwright/test';

test( 'el regalo muestra los campos de entrega y cuenta el mensaje', async ( {
	page,
} ) => {
	await page.goto( '/?add-to-cart=11' );
	await page.goto( '/checkout/' );
	const toggle = page.getByRole( 'checkbox', { name: /Es un regalo/ } );
	const name = page.getByRole( 'textbox', {
		name: /Nombre de quien recibe/,
	} );
	await expect( toggle ).toBeVisible();
	await expect( name ).toBeHidden();
	await toggle.check();
	await expect( name ).toBeVisible();
	await name.fill( 'Ana Prueba' );
	const message = page.getByRole( 'textbox', {
		name: /Mensaje de la tarjeta/,
	} );
	await message.fill( 'Á'.repeat( 90 ) );
	await expect( page.getByText( /90\/90 caracteres/ ) ).toBeVisible();
	await message.fill( 'Á'.repeat( 91 ) );
	expect(
		await message.evaluate( ( input: HTMLInputElement ) =>
			input.checkValidity()
		)
	).toBeFalsy();
	await expect(
		page.getByRole( 'checkbox', { name: /Declaro que tengo autorización/ } )
	).toBeVisible();
	await toggle.uncheck();
	await expect( name ).toBeHidden();
	await expect( message ).toBeHidden();
} );

test( 'Regalos conecta el menú con el catálogo', async ( { page } ) => {
	await page.goto( '/' );
	const link = page
		.locator( 'nav a' )
		.filter( { hasText: /^Regalos$/ } )
		.first();
	const url = await link.getAttribute( 'href' );
	expect( url ).toBeTruthy();
	const response = await page.goto( url! );
	expect( response?.status() ).toBe( 200 );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Regalos' } )
	).toBeVisible();
	await expect(
		page.getByText( 'Llega empacada, lista para regalar.', { exact: true } )
	).toBeVisible();
	await page.getByRole( 'link', { name: 'Elegir un regalo' } ).click();
	await expect(
		page.locator( 'article.wp-block-aralia-product-card' ).first()
	).toBeVisible();
} );

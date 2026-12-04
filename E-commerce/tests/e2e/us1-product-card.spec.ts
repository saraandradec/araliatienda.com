import { expect, test } from '@playwright/test';

test( 'la tarjeta exige tono solo para la pieza que lo requiere y agrega la variación', async ( {
	page,
} ) => {
	await page.goto( '/shop/' );

	const cards = page.locator( 'article.wp-block-aralia-product-card' );
	const base = cards.filter( {
		has: page.getByRole( 'heading', { name: 'Base de ejemplo' } ),
	} );
	const labial = cards.filter( {
		has: page.getByRole( 'heading', { name: 'Labial de ejemplo' } ),
	} );
	await expect( labial.getByRole( 'combobox' ) ).toHaveCount( 0 );
	await expect( labial.locator( '.wp-block-button__link' ) ).toHaveText(
		'Agregar'
	);

	const tone = base.getByRole( 'combobox', { name: 'Tono' } );
	const add = base.getByRole( 'button', { name: 'Agregar', exact: true } );
	await expect( tone ).toHaveValue( '' );
	await add.click();
	await expect( tone ).toBeFocused();

	await tone.selectOption( { label: 'Claro' } );
	const variationId = Number( await tone.inputValue() );
	const added = page.waitForResponse( ( response ) =>
		response.url().includes( '/wc/store/v1/cart/add-item' )
	);
	await add.click();
	const response = await added;
	expect( response.ok() ).toBeTruthy();
	const cart = await page.request.get( '/wp-json/wc/store/v1/cart' );
	expect( cart.ok() ).toBeTruthy();
	expect( ( await cart.json() ).items ).toEqual(
		expect.arrayContaining( [
			expect.objectContaining( { id: variationId, quantity: 1 } ),
		] )
	);
	await expect(
		base
			.getByRole( 'status' )
			.filter( { hasText: 'Pieza agregada al carrito.' } )
	).toBeVisible();
	await expect(
		base.getByRole( 'link', { name: 'Ver carrito' } )
	).toBeVisible();
} );

import { expect, test } from '@playwright/test';

test( 'la ficha sincroniza el tono, conserva la elección y permite agregar desde móvil', async ( {
	page,
	isMobile,
} ) => {
	await page.goto( '/product/base-de-ejemplo/' );
	const swatches = page.locator( '[data-tone-swatches]' );
	const mobile = page.locator( '[data-mobile-purchase]' );
	await expect( swatches ).toBeVisible();
	const tone = swatches.getByRole( 'button', { name: 'Claro' } );
	await tone.click();
	await expect( page.locator( '[data-tone-label]' ) ).toHaveText(
		'Tu tono: Claro'
	);
	await expect( tone ).toHaveAttribute( 'aria-pressed', 'true' );
	await expect
		.poll( () =>
			page.evaluate( () => localStorage.getItem( 'aralia_tone' ) )
		)
		.toBe( 'claro' );
	await page.reload();
	await expect( tone ).toHaveAttribute( 'aria-pressed', 'true' );

	if ( isMobile ) {
		const add = mobile.getByRole( 'button', {
			name: 'Agregar',
			exact: true,
		} );
		await expect( add ).toBeVisible();
		const variation = Number(
			await page
				.locator( 'form.cart input[name="variation_id"]' )
				.inputValue()
		);
		expect( variation ).toBeGreaterThan( 0 );
		await Promise.all( [ page.waitForNavigation(), add.click() ] );
		const cart = await page.request.get( '/wp-json/wc/store/v1/cart' );
		expect( ( await cart.json() ).items ).toEqual(
			expect.arrayContaining( [
				expect.objectContaining( { id: variation, quantity: 1 } ),
			] )
		);
	} else {
		await expect( mobile ).toBeHidden();
	}

	await page.goto( '/product/labial-de-ejemplo/' );
	await expect( swatches ).toHaveCount( 0 );
	await expect( page.locator( '[data-shipping-threshold]' ) ).toHaveCount(
		0
	);
} );

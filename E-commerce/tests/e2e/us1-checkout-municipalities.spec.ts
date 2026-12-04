import { expect, test } from '@playwright/test';

test( 'checkout sugiere municipios del departamento elegido', async ( {
	page,
} ) => {
	await page.goto( '/?add-to-cart=11' );
	await page.goto( '/checkout/' );
	const city = page.locator( '#shipping-city' );
	const state = page.locator( '#shipping-state' );
	await expect( city ).toBeVisible();
	await state.selectOption( 'CO-ANT' );
	await city.focus();
	const suggestions = page.locator( '#aralia-municipalities-shipping' );
	await expect( city ).toHaveAttribute(
		'list',
		'aralia-municipalities-shipping'
	);
	await expect( suggestions.locator( '[value="Medellín"]' ) ).toHaveAttribute(
		'data-code',
		'05001'
	);
	await expect( suggestions.locator( '[value="Barbosa"]' ) ).toHaveAttribute(
		'data-code',
		'05079'
	);
	await state.selectOption( 'CO-SAN' );
	await expect( suggestions.locator( '[value="Medellín"]' ) ).toHaveCount(
		0
	);
	await expect( suggestions.locator( '[value="Barbosa"]' ) ).toHaveAttribute(
		'data-code',
		'68077'
	);
} );

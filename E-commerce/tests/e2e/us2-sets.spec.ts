import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { randomUUID } from 'node:crypto';
import { expect, test } from '@playwright/test';

test( 'dos toques desde la portada y personalización de un set con una pieza agotada', async ( {
	page,
	baseURL,
} ) => {
	const url = new URL( baseURL! );
	test.skip(
		! [ 'localhost', '127.0.0.1' ].includes( url.hostname ) ||
			! [ '8888', '8889' ].includes( url.port ),
		'Usa el catálogo local de wp-env.'
	);
	const run = randomUUID();
	const fixture = ( action: string ) =>
		process.env.ARALIA_WP_CLI_CONTAINER
			? execFileSync(
					'docker',
					[
						'exec',
						'-i',
						process.env.ARALIA_WP_CLI_CONTAINER,
						'wp',
						'eval-file',
						'-',
						action,
						run,
					],
					{
						input: readFileSync(
							'tests/php/Support/set-journey.php'
						),
					}
				)
			: execFileSync( 'npx', [
					'wp-env',
					'run',
					url.port === '8888' ? 'cli' : 'tests-cli',
					'--env-cwd=wp-content/aralia-repo',
					'wp',
					'eval-file',
					'tests/php/Support/set-journey.php',
					action,
					run,
				] );

	try {
		fixture( 'create' );
		await page.goto( '/' );
		const homeCard = page
			.locator( 'main' )
			.getByRole( 'link', { name: 'Para principiantes', exact: true } );
		const menuLink = page
			.locator( 'nav a' )
			.filter( { hasText: /^Principiantes$/ } )
			.first();
		await expect( menuLink ).toHaveAttribute(
			'href',
			( await homeCard.getAttribute( 'href' ) )!
		);
		await homeCard.click();
		const ready = page.locator( 'article' ).filter( {
			has: page.getByRole( 'heading', { name: 'Dos toques ' + run } ),
		} );
		await ready.getByRole( 'button', { name: 'Agregar todo' } ).click();
		await expect( ready.getByRole( 'status' ) ).toHaveText(
			'Set agregado al carrito.'
		);

		const title = 'Con cambio ' + run;
		const card = page
			.locator( 'article' )
			.filter( { has: page.getByRole( 'heading', { name: title } ) } );
		await expect(
			card.getByText( 'Disponible con cambio', { exact: true } )
		).toBeVisible();
		await expect(
			card.getByRole( 'button', { name: 'Agregar todo' } )
		).toBeDisabled();
		await card
			.getByLabel( 'Labios' )
			.selectOption( { label: 'Gloss de cambio ' + run } );
		const tone = card.getByRole( 'combobox', { name: 'Tu tono' } );
		await expect( tone ).toHaveCount( 1 );
		await tone.selectOption( { label: 'Claro' } );
		await card.getByRole( 'button', { name: 'Agregar todo' } ).click();
		await expect( card.getByRole( 'status' ) ).toHaveText(
			'Set agregado al carrito.'
		);
		await page.locator( '[data-cart-open]' ).click();
		const cart = page.getByRole( 'dialog', { name: 'Tu carrito' } );
		const group = cart.getByRole( 'list', { name: new RegExp( title ) } );
		await expect( group.getByRole( 'listitem' ) ).toHaveCount( 2 );
		await expect( group.getByText( /Tono: Claro/i ) ).toBeVisible();
		await group
			.getByRole( 'listitem' )
			.filter( { hasText: 'Gloss de cambio' } )
			.getByRole( 'button', { name: 'Quitar' } )
			.click();
		await expect( group.getByRole( 'listitem' ) ).toHaveCount( 1 );
		await expect( group.getByText( /Tono: Claro/i ) ).toBeVisible();
		await expect(
			cart
				.getByRole( 'list', {
					name: new RegExp( 'Dos toques ' + run ),
				} )
				.getByRole( 'listitem' )
		).toHaveCount( 1 );
	} finally {
		fixture( 'clean' );
	}
} );

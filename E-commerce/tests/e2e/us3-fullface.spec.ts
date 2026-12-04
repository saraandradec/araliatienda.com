import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';

test( 'Full face conserva la marca, el paso y el tono al agregar el look', async ( {
	page,
	baseURL,
} ) => {
	const url = new URL( baseURL! );
	test.skip(
		! [ 'localhost', '127.0.0.1' ].includes( url.hostname ) ||
			! [ '8888', '8889' ].includes( url.port ),
		'Datos de wp-env local.'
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
							'tests/php/Support/fullface-journey.php'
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
					'tests/php/Support/fullface-journey.php',
					action,
					run,
				] );
	try {
		fixture( 'create' );
		const listing = await page.request.get( '/wp-json/aralia/v1/fullface' );
		expect( listing.ok() ).toBeTruthy();
		expect( listing.headers()[ 'cache-control' ] ).toContain(
			's-maxage=60'
		);
		const collection = await listing.json();
		expect( collection.visible ).toBeTruthy();
		const look = collection.looks.find(
			( item: { brand: { slug: string } } ) =>
				item.brand.slug === 'a-' + run
		);
		expect( look.steps ).toHaveLength( 4 );
		expect( look.total ).toBe(
			look.steps.reduce(
				( sum: number, step: { price: number } ) => sum + step.price,
				0
			)
		);
		const detail = await page.request.get(
			'/wp-json/aralia/v1/fullface/a-' + run
		);
		expect( await detail.json() ).toEqual( look );
		await page.goto( '/' );
		const featured = page.getByRole( 'region', {
			name: 'Full face',
			exact: true,
		} );
		const links = featured.getByRole( 'link' );
		expect( await links.count() ).toBeLessThanOrEqual( 3 );
		if ( collection.looks.length === 2 ) {
			await expect( links.first() ).toHaveText(
				'Full face con B-' + run
			);
			await links.first().click();
			await expect( page ).toHaveURL(
				new RegExp( '/full-face/b-' + run + '/$' )
			);
		}
		await page.goto( '/full-face/' );
		const other = page.locator( 'article' ).filter( {
			has: page.getByRole( 'heading', {
				name: 'Full face con B-' + run,
			} ),
		} );
		const foreignLip = Number(
			await other.getByLabel( 'Labios' ).inputValue()
		);
		await page
			.getByRole( 'link', {
				name: 'Full face con A-' + run,
				exact: true,
			} )
			.click();
		await expect( page ).toHaveURL(
			new RegExp( '/full-face/a-' + run + '/$' )
		);
		const form = page.locator( '[data-source="fullface"]' );
		const tone = form.getByRole( 'combobox', { name: 'Tu tono' } );
		await expect( tone ).toHaveCount( 1 );
		const addUrl = ( await form.getAttribute( 'data-add-url' ) )!;
		const cartUrl = ( await form.getAttribute( 'data-cart-url' ) )!;
		const brand = Number( await form.getAttribute( 'data-set-id' ) );
		const request = async ( selection: Record< string, unknown > ) => {
			const cart = await page.request.get( cartUrl );
			return page.request.post( addUrl, {
				headers: { Nonce: cart.headers().nonce },
				data: {
					namespace: 'aralia',
					data: {
						source: 'fullface',
						source_id: brand,
						...selection,
					},
				},
			} );
		};
		expect( ( await ( await request( {} ) ).json() ).code ).toBe(
			'tone_required'
		);
		expect(
			(
				await (
					await request( {
						tone: 'claro',
						swaps: { labios: foreignLip },
					} )
				).json()
			).code
		).toBe( 'invalid_swap' );
		await tone.selectOption( 'claro' );
		await form
			.getByLabel( 'Labios' )
			.selectOption( { label: 'A-' + run + ' labios 1' } );
		await form.getByLabel( 'Ojos' ).selectOption( '' );
		await form.getByRole( 'button', { name: 'Agregar todo' } ).click();
		await expect( form.getByRole( 'status' ) ).toHaveText(
			'Set agregado al carrito.'
		);
		await page.locator( '[data-cart-open]' ).click();
		const group = page.getByRole( 'list', {
			name: new RegExp( 'Full face con A-' + run ),
		} );
		await expect( group.getByRole( 'listitem' ) ).toHaveCount( 3 );
		await expect( group.getByText( /Tono: Claro/i ) ).toBeVisible();
		await expect(
			group.getByText( 'A-' + run + ' labios 1' )
		).toBeVisible();
		const withoutTone = await request( { tone: 'medio' } );
		expect( withoutTone.status() ).toBe( 200 );
		expect(
			( await withoutTone.json() ).extensions.aralia.skipped
		).toEqual( [
			expect.objectContaining( {
				step: 'piel-corrector',
				reason: 'tone_soldout',
				alternatives: [ { variation_id: expect.any( Number ) } ],
			} ),
		] );
		fixture( 'deplete' );
		const response = await page.goto( '/full-face/b-' + run + '/' );
		expect( response?.status() ).toBe( 404 );
		expect(
			(
				await page.request.get( '/wp-json/aralia/v1/fullface/b-' + run )
			).status()
		).toBe( 404 );
		if ( collection.looks.length === 2 ) {
			await page.goto( '/' );
			await expect(
				page.locator(
					'nav a[href*="/full-face/"], main a[href*="/full-face/"]'
				)
			).toHaveCount( 0 );
		}
	} finally {
		fixture( 'clean' );
	}
} );

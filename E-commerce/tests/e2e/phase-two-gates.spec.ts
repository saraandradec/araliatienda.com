import { createHash } from 'node:crypto';
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

const pages = [
	{ route: '/', name: 'portada' },
	{ route: '/shop/', name: 'listado' },
	{ route: '/shop/?tono=claro', name: 'listado con tono' },
	{
		route:
			process.env.ARALIA_TEST_PRODUCT_PATH ?? '/product/base-de-ejemplo/',
		name: 'ficha',
	},
];

function scriptPolicy( headers: Record< string, string > ): string {
	const policy =
		headers[ 'content-security-policy-report-only' ] ||
		headers[ 'content-security-policy' ] ||
		'';
	return (
		policy
			.split( ';' )
			.find( ( directive ) =>
				directive.trimStart().startsWith( 'script-src ' )
			) ?? ''
	);
}

function inlineHashes( html: string ): string[] {
	const hashes = new Set< string >();
	for ( const [ , attributes, body ] of html.matchAll(
		/<script\b([^>]*)>([\s\S]*?)<\/script\s*>/gi
	) ) {
		if ( /\ssrc\s*=/i.test( attributes ) || ! body.trim() ) {
			continue;
		}
		const type = attributes.match(
			/\stype\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+))/i
		);
		const mime = ( type?.[ 1 ] ?? type?.[ 2 ] ?? type?.[ 3 ] ?? '' ).trim();
		if (
			! mime ||
			/^(?:(?:text|application)\/(?:javascript|ecmascript)|module|importmap)$/i.test(
				mime
			)
		) {
			hashes.add(
				createHash( 'sha256' ).update( body ).digest( 'base64' )
			);
		}
	}
	return [ ...hashes ].sort();
}

for ( const { route, name } of pages ) {
	test( `CSP pública coincide con el HTML de ${ name }`, async ( {
		request,
	} ) => {
		let hit = false;
		for ( let visit = 0; visit < 2; visit++ ) {
			const response = await request.get( route );
			expect( response.status() ).toBe( 200 );
			const headers = response.headers();
			hit ||= /^hit(?:[ ,;]|$)/i.test(
				headers[ 'x-litespeed-cache' ] ?? ''
			);
			const directive = scriptPolicy( headers );
			expect( directive ).not.toContain( "'unsafe-inline'" );
			const expected = inlineHashes( await response.text() );
			const declared = [
				...directive.matchAll( /'sha256-([+/A-Za-z0-9=]+)'/g ),
			]
				.map( ( match ) => match[ 1 ] )
				.sort();
			expect( expected.length ).toBeGreaterThan( 0 );
			expect( declared ).toEqual( expected );
		}
		if ( process.env.ARALIA_REQUIRE_CACHE_HIT === '1' ) {
			expect(
				hit,
				'Al menos una respuesta debe provenir de LiteSpeed.'
			).toBe( true );
		}
	} );

	test( `axe WCAG AA en ${ name }`, async ( { page } ) => {
		await page.goto( route );
		const results = await new AxeBuilder( { page } )
			.withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ] )
			.analyze();
		expect(
			results.violations.map( ( violation ) => ( {
				id: violation.id,
				targets: violation.nodes.map( ( node ) => node.target ),
			} ) )
		).toEqual( [] );
	} );
}

test( 'checkout privado sin etiquetas de publicidad ni caché', async ( {
	page,
} ) => {
	await page.goto(
		'/?add-to-cart=' +
			encodeURIComponent(
				process.env.ARALIA_TEST_CART_PRODUCT_ID ?? '11'
			)
	);
	const response = await page.goto( '/checkout/' );
	expect( page.url() ).toMatch( /\/checkout\/?$/ );
	expect( response?.status() ).toBe( 200 );
	const headers = response?.headers() ?? {};
	expect( headers[ 'cache-control' ] ).toContain( 'no-store' );
	const directive = scriptPolicy( headers );
	expect( directive ).toMatch( /'nonce-[^']+'/ );
	expect( directive ).not.toContain( 'googletagmanager.com' );
	expect( directive ).not.toContain( 'facebook.net' );
	expect( directive ).not.toContain( 'checkout.wompi.co' );
	await expect( page.locator( '[data-aralia-privacy]' ) ).toHaveCount( 0 );
	await expect(
		page
			.locator(
				'.wc-block-components-order-summary .wc-block-components-order-summary-item'
			)
			.first()
	).toBeVisible();
	const results = await new AxeBuilder( { page } )
		.withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ] )
		.analyze();
	expect(
		results.violations.map( ( violation ) => ( {
			id: violation.id,
			targets: violation.nodes.map( ( node ) => node.target ),
		} ) )
	).toEqual( [] );
} );

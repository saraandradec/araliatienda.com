import { expect, test } from '@playwright/test';

const cards = 'article.wp-block-aralia-product-card';

test( 'el filtro elegido se conserva al abrir el enlace en otra sesión', async ( {
	page,
	browser,
	isMobile,
} ) => {
	await page.goto( '/shop/' );
	await expect(
		page.getByRole( 'heading', { name: 'Tienda', exact: true } )
	).toBeVisible();
	const marker = await page.evaluate( () => {
		Reflect.set( window, 'araliaTestDocument', 'original' );
		return 'original';
	} );
	const openFilters = async () => {
		const opened = page.locator(
			'.wc-block-product-filters.is-overlay-opened'
		);
		if ( isMobile && ! ( await opened.count() ) ) {
			await page
				.getByRole( 'button', {
					name: /Filter products|Filtrar productos/i,
				} )
				.click();
		}
	};
	await openFilters();
	await page.getByRole( 'checkbox', { name: 'Aralía Demo' } ).check();
	await expect( page ).toHaveURL( /brands=aralia-demo/ );
	await openFilters();
	await page.getByRole( 'checkbox', { name: 'Rosas' } ).check();
	await expect( page ).toHaveURL( /filter_color=rosas/ );
	await expect( page ).toHaveURL( /brands=aralia-demo/ );
	expect(
		await page.evaluate( () => Reflect.get( window, 'araliaTestDocument' ) )
	).toBe( marker );
	if (
		isMobile &&
		( await page
			.locator( '.wc-block-product-filters.is-overlay-opened' )
			.count() )
	) {
		await page
			.getByRole( 'button', { name: /^(Apply|Aplicar)$/i } )
			.click();
	}
	await expect( page.locator( cards ) ).toHaveCount( 1 );
	await expect( page.locator( cards ).getByRole( 'heading' ) ).toHaveText(
		'Labial de ejemplo'
	);

	const visitor = await browser.newPage();
	try {
		await visitor.goto( page.url() );
		await expect( visitor.locator( cards ) ).toHaveCount( 1 );
		await expect(
			visitor.locator( cards ).getByRole( 'heading' )
		).toHaveText( 'Labial de ejemplo' );
	} finally {
		await visitor.close();
	}
} );

test( 'la afinidad guardada ordena el catálogo y la categoría conserva su alcance', async ( {
	page,
} ) => {
	await page.addInitScript( () => {
		localStorage.setItem( 'aralia_tone', 'claro' );
		localStorage.setItem( 'aralia_look', 'noche' );
	} );
	await page.goto( '/shop/' );
	await expect( page ).toHaveURL( /tono=claro.*aralia_look=noche/ );
	await expect(
		page.locator( cards ).getByRole( 'heading' ).nth( 0 )
	).toHaveText( 'Base de ejemplo' );
	await expect(
		page.locator( cards ).getByRole( 'heading' ).nth( 1 )
	).toHaveText( 'Pestañina de ejemplo' );
	await page.goto( '/product-category/labios/' );
	await expect(
		page.getByRole( 'heading', { name: 'Labios', exact: true } )
	).toBeVisible();
	await expect( page.locator( cards ) ).toHaveCount( 1 );
	await expect( page.locator( cards ).getByRole( 'heading' ) ).toHaveText(
		'Labial de ejemplo'
	);
} );

/* global MutationObserver */
( () => {
	const selector = '[data-aralia-stock-id]';
	const requested = new WeakSet();

	function hydrate() {
		const groups = new Map();
		for ( const item of document.querySelectorAll( selector ) ) {
			if ( requested.has( item ) ) {
				continue;
			}
			requested.add( item );
			const id = item.dataset.araliaStockId;
			if ( ! groups.has( id ) ) {
				groups.set( id, [] );
			}
			groups.get( id ).push( item );
		}

		const ids = [ ...groups.keys() ].sort();
		const batchSize = 48;
		for ( let offset = 0; offset < ids.length; offset += batchSize ) {
			const batch = ids.slice( offset, offset + batchSize );
			const url = new URL(
				groups.get( batch[ 0 ] )[ 0 ].dataset.araliaStockUrl
			);
			url.searchParams.set( 'ids', batch.join( ',' ) );
			fetch( url, { credentials: 'omit' } )
				.then( ( response ) => ( response.ok ? response.json() : {} ) )
				.then( ( products ) => {
					for ( const id of batch ) {
						const stock = products[ id ];
						if ( ! stock ) {
							continue;
						}
						for ( const item of groups.get( id ) ) {
							let label = item.dataset.araliaStockOut;
							if ( stock.in_stock ) {
								label = stock.low
									? item.dataset.araliaStockLow
									: '';
							}
							item.textContent = label;
							item.hidden = ! label;
						}
					}
				} )
				.catch( () => {
					// Si no hay datos actuales, el indicador permanece oculto.
				} );
		}
	}

	hydrate();
	new MutationObserver( ( records ) => {
		const addedIndicator = records.some( ( record ) =>
			Array.from( record.addedNodes ).some(
				( node ) =>
					node.nodeType === 1 &&
					( node.matches( selector ) ||
						node.querySelector( selector ) )
			)
		);
		if ( addedIndicator ) {
			hydrate();
		}
	} ).observe( document.body, { childList: true, subtree: true } );
} )();

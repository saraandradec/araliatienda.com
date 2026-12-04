( () => {
	const url = new URL( window.location.href );
	const order = url.searchParams.get( 'orderby' );
	if ( order && order !== 'recomendado' ) {
		return;
	}

	let changed = false;
	try {
		for ( const [ key, parameter ] of [
			[ 'aralia_tone', 'tono' ],
			[ 'aralia_look', 'aralia_look' ],
		] ) {
			const value = localStorage.getItem( key );
			const expires =
				key === 'aralia_tone'
					? Number( localStorage.getItem( 'aralia_tone_expires' ) )
					: 0;
			if ( expires > 0 && expires <= Date.now() ) {
				continue;
			}
			if (
				! url.searchParams.has( parameter ) &&
				value &&
				/^[a-z0-9-]{1,40}$/.test( value )
			) {
				url.searchParams.set( parameter, value );
				changed = true;
			}
		}
	} catch {
		return;
	}
	if ( changed ) {
		window.location.replace( url.href );
	}
} )();

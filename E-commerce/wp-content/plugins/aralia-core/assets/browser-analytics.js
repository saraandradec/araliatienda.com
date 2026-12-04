/* global location */
( () => {
	const root = document.querySelector( '[data-aralia-privacy]' );
	if ( ! root ) {
		return;
	}

	const options = root.querySelector( '[data-privacy-options]' );
	const preferences = root.querySelector( '[data-privacy-open]' );
	const cookie = 'aralia_analytics_v1';
	const path = root.dataset.cookiePath || '/';
	const getChoice = () =>
		document.cookie
			.split( '; ' )
			.find( ( entry ) => entry.startsWith( cookie + '=' ) )
			?.split( '=' )[ 1 ];
	const ga4 = root.dataset.ga4;
	const pixel = root.dataset.pixel;
	const metaEvents = {
		page_view: 'PageView',
		view_item: 'ViewContent',
		add_to_cart: 'AddToCart',
	};
	let active = false;

	const showOptions = ( show ) => {
		options.hidden = ! show;
		preferences.setAttribute( 'aria-expanded', String( show ) );
	};
	const load = ( url ) => {
		const script = document.createElement( 'script' );
		script.async = true;
		script.referrerPolicy = 'no-referrer';
		script.src = url;
		document.head.append( script );
	};
	const track = ( name, params = {} ) => {
		if ( ! active || getChoice() !== 'allow' ) {
			return;
		}
		const eventID =
			window.crypto.randomUUID?.() ||
			Array.from(
				window.crypto.getRandomValues( new Uint32Array( 4 ) )
			).join( '-' );
		if ( ga4 ) {
			window.gtag( 'event', name, {
				...params,
				event_id: eventID,
				send_to: ga4,
			} );
		}
		if ( pixel ) {
			const { items, ...meta } = params;
			if ( items?.length ) {
				meta.content_ids = items.map( ( item ) => item.item_id );
				meta.content_type = 'product';
			}
			window.fbq(
				metaEvents[ name ] ? 'trackSingle' : 'trackSingleCustom',
				pixel,
				metaEvents[ name ] || name,
				meta,
				{ eventID }
			);
		}
	};
	const start = () => {
		// Los SDK pueden leer la URL por su cuenta; se omiten URLs con parámetros.
		if (
			active ||
			location.search ||
			location.hash ||
			( ! ga4 && ! pixel )
		) {
			return;
		}
		active = true;
		if ( ga4 ) {
			window.dataLayer = window.dataLayer || [];
			window.gtag = function () {
				window.dataLayer.push( arguments );
			};
			window.gtag( 'js', new Date() );
			window.gtag( 'config', ga4, {
				send_page_view: false,
				page_location: location.origin + location.pathname,
				page_referrer: '',
				allow_google_signals: false,
				allow_ad_personalization_signals: false,
			} );
			load(
				'https://www.googletagmanager.com/gtag/js?id=' +
					encodeURIComponent( ga4 )
			);
		}
		if ( pixel ) {
			const fbq = ( window.fbq = function () {
				if ( fbq.callMethod ) {
					fbq.callMethod.apply( fbq, arguments );
				} else {
					fbq.queue.push( arguments );
				}
			} );
			fbq.push = fbq;
			fbq.loaded = true;
			fbq.version = '2.0';
			fbq.queue = [];
			window._fbq = fbq;
			fbq( 'set', 'autoConfig', false, pixel );
			fbq( 'init', pixel );
			load( 'https://connect.facebook.net/en_US/fbevents.js' );
		}
		track( 'page_view' );
		const product = Number( root.dataset.product );
		if ( product > 0 ) {
			track( 'view_item', { items: [ { item_id: String( product ) } ] } );
		}
		const links = [
			...new Set(
				Array.from(
					document.querySelectorAll( '[data-aralia-stock-id]' ),
					( card ) => card.dataset.araliaStockId
				)
			),
		]
			.filter( ( id ) => /^\d+$/.test( id ) )
			.slice( 0, 48 );
		if ( ! product && links.length ) {
			track( 'view_item_list', {
				items: links.map( ( id ) => ( { item_id: id } ) ),
			} );
		}
		if ( root.dataset.cart === '1' ) {
			track( 'view_cart' );
		}
	};

	preferences.hidden = false;
	showOptions( ! getChoice() );
	preferences.addEventListener( 'click', () => {
		showOptions( options.hidden );
		if ( ! options.hidden ) {
			options.querySelector( 'button' ).focus();
		}
	} );
	for ( const button of options.querySelectorAll(
		'[data-privacy-choice]'
	) ) {
		button.addEventListener( 'click', () => {
			const choice = button.dataset.privacyChoice;
			const secure = location.protocol === 'https:' ? '; Secure' : '';
			document.cookie =
				cookie +
				'=' +
				choice +
				'; Path=' +
				path +
				'; Max-Age=15552000; SameSite=Lax' +
				secure;
			showOptions( false );
			preferences.focus();
			if ( choice === 'allow' && getChoice() === 'allow' ) {
				start();
			} else if ( choice === 'deny' ) {
				for ( const key of document.cookie
					.split( '; ' )
					.map( ( entry ) => entry.split( '=' )[ 0 ] ) ) {
					if ( /^(?:_ga(?:_.+)?|_fbp|_fbc)$/.test( key ) ) {
						document.cookie = key + '=; Path=/; Max-Age=0' + secure;
					}
				}
				if ( active ) {
					if ( ga4 ) {
						window[ 'ga-disable-' + ga4 ] = true;
					}
					if ( pixel ) {
						window.fbq( 'consent', 'revoke' );
					}
					location.reload();
				}
			}
		} );
	}
	if ( getChoice() === 'allow' ) {
		start();
	}

	document.addEventListener( 'change', ( event ) => {
		if (
			Number( root.dataset.product ) > 0 &&
			event.target.matches( 'select[name="attribute_pa_tono"]' ) &&
			event.target.value
		) {
			track( 'select_tone', {
				items: [ { item_id: root.dataset.product } ],
			} );
		}
	} );
	document.addEventListener( 'aralia_analytics_cart_add', ( event ) => {
		const id = String( event.detail?.id ?? '' );
		if ( /^[1-9]\d*$/.test( id ) ) {
			track( 'add_to_cart', { items: [ { item_id: id } ] } );
		}
	} );
} )();

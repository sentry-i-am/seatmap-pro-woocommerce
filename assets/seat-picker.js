/**
 * Shows the Seatmap Pro venue map and sends the chosen seats to the server.
 * The server holds the seats and decides their price, so nothing here has to be trusted.
 */
const fill = ( template, ...values ) =>
	values.reduce( ( text, value, i ) => text.replace( `%${ i + 1 }$s`, value ).replace( '%s', value ), template );

// Themes and speed plugins can move or defer the map program, so it may arrive after this file.
const mapProgram = () =>
	new Promise( ( resolve ) => {
		if ( window.SeatmapBookingRenderer || document.readyState === 'complete' ) {
			resolve();
		} else {
			window.addEventListener( 'load', resolve, { once: true } );
		}
	} );

const send = async ( url, fields = {} ) => {
	const response = await fetch( url, { method: 'POST', body: new URLSearchParams( fields ), credentials: 'same-origin' } );
	return response.json();
};

async function start( root ) {
	const config = JSON.parse( root.dataset.smpro );
	const find = ( name ) => root.querySelector( `.smpro-${ name }` );
	const button = find( 'add' );
	const inCart = new Set( config.inCart );
	const money = new Intl.NumberFormat( document.documentElement.lang || undefined, {
		style: 'currency',
		currency: config.currency.code,
		minimumFractionDigits: config.currency.decimals,
		maximumFractionDigits: config.currency.decimals,
	} );
	let selected = [];
	let renderer;

	const say = ( text ) => {
		find( 'message' ).textContent = text;
	};
	const describe = ( id ) => {
		const seat = renderer.getDataManager().getSeatMetadata( id );
		const price = config.prices[ seat?.priceId ];
		return {
			id,
			section: seat?.sectionId,
			price: price?.price,
			label: fill( seat?.sectionName?.length > 3 ? config.text.named : config.text.seat, seat?.sectionName ?? '', seat?.row ?? '', seat?.seat ?? '' ),
		};
	};
	const show = () => {
		find( 'seats' ).replaceChildren(
			...selected.map( ( seat ) => {
				const item = document.createElement( 'li' );
				item.textContent = `${ seat.label } · ${ money.format( seat.price ) }`;
				return item;
			} )
		);
		const total = selected.reduce( ( sum, seat ) => sum + seat.price, 0 );
		find( 'total' ).textContent = selected.length ? fill( config.text.total, money.format( total ) ) : config.text.empty;
		button.disabled = selected.length === 0;
	};

	try {
		await mapProgram();
		renderer = new window.SeatmapBookingRenderer( find( 'map' ), {
			publicKey: config.publicKey,
			baseUrl: config.apiUrl,
			onSeatSelect: ( { id } ) => {
				say( '' );
				if ( inCart.has( id ) || describe( id ).price === undefined ) {
					say( config.text.notSold );
				} else if ( selected.length >= config.maxSeats ) {
					say( fill( config.text.limit, config.maxSeats ) );
				} else {
					return true;
				}
				return false;
			},
			onCartChange: ( cart ) => {
				selected = cart.seats.map( ( seat ) => describe( seat.id ) );
				show();
			},
		} );
		await renderer.loadEvent( config.eventId );
	} catch ( error ) {
		window.console.error( error );
		say( config.text.failed );
		return;
	}

	button.addEventListener( 'click', async () => {
		button.disabled = true;
		say( '' );
		try {
			// The page can come from a cache, so the nonce is requested now.
			const { data: fresh } = await send( config.nonceUrl );
			const { success, data } = await send( config.addUrl, {
				nonce: fresh.nonce,
				product_id: config.productId,
				seats: JSON.stringify( selected.map( ( { id, section } ) => ( { id, section } ) ) ),
			} );
			if ( success ) {
				window.location.assign( data.cartUrl );
				return;
			}
			say( data?.message || config.text.error );
			if ( data?.taken?.length ) {
				renderer.removeSeatsFromCartByIds( data.taken );
				renderer.disableSeatsByIds( data.taken );
				selected = selected.filter( ( seat ) => ! data.taken.includes( seat.id ) );
			}
		} catch ( error ) {
			window.console.error( error );
			say( config.text.error );
		}
		show();
	} );
}

document.querySelectorAll( '.smpro-picker' ).forEach( start );

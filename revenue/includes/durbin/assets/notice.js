( () => {
	const notice = document.querySelector(
		'.revenue-durbin-notice[data-wpxpo-durbin]'
	);

	// Share saved choices with this site's other open admin tabs.
	const channel = window.BroadcastChannel
		? new BroadcastChannel( 'revenue-durbin:' + window.ajaxurl )
		: null;
	const announce = ( detail ) => {
		window.dispatchEvent(
			new CustomEvent( 'revenue-durbin-decided', { detail } )
		);
	};
	if ( channel ) {
		channel.onmessage = ( { data } ) => {
			if (
				[ 'notice', 'onboarding' ].includes( data?.source ) &&
				[ 'allowed', 'declined' ].includes( data.status )
			) {
				announce( { ...data, remote: true } );
			}
		};
	}
	window.addEventListener( 'revenue-durbin-decided', ( { detail } ) => {
		const { status, collected, source, remote } = detail;
		// Keep the guide in sync even before its lazy-loaded route mounts.
		if (
			window.revenue?.onboarding &&
			( collected || source === 'onboarding' )
		) {
			window.revenue.onboarding.durbin = null;
		}
		// This tab's own banner closes itself, or stays to confirm the address.
		const own = source === 'notice' && ! remote;
		if (
			! own &&
			( source === 'notice' ||
				status === 'declined' ||
				( status === 'allowed' && collected === true ) )
		) {
			notice?.remove();
		}
		if ( ! remote ) {
			channel?.postMessage( { status, collected, source } );
		}
	} );

	const form = notice?.querySelector( 'form' );
	if ( ! form ) {
		return;
	}
	const find = ( name ) => notice.querySelector( '.revenue-durbin-' + name );
	const [ email, allow, close, toggle, fields, error ] = [
		'field input',
		'allow',
		'close',
		'toggle',
		'fields',
		'error',
	].map( find );

	const save = async ( decision, address ) => {
		const response = await fetch( window.ajaxurl, {
			method: 'POST',
			keepalive: true,
			body: new URLSearchParams( {
				action: 'revenue_durbin_notice',
				nonce: notice.dataset.nonce,
				decision,
				...( notice.dataset.retry && { retry: notice.dataset.retry } ),
				...( address && { email: address } ),
			} ),
		} );
		return response.json();
	};
	const fail = ( message ) => {
		error.textContent = message;
		error.hidden = false;
	};

	toggle.addEventListener( 'click', () => {
		const { textContent, dataset } = toggle;
		fields.hidden = ! fields.hidden;
		toggle.setAttribute( 'aria-expanded', String( ! fields.hidden ) );
		toggle.textContent = dataset.hide;
		dataset.hide = textContent;
	} );

	email.addEventListener( 'input', () => {
		email.removeAttribute( 'aria-invalid' );
		error.hidden = true;
	} );

	form.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		if ( allow.disabled ) {
			return;
		}
		const address = email.value.trim();
		if ( ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( address ) ) {
			email.setAttribute( 'aria-invalid', 'true' );
			fail( error.dataset.invalid );
			email.focus();
			return;
		}
		error.hidden = true;
		allow.disabled = close.disabled = email.readOnly = true;
		allow.textContent = allow.dataset.sending;

		let result;
		try {
			result = await save( 'allow', address );
		} catch {
			// The form stays open so the admin can try again.
		}
		allow.disabled = close.disabled = email.readOnly = false;
		const { status, collected } = result?.data || {};
		// A recorded failure ends the interrupted attempt. The next click is a normal retry.
		if ( result?.success && status === null && collected === false ) {
			delete notice.dataset.retry;
		}
		if ( ! result?.success || status !== 'allowed' ) {
			allow.textContent = allow.dataset.retry;
			fail( result?.data?.[ 0 ]?.message || error.dataset.failed );
			return;
		}
		announce( { status, collected, source: 'notice' } );
		// Another tab may still be sending. Only confirm a report that arrived.
		if ( collected !== true ) {
			notice.remove();
			return;
		}
		const done = find( 'done' );
		done.querySelector( 'strong' ).textContent = address;
		find( 'ask' ).hidden = true;
		fields.hidden = true;
		done.hidden = false;
		notice.classList.add( 'is-done' );
		delete close.dataset.decision;
		close.setAttribute( 'aria-label', close.dataset.done );
		done.querySelector( 'h2' ).focus();

		// Close the confirmation by itself, but not while the admin is using it.
		let timer;
		const hideLater = () => {
			clearTimeout( timer );
			notice.classList.remove( 'is-leaving' );
			timer = setTimeout( () => {
				notice.classList.add( 'is-leaving' );
				timer = setTimeout( () => notice.remove(), 200 );
			}, 6000 );
		};
		notice.addEventListener( 'pointermove', hideLater );
		notice.addEventListener( 'focusin', hideLater );
		hideLater();
	} );

	close.addEventListener( 'click', async () => {
		// Always let the admin close this page's banner. Only broadcast saved choices.
		notice.remove();
		if ( ! close.dataset.decision ) {
			return;
		}
		try {
			const result = await save( 'decline' );
			if ( result.success && result.data?.status === 'declined' ) {
				announce( {
					status: 'declined',
					collected: result.data.collected,
					source: 'notice',
				} );
			}
		} catch {
			// The banner returns on a later page if the choice was not saved.
		}
	} );
} )();

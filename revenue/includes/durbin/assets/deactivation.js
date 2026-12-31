( () => {
	const dialog = document.getElementById( 'revenue-durbin-deactivate' );
	if ( ! dialog || ! dialog.showModal ) {
		return;
	}
	let deactivateUrl;
	const form = dialog.querySelector( 'form' );
	const loading = dialog.querySelector( '.revenue-durbin-loading' );
	const details = form.querySelectorAll( '[data-details]' );
	const updateDetails = () => {
		details.forEach( ( input ) => {
			input.hidden = input.dataset.details !== form.elements.reason.value;
		} );
	};
	// Installed Plugins live search replaces the table, including action URLs.
	document.addEventListener( 'click', ( event ) => {
		if ( event.defaultPrevented || ! dialog.isConnected ) {
			return;
		}
		const link = event.target.closest( '.deactivate a' );
		const row = link?.closest( 'tr[data-plugin]' );
		if ( ! row || row.dataset.plugin !== dialog.dataset.plugin ) {
			return;
		}
		event.preventDefault();
		if ( form.hasAttribute( 'inert' ) ) {
			return;
		}
		deactivateUrl = link.href;
		form.reset();
		updateDetails();
		dialog.showModal();
	} );
	const info = form.querySelector( '.revenue-durbin-info' );
	const tooltip = form.querySelector( '[role="tooltip"]' );
	let pinned = false;
	const show = ( visible ) => {
		tooltip.hidden = ! visible;
		info.setAttribute( 'aria-expanded', String( visible ) );
	};
	const hideTip = () => {
		pinned = false;
		show( false );
	};
	info.addEventListener( 'mouseenter', () => show( true ) );
	info.addEventListener( 'mouseleave', () => show( pinned ) );
	info.addEventListener( 'focus', () => show( true ) );
	info.addEventListener( 'blur', hideTip );
	info.addEventListener( 'click', () => {
		pinned = ! pinned;
		show( pinned );
	} );
	info.addEventListener( 'keydown', ( event ) => {
		// First Escape closes the tooltip, not the dialog.
		if ( event.key === 'Escape' && ! tooltip.hidden ) {
			event.preventDefault();
			hideTip();
		}
	} );
	dialog.addEventListener( 'close', hideTip );
	dialog.addEventListener( 'cancel', ( event ) => {
		if ( form.hasAttribute( 'inert' ) ) {
			event.preventDefault();
		}
	} );
	form.addEventListener( 'change', updateDetails );
	form.querySelector( '[data-close]' ).onclick = () => dialog.close();
	form.querySelector( '[data-cancel]' ).onclick = () => dialog.close();
	// Close on a backdrop click: the press and the release must both land outside the box.
	const outside = ( event ) => {
		const box = dialog.getBoundingClientRect();
		return (
			event.target === dialog &&
			( event.clientX < box.left ||
				event.clientX > box.right ||
				event.clientY < box.top ||
				event.clientY > box.bottom )
		);
	};
	let pressedOutside = false;
	dialog.addEventListener( 'pointerdown', ( event ) => {
		pressedOutside = outside( event );
	} );
	dialog.addEventListener( 'click', ( event ) => {
		if (
			pressedOutside &&
			outside( event ) &&
			! form.hasAttribute( 'inert' )
		) {
			dialog.close();
		}
		pressedOutside = false;
	} );
	const deactivate = () => window.location.assign( deactivateUrl );
	form.querySelector( '[data-skip]' ).onclick = deactivate;
	form.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		if ( form.hasAttribute( 'inert' ) ) {
			return;
		}
		const reason = form.elements.reason.value;
		const input = Array.from( details ).find( ( item ) => ! item.hidden );
		form.setAttribute( 'inert', '' );
		form.setAttribute( 'aria-busy', 'true' );
		form.querySelectorAll( 'button' ).forEach(
			( button ) => ( button.disabled = true )
		);
		loading.hidden = false;
		dialog.setAttribute(
			'aria-labelledby',
			'revenue-durbin-loading-title'
		);
		loading.focus();

		// Allow the server's 10-second send to finish, but never trap the admin.
		let redirected = false;
		const finish = () => {
			if ( redirected ) {
				return;
			}
			redirected = true;
			deactivate();
		};
		const timeout = window.setTimeout( finish, 15000 );
		try {
			await fetch( window.ajaxurl, {
				method: 'POST',
				keepalive: true,
				body: new URLSearchParams( {
					action: 'revenue_durbin_deactivate',
					nonce: dialog.dataset.nonce,
					decision: 'send',
					reason,
					reason_details: input ? input.value : '',
				} ),
			} );
		} catch {
			// Feedback must never prevent deactivation.
		} finally {
			window.clearTimeout( timeout );
			finish();
		}
	} );
} )();

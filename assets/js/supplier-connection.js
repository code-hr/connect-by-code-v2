/**
 * Supplier connection tab: password toggle, cert mode, test overlay.
 */
( function () {
	'use strict';

	const form = document.getElementById( 'cbc-connection-form' );

	if ( ! form ) {
		return;
	}

	const settings      = window.cbcConnection || {};
	const errorNotice   = document.getElementById( 'cbc-connection-error' );
	const successNotice = document.getElementById( 'cbc-connection-success' );
	const busyEl        = document.getElementById( 'cbc-connection-busy' );
	const busyStatus    = document.getElementById( 'cbc-connection-busy-status' );
	const busyFill      = document.getElementById( 'cbc-connection-busy-fill' );
	const busyPct       = document.getElementById( 'cbc-connection-busy-pct' );
	const mainEl        = form.querySelector( '.cdc-connection__main' );

	let testing    = false;
	let busyRaf    = 0;
	let busyTimer  = 0;
	let pollTimer  = 0;
	let displayPct = 0;
	let serverPct  = 0;
	let busyStart  = 0;
	let finishing  = false;

	function showNotice( notice, message ) {
		if ( ! notice ) {
			return;
		}

		const text = notice.querySelector( '[data-cbc-error-text], [data-cbc-success-text]' );

		if ( text ) {
			text.textContent = message;
		}

		notice.style.display = 'flex';
	}

	function hideNotices() {
		[ errorNotice, successNotice ].forEach( function ( notice ) {
			if ( notice ) {
				notice.style.display = 'none';
			}
		} );
	}

	form.addEventListener( 'click', function ( e ) {
		const close = e.target.closest( '.cdc-notice__close' );

		if ( close ) {
			const notice = close.closest( '.cdc-notice' );

			if ( notice ) {
				notice.style.display = 'none';
			}
		}

		const toggle = e.target.closest( '.cdc-form-input-toggle' );

		if ( toggle ) {
			const input = toggle.parentElement.querySelector( 'input' );
			const icon  = toggle.querySelector( '.dashicons' );

			if ( ! input ) {
				return;
			}

			const reveal = input.type === 'password';
			input.type = reveal ? 'text' : 'password';

			if ( icon ) {
				icon.classList.toggle( 'dashicons-visibility', ! reveal );
				icon.classList.toggle( 'dashicons-hidden', reveal );
			}
		}
	} );

	function syncToggleGroups() {
		form.querySelectorAll( '[data-toggle-group]' ).forEach( function ( group ) {
			const chosen = group.querySelector( 'input[type="radio"]:checked' );
			const value  = chosen ? chosen.dataset.toggleValue : '';

			group.querySelectorAll( 'label' ).forEach( function ( label ) {
				label.classList.toggle( 'is-selected', label.contains( chosen ) );
			} );

			form.querySelectorAll( '[data-show-when]' ).forEach( function ( row ) {
				row.hidden = row.dataset.showWhen !== value;
			} );
		} );
	}

	form.addEventListener( 'change', function ( e ) {
		if ( e.target.dataset.toggleValue !== undefined ) {
			syncToggleGroups();
		}
	} );

	syncToggleGroups();

	function validateCredentials() {
		let valid = true;

		form.querySelectorAll( '[data-cbc-required]' ).forEach( function ( input ) {
			const row     = input.closest( '.cdc-form-row' );
			const skipped = row && row.hidden;
			const empty   = ! skipped && input.value.trim() === '';

			if ( row ) {
				row.classList.toggle( 'has-error', empty );
			}

			if ( empty ) {
				valid = false;
			}
		} );

		return valid;
	}

	function phaseLabel( phase ) {
		const labels = settings.phases || {};
		return labels[ phase ] || labels.connecting || 'Spajanje…';
	}

	function setBusyPct( pct ) {
		const shown = Math.max( 0, Math.min( 100, Math.round( pct ) ) );

		if ( busyFill ) {
			busyFill.style.width = shown + '%';
		}

		if ( busyPct ) {
			busyPct.textContent = shown + '%';
		}
	}

	function tickBusy( now ) {
		if ( finishing ) {
			displayPct += ( 100 - displayPct ) * 0.22;

			if ( displayPct > 99.2 ) {
				displayPct = 100;
			}

			setBusyPct( displayPct );

			if ( displayPct >= 100 ) {
				busyRaf = 0;
				return;
			}

			busyRaf = requestAnimationFrame( tickBusy );
			return;
		}

		const elapsed = ( now - busyStart ) / 1000;
		const eased   = 90 * ( 1 - Math.exp( -elapsed / 28 ) );
		const target  = Math.min( 90, Math.max( eased, serverPct ) );

		displayPct += ( target - displayPct ) * 0.12;
		setBusyPct( displayPct );
		busyRaf = requestAnimationFrame( tickBusy );
	}

	function startBusy() {
		displayPct = 1;
		serverPct  = 0;
		finishing  = false;
		busyStart  = performance.now();
		testing    = true;

		if ( busyEl ) {
			busyEl.hidden = false;
		}

		if ( mainEl ) {
			mainEl.classList.add( 'is-busy' );
			mainEl.setAttribute( 'aria-busy', 'true' );
		}

		if ( busyStatus ) {
			busyStatus.textContent = phaseLabel( 'connecting' );
		}

		setBusyPct( 1 );

		form.querySelectorAll( '.cdc-connection__actions button' ).forEach( function ( btn ) {
			btn.disabled = true;
		} );

		if ( busyRaf ) {
			cancelAnimationFrame( busyRaf );
		}

		busyRaf = requestAnimationFrame( tickBusy );
	}

	function stopBusy( success ) {
		testing = false;

		if ( pollTimer ) {
			clearInterval( pollTimer );
			pollTimer = 0;
		}

		const unlock = function () {
			if ( busyRaf ) {
				cancelAnimationFrame( busyRaf );
				busyRaf = 0;
			}

			if ( busyEl ) {
				busyEl.hidden = true;
			}

			if ( mainEl ) {
				mainEl.classList.remove( 'is-busy' );
				mainEl.removeAttribute( 'aria-busy' );
			}

			form.querySelectorAll( '.cdc-connection__actions button' ).forEach( function ( btn ) {
				btn.disabled = false;
			} );
		};

		if ( success ) {
			finishing = true;

			if ( ! busyRaf ) {
				busyRaf = requestAnimationFrame( tickBusy );
			}

			busyTimer = window.setTimeout( unlock, 420 );
		} else {
			finishing = false;
			unlock();
		}
	}

	function progressToken() {
		if ( window.crypto && typeof window.crypto.randomUUID === 'function' ) {
			return window.crypto.randomUUID();
		}

		return 'cbc' + Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 10 );
	}

	function pollProgress( token ) {
		const body = new FormData();
		body.set( 'action', 'cbc_test_progress' );
		body.set( 'nonce', settings.nonce );
		body.set( 'progress', token );

		pollTimer = window.setInterval( function () {
			fetch( settings.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( result ) {
					if ( ! result || ! result.success || ! result.data ) {
						return;
					}

					const data = result.data;

					if ( busyStatus && ( data.message || data.phase ) ) {
						busyStatus.textContent = data.message || phaseLabel( data.phase );
					}

					const bytes = parseInt( data.bytes, 10 ) || 0;
					const total = parseInt( data.total, 10 ) || 0;

					if ( total > 0 && bytes > 0 ) {
						serverPct = Math.min( 90, ( bytes / total ) * 90 );
					} else if ( bytes > 0 ) {
						serverPct = Math.min( 85, 20 + Math.log10( bytes ) * 12 );
					}
				} )
				.catch( function () {} );
		}, 400 );
	}

	function postCatalog( data, attempt ) {
		return fetch( settings.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( result ) {
				if ( result && result.success && result.data && result.data.continue ) {
					if ( attempt >= 120 ) {
						throw new Error( 'limit' );
					}

					return postCatalog( data, attempt + 1 );
				}

				return result;
			} );
	}

	function testConnection() {
		const slug = ( form.querySelector( '[name="cbc_supplier"]' ) || {} ).value || '';
		const id   = ( form.querySelector( '[name="cbc_supplier_id"]' ) || {} ).value || '';

		if ( ! validateCredentials() ) {
			showNotice( errorNotice, settings.missingFields );
			return;
		}

		hideNotices();

		const token = progressToken();
		const data  = new FormData( form );

		data.set( 'action', 'cbc_test_connection' );
		data.set( 'supplier', slug );
		data.set( 'supplier_id', id );
		data.set( 'context', 'connection' );
		data.set( 'nonce', settings.nonce );
		data.set( 'progress', token );

		startBusy();
		pollProgress( token );

		postCatalog( data, 0 )
			.then( function ( result ) {
				if ( result && result.success ) {
					stopBusy( true );
					window.setTimeout( function () {
						showNotice(
							successNotice,
							( result.data && result.data.message ) || 'Veza je uspješno uspostavljena.'
						);
					}, 420 );
				} else {
					stopBusy( false );
					showNotice(
						errorNotice,
						( result && result.data && result.data.message ) || settings.genericError
					);
				}
			} )
			.catch( function () {
				stopBusy( false );
				showNotice( errorNotice, settings.genericError );
			} );
	}

	form.addEventListener( 'click', function ( e ) {
		const testBtn = e.target.closest( '[data-connection="test"]' );

		if ( ! testBtn ) {
			return;
		}

		e.preventDefault();

		if ( ! testing ) {
			testConnection();
		}
	} );

	form.addEventListener( 'submit', function ( e ) {
		if ( testing ) {
			e.preventDefault();
			return;
		}

		if ( ! validateCredentials() ) {
			e.preventDefault();
			showNotice( errorNotice, settings.missingFields );
		}
	} );
} )();

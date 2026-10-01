/**
 * Supplier categories tab: search, check-all, row selection count.
 */
( function () {
	'use strict';

	const tabForm = document.getElementById( 'cbc-categories-form' );
	const form    = tabForm || document.querySelector( '#cbc-wizard-form .cdc-categories' );
	const isTab   = !! tabForm;

	if ( ! form ) {
		return;
	}

	const tbody     = document.getElementById( 'cbc-category-rows' );
	const countEl   = document.getElementById( 'cbc-cat-count' );
	const summaryEl = form.querySelector( '[data-cbc-summary="cats"]' ) || document.querySelector( '[data-cbc-summary="cats"]' );
	const searchEl  = document.getElementById( 'cbc-cat-search' );
	const checkAll  = document.getElementById( 'cbc-cat-check-all' );
	const refresh   = document.getElementById( 'cbc-cat-refresh' );
	const settings  = window.cbcCategories || {};
	const errorNotice = document.getElementById( 'cbc-categories-error' );
	const successNotice = document.getElementById( 'cbc-categories-success' );
	const busyEl    = document.getElementById( 'cbc-categories-busy' );
	const busyStatus = document.getElementById( 'cbc-categories-busy-status' );
	const busyFill  = document.getElementById( 'cbc-categories-busy-fill' );
	const busyPct   = document.getElementById( 'cbc-categories-busy-pct' );
	const mainEl    = form.querySelector( '.cdc-categories__main' );

	let refreshing = false;
	let busyRaf = 0;
	let pollTimer = 0;
	let displayPct = 0;
	let serverPct = 0;
	let busyStart = 0;
	let finishing = false;

	function rows() {
		return tbody ? tbody.querySelectorAll( 'tr[data-cat-id]' ) : [];
	}

	function selectedBoxes() {
		return tbody ? tbody.querySelectorAll( 'input[type="checkbox"][name*="[selected]"]' ) : [];
	}

	function updateCount() {
		const all = rows();
		const on  = tbody ? tbody.querySelectorAll( 'input[type="checkbox"][name*="[selected]"]:checked' ) : [];
		const text = 'Odabrano ' + on.length + ' od ' + all.length + ' kategorija';

		if ( countEl ) {
			countEl.textContent = text;
		}

		if ( summaryEl ) {
			summaryEl.textContent = on.length + ' od ' + all.length;
		}

		if ( checkAll && all.length ) {
			checkAll.checked = on.length === all.length;
			checkAll.indeterminate = on.length > 0 && on.length < all.length;
		}
	}

	function syncFromCheckbox( box ) {
		const row    = box.closest( 'tr' );
		const toggle = row && row.querySelector( '.cdc-toggle input' );

		if ( row ) {
			row.classList.toggle( 'is-selected', box.checked );

			if ( ! box.checked ) {
				clearRowInvalid( row );
			}
		}

		if ( toggle ) {
			toggle.checked = box.checked;
		}
	}

	function syncFromToggle( toggle ) {
		if ( ! toggle.checked ) {
			return;
		}

		const row = toggle.closest( 'tr' );
		const box = row && row.querySelector( 'input[type="checkbox"][name*="[selected]"]' );

		if ( box ) {
			box.checked = true;
		}

		if ( row ) {
			row.classList.add( 'is-selected' );
		}
	}

	function syncTreeSelection() {
		if ( window.cbcCategoryTree && typeof window.cbcCategoryTree.syncSelection === 'function' ) {
			window.cbcCategoryTree.syncSelection();
		}
	}

	function showError( message ) {
		const errorEl   = document.getElementById( 'cbc-categories-error' );
		const successEl = document.getElementById( 'cbc-categories-success' );
		const textEl    = errorEl && errorEl.querySelector( '[data-cbc-error-text]' );

		if ( successEl ) {
			successEl.style.display = 'none';
		}

		if ( textEl ) {
			textEl.textContent = message;
		}

		if ( errorEl ) {
			errorEl.style.display = 'flex';
		}
	}

	function clearRowInvalid( row ) {
		const trigger = row && row.querySelector( '.cdc-dropdown__trigger' );

		if ( trigger ) {
			trigger.classList.remove( 'is-invalid' );
		}
	}

	function validateMapping() {
		let firstInvalid = null;

		rows().forEach( function ( row ) {
			const box    = row.querySelector( 'input[type="checkbox"][name*="[selected]"]' );
			const term   = row.querySelector( 'input[type="hidden"][name*="[term_id]"]' );
			const trigger = row.querySelector( '.cdc-dropdown__trigger' );
			const missing = box && box.checked && ( ! term || term.value === '0' || term.value === '' );

			if ( trigger ) {
				trigger.classList.toggle( 'is-invalid', !! missing );
			}

			if ( missing && ! firstInvalid ) {
				firstInvalid = row;
			}
		} );

		if ( ! firstInvalid ) {
			return true;
		}

		firstInvalid.hidden = false;
		showError( 'Odaberite WooCommerce kategoriju za svaku odabranu kategoriju.' );
		firstInvalid.scrollIntoView( { behavior: 'smooth', block: 'center' } );

		return false;
	}

	if ( tbody ) {
		tbody.addEventListener( 'change', function ( e ) {
			const box = e.target.closest( 'input[type="checkbox"][name*="[selected]"]' );

			if ( box ) {
				syncFromCheckbox( box );
				updateCount();
				syncTreeSelection();
				return;
			}

			const toggle = e.target.closest( '.cdc-toggle input' );

			if ( toggle ) {
				syncFromToggle( toggle );
				updateCount();
				syncTreeSelection();
			}
		} );
	}

	if ( checkAll ) {
		checkAll.addEventListener( 'change', function () {
			selectedBoxes().forEach( function ( box ) {
				box.checked = checkAll.checked;
				syncFromCheckbox( box );
			} );
			updateCount();
			syncTreeSelection();
		} );
	}

	if ( searchEl ) {
		searchEl.addEventListener( 'input', function () {
			if ( window.cbcCategoryTree ) {
				window.cbcCategoryTree.filter( searchEl.value );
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

		const trigger = e.target.closest( '.cdc-dropdown__trigger' );

		if ( trigger ) {
			e.stopPropagation();
			const dropdown = trigger.closest( '.cdc-dropdown' );
			const wasOpen  = dropdown && dropdown.classList.contains( 'is-open' );

			form.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
				window.cbcDropdown.close( d );
			} );

			if ( dropdown && ! wasOpen ) {
				dropdown.classList.add( 'is-open' );
				trigger.setAttribute( 'aria-expanded', 'true' );
				window.cbcDropdown.place( dropdown );
			}

			return;
		}

		const option = e.target.closest( '.cdc-dropdown__option' );

		if ( option ) {
			const dropdown    = option.closest( '.cdc-dropdown' );
			const menu        = option.closest( '.cdc-dropdown__menu' );
			const hiddenInput = dropdown && dropdown.querySelector( 'input[type="hidden"]' );
			const triggerBtn  = dropdown && dropdown.querySelector( '.cdc-dropdown__trigger' );
			const triggerText = dropdown && dropdown.querySelector( '.cdc-dropdown__trigger-text' );

			if ( menu ) {
				menu.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( o ) {
					o.classList.remove( 'is-selected' );
					o.setAttribute( 'aria-selected', 'false' );
				} );
			}

			option.classList.add( 'is-selected' );
			option.setAttribute( 'aria-selected', 'true' );

			if ( hiddenInput ) {
				hiddenInput.value = option.dataset.value || '';
			}

			if ( triggerText ) {
				triggerText.textContent = option.textContent.trim();
			}

			if ( triggerBtn ) {
				triggerBtn.classList.toggle( 'is-empty', ( option.dataset.value || '0' ) === '0' );
				triggerBtn.setAttribute( 'aria-expanded', 'false' );

				if ( ( option.dataset.value || '0' ) !== '0' ) {
					triggerBtn.classList.remove( 'is-invalid' );
				}
			}

			if ( dropdown ) {
				window.cbcDropdown.close( dropdown );
			}

			const row   = option.closest( 'tr[data-cat-id]' );
			const term  = option.dataset.value || '0';
			const isWoo = dropdown && dropdown.closest( '.cdc-data-table__type' );

			if ( row && isWoo && term !== '' && term !== '0' ) {
				const box    = row.querySelector( 'input[type="checkbox"][name*="[selected]"]' );
				const toggle = row.querySelector( '.cdc-toggle input' );

				if ( box ) {
					box.checked = true;
					syncFromCheckbox( box );
				}

				if ( toggle ) {
					toggle.checked = true;
				}

				updateCount();
				syncTreeSelection();
			}
		}
	} );

	document.addEventListener( 'click', function ( e ) {
		if ( e.target.closest( '.cdc-dropdown' ) ) {
			return;
		}

		form.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
			window.cbcDropdown.close( d );
		} );
	} );

	if ( isTab ) {
		form.addEventListener( 'submit', function ( e ) {
			if ( refreshing ) {
				e.preventDefault();
				return;
			}

			if ( ! validateMapping() ) {
				e.preventDefault();
			}
		} );
	}

	function showCatNotice( notice, message ) {
		if ( ! notice ) {
			return;
		}

		const text = notice.querySelector( '[data-cbc-error-text], [data-cbc-success-text]' );

		if ( text ) {
			text.textContent = message;
		}

		notice.style.display = 'flex';
	}

	function hideCatNotices() {
		[ errorNotice, successNotice ].forEach( function ( notice ) {
			if ( notice ) {
				notice.style.display = 'none';
			}
		} );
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
		refreshing = true;

		if ( busyEl ) {
			busyEl.hidden = false;
		}

		if ( mainEl ) {
			mainEl.setAttribute( 'aria-busy', 'true' );
		}

		if ( busyStatus ) {
			busyStatus.textContent = phaseLabel( 'downloading' );
		}

		setBusyPct( 1 );

		if ( refresh ) {
			refresh.disabled = true;
		}

		form.querySelectorAll( '.cdc-categories__actions button, [data-cbc-feed-refresh]' ).forEach( function ( btn ) {
			btn.disabled = true;
		} );

		const feedNotice = document.getElementById( 'cbc-categories-feed-problem' );

		if ( feedNotice ) {
			feedNotice.style.display = 'none';
		}

		if ( busyRaf ) {
			cancelAnimationFrame( busyRaf );
		}

		busyRaf = requestAnimationFrame( tickBusy );
	}

	function stopBusy( success ) {
		refreshing = false;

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
				mainEl.removeAttribute( 'aria-busy' );
			}

			if ( refresh ) {
				refresh.disabled = false;
			}

			form.querySelectorAll( '.cdc-categories__actions button' ).forEach( function ( btn ) {
				btn.disabled = false;
			} );
		};

		if ( success ) {
			finishing = true;

			if ( ! busyRaf ) {
				busyRaf = requestAnimationFrame( tickBusy );
			}

			window.setTimeout( unlock, 420 );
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
		body.set( 'nonce', settings.nonce || '' );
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

	function refreshCategories() {
		if ( refreshing ) {
			return;
		}

		const id = ( form.querySelector( '[name="cbc_supplier_id"]' ) || {} ).value || '';

		if ( ! id || ! settings.ajaxUrl ) {
			showCatNotice( errorNotice, settings.genericError || 'Osvježavanje kategorija nije uspjelo.' );
			return;
		}

		hideCatNotices();

		const token = progressToken();
		const data  = new FormData();

		data.set( 'action', 'cbc_refresh_categories' );
		data.set( 'supplier_id', id );
		data.set( 'nonce', settings.nonce || '' );
		data.set( 'progress', token );

		startBusy();
		pollProgress( token );

		postCatalog( data, 0 )
			.then( function ( result ) {
				if ( result && result.success ) {
					stopBusy( true );
					window.setTimeout( function () {
						window.location.reload();
					}, 420 );
				} else {
					stopBusy( false );
					showCatNotice(
						errorNotice,
						( result && result.data && result.data.message ) || settings.genericError || 'Osvježavanje kategorija nije uspjelo.'
					);
				}
			} )
			.catch( function () {
				stopBusy( false );
				showCatNotice( errorNotice, settings.genericError || 'Osvježavanje kategorija nije uspjelo.' );
			} );
	}

	if ( isTab && refresh ) {
		refresh.addEventListener( 'click', function () {
			refreshCategories();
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

		const proxy = e.target.closest( '[data-cbc-feed-refresh]' );

		if ( proxy && refresh ) {
			e.preventDefault();
			refresh.click();
		}
	} );

	updateCount();
} )();

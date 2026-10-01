/**
 * Supplier fields tab: search, check-all, dropdowns, validation.
 */
( function () {
	'use strict';

	const tabForm = document.getElementById( 'cbc-fields-form' );
	const form    = tabForm || document.querySelector( '#cbc-wizard-form .cdc-fields' );
	const isTab   = !! tabForm;

	if ( ! form ) {
		return;
	}

	const tbody     = document.getElementById( 'cbc-field-rows' );
	const countEl   = document.getElementById( 'cbc-field-count' );
	const searchEl  = document.getElementById( 'cbc-field-search' );
	const checkAll  = document.getElementById( 'cbc-field-check-all' );
	const refresh   = document.getElementById( 'cbc-field-refresh' );
	const loadSample = document.getElementById( 'cbc-field-load-sample' );
	const exampleEl = document.getElementById( 'cbc-field-example' );
	const settings  = window.cbcFields || {};
	const busyEl    = document.getElementById( 'cbc-fields-busy' );
	const busyStatus = document.getElementById( 'cbc-fields-busy-status' );
	const busyFill  = document.getElementById( 'cbc-fields-busy-fill' );
	const busyPct   = document.getElementById( 'cbc-fields-busy-pct' );
	const mainEl    = form.querySelector( '.cdc-fields__main' );

	let loadingSample = false;
	let busyRaf = 0;
	let pollTimer = 0;
	let displayPct = 0;
	let serverPct = 0;
	let busyStart = 0;
	let finishing = false;

	function rows() {
		return tbody ? tbody.querySelectorAll( 'tr[data-field-key]' ) : [];
	}

	function enabledBoxes() {
		return tbody ? tbody.querySelectorAll( 'input[type="checkbox"][name*="[enabled]"]' ) : [];
	}

	function updateCount() {
		const all = rows();
		const on  = tbody ? tbody.querySelectorAll( 'input[type="checkbox"][name*="[enabled]"]:checked' ) : [];
		const text = 'Odabrano ' + on.length + ' od ' + all.length + ' polja';

		if ( countEl ) {
			countEl.textContent = text;
		}

		if ( checkAll && all.length ) {
			checkAll.checked = on.length === all.length;
			checkAll.indeterminate = on.length > 0 && on.length < all.length;
		}
	}

	function syncTypeLock( row, wooGroup ) {
		const typeDrop = row.querySelector( '.cdc-field-table__maptype .cdc-dropdown' );
		const typeBtn  = typeDrop && typeDrop.querySelector( '.cdc-dropdown__trigger' );
		const typeText = typeDrop && typeDrop.querySelector( '.cdc-dropdown__trigger-text' );
		const typeInput = typeDrop && typeDrop.querySelector( 'input[type="hidden"]' );
		const locked   = wooGroup !== 'attribute';

		if ( ! typeDrop ) {
			return;
		}

		typeDrop.classList.toggle( 'is-disabled', locked );

		if ( typeBtn ) {
			typeBtn.disabled = locked;
		}

		if ( ! locked ) {
			return;
		}

		if ( typeInput ) {
			typeInput.value = 'text';
		}

		if ( typeText ) {
			typeText.textContent = 'Tekst polje';
		}

		row.setAttribute( 'data-type', 'text' );

		typeDrop.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( opt ) {
			const isText = ( opt.dataset.value || '' ) === 'text';
			opt.classList.toggle( 'is-selected', isText );
			opt.setAttribute( 'aria-selected', isText ? 'true' : 'false' );
		} );
	}

	function applyFilters() {
		const q = searchEl ? searchEl.value.trim().toLowerCase() : '';

		rows().forEach( function ( row ) {
			const name = ( row.querySelector( '.cdc-field-table__source-name' ) || {} ).textContent || '';
			const hay  = name.toLowerCase();

			row.hidden = q !== '' && hay.indexOf( q ) === -1;
		} );
	}

	function wooOption( row, value ) {
		let found = null;

		row.querySelectorAll( '.cdc-field-table__woo .cdc-dropdown__option' ).forEach( function ( opt ) {
			if ( ( opt.dataset.value || '' ) === value ) {
				found = opt;
			}
		} );

		return found;
	}

	function clearWoo( row ) {
		const dropdown = row.querySelector( '.cdc-field-table__woo .cdc-dropdown' );

		if ( ! dropdown ) {
			return;
		}

		const hidden = dropdown.querySelector( 'input[type="hidden"]' );
		const text   = dropdown.querySelector( '.cdc-dropdown__trigger-text' );
		const btn    = dropdown.querySelector( '.cdc-dropdown__trigger' );

		if ( hidden ) {
			hidden.value = '';
		}

		if ( text ) {
			text.textContent = '— Nije mapirano —';
		}

		if ( btn ) {
			btn.classList.add( 'is-empty' );
		}

		row.setAttribute( 'data-mapped', '0' );

		dropdown.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( opt ) {
			const on = ( opt.dataset.value || '' ) === '';
			opt.classList.toggle( 'is-selected', on );
			opt.setAttribute( 'aria-selected', on ? 'true' : 'false' );
		} );

		syncTypeLock( row, 'product' );
	}

	function lockTakenWooFields() {
		if ( ! tbody ) {
			return;
		}

		const owner = Object.create( null );
		const list  = rows();

		list.forEach( function ( row ) {
			const box   = row.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );
			const input = row.querySelector( '.cdc-field-table__woo input[type="hidden"]' );
			const value = input ? input.value : '';

			if ( ! value || ! box || ! box.checked || owner[ value ] ) {
				return;
			}

			const opt = wooOption( row, value );

			if ( opt && ( opt.getAttribute( 'data-group' ) || '' ) === 'product' ) {
				owner[ value ] = row;
			}
		} );

		list.forEach( function ( row ) {
			const box   = row.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );
			const input = row.querySelector( '.cdc-field-table__woo input[type="hidden"]' );
			const value = input ? input.value : '';

			if ( box && box.checked && value && owner[ value ] && owner[ value ] !== row ) {
				clearWoo( row );
			}
		} );

		list.forEach( function ( row ) {
			row.querySelectorAll( '.cdc-field-table__woo .cdc-dropdown__option[data-group="product"]' ).forEach( function ( opt ) {
				const value = opt.dataset.value || '';
				const taken = value !== '' && owner[ value ] && owner[ value ] !== row;

				opt.classList.toggle( 'is-taken', !! taken );

				if ( taken ) {
					opt.setAttribute( 'aria-disabled', 'true' );
				} else {
					opt.removeAttribute( 'aria-disabled' );
				}
			} );
		} );
	}

	window.cbcLockWooFields = lockTakenWooFields;

	function syncFromCheckbox( box ) {
		const row = box.closest( 'tr' );

		if ( row ) {
			row.classList.toggle( 'is-selected', box.checked );

			if ( ! box.checked ) {
				clearRowInvalid( row );
			}
		}

		lockTakenWooFields();
		updateExample();
	}

	function showError( message ) {
		const errorEl   = document.getElementById( 'cbc-fields-error' );
		const successEl = document.getElementById( 'cbc-fields-success' );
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

	function showNotice( message, kind ) {
		const errorEl   = document.getElementById( 'cbc-fields-error' );
		const successEl = document.getElementById( 'cbc-fields-success' );
		const target    = 'success' === kind ? successEl : errorEl;
		const other     = 'success' === kind ? errorEl : successEl;
		const textSel   = 'success' === kind ? '[data-cbc-success-text]' : '[data-cbc-error-text]';
		const textEl    = target && target.querySelector( textSel );

		if ( other ) {
			other.style.display = 'none';
		}

		if ( textEl ) {
			textEl.textContent = message;
		}

		if ( target ) {
			target.style.display = 'flex';
		}
	}

	function clearRowInvalid( row ) {
		const trigger = row && row.querySelector( '.cdc-field-table__woo .cdc-dropdown__trigger' );

		if ( trigger ) {
			trigger.classList.remove( 'is-invalid' );
		}
	}

	function validateMapping() {
		let firstInvalid = null;
		const mapped = Object.create( null );

		rows().forEach( function ( row ) {
			const box     = row.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );
			const woo     = row.querySelector( 'input[type="hidden"][name*="[woo]"]' );
			const trigger = row.querySelector( '.cdc-field-table__woo .cdc-dropdown__trigger' );
			const missing = box && box.checked && ( ! woo || woo.value === '' );

			if ( trigger ) {
				trigger.classList.toggle( 'is-invalid', !! missing );
			}

			if ( missing && ! firstInvalid ) {
				firstInvalid = row;
			}

			if ( box && box.checked && woo && woo.value ) {
				mapped[ woo.value ] = true;
			}
		} );

		if ( firstInvalid ) {
			firstInvalid.hidden = false;
			showError( 'Odaberite WooCommerce polje za svako odabrano polje.' );
			firstInvalid.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			return false;
		}

		const required = Array.isArray( settings.requiredWoo ) ? settings.requiredWoo : [ 'name', 'regular_price', 'global_unique_id' ];
		const missingRequired = required.filter( function ( slug ) {
			return ! mapped[ slug ];
		} );

		if ( ! missingRequired.length ) {
			return true;
		}

		const labels = settings.requiredWooLabels || {};
		const names = missingRequired.map( function ( slug ) {
			return labels[ slug ] || slug;
		} );
		const tpl = settings.missingRequiredFields || 'Mapirajte obavezna polja: %s.';

		showError( tpl.replace( '%s', names.join( ', ' ) ) );

		if ( tbody ) {
			tbody.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		}

		return false;
	}

	function updateExample() {
		if ( ! exampleEl ) {
			return;
		}

		const items = [];

		rows().forEach( function ( row ) {
			const box   = row.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );
			const woo   = row.querySelector( 'input[type="hidden"][name*="[woo]"]' );
			const name  = ( row.querySelector( '.cdc-field-table__source-name' ) || {} ).textContent || '';
			const sample = ( row.querySelector( '[data-cbc-sample]' ) || {} ).getAttribute
				? row.querySelector( '[data-cbc-sample]' ).getAttribute( 'data-cbc-sample' )
				: '';
			const triggerText = row.querySelector( '.cdc-field-table__woo .cdc-dropdown__trigger-text' );

			if ( ! box || ! box.checked || ! woo || woo.value === '' ) {
				return;
			}

			items.push( {
				label: name.trim(),
				woo: triggerText ? triggerText.textContent.trim() : woo.value,
				sample: sample || '—',
			} );
		} );

		if ( ! items.length ) {
			exampleEl.innerHTML = '<dt class="is-empty"></dt><dd class="is-empty">Nema mapiranih polja.</dd>';
			return;
		}

		exampleEl.innerHTML = items.map( function ( item ) {
			return '<dt>' + escapeHtml( item.label ) + ' → ' + escapeHtml( item.woo ) + '</dt><dd>' + escapeHtml( item.sample ) + '</dd>';
		} ).join( '' );
	}

	function escapeHtml( value ) {
		return String( value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

	if ( tbody ) {
		tbody.addEventListener( 'change', function ( e ) {
			const box = e.target.closest( 'input[type="checkbox"][name*="[enabled]"]' );

			if ( box ) {
				syncFromCheckbox( box );
				updateCount();
			}
		} );
	}

	if ( checkAll ) {
		checkAll.addEventListener( 'change', function () {
			enabledBoxes().forEach( function ( box ) {
				box.checked = checkAll.checked;
				syncFromCheckbox( box );
			} );
			updateCount();
		} );
	}

	if ( searchEl ) {
		searchEl.addEventListener( 'input', applyFilters );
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
		loadingSample = true;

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

		form.querySelectorAll( '.cdc-fields__actions button, #cbc-field-refresh, #cbc-field-load-sample, [data-cbc-feed-refresh]' ).forEach( function ( btn ) {
			btn.disabled = true;
		} );

		const feedNotice = document.getElementById( 'cbc-fields-feed-problem' );

		if ( feedNotice ) {
			feedNotice.style.display = 'none';
		}

		if ( busyRaf ) {
			cancelAnimationFrame( busyRaf );
		}

		busyRaf = requestAnimationFrame( tickBusy );
	}

	function stopBusy( success ) {
		loadingSample = false;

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

			form.querySelectorAll( '.cdc-fields__actions button, #cbc-field-refresh, #cbc-field-load-sample' ).forEach( function ( btn ) {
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

	function loadMsanSample( force, confirmQuota ) {
		if ( loadingSample ) {
			return;
		}

		if ( confirmQuota && ! window.confirm( settings.msanQuota || 'Osvježiti uzorak proizvoda s MSAN-a?' ) ) {
			return;
		}

		const id = ( form.querySelector( '[name="cbc_supplier_id"]' ) || {} ).value || '';

		if ( ! id || ! settings.ajaxUrl ) {
			showError( settings.genericError || 'Učitavanje uzorka nije uspjelo.' );
			return;
		}

		const token = progressToken();
		const data  = new FormData();

		data.set( 'action', 'cbc_refresh_fields' );
		data.set( 'supplier_id', id );
		data.set( 'nonce', settings.nonce || '' );
		data.set( 'progress', token );

		if ( force ) {
			data.set( 'force', '1' );
		}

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
					showError( ( result && result.data && result.data.message ) || settings.genericError || 'Učitavanje uzorka nije uspjelo.' );
				}
			} )
			.catch( function () {
				stopBusy( false );
				showError( settings.genericError || 'Učitavanje uzorka nije uspjelo.' );
			} );
	}

	if ( isTab && refresh ) {
		refresh.addEventListener( 'click', function () {
			const msan  = refresh.getAttribute( 'data-cbc-msan-sample' ) === '1';
			const force = refresh.getAttribute( 'data-cbc-force' ) === '1';

			loadMsanSample( ! msan || force, msan && force );
		} );
	}

	form.addEventListener( 'click', function ( e ) {
		const proxy = e.target.closest( '[data-cbc-feed-refresh]' );

		if ( ! proxy || ! refresh ) {
			return;
		}

		e.preventDefault();
		refresh.click();
	} );

	if ( loadSample ) {
		loadSample.addEventListener( 'click', function () {
			loadMsanSample( false );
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

			if ( dropdown && dropdown.classList.contains( 'is-disabled' ) ) {
				return;
			}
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

		if ( ! option || option.classList.contains( 'is-header' ) || option.classList.contains( 'is-taken' ) ) {
			if ( option && option.classList.contains( 'is-taken' ) ) {
				e.preventDefault();
				e.stopPropagation();
			}

			return;
		}

		const dropdown    = option.closest( '.cdc-dropdown' );
		const menu        = option.closest( '.cdc-dropdown__menu' );
		const hiddenInput = dropdown && dropdown.querySelector( 'input[type="hidden"]' );
		const triggerBtn  = dropdown && dropdown.querySelector( '.cdc-dropdown__trigger' );
		const triggerText = dropdown && dropdown.querySelector( '.cdc-dropdown__trigger-text' );
		const value       = option.dataset.value || '';

		if ( menu ) {
			menu.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( o ) {
				o.classList.remove( 'is-selected' );
				o.setAttribute( 'aria-selected', 'false' );
			} );
		}

		option.classList.add( 'is-selected' );
		option.setAttribute( 'aria-selected', 'true' );

		if ( hiddenInput ) {
			hiddenInput.value = value;
		}

		if ( triggerText ) {
			triggerText.textContent = option.textContent.trim();
		}

		if ( triggerBtn ) {
			triggerBtn.setAttribute( 'aria-expanded', 'false' );
		}

		if ( dropdown ) {
			window.cbcDropdown.close( dropdown );
		}

		const row = option.closest( 'tr[data-field-key]' );

		if ( ! row ) {
			return;
		}

		if ( dropdown && dropdown.closest( '.cdc-field-table__woo' ) ) {
			row.setAttribute( 'data-mapped', value !== '' ? '1' : '0' );

			if ( triggerBtn ) {
				triggerBtn.classList.toggle( 'is-empty', value === '' );

				if ( value !== '' ) {
					triggerBtn.classList.remove( 'is-invalid' );
				}
			}

			if ( value !== '' ) {
				const box = row.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );

				if ( box ) {
					box.checked = true;
					syncFromCheckbox( box );
					updateCount();
				}
			}

			syncTypeLock( row, option.getAttribute( 'data-group' ) || '' );
			lockTakenWooFields();
			updateExample();

			if ( window.cbcStockCard ) {
				window.cbcStockCard.sync( value === 'stock' );
			}
		}

		if ( dropdown && dropdown.closest( '.cdc-field-table__maptype' ) ) {
			row.setAttribute( 'data-type', value || 'text' );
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
			if ( loadingSample ) {
				e.preventDefault();
				return;
			}

			if ( ! validateMapping() ) {
				e.preventDefault();
			}
		} );
	}

	updateCount();
	updateExample();
	lockTakenWooFields();

	if ( window.cbcStockCard ) {
		window.cbcStockCard.bind();
		window.cbcStockCard.sync();
	}
} )();

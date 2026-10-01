( function () {
	'use strict';

	const panels      = document.querySelectorAll( '.cdc-wizard-panel' );
	const stepEls     = document.querySelectorAll( '.cdc-wizard-step' );
	const footerSteps = document.querySelectorAll( '.cdc-wizard-footer__step' );
	let wizardMapped  = false;
	let catalogState = null;
	let draftToken   = '';
	let draftEpoch   = 0;
	let suspendDraft = false;
	let draftTimer   = 0;

	if ( ! panels.length ) return;

	function allowsBrandMargin() {
		const flag = window.cbcWizard && cbcWizard.brandMargin;

		return flag === true || flag === 1 || flag === '1';
	}

	function panelSteps() {
		const steps = [];

		panels.forEach( function ( panel ) {
			const step = parseInt( panel.dataset.step, 10 );

			if ( step > 0 ) {
				steps.push( step );
			}
		} );

		return steps;
	}

	function adjacentStep( delta ) {
		const steps = panelSteps();
		const index = steps.indexOf( currentStep() );

		if ( index < 0 ) {
			return 0;
		}

		return steps[ index + delta ] || 0;
	}

	/**
	 * Prelazi na zadani korak: ažurira panele i stepper.
	 */
	function goToStep( targetStep ) {
		const steps = panelSteps();

		if ( steps.indexOf( targetStep ) < 0 && ! allowsBrandMargin() && 4 === targetStep ) {
			targetStep = currentStep() > 4 ? 3 : 5;
		}

		if ( steps.indexOf( targetStep ) < 0 ) {
			return;
		}

		// Prikaži/sakrij panele
		panels.forEach( function ( panel ) {
			const step = parseInt( panel.dataset.step, 10 );
			panel.classList.toggle( 'is-active', step === targetStep );
		} );

		stepEls.forEach( function ( el ) {
			const stepNum = parseInt( el.getAttribute( 'data-step' ), 10 );

			el.classList.remove( 'is-active', 'is-done' );

			if ( stepNum < targetStep ) {
				el.classList.add( 'is-done' );
			} else if ( stepNum === targetStep ) {
				el.classList.add( 'is-active' );
			}
		} );

		// Ažuriraj footer gumbe
		footerSteps.forEach( function ( el ) {
			const step = parseInt( el.dataset.footerStep, 10 );
			el.classList.toggle( 'is-active', step === targetStep );
		} );

		window.scrollTo( { top: 0, behavior: 'smooth' } );

		if ( 4 === targetStep ) {
			loadBrandTable();
		}

		if ( ! suspendDraft ) {
			scheduleDraftSave( true );
		}
	}

	/**
	 * Vraća trenutno aktivan korak.
	 */
	function currentStep() {
		const active = document.querySelector( '.cdc-wizard-panel.is-active' );
		return active ? parseInt( active.dataset.step, 10 ) : 1;
	}

	let brandRequest = 0;
	let pendingBrands = {};

	const brandSearch  = document.getElementById( 'cbc-brand-search' );
	const brandRefresh = document.getElementById( 'cbc-brand-refresh' );
	const brandBody    = document.getElementById( 'cbc-brand-rows' );

	function brandDefaultText() {
		const marginField  = document.getElementById( 'cbc_margin' );
		const form         = document.getElementById( 'cbc-wizard-form' );
		const pluginMargin = form ? ( form.getAttribute( 'data-plugin-margin' ) || '0' ) : '0';
		const raw          = marginField && marginField.value.trim() !== '' ? marginField.value.trim() : pluginMargin;
		const number       = Number( String( raw ).replace( ',', '.' ) );

		if ( isNaN( number ) ) {
			return '0%';
		}

		return String( number ).replace( '.', ',' ) + '%';
	}

	function updateBrandSummary() {
		const ownEl     = document.querySelector( '[data-cbc-brand-own]' );
		const inheritEl = document.querySelector( '[data-cbc-brand-inherit]' );
		const defaultEl = document.querySelector( '[data-cbc-brand-default]' );
		let ownCount    = 0;
		let all         = 0;

		if ( defaultEl ) {
			defaultEl.textContent = brandDefaultText();
		}

		if ( ! ownEl || ! inheritEl || ! brandBody ) {
			return;
		}

		brandBody.querySelectorAll( 'tr[data-brand]' ).forEach( function ( row ) {
			const input = row.querySelector( 'input[type="number"]' );
			const cell  = row.querySelector( '.cdc-data-table__type' );
			const value = input ? input.value.trim() : '';
			const own   = '' !== value && ! isNaN( Number( value.replace( ',', '.' ) ) );

			all += 1;

			if ( cell ) {
				cell.textContent = own
					? 'Koristi se ' + value.replace( '.', ',' ) + '%'
					: ( row.getAttribute( 'data-inherit' ) || '' );
			}

			row.classList.toggle( 'is-selected', own );

			if ( own ) {
				ownCount += 1;
			}
		} );

		ownEl.textContent     = String( ownCount );
		inheritEl.textContent = String( all - ownCount );
	}

	if ( brandSearch ) {
		brandSearch.addEventListener( 'input', function () {
			const needle = brandSearch.value.trim().toLowerCase();
			const rows   = document.querySelectorAll( '#cbc-brand-rows tr[data-brand]' );

			rows.forEach( function ( row ) {
				const label = ( row.getAttribute( 'data-label' ) || '' ).toLowerCase();
				row.hidden  = needle !== '' && label.indexOf( needle ) === -1;
			} );
		} );
	}

	if ( brandRefresh ) {
		brandRefresh.addEventListener( 'click', function () {
			loadBrandTable();
		} );
	}

	if ( brandBody ) {
		brandBody.addEventListener( 'input', function ( event ) {
			if ( event.target && event.target.matches( 'input[type="number"]' ) ) {
				updateBrandSummary();
			}
		} );

		brandBody.addEventListener( 'click', function ( event ) {
			const button = event.target.closest( '[data-cbc-brand-reset]' );

			if ( ! button ) {
				return;
			}

			const row   = button.closest( 'tr' );
			const input = row ? row.querySelector( 'input[type="number"]' ) : null;

			if ( input ) {
				input.value = '';
				input.focus();
			}

			updateBrandSummary();
		} );
	}

	const marginField = document.getElementById( 'cbc_margin' );

	if ( marginField ) {
		marginField.addEventListener( 'input', updateBrandSummary );
	}

	function loadBrandTable() {
		const body = document.getElementById( 'cbc-brand-rows' );
		const form = document.getElementById( 'cbc-wizard-form' );

		if ( ! body || ! form ) {
			return;
		}

		const kept = {};

		body.querySelectorAll( 'input[name$="[margin]"]' ).forEach( function ( input ) {
			const row = input.closest( 'tr' );
			const key = row ? row.getAttribute( 'data-brand' ) : '';

			if ( key ) {
				kept[ key ] = input.value;
			}
		} );

		const seen = {};

		body.innerHTML = '<tr><td colspan="5">Učitavam brendove…</td></tr>';

		const token = ++brandRequest;
		const data  = new FormData();
		const marginField = document.getElementById( 'cbc_margin' );
		const pluginMargin = form.getAttribute( 'data-plugin-margin' ) || '0';

		data.set( 'action', 'cbc_brand_list' );
		data.set( 'nonce', ( window.cbcWizard || {} ).nonce || '' );
		data.set( 'supplier', selectedSupplier() );
		data.set( 'default_margin', marginField && marginField.value !== '' ? marginField.value : pluginMargin );

		form.querySelectorAll( '#cbc-category-rows tr[data-cat-id]' ).forEach( function ( row ) {
			const selected = row.querySelector( 'input[name$="[selected]"]' );
			const enabled  = row.querySelector( 'input[name$="[enabled]"]' );

			if ( ! ( ( selected && selected.checked ) || ( enabled && enabled.checked ) ) ) {
				return;
			}

			const id = row.getAttribute( 'data-cat-id' ) || '';

			if ( '' === id || seen[ id ] ) {
				return;
			}

			seen[ id ] = true;

			const label  = row.querySelector( 'input[name$="[label]"]' );
			const margin = row.querySelector( 'input[name$="[margin]"]' );

			data.append( 'cat_id[]', id );
			data.append( 'cat_label[]', label ? label.value : '' );
			data.append( 'cat_margin[]', margin ? margin.value : '' );
		} );

		fetch( ( window.cbcWizard || {} ).ajaxUrl, {
			method: 'POST',
			body: data,
			credentials: 'same-origin',
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( payload ) {
				if ( token !== brandRequest ) {
					return;
				}

				const brands = payload && payload.success && payload.data ? payload.data.brands : [];

				if ( ! brands || ! brands.length ) {
					body.innerHTML = '<tr><td colspan="5">Nema brendova u označenim kategorijama. Možete nastaviti.</td></tr>';
					updateBrandSummary();
					return;
				}

				body.innerHTML = brands.map( function ( brand ) {
					const key   = String( brand.key || '' );
					const label = String( brand.label || '' );
					let value = '';

					if ( Object.prototype.hasOwnProperty.call( kept, key ) ) {
						value = kept[ key ];
					} else if ( pendingBrands[ key ] && pendingBrands[ key ].margin_set ) {
						value = String( pendingBrands[ key ].margin );
					}

					const inherit = String( brand.inherit || '' );

					return '<tr data-brand="' + escapeHtml( key ) + '" data-label="' + escapeHtml( label ) + '" data-inherit="' + escapeHtml( inherit ) + '">' +
						'<td>' + escapeHtml( label ) +
						'<input type="hidden" name="cbc_brand[' + escapeHtml( key ) + '][label]" value="' + escapeHtml( label ) + '"></td>' +
						'<td class="cdc-data-table__products">' + escapeHtml( String( brand.count || 0 ) ) + '</td>' +
						'<td class="cdc-data-table__type"></td>' +
						'<td class="cdc-data-table__mapping"><div class="cdc-form-input-group">' +
						'<input type="number" class="cdc-form-input is-small" step="any" name="cbc_brand[' + escapeHtml( key ) + '][margin]" value="' + escapeHtml( value ) + '" placeholder="0">' +
						'<span class="cdc-form-input-suffix">%</span></div></td>' +
						'<td class="cbc-article-actions"><button type="button" class="cbc-article-remove" data-cbc-brand-reset data-tooltip="Obriši upisanu maržu za ovaj brend." aria-label="Obriši upisanu maržu za ovaj brend.">' +
						'<span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button></td></tr>';
				} ).join( '' );

				if ( brandSearch ) {
					brandSearch.dispatchEvent( new Event( 'input' ) );
				}

				updateBrandSummary();
			} )
			.catch( function () {
				if ( token !== brandRequest ) {
					return;
				}

				body.innerHTML = '<tr><td colspan="5">Brendovi se nisu učitali. Možete nastaviti bez marže po brendu.</td></tr>';
				updateBrandSummary();
			} );
	}

	const supplierNotice = document.getElementById( 'cbc-supplier-notice' );

	// Zatvori notice klik
	if ( supplierNotice ) {
		supplierNotice.addEventListener( 'click', function ( e ) {
			if ( e.target.closest( '.cdc-notice__close' ) ) {
				supplierNotice.style.display = 'none';
			}
		} );
	}

	// ---------------------------------------------------------------------------
	// Custom Dropdown
	// ---------------------------------------------------------------------------

	document.querySelectorAll( '.cdc-dropdown' ).forEach( function ( dropdown ) {
		const trigger     = dropdown.querySelector( '.cdc-dropdown__trigger' );
		const menu        = dropdown.querySelector( '.cdc-dropdown__menu' );
		const hiddenInput = dropdown.querySelector( 'input[type="hidden"]' );
		const triggerText = dropdown.querySelector( '.cdc-dropdown__trigger-text' );

		if ( ! trigger || ! menu ) return;

		// Otvori/zatvori dropdown — samo jedan može biti otvoren istovremeno
		trigger.addEventListener( 'click', function ( e ) {
			e.stopPropagation();
			const wasOpen = dropdown.classList.contains( 'is-open' );

			document.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
				window.cbcDropdown.close( d );
			} );

			if ( ! wasOpen ) {
				dropdown.classList.add( 'is-open' );
				trigger.setAttribute( 'aria-expanded', 'true' );
				window.cbcDropdown.place( dropdown );
			}
		} );

		// Odabir opcije
		menu.addEventListener( 'click', function ( e ) {
			const option = e.target.closest( '.cdc-dropdown__option' );
			if ( ! option ) return;

			menu.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( o ) {
				o.classList.remove( 'is-selected' );
				o.setAttribute( 'aria-selected', 'false' );
			} );

			option.classList.add( 'is-selected' );
			option.setAttribute( 'aria-selected', 'true' );

			if ( hiddenInput )  hiddenInput.value       = option.dataset.value;
			if ( triggerText )  triggerText.textContent = option.textContent.trim();

			window.cbcDropdown.close( dropdown );
			updateSummary();
		} );
	} );

	// Zatvori sve otvorene dropdown-e klikom van
	document.addEventListener( 'click', function ( e ) {
		if ( ! e.target.closest( '.cdc-dropdown' ) ) {
			document.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
				window.cbcDropdown.close( d );
			} );
		}
	} );

	// ---------------------------------------------------------------------------
	// Wizard navigacija (klikovi)
	// ---------------------------------------------------------------------------

	// Delegirani klik na cijeli document
	document.addEventListener( 'click', function ( e ) {
		if ( e.target.closest( '[data-wizard="next"]' ) ) {
			if ( currentStep() === 1 ) {
				const selected = document.querySelector( 'input[type="radio"][name="cbc_supplier"]:checked' );
				if ( ! selected ) {
					if ( supplierNotice ) {
						supplierNotice.style.display = 'flex';
						supplierNotice.scrollIntoView( { behavior: 'smooth', block: 'center' } );
					}
					return;
				}
				if ( supplierNotice ) supplierNotice.style.display = 'none';

				const slug      = selected.value;
				const savedStep = settings.draftSteps && settings.draftSteps[ slug ];

				if ( savedStep ) {
					if ( catalogState && catalogState.supplier === slug ) {
						goToStep( savedStep );
					} else {
						loadDraft( slug );
					}
					return;
				}
			}

			if ( currentStep() === 2 && ! wizardMapped ) {
				return;
			}

			if ( currentStep() === 3 && ! validateCategoryMapping() ) {
				return;
			}

			const next = adjacentStep( 1 );
			if ( next ) goToStep( next );
		}

		if ( e.target.closest( '[data-wizard="prev"]' ) ) {
			const prev = adjacentStep( -1 );
			if ( prev ) goToStep( prev );
		}

		const stepEl = e.target.closest( '.cdc-wizard-step' );
		if ( stepEl && stepEl.classList.contains( 'is-done' ) ) {
			const step = parseInt( stepEl.getAttribute( 'data-step' ), 10 );
			if ( step ) goToStep( step );
		}
	} );

	// ---------------------------------------------------------------------------
	// Korak 2 — kredencijali, test veze, overlay i mapiranje
	// ---------------------------------------------------------------------------

	const form     = document.getElementById( 'cbc-wizard-form' );
	const settings = window.cbcWizard || {};

	if ( ! form ) return;

	const errorNotice   = document.getElementById( 'cbc-connection-error' );
	const successNotice = document.getElementById( 'cbc-connection-success' );
	const busyEl        = document.getElementById( 'cbc-wizard-busy' );
	const busyStatus    = document.getElementById( 'cbc-wizard-busy-status' );
	const busyFill      = document.getElementById( 'cbc-wizard-busy-fill' );
	const busyPct       = document.getElementById( 'cbc-wizard-busy-pct' );
	const step2Main     = document.querySelector( '.cdc-wizard-panel.step-2 .cdc-wizard-main' );

	let testing      = false;
	let busyRaf      = 0;
	let busyTimer    = 0;
	let pollTimer    = 0;
	let displayPct   = 0;
	let serverPct    = 0;
	let busyStart    = 0;
	let finishing    = false;

	function showNotice( notice, message ) {
		if ( ! notice ) return;
		const text = notice.querySelector( '[data-cbc-error-text], [data-cbc-success-text]' );
		if ( text ) text.textContent = message;
		notice.style.display = 'flex';
	}

	function hideNotices() {
		[ errorNotice, successNotice ].forEach( function ( notice ) {
			if ( notice ) notice.style.display = 'none';
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		const close = e.target.closest( '.cdc-notice__close' );
		if ( close ) close.closest( '.cdc-notice' ).style.display = 'none';
	} );

	function selectedSupplier() {
		const checked = form.querySelector( 'input[name="cbc_supplier"]:checked' );
		return checked ? checked.value : '';
	}

	function activeBlock() {
		const slug = selectedSupplier();
		return slug ? form.querySelector( '[data-supplier-fields="' + slug + '"]' ) : null;
	}

	function syncSupplierFields() {
		const slug = selectedSupplier();

		form.querySelectorAll( '[data-supplier-fields]' ).forEach( function ( block ) {
			block.hidden = block.dataset.supplierFields !== slug;
		} );

		form.querySelectorAll( '[data-supplier-logo]' ).forEach( function ( logo ) {
			logo.hidden = logo.dataset.supplierLogo !== slug;
		} );

		syncToggleGroups();
	}

	function syncToggleGroups() {
		form.querySelectorAll( '[data-toggle-group]' ).forEach( function ( group ) {
			const chosen = group.querySelector( 'input[type="radio"]:checked' );
			const value  = chosen ? chosen.dataset.toggleValue : '';
			const block  = group.closest( '[data-supplier-fields]' );

			group.querySelectorAll( 'label' ).forEach( function ( label ) {
				label.classList.toggle( 'is-selected', label.contains( chosen ) );
			} );

			if ( ! block ) return;

			block.querySelectorAll( '[data-show-when]' ).forEach( function ( row ) {
				row.hidden = row.dataset.showWhen !== value;
			} );
		} );
	}

	form.addEventListener( 'input', function ( e ) {
		if ( e.target.id === 'cbc_margin' || e.target.id === 'cbc_vat_rate' || e.target.id === 'cbc_sku_prefix' ) {
			updateSummary();
		}
	} );

	form.addEventListener( 'change', function ( e ) {
		if ( e.target.name === 'cbc_supplier' ) {
			syncSupplierFields();
			hideNotices();
		}

		if ( e.target.dataset.toggleValue !== undefined ) {
			syncToggleGroups();
		}

		if ( e.target.id === 'cbc_margin' || e.target.id === 'cbc_vat_rate' || e.target.id === 'cbc_sku_prefix' ) {
			updateSummary();
		}

		const attrRow = e.target.closest( '#cbc-field-rows tr[data-field-key]' );

		if ( attrRow && e.target.closest( '.cdc-field-table__woo, .cdc-field-table__maptype' ) ) {
			lockWizardTypeSelect( attrRow );

			if ( e.target.closest( '.cdc-field-table__woo' ) && e.target.value ) {
				const box = attrRow.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );

				if ( box ) {
					box.checked = true;
				}

				attrRow.classList.add( 'is-selected' );
			}

			if ( window.cbcStockCard ) {
				window.cbcStockCard.sync();
			}
		}
	} );

	form.addEventListener( 'click', function ( e ) {
		const toggle = e.target.closest( '.cdc-form-input-toggle' );
		if ( ! toggle ) return;

		const input = toggle.parentElement.querySelector( 'input' );
		const icon  = toggle.querySelector( '.dashicons' );
		if ( ! input ) return;

		const reveal = input.type === 'password';
		input.type = reveal ? 'text' : 'password';

		if ( icon ) {
			icon.classList.toggle( 'dashicons-visibility', ! reveal );
			icon.classList.toggle( 'dashicons-hidden', reveal );
		}
	} );

	function validateCredentials() {
		const block = activeBlock();
		if ( ! block ) return false;

		let valid = true;

		block.querySelectorAll( '[data-cbc-required]' ).forEach( function ( input ) {
			const row = input.closest( '.cdc-form-row' );
			const skipped = row && row.hidden;
			const empty = ! skipped && input.value.trim() === '';

			if ( row ) row.classList.toggle( 'has-error', empty );
			if ( empty ) valid = false;
		} );

		return valid;
	}

	function phaseLabel( phase ) {
		const labels = settings.phases || {};
		return labels[ phase ] || labels.connecting || 'Spajanje…';
	}

	function setBusyPct( pct ) {
		const shown = Math.max( 0, Math.min( 100, Math.round( pct ) ) );
		if ( busyFill ) busyFill.style.width = shown + '%';
		if ( busyPct ) busyPct.textContent = shown + '%';
	}

	function tickBusy( now ) {
		if ( finishing ) {
			displayPct += ( 100 - displayPct ) * 0.22;
			if ( displayPct > 99.2 ) displayPct = 100;
			setBusyPct( displayPct );
			if ( displayPct >= 100 ) {
				busyRaf = 0;
				return;
			}
			busyRaf = requestAnimationFrame( tickBusy );
			return;
		}

		const elapsed = ( now - busyStart ) / 1000;
		const eased = 90 * ( 1 - Math.exp( -elapsed / 28 ) );
		const target = Math.min( 90, Math.max( eased, serverPct ) );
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

		if ( busyEl ) busyEl.hidden = false;
		if ( step2Main ) {
			step2Main.classList.add( 'is-busy' );
			step2Main.setAttribute( 'aria-busy', 'true' );
		}
		if ( busyStatus ) busyStatus.textContent = phaseLabel( 'connecting' );
		setBusyPct( 1 );

		form.querySelectorAll( '.cdc-wizard-panel.step-2 .cdc-wizard-footer button' ).forEach( function ( btn ) {
			btn.disabled = true;
		} );

		if ( busyRaf ) cancelAnimationFrame( busyRaf );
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
			if ( busyEl ) busyEl.hidden = true;
			if ( step2Main ) {
				step2Main.classList.remove( 'is-busy' );
				step2Main.removeAttribute( 'aria-busy' );
			}
			form.querySelectorAll( '.cdc-wizard-panel.step-2 .cdc-wizard-footer button' ).forEach( function ( btn ) {
				btn.disabled = false;
			} );
		};

		if ( success ) {
			finishing = true;
			if ( ! busyRaf ) busyRaf = requestAnimationFrame( tickBusy );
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
				.then( function ( response ) { return response.json(); } )
				.then( function ( result ) {
					if ( ! result || ! result.success || ! result.data ) return;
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

	function escapeHtml( value ) {
		return String( value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

	function chevronSvg() {
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';
	}

	function categoryDropdown( id, selected ) {
		const cats = ( catalogState && catalogState.wc_categories ) || [];
		const selectedId = String( selected || '0' );
		const parents = {};
		let label = '— Odaberite kategoriju —';
		let opts = '<li class="cdc-dropdown__option' + ( selectedId === '0' ? ' is-selected' : '' ) + '" role="option" data-value="0" aria-selected="' + ( selectedId === '0' ? 'true' : 'false' ) + '">— Odaberite kategoriju —</li>';

		cats.forEach( function ( cat ) {
			const parent = String( cat.parent || '' );
			if ( parent && parent !== '0' ) {
				parents[ parent ] = true;
			}
		} );

		cats.forEach( function ( cat ) {
			const cid = String( cat.id );
			const name = cat.name || '';
			const on = cid === selectedId;
			const cls = 'cdc-dropdown__option' + ( on ? ' is-selected' : '' ) + ( cat.depth > 0 ? ' is-child' : '' ) + ( parents[ cid ] ? ' is-parent' : '' );

			if ( on ) {
				label = name;
			}

			opts += '<li class="' + cls + '" role="option" data-value="' + escapeHtml( cid ) + '" aria-selected="' + ( on ? 'true' : 'false' ) + '">' + escapeHtml( name ) + '</li>';
		} );

		return (
			'<div class="cdc-dropdown">' +
				'<input type="hidden" name="cbc_cat[' + escapeHtml( id ) + '][term_id]" value="' + escapeHtml( selectedId ) + '">' +
				'<button type="button" class="cdc-dropdown__trigger' + ( selectedId === '0' ? ' is-empty' : '' ) + '" aria-haspopup="listbox" aria-expanded="false">' +
					'<span class="cdc-dropdown__trigger-text">' + escapeHtml( label ) + '</span>' +
					chevronSvg() +
				'</button>' +
				'<ul class="cdc-dropdown__menu" role="listbox">' + opts + '</ul>' +
			'</div>'
		);
	}

	function isProductWooSlug( slug ) {
		const attrs = ( catalogState && catalogState.wc_fields ) || [];

		if ( ! slug ) {
			return true;
		}

		return attrs.some( function ( attr ) {
			return attr.slug === slug && attr.group === 'product';
		} );
	}

	function lockWizardTypeSelect( row ) {
		const wooInput = row && row.querySelector( '.cdc-field-table__woo input[type="hidden"]' );
		const typeDrop = row && row.querySelector( '.cdc-field-table__maptype .cdc-dropdown' );
		const typeBtn  = typeDrop && typeDrop.querySelector( '.cdc-dropdown__trigger' );
		const typeText = typeDrop && typeDrop.querySelector( '.cdc-dropdown__trigger-text' );
		const typeInput = typeDrop && typeDrop.querySelector( 'input[type="hidden"]' );
		const slug = wooInput ? wooInput.value : '';
		const locked = isProductWooSlug( slug );

		if ( ! typeDrop ) {
			return;
		}

		typeDrop.classList.toggle( 'is-disabled', locked );

		if ( typeBtn ) {
			typeBtn.disabled = locked;
		}

		if ( locked && typeInput ) {
			typeInput.value = 'text';
		}

		if ( locked && typeText ) {
			typeText.textContent = 'Tekst polje';
		}
	}

	function fieldGroup( key ) {
		const k = String( key || '' ).toLowerCase();

		if ( /price|stock|ean|gtin|barcode|cost|avail|qty|quantity|margin/.test( k ) ) {
			return 'pricing';
		}

		if ( /sku|itemkey|^key$|productcode|productname|(^|_)(id|name|title)(_|$)/.test( k ) ) {
			return 'product';
		}

		return 'other';
	}

	function fieldWooDropdown( key, selected ) {
		const attrs = ( catalogState && catalogState.wc_fields ) || [];
		const groups = { product: [], attribute: [], other: [] };
		let label = '— Nije mapirano —';

		attrs.forEach( function ( attr ) {
			const group = attr.group === 'product' || attr.group === 'attribute' ? attr.group : 'other';
			groups[ group ].push( attr );

			if ( attr.slug === selected ) {
				label = ( attr.name || attr.slug ) + ( attr.required ? ' *' : '' );
			}
		} );

		let opts = '<li class="cdc-dropdown__option' + ( selected ? '' : ' is-selected' ) + '" role="option" data-value="" data-group="product" aria-selected="' + ( selected ? 'false' : 'true' ) + '">— Nije mapirano —</li>';

		[
			{ key: 'product', label: 'Polja proizvoda' },
			{ key: 'attribute', label: 'Atributi' },
			{ key: 'other', label: 'Ostala polja' },
		].forEach( function ( block ) {
			if ( ! groups[ block.key ].length ) {
				return;
			}

			opts += '<li class="cdc-dropdown__option is-header" role="presentation">' + escapeHtml( block.label ) + '</li>';
			groups[ block.key ].forEach( function ( attr ) {
				const on = attr.slug === selected;
				const star = attr.required ? ' *' : '';
				opts += '<li class="cdc-dropdown__option' + ( on ? ' is-selected' : '' ) + '" role="option" data-value="' + escapeHtml( attr.slug ) + '" data-group="' + escapeHtml( block.key ) + '" aria-selected="' + ( on ? 'true' : 'false' ) + '">' + escapeHtml( attr.name ) + star + '</li>';
			} );
		} );

		return (
			'<div class="cdc-dropdown">' +
				'<input type="hidden" name="cbc_field[' + escapeHtml( key ) + '][woo]" value="' + escapeHtml( selected || '' ) + '">' +
				'<button type="button" class="cdc-dropdown__trigger' + ( selected ? '' : ' is-empty' ) + '" aria-haspopup="listbox" aria-expanded="false">' +
					'<span class="cdc-dropdown__trigger-text">' + escapeHtml( label ) + '</span>' +
					chevronSvg() +
				'</button>' +
				'<ul class="cdc-dropdown__menu" role="listbox">' + opts + '</ul>' +
			'</div>'
		);
	}

	function fieldTypeDropdown( key, selected ) {
		const type = selected === 'variation' ? 'variation' : 'text';
		const label = type === 'variation' ? 'Polje za varijacije' : 'Tekst polje';

		return (
			'<div class="cdc-dropdown">' +
				'<input type="hidden" name="cbc_field[' + escapeHtml( key ) + '][type]" value="' + type + '">' +
				'<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">' +
					'<span class="cdc-dropdown__trigger-text">' + label + '</span>' +
					chevronSvg() +
				'</button>' +
				'<ul class="cdc-dropdown__menu" role="listbox">' +
					'<li class="cdc-dropdown__option' + ( type === 'text' ? ' is-selected' : '' ) + '" role="option" data-value="text" aria-selected="' + ( type === 'text' ? 'true' : 'false' ) + '">Tekst polje</li>' +
					'<li class="cdc-dropdown__option' + ( type === 'variation' ? ' is-selected' : '' ) + '" role="option" data-value="variation" aria-selected="' + ( type === 'variation' ? 'true' : 'false' ) + '">Polje za varijacije</li>' +
				'</ul>' +
			'</div>'
		);
	}

	function treeOrder( items ) {
		const byId     = Object.create( null );
		const children = Object.create( null );

		items.forEach( function ( item ) {
			const id = String( item.id || item.code || item.label || '' );

			if ( id ) {
				byId[ id ] = item;
			}
		} );

		Object.keys( byId ).forEach( function ( id ) {
			const parent = String( byId[ id ].parent || '' );
			const key    = parent && byId[ parent ] ? parent : '';

			if ( ! children[ key ] ) {
				children[ key ] = [];
			}

			children[ key ].push( id );
		} );

		const out = [];

		function walk( parentId, depth ) {
			const ids = ( children[ parentId ] || [] ).slice().sort( function ( a, b ) {
				return String( byId[ a ].label || '' ).localeCompare( String( byId[ b ].label || '' ), undefined, { sensitivity: 'base' } );
			} );

			ids.forEach( function ( id ) {
				const item = Object.assign( {}, byId[ id ], { depth: depth } );
				out.push( item );
				walk( id, depth + 1 );
			} );
		}

		walk( '', 0 );

		return out.length ? out : items;
	}

	function renderCategories() {
		const tbody = document.getElementById( 'cbc-category-rows' );
		if ( ! tbody || ! catalogState ) return;

		const items = treeOrder( ( catalogState.catalog && catalogState.catalog.categories ) || [] );
		const label = catalogState.label || 'dobavljača';
		const intro = document.querySelector( '[data-cbc-cat-intro]' );
		const col   = document.querySelector( '[data-cbc-cat-col]' );

		if ( intro ) {
			intro.textContent = 'Odaberite kategorije iz ' + label + ' kataloga koje želite uvesti u svoj webshop.';
		}
		if ( col ) col.textContent = 'Kategorija (' + label + ')';

		if ( ! items.length ) {
			tbody.innerHTML = '<tr><td colspan="6">Katalog nema kategorija za mapiranje.</td></tr>';
			updateCatCount();
			return;
		}

		const kids = {};
		items.forEach( function ( item ) {
			const parent = String( item.parent || '' );
			if ( parent ) {
				kids[ parent ] = true;
			}
		} );

		const chevron = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';

		tbody.innerHTML = items.map( function ( item ) {
			const id      = String( item.id || item.code || item.label );
			const name    = item.label || item.code || id;
			const count   = typeof item.count === 'number' ? item.count : '—';
			const parent  = String( item.parent || '' );
			const depth   = Number.isFinite( Number( item.depth ) ) ? Number( item.depth ) : ( parent ? 1 : 0 );
			const branch  = !! kids[ id ];
			const rowCls  = branch ? 'is-tree-branch' : 'is-tree-leaf';
			const toggle  = branch
				? '<button type="button" class="cdc-tree-toggle" aria-expanded="false" aria-label="Otvori podkategorije">' + chevron + '</button>'
				: '<span class="cdc-tree-toggle is-leaf" aria-hidden="true"></span>';
			return (
				'<tr data-cat-id="' + escapeHtml( id ) + '" data-depth="' + depth + '" data-parent="' + escapeHtml( parent ) + '"' +
					( branch ? ' data-has-children="1"' : '' ) +
					( depth > 0 ? ' hidden' : '' ) +
					' class="' + rowCls + '">' +
					'<td class="cdc-data-table__checkbox"><input type="checkbox" name="cbc_cat[' + escapeHtml( id ) + '][selected]" value="1"></td>' +
					'<td class="cdc-data-table__name"><div class="cdc-tree-cell" style="--cdc-depth: ' + depth + '">' +
						toggle + '<span class="cdc-tree-label">' + escapeHtml( name ) + '</span></div>' +
						'<input type="hidden" name="cbc_cat[' + escapeHtml( id ) + '][label]" value="' + escapeHtml( name ) + '"></td>' +
					'<td class="cdc-data-table__products">' + escapeHtml( count ) + '</td>' +
					'<td class="cdc-data-table__type">' + categoryDropdown( id, 0 ) + '</td>' +
					'<td class="cdc-data-table__mapping"><div class="cdc-form-input-group"><input type="number" class="cdc-form-input is-small" name="cbc_cat[' + escapeHtml( id ) + '][margin]" value="" placeholder="0"><span class="cdc-form-input-suffix">%</span></div></td>' +
					'<td class="cdc-data-table__status"><label class="cdc-toggle"><input type="checkbox" name="cbc_cat[' + escapeHtml( id ) + '][enabled]" value="1"><span></span> Uvoziti</label></td>' +
				'</tr>'
			);
		} ).join( '' );

		if ( window.cbcCategoryTree ) {
			window.cbcCategoryTree.bind( tbody );
		}

		updateCatCount();
	}

	function renderAttributes() {
		const tbody = document.getElementById( 'cbc-field-rows' );
		if ( ! tbody || ! catalogState ) return;

		const fields = ( catalogState.catalog && catalogState.catalog.sample_fields ) || [];
		const label  = catalogState.label || 'dobavljača';
		const intro  = document.querySelector( '[data-cbc-field-intro]' );

		if ( intro ) {
			intro.textContent = 'Povežite polja iz ' + label + ' kataloga s poljima u vašem WooCommerce webshopu. Obavezno mapirajte Naziv, Cijenu, EAN / GTIN i Zalihu (označeno *). Šifra (SKU) se postavlja automatski.';
		}

		if ( ! fields.length ) {
			tbody.innerHTML = '<tr><td colspan="5">Nema uzorka polja za mapiranje.</td></tr>';
			return;
		}

		tbody.innerHTML = fields.map( function ( field ) {
			const key    = field.key || '';
			const name   = field.label || key;
			const sample = field.sample || '—';
			const group  = fieldGroup( key );
			return (
				'<tr data-field-key="' + escapeHtml( key ) + '" data-group="' + escapeHtml( group ) + '" data-type="text" data-mapped="0">' +
					'<td class="cdc-data-table__checkbox"><input type="checkbox" name="cbc_field[' + escapeHtml( key ) + '][enabled]" value="1"></td>' +
					'<td class="cdc-field-table__source"><span class="cdc-field-table__source-name">' + escapeHtml( key ) + '</span>' +
						'<input type="hidden" name="cbc_field[' + escapeHtml( key ) + '][label]" value="' + escapeHtml( name ) + '"></td>' +
					'<td class="cdc-field-table__values" data-cbc-sample="' + escapeHtml( sample ) + '">' + escapeHtml( sample ) + '</td>' +
					'<td class="cdc-field-table__woo">' + fieldWooDropdown( key, '' ) + '</td>' +
					'<td class="cdc-field-table__maptype">' + fieldTypeDropdown( key, 'text' ) + '</td>' +
				'</tr>'
			);
		} ).join( '' );

		const fieldCount = document.getElementById( 'cbc-field-count' );
		if ( fieldCount ) {
			fieldCount.textContent = 'Odabrano 0 od ' + fields.length + ' polja';
		}

		tbody.querySelectorAll( 'tr[data-field-key]' ).forEach( function ( row ) {
			lockWizardTypeSelect( row );
		} );

		if ( window.cbcStockCard ) {
			window.cbcStockCard.setMeta( {
				uniques: ( catalogState && catalogState.catalog && catalogState.catalog.field_uniques ) || {},
				kinds: ( catalogState && catalogState.catalog && catalogState.catalog.field_kinds ) || {},
				slug: ( catalogState && catalogState.supplier ) || '',
			} );
			window.cbcStockCard.bind();
			window.cbcStockCard.sync();
		}

		const exampleBox = tbody.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );

		if ( exampleBox ) {
			exampleBox.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}

		applyAsbisFieldSuggestions( catalogState && catalogState.has_choices ? catalogState.choices : null );
		applySpecSuggestion( catalogState && catalogState.has_choices ? catalogState.choices : null );

		if ( window.cbcLockWooFields ) {
			window.cbcLockWooFields();
		}
	}

	function asbisFieldOverrides( choices ) {
		const fields = ( choices && choices.fields ) || [];
		const byKey  = {};

		fields.forEach( function ( row ) {
			if ( row && row.key ) {
				byKey[ String( row.key ) ] = row;
			}
		} );

		const has  = fields.length > 0;
		const desc = byKey.DESCRIPTION || null;
		const name = byKey.NAME || null;
		const info = byKey.MarketingInfo || null;

		function wooOf( row ) {
			if ( ! row || ! row.enabled || ! row.woo ) {
				return '';
			}

			return String( row.woo );
		}

		const out     = {};
		const nameWoo = wooOf( name );
		const descWoo = wooOf( desc );

		if ( ! nameWoo && ( ! has || ! name || 'name' === descWoo ) ) {
			out.NAME = { enabled: true, woo: 'name' };
		}

		if ( ! has || 'name' === descWoo ) {
			out.DESCRIPTION = { enabled: true, woo: 'short_description' };
		}

		if ( ! wooOf( info ) && ( ! has || ! info ) ) {
			out.MarketingInfo = { enabled: true, woo: 'description' };
		}

		return out;
	}

	function applyAsbisFieldSuggestions( choices ) {
		if ( ! catalogState || catalogState.supplier !== 'asbis' ) {
			return;
		}

		const fieldBody = document.getElementById( 'cbc-field-rows' );

		if ( ! fieldBody ) {
			return;
		}

		const overrides = asbisFieldOverrides( choices );

		Object.keys( overrides ).forEach( function ( key ) {
			let tr = null;

			fieldBody.querySelectorAll( 'tr[data-field-key]' ).forEach( function ( candidate ) {
				if ( candidate.dataset.fieldKey === key ) {
					tr = candidate;
				}
			} );

			if ( ! tr ) {
				return;
			}

			const spec = overrides[ key ];
			const box  = tr.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );

			if ( box ) {
				box.checked = !! spec.enabled;
			}

			tr.classList.toggle( 'is-selected', !! spec.enabled );
			setDropdownValue( tr.querySelector( '.cdc-field-table__woo .cdc-dropdown' ), spec.woo || '' );
			tr.setAttribute( 'data-mapped', spec.woo ? '1' : '0' );
			lockWizardTypeSelect( tr );
		} );

		const all   = fieldBody.querySelectorAll( 'tr[data-field-key]' ).length;
		const on    = fieldBody.querySelectorAll( 'input[type="checkbox"][name*="[enabled]"]:checked' ).length;
		const count = document.getElementById( 'cbc-field-count' );

		if ( count ) {
			count.textContent = 'Odabrano ' + on + ' od ' + all + ' polja';
		}

		if ( window.cbcStockCard ) {
			window.cbcStockCard.sync();
		}
	}

	function applySpecSuggestion() {
		const fieldBody = document.getElementById( 'cbc-field-rows' );
		const hint      = document.getElementById( 'cbc-spec-hint' );

		if ( ! hint ) {
			return;
		}

		hint.hidden = ! fieldBody || ! fieldBody.querySelector( 'tr[data-field-key="Specifikacije"]' );
	}

	function updateCatCount() {
		const rows = document.querySelectorAll( '#cbc-category-rows tr[data-cat-id]' );
		const on   = document.querySelectorAll( '#cbc-category-rows input[name*="[selected]"]:checked' );
		const el   = document.getElementById( 'cbc-cat-count' );
		if ( el ) el.textContent = 'Odabrano ' + on.length + ' od ' + rows.length + ' kategorija';
		const summary = document.querySelector( '[data-cbc-summary="cats"]' );
		if ( summary ) summary.textContent = on.length + ' od ' + rows.length;
	}

	function validateCategoryMapping() {
		let firstInvalid = null;

		document.querySelectorAll( '#cbc-category-rows tr[data-cat-id]' ).forEach( function ( row ) {
			const box    = row.querySelector( 'input[type="checkbox"][name*="[selected]"]' );
			const hidden = row.querySelector( '.cdc-dropdown input[name*="[term_id]"]' );
			const trigger = row.querySelector( '.cdc-dropdown__trigger' );
			const val = hidden ? hidden.value : '0';
			const missing = box && box.checked && ( val === '0' || val === '' );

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
		showNotice( errorNotice, 'Odaberite WooCommerce kategoriju za svaku odabranu kategoriju.' );
		firstInvalid.scrollIntoView( { behavior: 'smooth', block: 'center' } );

		return false;
	}

	function requiredWooSlugs() {
		return Array.isArray( settings.requiredWoo ) ? settings.requiredWoo : [ 'name', 'regular_price', 'global_unique_id', 'stock' ];
	}

	function missingRequiredMessage( missing ) {
		const labels = settings.requiredWooLabels || {};
		const names = missing.map( function ( slug ) {
			return labels[ slug ] || slug;
		} );
		const tpl = settings.missingRequiredFields || 'Mapirajte obavezna polja: %s.';

		return tpl.replace( '%s', names.join( ', ' ) );
	}

	function validateFieldMapping() {
		let firstInvalid = null;
		const mapped = Object.create( null );

		document.querySelectorAll( '#cbc-field-rows tr[data-field-key]' ).forEach( function ( row ) {
			const box = row.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );
			const select = row.querySelector( 'select[name*="[woo]"]' );
			const hidden = row.querySelector( '.cdc-dropdown input[name*="[woo]"]' );
			const wooVal = select ? select.value : ( hidden ? hidden.value : '' );
			const missing = box && box.checked && wooVal === '';

			if ( select ) {
				select.classList.toggle( 'is-invalid', !! missing );
			}

			if ( missing && ! firstInvalid ) {
				firstInvalid = row;
			}

			if ( box && box.checked && wooVal ) {
				mapped[ wooVal ] = true;
			}
		} );

		if ( firstInvalid ) {
			firstInvalid.hidden = false;
			showNotice( errorNotice, 'Odaberite WooCommerce polje za svako odabrano polje.' );
			firstInvalid.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			return false;
		}

		const missingRequired = requiredWooSlugs().filter( function ( slug ) {
			return ! mapped[ slug ];
		} );

		if ( ! missingRequired.length ) {
			return true;
		}

		showNotice( errorNotice, missingRequiredMessage( missingRequired ) );

		const table = document.getElementById( 'cbc-field-rows' );

		if ( table ) {
			table.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		}

		return false;
	}

	function updateSummary() {
		if ( ! catalogState ) return;
		const set = function ( key, value ) {
			const el = document.querySelector( '[data-cbc-summary="' + key + '"]' );
			if ( el ) el.textContent = value;
		};
		set( 'label', catalogState.label || '—' );
		set( 'connection', catalogState.connection || '—' );
		const margin = document.getElementById( 'cbc_margin' );
		const pluginMargin = form.dataset.pluginMargin || '';
		const marginVal = margin && margin.value !== '' ? margin.value : pluginMargin;
		set( 'margin', marginVal !== '' ? marginVal + '%' + ( margin && margin.value === '' && pluginMargin !== '' ? ' (postavke dodatka)' : '' ) : '—' );
		const vat = document.getElementById( 'cbc_vat_rate' );
		const pluginVat = form.dataset.pluginVat || '';
		const vatVal = vat && vat.value !== '' ? vat.value : pluginVat;
		set( 'vat', vatVal !== '' ? vatVal + '%' + ( vat && vat.value === '' && pluginVat !== '' ? ' (postavke dodatka)' : '' ) : '—' );
		const prefix = document.getElementById( 'cbc_sku_prefix' );
		const prefixVal = prefix && prefix.value ? prefix.value.trim() : '';
		set( 'sku-prefix', prefixVal !== '' ? prefixVal : '—' );
		updateCatCount();
	}

	function applyCatalog( payload ) {
		catalogState = payload;
		wizardMapped = true;

		const idInput = document.getElementById( 'cbc_supplier_id' );
		if ( idInput ) idInput.value = payload.supplier_id || '';

		renderCategories();
		renderAttributes();
		renderSampleViewer( payload.catalog || {} );
		updateSummary();
	}

	function renderSampleViewer( catalog ) {
		const treeEl = document.getElementById( 'cbc-xml-tree' );
		const jsonEl = document.getElementById( 'cbc-xml-json' );
		const tree   = catalog && catalog.sample_tree;

		if ( ! treeEl ) {
			return;
		}

		if ( ! tree || ! tree.name ) {
			treeEl.innerHTML = '<p class="cdc-xml-viewer__empty">Pripremite katalog da biste vidjeli uzorak proizvoda.</p>';

			if ( jsonEl ) {
				jsonEl.textContent = '';
			}

			return;
		}

		treeEl.innerHTML = renderTreeNode( tree, 0 );

		if ( jsonEl ) {
			const wrapped = {};
			wrapped[ tree.name ] = treeToJson( tree );
			jsonEl.textContent = JSON.stringify( wrapped, null, 2 );
		}
	}

	function renderTreeNode( node, depth ) {
		if ( node.more ) {
			return '<div class="cdc-xml-leaf"><span class="cdc-xml-value">…</span></div>';
		}

		const name = escapeHtml( node.name || '' );
		const kids = node.children || [];

		if ( kids.length ) {
			const inner = kids.map( function ( child ) {
				return renderTreeNode( child, depth + 1 );
			} ).join( '' );
			const open = depth < 2 ? ' open' : '';
			const closeCls = 0 === depth ? ' last-close' : '';

			return '<details' + open + '><summary><span class="cdc-xml-tag">&lt;' + name + '&gt;</span></summary>' +
				inner +
				'<div class="cdc-xml-close' + closeCls + '"><span class="cdc-xml-tag">&lt;/' + name + '&gt;</span></div></details>';
		}

		return '<details><summary><span class="cdc-xml-tag">&lt;' + name + '&gt;</span></summary>' +
			'<div class="cdc-xml-leaf"><span class="cdc-xml-value">' + escapeHtml( node.text || '' ) + '</span></div>' +
			'<div class="cdc-xml-close"><span class="cdc-xml-tag">&lt;/' + name + '&gt;</span></div></details>';
	}

	function treeToJson( node ) {
		if ( ! node || node.more ) {
			return '…';
		}

		const kids = node.children || [];

		if ( ! kids.length ) {
			return node.text || '';
		}

		const out = {};

		kids.forEach( function ( child ) {
			if ( child.more ) {
				return;
			}

			const key = child.name || '';
			const val = treeToJson( child );

			if ( Object.prototype.hasOwnProperty.call( out, key ) ) {
				if ( ! Array.isArray( out[ key ] ) ) {
					out[ key ] = [ out[ key ] ];
				}

				out[ key ].push( val );
				return;
			}

			out[ key ] = val;
		} );

		return out;
	}

	function postCatalog( data, attempt ) {
		return fetch( settings.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
			.then( function ( response ) { return response.json(); } )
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
		const slug = selectedSupplier();

		if ( ! slug ) {
			showNotice( errorNotice, settings.missingStep1 );
			return;
		}

		if ( ! validateCredentials() ) {
			showNotice( errorNotice, settings.missingFields );
			return;
		}

		hideNotices();

		suspendDraft = true;
		draftEpoch += 1;
		const epoch = draftEpoch;

		const token = progressToken();
		const data  = new FormData( form );
		data.set( 'action', 'cbc_test_connection' );
		data.set( 'supplier', slug );
		data.set( 'context', 'wizard' );
		data.set( 'nonce', settings.nonce );
		data.set( 'progress', token );

		startBusy();
		pollProgress( token );

		postCatalog( data, 0 )
			.then( function ( result ) {
				if ( epoch !== draftEpoch ) {
					return;
				}

				if ( result && result.success ) {
					draftToken = ( result.data && result.data.draft_token ) || '';

					if ( settings.draftSteps && result.data && result.data.supplier ) {
						settings.draftSteps[ result.data.supplier ] = 3;
					}

					applyCatalog( result.data || {} );

					if ( result.data && result.data.has_choices && result.data.choices ) {
						applyChoices( result.data.choices );
					}

					stopBusy( true );
					suspendDraft = false;
					window.setTimeout( function () {
						goToStep( 3 );
					}, 450 );
				} else {
					suspendDraft = false;
					stopBusy( false );
					showNotice( errorNotice, ( result && result.data && result.data.message ) || settings.genericError );
				}
			} )
			.catch( function () {
				if ( epoch !== draftEpoch ) {
					return;
				}

				suspendDraft = false;
				stopBusy( false );
				showNotice( errorNotice, settings.genericError );
			} );
	}

	function pruneWizardPost() {
		document.querySelectorAll( '#cbc-category-rows tr[data-cat-id]' ).forEach( function ( row ) {
			const box = row.querySelector( 'input[type="checkbox"][name*="[selected]"]' );
			const on  = ! ! ( box && box.checked );

			row.querySelectorAll( 'input, select, textarea' ).forEach( function ( el ) {
				if ( el === box ) {
					return;
				}

				el.disabled = ! on;
			} );
		} );

		document.querySelectorAll( '#cbc-field-rows tr[data-field-key]' ).forEach( function ( row ) {
			const box = row.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );
			const on  = ! ! ( box && box.checked );

			row.querySelectorAll( 'input, select, textarea' ).forEach( function ( el ) {
				if ( el === box ) {
					return;
				}

				el.disabled = ! on;
			} );
		} );
	}

	function applyWizardDropdown( option ) {
		if ( ! option || option.classList.contains( 'is-header' ) ) {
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
			hiddenInput.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}

		if ( triggerText ) {
			triggerText.textContent = option.textContent.trim();
		}

		if ( triggerBtn ) {
			triggerBtn.setAttribute( 'aria-expanded', 'false' );
			triggerBtn.classList.toggle( 'is-empty', value === '' || value === '0' );
			triggerBtn.classList.remove( 'is-invalid' );
		}

		if ( dropdown && window.cbcDropdown ) {
			window.cbcDropdown.close( dropdown );
		}

		const catRow = option.closest( 'tr[data-cat-id]' );

		if ( catRow && dropdown.closest( '.cdc-data-table__type' ) && value !== '' && value !== '0' ) {
			const box    = catRow.querySelector( 'input[type="checkbox"][name*="[selected]"]' );
			const toggle = catRow.querySelector( '.cdc-toggle input' );

			if ( box ) {
				box.checked = true;
			}

			if ( toggle ) {
				toggle.checked = true;
			}

			catRow.classList.add( 'is-selected' );
			updateCatCount();

			if ( window.cbcCategoryTree ) {
				window.cbcCategoryTree.syncSelection();
			}
		}

		const fieldRow = option.closest( 'tr[data-field-key]' );

		if ( fieldRow && dropdown.closest( '.cdc-field-table__woo' ) ) {
			if ( value !== '' ) {
				const box = fieldRow.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );

				if ( box ) {
					box.checked = true;
				}

				fieldRow.classList.add( 'is-selected' );
			}

			lockWizardTypeSelect( fieldRow );

			if ( window.cbcStockCard ) {
				window.cbcStockCard.sync();
			}
		}
	}

	form.addEventListener( 'click', function ( e ) {
		const testBtn = e.target.closest( '[data-wizard="test"]' );
		if ( testBtn ) {
			e.preventDefault();
			if ( ! testing ) testConnection();
			return;
		}

		if ( e.target.closest( '.cdc-categories .cdc-dropdown, .cdc-fields .cdc-dropdown' ) ) {
			return;
		}

		const trigger = e.target.closest( '.cdc-dropdown__trigger' );

		if ( trigger ) {
			if ( trigger.disabled || trigger.closest( '.cdc-dropdown.is-disabled' ) ) {
				return;
			}

			e.preventDefault();
			e.stopPropagation();
			const dropdown = trigger.closest( '.cdc-dropdown' );
			const wasOpen  = dropdown && dropdown.classList.contains( 'is-open' );

			form.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
				if ( window.cbcDropdown ) {
					window.cbcDropdown.close( d );
				}
			} );

			if ( dropdown && ! wasOpen ) {
				dropdown.classList.add( 'is-open' );
				trigger.setAttribute( 'aria-expanded', 'true' );

				if ( window.cbcDropdown ) {
					window.cbcDropdown.place( dropdown );
				}
			}

			return;
		}

		const option = e.target.closest( '.cdc-dropdown__option' );

		if ( option && option.classList.contains( 'is-taken' ) ) {
			e.preventDefault();
			e.stopPropagation();
			return;
		}

		if ( option ) {
			e.preventDefault();
			applyWizardDropdown( option );

			if ( option.closest( '.cdc-field-table__woo' ) && window.cbcLockWooFields ) {
				window.cbcLockWooFields();
			}
		}
	} );

	form.addEventListener( 'submit', function ( e ) {
		if ( testing ) {
			e.preventDefault();
			return;
		}

		if ( currentStep() !== 5 ) {
			e.preventDefault();
			return;
		}

		if ( ! selectedSupplier() ) {
			e.preventDefault();
			showNotice( errorNotice, settings.missingStep1 );
			return;
		}

		if ( ! validateCredentials() ) {
			e.preventDefault();
			showNotice( errorNotice, settings.missingFields );
			return;
		}

		if ( ! validateCategoryMapping() ) {
			e.preventDefault();
			return;
		}

		const fieldsOk = validateFieldMapping();

		if ( fieldsOk ) {
			pruneWizardPost();
		}

		if ( ! fieldsOk ) {
			e.preventDefault();
		}
	} );

	const catRefresh = document.getElementById( 'cbc-cat-refresh' );
	if ( catRefresh ) {
		catRefresh.addEventListener( 'click', function () {
			renderCategories();
		} );
	}

	const attrRefresh = document.getElementById( 'cbc-field-refresh' );
	if ( attrRefresh ) {
		attrRefresh.addEventListener( 'click', function () {
			renderAttributes();
		} );
	}

	function rowByCat( id ) {
		const tbody = document.getElementById( 'cbc-category-rows' );
		let found   = null;

		if ( ! tbody ) {
			return null;
		}

		tbody.querySelectorAll( 'tr[data-cat-id]' ).forEach( function ( row ) {
			if ( row.dataset.catId === String( id ) ) {
				found = row;
			}
		} );

		return found;
	}

	function setDropdownValue( dropdown, value ) {
		if ( ! dropdown ) {
			return;
		}

		const want = String( value );
		let match  = null;

		dropdown.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( opt ) {
			if ( opt.classList.contains( 'is-header' ) ) {
				return;
			}

			if ( ( opt.dataset.value || '' ) === want ) {
				match = opt;
			}
		} );

		if ( ! match ) {
			return;
		}

		const menu   = dropdown.querySelector( '.cdc-dropdown__menu' );
		const hidden = dropdown.querySelector( 'input[type="hidden"]' );
		const text   = dropdown.querySelector( '.cdc-dropdown__trigger-text' );
		const btn    = dropdown.querySelector( '.cdc-dropdown__trigger' );

		if ( menu ) {
			menu.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( opt ) {
				opt.classList.remove( 'is-selected' );
				opt.setAttribute( 'aria-selected', 'false' );
			} );
		}

		match.classList.add( 'is-selected' );
		match.setAttribute( 'aria-selected', 'true' );

		if ( hidden ) {
			hidden.value = want;
		}

		if ( text ) {
			text.textContent = match.textContent.trim();
		}

		if ( btn ) {
			btn.classList.toggle( 'is-empty', want === '' || want === '0' );
		}
	}

	function revealCategory( row ) {
		const chain = [];
		let parentId = row.dataset.parent || '';

		while ( parentId ) {
			const parent = rowByCat( parentId );

			if ( ! parent ) {
				break;
			}

			chain.push( parent );
			parentId = parent.dataset.parent || '';
		}

		chain.reverse().forEach( function ( parent ) {
			const btn = parent.querySelector( '.cdc-tree-toggle:not(.is-leaf)' );

			if ( btn && btn.getAttribute( 'aria-expanded' ) !== 'true' ) {
				btn.click();
			}
		} );
	}

	function fillCredentials( slug, values ) {
		const block = form.querySelector( '[data-supplier-fields="' + slug + '"]' );

		if ( ! block || ! values ) {
			return;
		}

		Object.keys( values ).forEach( function ( name ) {
			const nodes = block.querySelectorAll( '[name="credentials[' + slug + '][' + name + ']"]' );

			nodes.forEach( function ( input ) {
				if ( input.type === 'file' ) {
					return;
				}

				if ( input.type === 'radio' || input.type === 'checkbox' ) {
					input.checked = input.value === String( values[ name ] );
					return;
				}

				input.value = String( values[ name ] );
			} );
		} );

		syncToggleGroups();
	}

	function markStoredFiles( slug, names ) {
		const block = form.querySelector( '[data-supplier-fields="' + slug + '"]' );

		if ( ! block ) {
			return;
		}

		( names || [] ).forEach( function ( name ) {
			const input = block.querySelector( '[name="credentials[' + slug + '][' + name + ']"]' );
			const wrap  = input && input.closest( '.cdc-form-file' );

			if ( ! wrap || wrap.classList.contains( 'is-stored' ) ) {
				return;
			}

			wrap.classList.add( 'is-stored' );

			const hint = document.createElement( 'p' );
			hint.className = 'cdc-form-hint is-stored';
			hint.innerHTML = '<span class="dashicons dashicons-yes"></span> Datoteka je već spremljena — učitaj novu samo ako je mijenjaš.';
			wrap.insertAdjacentElement( 'afterend', hint );
		} );
	}

	function applyChoices( choices ) {
		const pricing = choices.pricing || {};
		const numbers = {
			cbc_margin: 'margin',
			cbc_min_profit: 'min_profit',
			cbc_vat_rate: 'vat_rate',
		};

		Object.keys( numbers ).forEach( function ( id ) {
			const input = document.getElementById( id );
			const key   = numbers[ id ];

			if ( ! input ) {
				return;
			}

			input.value = pricing[ key + '_set' ] ? String( pricing[ key ] ) : '';
		} );

		const rounding = document.getElementById( 'cbc_rounding' );

		if ( rounding ) {
			const value = pricing.rounding_set && pricing.rounding ? pricing.rounding : 'inherit';
			setDropdownValue( rounding.closest( '.cdc-dropdown' ), value );
		}

		const prefix = document.getElementById( 'cbc_sku_prefix' );

		if ( prefix ) {
			prefix.value = choices.sku_prefix || '';
		}

		( choices.categories || [] ).forEach( function ( row ) {
			const tr = rowByCat( row.id );

			if ( ! tr ) {
				return;
			}

			const selected = tr.querySelector( 'input[type="checkbox"][name*="[selected]"]' );
			const enabled  = tr.querySelector( '.cdc-toggle input' );
			const margin   = tr.querySelector( 'input[name*="[margin]"]' );
			const dropdown = tr.querySelector( '.cdc-data-table__type .cdc-dropdown' );

			if ( selected ) {
				selected.checked = !! row.selected;
			}

			if ( enabled ) {
				enabled.checked = !! row.enabled;
			}

			if ( margin ) {
				margin.value = row.margin_set ? String( row.margin ) : '';
			}

			setDropdownValue( dropdown, row.term_id ? String( row.term_id ) : '0' );

			if ( row.selected || row.enabled ) {
				tr.classList.add( 'is-selected' );
				revealCategory( tr );
			}
		} );

		updateCatCount();

		if ( window.cbcCategoryTree ) {
			window.cbcCategoryTree.syncSelection();
		}

		const fieldBody = document.getElementById( 'cbc-field-rows' );

		( choices.fields || [] ).forEach( function ( row ) {
			if ( ! fieldBody ) {
				return;
			}

			let tr = null;

			fieldBody.querySelectorAll( 'tr[data-field-key]' ).forEach( function ( candidate ) {
				if ( candidate.dataset.fieldKey === String( row.key ) ) {
					tr = candidate;
				}
			} );

			if ( ! tr ) {
				return;
			}

			const box = tr.querySelector( 'input[type="checkbox"][name*="[enabled]"]' );

			if ( box ) {
				box.checked = !! row.enabled;
			}

			tr.classList.toggle( 'is-selected', !! row.enabled );
			setDropdownValue( tr.querySelector( '.cdc-field-table__woo .cdc-dropdown' ), row.woo || '' );
			tr.setAttribute( 'data-mapped', row.woo ? '1' : '0' );
			lockWizardTypeSelect( tr );

			const typeDrop = tr.querySelector( '.cdc-field-table__maptype .cdc-dropdown' );

			if ( typeDrop && ! typeDrop.classList.contains( 'is-disabled' ) ) {
				setDropdownValue( typeDrop, row.type === 'variation' ? 'variation' : 'text' );
			}
		} );

		if ( fieldBody ) {
			const all = fieldBody.querySelectorAll( 'tr[data-field-key]' ).length;
			const on  = fieldBody.querySelectorAll( 'input[type="checkbox"][name*="[enabled]"]:checked' ).length;
			const count = document.getElementById( 'cbc-field-count' );

			if ( count ) {
				count.textContent = 'Odabrano ' + on + ' od ' + all + ' polja';
			}
		}

		pendingBrands = choices.brands || {};
		applyStockChoices( choices.stock || {} );
		applyAsbisFieldSuggestions( choices );
		applySpecSuggestion( choices );

		if ( window.cbcLockWooFields ) {
			window.cbcLockWooFields();
		}

		updateSummary();
	}

	function applyStockChoices( stock ) {
		const card = document.getElementById( 'cbc-stock-card' );

		if ( ! card || ! window.cbcStockCard || ! stock || ! stock.stock_mode ) {
			if ( window.cbcStockCard ) {
				window.cbcStockCard.sync();
			}
			return;
		}

		card._cbcStockTouched = true;
		window.cbcStockCard.sync();

		const mode = stock.stock_mode;

		card.querySelectorAll( 'input[name="cbc_stock_mode"]' ).forEach( function ( input ) {
			input.disabled = false;
			input.checked = input.value === mode;
		} );

		if ( window.cbcStockCard.reflect ) {
			window.cbcStockCard.reflect();
		}

		const rows = Array.isArray( stock.stock_rows ) ? stock.stock_rows : [];

		if ( stock.stock_mode === 'values' && rows.length && window.cbcStockCard.addRow ) {
			const tbody = document.getElementById( 'cbc-stock-value-rows' );

			if ( tbody ) {
				tbody.innerHTML = '';
				rows.forEach( function ( row ) {
					window.cbcStockCard.addRow( row.value, row.status );
				} );
			}
		}
	}

	function restoreDraft( draft ) {
		if ( ! draft || ! draft.supplier ) {
			return;
		}

		suspendDraft = true;
		draftToken   = draft.token || '';

		const radio = form.querySelector( 'input[name="cbc_supplier"][value="' + draft.supplier + '"]' );

		if ( radio && ! radio.disabled ) {
			radio.checked = true;
			syncSupplierFields();
		}

		fillCredentials( draft.supplier, draft.credentials );
		markStoredFiles( draft.supplier, draft.stored_files );
		applyCatalog( draft );

		if ( draft.has_choices ) {
			applyChoices( draft.choices || {} );
		}

		const errorVisible = errorNotice && errorNotice.style.display === 'flex';

		goToStep( errorVisible ? 2 : ( draft.step || 3 ) );
		suspendDraft = false;

		if ( settings.draftSteps ) {
			settings.draftSteps[ draft.supplier ] = draft.step || 3;
		}
	}

	function loadDraft( slug ) {
		const data = new FormData();
		data.set( 'action', 'cbc_load_wizard_draft' );
		data.set( 'nonce', settings.nonce );
		data.set( 'supplier', slug );

		fetch( settings.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( result ) {
				if ( result && result.success && result.data ) {
					restoreDraft( result.data );
					return;
				}

				goToStep( 2 );
			} )
			.catch( function () {
				goToStep( 2 );
			} );
	}

	function draftFormData() {
		const data = new FormData( form );

		Array.from( data.keys() ).forEach( function ( key ) {
			if ( key.indexOf( 'credentials[' ) === 0 ) {
				data.delete( key );
			}
		} );

		data.set( 'action', 'cbc_save_wizard_draft' );
		data.set( 'nonce', settings.nonce );
		data.set( 'cbc_wizard_step', String( currentStep() ) );
		data.set( 'cbc_draft_token', draftToken );

		return data;
	}

	function saveDraft() {
		draftTimer = 0;

		if ( ! form || suspendDraft || ! draftToken || ! catalogState || selectedSupplier() !== catalogState.supplier ) {
			return;
		}

		const epoch = draftEpoch;

		fetch( settings.ajaxUrl, { method: 'POST', body: draftFormData(), credentials: 'same-origin' } )
			.catch( function () {} )
			.then( function () {
				if ( epoch !== draftEpoch ) {
					return;
				}
			} );
	}

	function scheduleDraftSave( immediate ) {
		if ( ! form || suspendDraft || ! draftToken || ! catalogState || selectedSupplier() !== catalogState.supplier ) {
			return;
		}

		if ( draftTimer ) {
			window.clearTimeout( draftTimer );
		}

		draftTimer = window.setTimeout( saveDraft, immediate ? 0 : 500 );
	}

	form.addEventListener( 'change', function () {
		scheduleDraftSave( false );
	} );

	form.addEventListener( 'input', function () {
		scheduleDraftSave( false );
	} );

	window.addEventListener( 'pagehide', function () {
		if ( ! form || suspendDraft || ! draftToken || ! catalogState || selectedSupplier() !== catalogState.supplier ) {
			return;
		}

		if ( navigator.sendBeacon ) {
			navigator.sendBeacon( settings.ajaxUrl, draftFormData() );
		}
	} );

	if ( settings.draft && settings.draft.supplier ) {
		restoreDraft( settings.draft );
	} else {
		const preselected = form.dataset.selectedSupplier;

		if ( preselected ) {
			const radio = form.querySelector( 'input[name="cbc_supplier"][value="' + preselected + '"]' );

			if ( radio ) {
				radio.checked = true;
				syncSupplierFields();
				goToStep( 2 );
			}
		} else {
			syncSupplierFields();
		}
	}
} )();

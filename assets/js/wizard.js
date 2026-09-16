( function () {
	'use strict';

	const panels      = document.querySelectorAll( '.cdc-wizard-panel' );
	const stepEls     = document.querySelectorAll( '.cdc-wizard-step' );
	const footerSteps = document.querySelectorAll( '.cdc-wizard-footer__step' );
	let wizardMapped  = false;

	if ( ! panels.length ) return;

	/**
	 * Prelazi na zadani korak: ažurira panele i stepper.
	 */
	function goToStep( targetStep ) {
		// Prikaži/sakrij panele
		panels.forEach( function ( panel ) {
			const step = parseInt( panel.dataset.step, 10 );
			panel.classList.toggle( 'is-active', step === targetStep );
		} );

		// Ažuriraj stepper klase i sadržaj broja
		stepEls.forEach( function ( el, i ) {
			const stepNum = i + 1;
			const numEl   = el.querySelector( '.cdc-wizard-step__num' );

			el.classList.remove( 'is-active', 'is-done' );

			if ( stepNum < targetStep ) {
				el.classList.add( 'is-done' );
				if ( numEl ) {
					numEl.textContent = stepNum;
				}
			} else if ( stepNum === targetStep ) {
				el.classList.add( 'is-active' );
				if ( numEl ) {
					numEl.textContent = stepNum;
				}
			} else {
				if ( numEl ) {
					numEl.textContent = stepNum;
				}
			}
		} );

		// Ažuriraj footer gumbe
		footerSteps.forEach( function ( el ) {
			const step = parseInt( el.dataset.footerStep, 10 );
			el.classList.toggle( 'is-active', step === targetStep );
		} );

		window.scrollTo( { top: 0, behavior: 'smooth' } );
	}

	/**
	 * Vraća trenutno aktivan korak.
	 */
	function currentStep() {
		const active = document.querySelector( '.cdc-wizard-panel.is-active' );
		return active ? parseInt( active.dataset.step, 10 ) : 1;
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
			}

			if ( currentStep() === 2 && ! wizardMapped ) {
				return;
			}

			if ( currentStep() === 3 && ! validateCategoryMapping() ) {
				return;
			}

			const next = currentStep() + 1;
			if ( next <= panels.length ) goToStep( next );
		}

		if ( e.target.closest( '[data-wizard="prev"]' ) ) {
			const prev = currentStep() - 1;
			if ( prev >= 1 ) goToStep( prev );
		}

		const stepEl = e.target.closest( '.cdc-wizard-step' );
		if ( stepEl && stepEl.classList.contains( 'is-done' ) ) {
			const idx = Array.from( stepEls ).indexOf( stepEl );
			if ( idx !== -1 ) goToStep( idx + 1 );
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

	let catalogState = null;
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

	form.addEventListener( 'change', function ( e ) {
		if ( e.target.name === 'cbc_supplier' ) {
			syncSupplierFields();
			hideNotices();
		}

		if ( e.target.dataset.toggleValue !== undefined ) {
			syncToggleGroups();
		}

		if ( e.target.id === 'cbc_margin' ) {
			updateSummary();
		}

		const attrRow = e.target.closest( '#cbc-field-rows tr[data-field-key]' );

		if ( attrRow && e.target.closest( '.cdc-field-table__woo, .cdc-field-table__maptype' ) ) {
			lockWizardTypeSelect( attrRow );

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
					if ( data.phase && busyStatus ) {
						busyStatus.textContent = phaseLabel( data.phase );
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

	function categoryOptions( selected ) {
		const cats = ( catalogState && catalogState.wc_categories ) || [];
		let html = '<option value="0">— Odaberite kategoriju —</option>';
		cats.forEach( function ( cat ) {
			const pad = cat.depth ? '— '.repeat( cat.depth ) : '';
			const sel = String( cat.id ) === String( selected ) ? ' selected' : '';
			html += '<option value="' + cat.id + '"' + sel + '>' + pad + escapeHtml( cat.name ) + '</option>';
		} );
		return html;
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
		const woo  = row && row.querySelector( '.cdc-field-table__woo select' );
		const type = row && row.querySelector( '.cdc-field-table__maptype select' );

		if ( ! type ) {
			return;
		}

		const locked = ! woo || isProductWooSlug( woo.value );

		type.disabled = locked;

		if ( locked ) {
			type.value = 'text';
		}
	}

	function fieldOptions( selected ) {
		const attrs = ( catalogState && catalogState.wc_fields ) || [];
		const groups = { product: [], other: [] };

		attrs.forEach( function ( attr ) {
			const group = attr.group === 'product' ? 'product' : 'other';
			groups[ group ].push( attr );
		} );

		let html = '<option value="">— Nije mapirano —</option>';

		[
			{ key: 'product', label: 'Polja proizvoda' },
			{ key: 'other', label: 'Ostala polja' },
		].forEach( function ( block ) {
			if ( ! groups[ block.key ].length ) {
				return;
			}

			html += '<optgroup label="' + escapeHtml( block.label ) + '">';
			groups[ block.key ].forEach( function ( attr ) {
				const sel = attr.slug === selected ? ' selected' : '';
				html += '<option value="' + escapeHtml( attr.slug ) + '"' + sel + '>' + escapeHtml( attr.name ) + '</option>';
			} );
			html += '</optgroup>';
		} );

		return html;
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
					'<td class="cdc-data-table__type"><select class="cdc-form-select" name="cbc_cat[' + escapeHtml( id ) + '][term_id]">' + categoryOptions( 0 ) + '</select></td>' +
					'<td class="cdc-data-table__mapping"><div class="cdc-form-input-group"><input type="number" class="cdc-form-input is-small" name="cbc_cat[' + escapeHtml( id ) + '][margin]" value="" placeholder="0"><span class="cdc-form-input-suffix">%</span></div></td>' +
					'<td class="cdc-data-table__status"><label class="cdc-toggle"><input type="checkbox" name="cbc_cat[' + escapeHtml( id ) + '][enabled]" value="1"><span></span> Uvoziti</label></td>' +
				'</tr>'
			);
		} ).join( '' );

		if ( window.cbcCategoryTree ) {
			window.cbcCategoryTree.bind( tbody );
		}

		tbody.querySelectorAll( 'input[type="checkbox"][name*="[selected]"]' ).forEach( function ( box ) {
			box.addEventListener( 'change', function () {
				const row = box.closest( 'tr' );
				if ( row ) row.classList.toggle( 'is-selected', box.checked );
				const toggle = row && row.querySelector( '.cdc-toggle input' );
				if ( toggle ) toggle.checked = box.checked;
				if ( ! box.checked && row ) {
					const select = row.querySelector( 'select[name*="[term_id]"]' );
					if ( select ) select.classList.remove( 'is-invalid' );
				}
				updateCatCount();
				if ( window.cbcCategoryTree ) {
					window.cbcCategoryTree.syncSelection();
				}
			} );
		} );

		tbody.querySelectorAll( '.cdc-toggle input' ).forEach( function ( toggle ) {
			toggle.addEventListener( 'change', function () {
				if ( ! toggle.checked ) {
					return;
				}
				const row = toggle.closest( 'tr' );
				const box = row && row.querySelector( 'input[type="checkbox"][name*="[selected]"]' );
				if ( box ) box.checked = true;
				if ( row ) row.classList.add( 'is-selected' );
				updateCatCount();
				if ( window.cbcCategoryTree ) {
					window.cbcCategoryTree.syncSelection();
				}
			} );
		} );

		tbody.querySelectorAll( 'select[name*="[term_id]"]' ).forEach( function ( select ) {
			select.addEventListener( 'change', function () {
				if ( select.value !== '0' && select.value !== '' ) {
					select.classList.remove( 'is-invalid' );
				}
			} );
		} );

		updateCatCount();
	}

	function renderAttributes() {
		const tbody = document.getElementById( 'cbc-field-rows' );
		if ( ! tbody || ! catalogState ) return;

		const fields = ( catalogState.catalog && catalogState.catalog.sample_fields ) || [];
		const label  = catalogState.label || 'dobavljača';
		const intro  = document.querySelector( '[data-cbc-field-intro]' );

		if ( intro ) {
			intro.textContent = 'Povežite polja iz ' + label + ' kataloga s poljima u vašem WooCommerce webshopu.';
		}

		if ( ! fields.length ) {
			tbody.innerHTML = '<tr><td colspan="5">Nema uzorka polja za mapiranje.</td></tr>';
			return;
		}

		tbody.innerHTML = fields.map( function ( field ) {
			const key  = field.key || '';
			const name = field.label || key;
			const sample = field.sample || '—';
			return (
				'<tr class="is-selected" data-field-key="' + escapeHtml( key ) + '">' +
					'<td class="cdc-data-table__checkbox"><input type="checkbox" name="cbc_field[' + escapeHtml( key ) + '][enabled]" value="1" checked></td>' +
					'<td class="cdc-field-table__source"><span class="cdc-field-table__source-name">' + escapeHtml( name ) + '</span>' +
						'<span class="cdc-field-table__source-path">' + escapeHtml( key ) + '</span></td>' +
					'<td class="cdc-field-table__woo"><select class="cdc-form-select" name="cbc_field[' + escapeHtml( key ) + '][woo]">' + fieldOptions( '' ) + '</select></td>' +
					'<td class="cdc-field-table__maptype"><select class="cdc-form-select" name="cbc_field[' + escapeHtml( key ) + '][type]">' +
						'<option value="text" selected>Tekst polje</option>' +
						'<option value="variation">Polje za varijacije</option>' +
					'</select></td>' +
					'<td class="cdc-field-table__values" data-cbc-sample="' + escapeHtml( sample ) + '">' + escapeHtml( sample ) + '</td>' +
				'</tr>'
			);
		} ).join( '' );

		tbody.querySelectorAll( 'tr[data-field-key]' ).forEach( function ( row ) {
			lockWizardTypeSelect( row );
		} );

		if ( window.cbcStockCard ) {
			window.cbcStockCard.setMeta( {
				uniques: ( catalogState && catalogState.catalog && catalogState.catalog.field_uniques ) || {},
				kinds: ( catalogState && catalogState.catalog && catalogState.catalog.field_kinds ) || {},
			} );
			window.cbcStockCard.bind();
			window.cbcStockCard.sync();
		}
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
			const select = row.querySelector( 'select[name*="[term_id]"]' );
			const missing = box && box.checked && select && ( select.value === '0' || select.value === '' );

			if ( select ) {
				select.classList.toggle( 'is-invalid', !! missing );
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

	function updateSummary() {
		if ( ! catalogState ) return;
		const set = function ( key, value ) {
			const el = document.querySelector( '[data-cbc-summary="' + key + '"]' );
			if ( el ) el.textContent = value;
		};
		set( 'label', catalogState.label || '—' );
		set( 'connection', catalogState.connection || '—' );
		const margin = document.getElementById( 'cbc_margin' );
		set( 'margin', ( margin ? margin.value : '15' ) + '%' );
		updateCatCount();
	}

	function applyCatalog( payload ) {
		catalogState = payload;
		wizardMapped = true;

		const idInput = document.getElementById( 'cbc_supplier_id' );
		if ( idInput ) idInput.value = payload.supplier_id || '';

		renderCategories();
		renderAttributes();
		updateSummary();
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

		const token = progressToken();
		const data  = new FormData( form );
		data.set( 'action', 'cbc_test_connection' );
		data.set( 'supplier', slug );
		data.set( 'nonce', settings.nonce );
		data.set( 'progress', token );

		startBusy();
		pollProgress( token );

		fetch( settings.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( result ) {
				if ( result && result.success ) {
					applyCatalog( result.data || {} );
					stopBusy( true );
					window.setTimeout( function () {
						goToStep( 3 );
					}, 450 );
				} else {
					stopBusy( false );
					showNotice( errorNotice, ( result && result.data && result.data.message ) || settings.genericError );
				}
			} )
			.catch( function () {
				stopBusy( false );
				showNotice( errorNotice, settings.genericError );
			} );
	}

	form.addEventListener( 'click', function ( e ) {
		const testBtn = e.target.closest( '[data-wizard="test"]' );
		if ( testBtn ) {
			e.preventDefault();
			if ( ! testing ) testConnection();
		}
	} );

	form.addEventListener( 'submit', function ( e ) {
		if ( testing ) {
			e.preventDefault();
			return;
		}

		if ( currentStep() !== 4 ) {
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
		}
	} );

	const catSearch = document.getElementById( 'cbc-cat-search' );
	if ( catSearch ) {
		catSearch.addEventListener( 'input', function () {
			if ( window.cbcCategoryTree ) {
				window.cbcCategoryTree.filter( catSearch.value );
			}
		} );
	}

	const catAll = document.getElementById( 'cbc-cat-check-all' );
	if ( catAll ) {
		catAll.addEventListener( 'change', function () {
			document.querySelectorAll( '#cbc-category-rows input[name*="[selected]"]' ).forEach( function ( box ) {
				box.checked = catAll.checked;
				box.dispatchEvent( new Event( 'change' ) );
			} );
			if ( window.cbcCategoryTree ) {
				window.cbcCategoryTree.syncSelection();
			}
		} );
	}

	const attrSearch = document.getElementById( 'cbc-field-search' );
	if ( attrSearch ) {
		attrSearch.addEventListener( 'input', function () {
			const q = attrSearch.value.trim().toLowerCase();
			document.querySelectorAll( '#cbc-field-rows tr[data-field-key]' ).forEach( function ( row ) {
				const name = ( row.textContent || '' ).toLowerCase();
				row.hidden = q !== '' && name.indexOf( q ) === -1;
			} );
		} );
	}

	const attrAll = document.getElementById( 'cbc-field-check-all' );
	if ( attrAll ) {
		attrAll.addEventListener( 'change', function () {
			document.querySelectorAll( '#cbc-field-rows input[name*="[enabled]"]' ).forEach( function ( box ) {
				box.checked = attrAll.checked;
				const row = box.closest( 'tr' );
				if ( row ) row.classList.toggle( 'is-selected', box.checked );
			} );
		} );
	}

	const attrRefresh = document.getElementById( 'cbc-field-refresh' );
	if ( attrRefresh ) {
		attrRefresh.addEventListener( 'click', function () {
			renderAttributes();
		} );
	}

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
} )();

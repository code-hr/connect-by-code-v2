/**
 * Admin chrome for Connect by CODE. screens.
 *
 * WordPress / Chromium start a View Transition on in-admin navigation.
 * A full page load skips it and logs: AbortError: Transition was skipped.
 */
( function () {
	'use strict';

	( function () {
		const url = new URL( window.location.href );

		if ( ! url.searchParams.has( 'cbc_slots' ) && ! url.searchParams.has( 'cbc_slots_error' ) ) {
			return;
		}

		url.searchParams.delete( 'cbc_slots' );
		url.searchParams.delete( 'cbc_slots_error' );
		url.searchParams.delete( 'cbc_label' );
		url.searchParams.delete( 'cbc_count' );
		window.history.replaceState( null, '', url.toString() );
	} )();

	document.addEventListener( 'click', function ( event ) {
		const close = event.target.closest( '.cdc-notice__close' );

		if ( ! close ) {
			return;
		}

		const notice = close.closest( '.cdc-notice' );

		if ( notice ) {
			notice.hidden = true;
		}
	} );

	window.addEventListener( 'unhandledrejection', function ( event ) {
		const reason = event.reason;

		if ( ! reason || reason.name !== 'AbortError' ) {
			return;
		}

		const message = String( reason.message || reason );

		if ( message.indexOf( 'Transition was skipped' ) !== -1 ) {
			event.preventDefault();
		}
	} );

	function resetMenuHeight( dropdown ) {
		const menu = dropdown && dropdown.querySelector( '.cdc-dropdown__menu' );

		if ( ! menu ) {
			return;
		}

		menu.style.maxHeight = '';
		menu.style.position = '';
		menu.style.top = '';
		menu.style.left = '';
		menu.style.right = '';
		menu.style.bottom = '';
		menu.style.width = '';
		menu.style.minWidth = '';
		menu.style.maxWidth = '';
		menu.style.boxSizing = '';
		menu.style.overflowX = '';
		menu.style.zIndex = '';
	}

	function closeCdcDropdown( dropdown ) {
		if ( ! dropdown ) {
			return;
		}

		dropdown.classList.remove( 'is-open', 'is-drop-up' );
		resetMenuHeight( dropdown );

		const trigger = dropdown.querySelector( '.cdc-dropdown__trigger' );

		if ( trigger ) {
			trigger.setAttribute( 'aria-expanded', 'false' );
		}
	}

	function placeCdcDropdown( dropdown ) {
		if ( ! dropdown ) {
			return;
		}

		const trigger = dropdown.querySelector( '.cdc-dropdown__trigger' );
		const menu    = dropdown.querySelector( '.cdc-dropdown__menu' );

		if ( ! dropdown.classList.contains( 'is-open' ) ) {
			dropdown.classList.remove( 'is-drop-up' );
			resetMenuHeight( dropdown );
			return;
		}

		if ( ! trigger || ! menu ) {
			return;
		}

		menu.style.maxHeight = '320px';
		menu.style.position = 'fixed';
		menu.style.visibility = 'hidden';

		const gap        = 4;
		const edge       = 12;
		const rect       = trigger.getBoundingClientRect();
		const spaceBelow = Math.max( 0, window.innerHeight - rect.bottom - gap - edge );
		const spaceAbove = Math.max( 0, rect.top - gap - edge );
		const dropUp     = spaceBelow < 180 && spaceAbove > spaceBelow;
		const available  = dropUp ? spaceAbove : spaceBelow;
		const cap   = Math.max( 0, Math.min( 320, available ) );
		const width = Math.max( 0, Math.round( rect.width ) );

		dropdown.classList.toggle( 'is-drop-up', dropUp );
		menu.style.boxSizing = 'border-box';
		menu.style.left = rect.left + 'px';
		menu.style.width = width + 'px';
		menu.style.minWidth = width + 'px';
		menu.style.maxWidth = width + 'px';
		menu.style.right = 'auto';
		menu.style.bottom = 'auto';
		menu.style.overflowX = 'hidden';
		menu.style.maxHeight = cap + 'px';
		menu.style.zIndex = '100000';
		menu.style.top = ( rect.bottom + gap ) + 'px';

		if ( dropUp ) {
			menu.style.top = Math.max( edge, rect.top - gap - Math.min( cap, menu.offsetHeight ) ) + 'px';
		}

		menu.style.visibility = '';
	}

	function replaceOpenDropdowns() {
		document.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( placeCdcDropdown );
	}

	window.addEventListener( 'resize', replaceOpenDropdowns );
	window.addEventListener( 'scroll', function ( e ) {
		const target = e.target;

		if ( target && 1 === target.nodeType && target.closest( '.cdc-dropdown__menu' ) ) {
			return;
		}

		replaceOpenDropdowns();
	}, true );

	window.cbcDropdown = {
		place: placeCdcDropdown,
		close: closeCdcDropdown,
	};
} )();

( function () {
	'use strict';

	function bind( viewer ) {
		if ( ! viewer || viewer._cbcXmlBound ) {
			return;
		}

		viewer._cbcXmlBound = true;

		const tabs    = viewer.querySelectorAll( '.cdc-xml-viewer__tab' );
		const panels  = viewer.querySelectorAll( '.cdc-xml-viewer__body' );
		const copyBtn = viewer.querySelector( '[data-xml-copy]' );

		tabs.forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				const target = tab.dataset.xmlTab;

				tabs.forEach( function ( t ) {
					t.classList.remove( 'is-active' );
				} );

				panels.forEach( function ( p ) {
					p.classList.remove( 'is-active' );
				} );

				tab.classList.add( 'is-active' );

				const panel = viewer.querySelector( '[data-xml-panel="' + target + '"]' );

				if ( panel ) {
					panel.classList.add( 'is-active' );
				}
			} );
		} );

		if ( ! copyBtn ) {
			return;
		}

		copyBtn.addEventListener( 'click', function () {
			const activePanel = viewer.querySelector( '.cdc-xml-viewer__body.is-active' );

			if ( ! activePanel ) {
				return;
			}

			const text = ( activePanel.innerText || activePanel.textContent || '' ).trim();

			const copied = function () {
				copyBtn.classList.add( 'is-copied' );
				const originalHTML = copyBtn.innerHTML;
				copyBtn.innerHTML = '<span class="dashicons dashicons-yes"></span> Kopirano!';
				setTimeout( function () {
					copyBtn.classList.remove( 'is-copied' );
					copyBtn.innerHTML = originalHTML;
				}, 2000 );
			};

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then( copied ).catch( function () {
					fallbackCopy( activePanel );
					copied();
				} );
				return;
			}

			fallbackCopy( activePanel );
			copied();
		} );
	}

	function fallbackCopy( node ) {
		const range = document.createRange();
		range.selectNode( node );
		window.getSelection().removeAllRanges();
		window.getSelection().addRange( range );
		document.execCommand( 'copy' );
		window.getSelection().removeAllRanges();
	}

	window.cbcXmlViewer = {
		bind: bind,
	};

	document.querySelectorAll( '.cdc-xml-viewer' ).forEach( bind );
} )();

( function () {
	'use strict';

	let tbody    = null;
	const expanded = new Set();
	let query    = '';

	function rows() {
		return tbody ? Array.prototype.slice.call( tbody.querySelectorAll( 'tr[data-cat-id]' ) ) : [];
	}

	function isCatRow( el ) {
		return el && 1 === el.nodeType && el.matches && el.matches( 'tr[data-cat-id]' );
	}

	function depthOf( row ) {
		return parseInt( row.getAttribute( 'data-depth' ) || '0', 10 ) || 0;
	}

	function visualParent( row ) {
		const d = depthOf( row );

		if ( d <= 0 ) {
			return null;
		}

		let prev = row.previousElementSibling;

		while ( prev ) {
			if ( isCatRow( prev ) ) {
				const pd = depthOf( prev );

				if ( pd === d - 1 ) {
					return prev;
				}

				if ( pd < d - 1 ) {
					return null;
				}
			}

			prev = prev.previousElementSibling;
		}

		return null;
	}

	function isPathExpanded( row ) {
		let current = row;

		while ( depthOf( current ) > 0 ) {
			const parent = visualParent( current );

			if ( ! parent || ! expanded.has( parent ) ) {
				return false;
			}

			current = parent;
		}

		return true;
	}

	function hasVisibleChild( row ) {
		const parentDepth = depthOf( row );
		let next = row.nextElementSibling;

		while ( isCatRow( next ) ) {
			const d = depthOf( next );

			if ( d <= parentDepth ) {
				break;
			}

			if ( d === parentDepth + 1 && ! next.hidden ) {
				return true;
			}

			next = next.nextElementSibling;
		}

		return false;
	}

	function syncChevrons() {
		const searching = query.trim() !== '';

		rows().forEach( function ( row ) {
			const btn = row.querySelector( '.cdc-tree-toggle:not(.is-leaf)' );

			if ( ! btn ) {
				return;
			}

			const open = searching ? ( ! row.hidden && hasVisibleChild( row ) ) : expanded.has( row );

			btn.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			btn.setAttribute( 'aria-label', open ? 'Zatvori podkategorije' : 'Otvori podkategorije' );
		} );
	}

	function applyVisibility() {
		const list = rows();
		const q    = query.trim().toLowerCase();

		if ( ! q ) {
			list.forEach( function ( row ) {
				row.hidden = depthOf( row ) > 0 && ! isPathExpanded( row );
			} );
			syncChevrons();
			return;
		}

		const show = new Set();

		list.forEach( function ( row ) {
			const label = ( row.querySelector( '.cdc-tree-label' ) || {} ).textContent || '';

			if ( label.toLowerCase().indexOf( q ) === -1 ) {
				return;
			}

			show.add( row );

			let parent = visualParent( row );

			while ( parent ) {
				show.add( parent );
				parent = visualParent( parent );
			}
		} );

		list.forEach( function ( row ) {
			row.hidden = ! show.has( row );
		} );

		syncChevrons();
	}

	function isRowSelected( row ) {
		const box = row.querySelector( 'input[type="checkbox"][name*="[selected]"]' );

		return !!( box && box.checked );
	}

	function syncSelection() {
		const list = rows();

		list.forEach( function ( row ) {
			row.classList.remove( 'has-selected-child' );
		} );

		list.forEach( function ( row ) {
			if ( ! isRowSelected( row ) ) {
				return;
			}

			let parent = visualParent( row );

			while ( parent ) {
				parent.classList.add( 'has-selected-child' );
				parent = visualParent( parent );
			}
		} );
	}

	function onSelectionChange( e ) {
		const target = e.target;

		if ( ! target || ! target.closest ) {
			return;
		}

		if ( target.closest( 'input[name*="[selected]"]' ) || target.closest( '.cdc-toggle input' ) ) {
			syncSelection();
		}
	}

	function onToggleClick( e ) {
		const btn = e.target.closest( '.cdc-tree-toggle' );

		if ( ! btn || btn.classList.contains( 'is-leaf' ) ) {
			return;
		}

		e.preventDefault();
		e.stopPropagation();

		const row = btn.closest( 'tr[data-cat-id]' );

		if ( ! row ) {
			return;
		}

		if ( expanded.has( row ) ) {
			expanded.delete( row );
		} else {
			expanded.add( row );
		}

		if ( query.trim() === '' ) {
			applyVisibility();
		} else {
			syncChevrons();
		}
	}

	function bind( el ) {
		tbody = el || document.getElementById( 'cbc-category-rows' );

		if ( ! tbody ) {
			return;
		}

		if ( ! tbody._cbcTreeBound ) {
			tbody.addEventListener( 'click', onToggleClick );
			tbody.addEventListener( 'change', onSelectionChange );
			tbody._cbcTreeBound = true;
		}

		expanded.clear();

		const searchEl = document.getElementById( 'cbc-cat-search' );

		query = searchEl ? searchEl.value : '';
		applyVisibility();
		syncSelection();
	}

	function filter( q ) {
		query = q || '';
		applyVisibility();
	}

	window.cbcCategoryTree = {
		bind: bind,
		filter: filter,
		syncSelection: syncSelection,
	};

	bind( document.getElementById( 'cbc-category-rows' ) );
} )();

( function () {
	'use strict';

	function card() {
		return document.getElementById( 'cbc-stock-card' );
	}

	function wooInputs() {
		return document.querySelectorAll(
			'#cbc-field-rows input[type="hidden"][name*="[woo]"], #cbc-field-rows select[name*="[woo]"]'
		);
	}

	function hasStockTarget() {
		return Array.prototype.some.call( wooInputs(), function ( el ) {
			return el.value === 'stock';
		} );
	}

	function stockSource() {
		let found = null;

		wooInputs().forEach( function ( el ) {
			if ( el.value !== 'stock' || found ) {
				return;
			}

			const row = el.closest( 'tr[data-field-key]' );
			found = {
				key: row ? ( row.getAttribute( 'data-field-key' ) || '' ) : '',
				sample: row && row.querySelector( '[data-cbc-sample]' )
					? ( row.querySelector( '[data-cbc-sample]' ).getAttribute( 'data-cbc-sample' ) || '' )
					: '',
			};
		} );

		return found;
	}

	function stockMeta() {
		if ( window.cbcStockMeta && typeof window.cbcStockMeta === 'object' ) {
			return window.cbcStockMeta;
		}

		const node = document.getElementById( 'cbc-stock-meta' );

		if ( ! node ) {
			return { uniques: {}, kinds: {} };
		}

		try {
			return JSON.parse( node.textContent || '{}' );
		} catch ( e ) {
			return { uniques: {}, kinds: {} };
		}
	}

	function classifyValues( values ) {
		const nums = [];

		for ( let i = 0; i < values.length; i++ ) {
			const value = String( values[ i ] || '' ).trim();

			if ( ! value ) {
				continue;
			}

			if ( ! /^-?\d+(?:[.,]\d+)?$/.test( value ) ) {
				return 'values';
			}

			nums.push( parseFloat( value.replace( ',', '.' ) ) );
		}

		if ( ! nums.length ) {
			return 'values';
		}

		return Math.max.apply( null, nums ) > 4 ? 'quantity' : 'values';
	}

	function supplierSlug() {
		const meta = stockMeta();

		if ( meta.slug ) {
			return String( meta.slug );
		}

		const el = card();

		if ( el && el.dataset.cbcSupplier ) {
			return el.dataset.cbcSupplier;
		}

		const radio = document.querySelector( 'input[name="cbc_supplier"]:checked' );

		return radio ? radio.value : '';
	}

	function isKnownField( key, name ) {
		return key === name || key.slice( -name.length - 1 ) === '.' + name;
	}

	function stockProfile( fieldKey ) {
		const src  = stockSource();
		const key  = fieldKey === undefined ? ( src ? src.key : '' ) : fieldKey;
		const slug = supplierSlug();

		if ( 'asbis' === slug && isKnownField( key, 'AVAIL' ) ) {
			return {
				kind: 'quantity',
				hint: 'ASBIS u AVAIL šalje broj komada. Preporuka: upisati broj komada. 0 znači nema na zalihi.',
			};
		}

		if ( 'microline' === slug && isKnownField( key, 'quantityAvailable' ) ) {
			return {
				kind: 'quantity',
				hint: 'Microline u quantityAvailable šalje broj komada. Preporuka: upisati broj komada. 0 i -1 znače da nema raspoloživog broja.',
			};
		}

		if ( 'microline' === slug && isKnownField( key, 'availability' ) ) {
			return {
				kind: 'values',
				skipPrefill: true,
				hint: 'Ovo nije broj komada, nego tekst (Enough, By order). Zalihu veži na quantityAvailable.',
			};
		}

		if ( 'msan' === slug && isKnownField( key, 'ProductAvailability' ) ) {
			return {
				kind: 'values',
				rows: [
					[ '0', 'outofstock' ],
					[ '1', 'instock' ],
					[ '2', 'instock' ],
					[ '3', 'instock' ],
					[ '4', 'instock' ],
				],
				hint: 'MSAN šalje šifre 0–4, ne broj komada. Preporuka: vlastite šifre. 0 = nema na zalihi, 1–4 = na zalihi.',
			};
		}

		if ( 'also' === slug && isKnownField( key, 'Status' ) ) {
			return {
				kind: 'values',
				hint: 'ALSO u Status šalje tekst raspoloživosti, ne broj komada. Preporuka: vlastite šifre.',
			};
		}

		return null;
	}

	function isSaved() {
		const el = card();

		return !!( el && el.dataset.cbcStockSaved === '1' );
	}

	function detectKind() {
		const profile = stockProfile();

		if ( profile ) {
			return profile.kind;
		}

		const src  = stockSource();
		const meta = stockMeta();
		const key  = src ? src.key : '';

		if ( key && meta.kinds && meta.kinds[ key ] ) {
			return meta.kinds[ key ];
		}

		const extras = key && meta.uniques && meta.uniques[ key ] ? meta.uniques[ key ] : [];
		const sample = src && src.sample ? [ src.sample ] : [];

		return classifyValues( extras.concat( sample ) );
	}

	function writeIntro() {
		const intro = document.getElementById( 'cbc-stock-intro' );

		if ( ! intro ) {
			return;
		}

		const profile = stockProfile();

		if ( profile && profile.hint ) {
			intro.textContent = profile.hint;
			return;
		}

		intro.textContent = 'quantity' === detectKind()
			? 'Ovo polje izgleda kao broj komada. Zadano je upisati količinu. 0 znači nema na zalihi. Uvoz kasnije koristi ovaj izbor.'
			: 'Ovo polje nije broj komada. Vrijednosti iz uzorka idu u tablicu. Ako vrijednost nije u tablici, uvoz stavlja nema na zalihi.';
	}

	function defaultMode() {
		const profile = stockProfile();

		if ( profile ) {
			return profile.kind === 'quantity' ? 'qty' : 'values';
		}

		return detectKind() === 'quantity' ? 'qty' : 'values';
	}

	function selectedMode() {
		const el      = card();
		const checked = el && el.querySelector( 'input[name="cbc_stock_mode"]:checked' );

		return checked ? checked.value : 'qty';
	}

	function reflectMode() {
		const el     = card();
		const mode   = selectedMode();
		const valBox = el && el.querySelector( '[data-cbc-stock-values]' );
		const kindIn = document.getElementById( 'cbc-stock-kind' );
		const kind   = mode === 'values' ? 'values' : 'quantity';

		if ( ! el ) {
			return;
		}

		el.dataset.cbcStockKind = kind;

		if ( kindIn ) {
			kindIn.value = kind;
		}

		if ( valBox ) {
			valBox.hidden = mode !== 'values';
		}
	}

	function applyMode( mode ) {
		const el = card();

		if ( ! el ) {
			return;
		}

		mode = mode === 'status' || mode === 'values' ? mode : 'qty';

		el.querySelectorAll( 'input[name="cbc_stock_mode"]' ).forEach( function ( input ) {
			input.disabled = false;
			input.checked  = input.value === mode;
		} );

		reflectMode();

		if ( mode === 'values' ) {
			prefillValues();
		}
	}

	function defaultStatus( value ) {
		const key = String( value || '' ).toLowerCase();

		if ( [ 'raspoloživo', 'raspolozivo', 'dostupno', 'available', 'in stock', 'na zalihi' ].indexOf( key ) !== -1 ) {
			return 'instock';
		}

		if ( [ 'na upit', 'po narudžbi', 'po narudzbi', 'on request', 'backorder' ].indexOf( key ) !== -1 ) {
			return 'onbackorder';
		}

		if ( [ 'nema', 'nema na zalihi', 'nedostupno', 'out of stock', '0' ].indexOf( key ) !== -1 ) {
			return 'outofstock';
		}

		return 'instock';
	}

	function prefillValues() {
		const tbody   = document.getElementById( 'cbc-stock-value-rows' );
		const profile = stockProfile();

		if ( ! tbody || ( profile && profile.skipPrefill ) ) {
			return;
		}

		const src  = stockSource();
		const meta = stockMeta();
		const key  = src ? src.key : '';
		const vals = profile && profile.rows
			? profile.rows
			: ( key && meta.uniques && meta.uniques[ key ] ? meta.uniques[ key ] : [] );

		if ( ! vals.length ) {
			return;
		}

		const filled = tbody.querySelectorAll( 'input[type="text"]' );
		const hasVal = Array.prototype.some.call( filled, function ( input ) {
			return input.value.trim() !== '';
		} );

		if ( hasVal && ( isSaved() || ! ( profile && profile.rows ) ) ) {
			return;
		}

		tbody.innerHTML = '';
		vals.forEach( function ( value ) {
			if ( Array.isArray( value ) ) {
				addRow( String( value[ 0 ] ), value[ 1 ] );
				return;
			}

			addRow( String( value ), defaultStatus( value ) );
		} );
	}

	function syncVisibility( scroll ) {
		const el = card();

		if ( ! el ) {
			return;
		}

		const show = hasStockTarget();
		el.hidden  = ! show;

		if ( ! show ) {
			return;
		}

		writeIntro();

		if ( ! isSaved() && ! el._cbcStockTouched ) {
			applyMode( defaultMode() );
		} else {
			reflectMode();
		}

		if ( scroll && show ) {
			el.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}
	}

	function paintTips() {
		const rows = document.querySelectorAll( '#cbc-field-rows tr[data-field-key]' );

		rows.forEach( function ( row ) {
			const name = row.querySelector( '.cdc-field-table__source-name' );

			if ( ! name ) {
				return;
			}

			const profile  = stockProfile( row.getAttribute( 'data-field-key' ) || '' );
			const existing = name.querySelector( '.help' );

			if ( ! profile || ! profile.hint ) {
				if ( existing ) {
					existing.remove();
				}

				return;
			}

			if ( existing ) {
				existing.setAttribute( 'data-tooltip', profile.hint );
				existing.setAttribute( 'aria-label', profile.hint );
				return;
			}

			const button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'help dashicons dashicons-editor-help';
			button.setAttribute( 'data-tooltip', profile.hint );
			button.setAttribute( 'aria-label', profile.hint );
			button.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				event.stopPropagation();
			} );
			name.appendChild( button );
		} );
	}

	function syncMode() {
	}

	function addRow( value, status ) {
		const tbody = document.getElementById( 'cbc-stock-value-rows' );
		const tpl   = document.getElementById( 'cbc-stock-value-row' );

		if ( ! tbody || ! tpl ) {
			return;
		}

		const html = tpl.innerHTML.replace( /__i__/g, String( Date.now() ) + Math.random().toString( 16 ).slice( 2 ) );
		tbody.insertAdjacentHTML( 'beforeend', html );

		const row = tbody.lastElementChild;

		if ( ! row ) {
			return;
		}

		const input  = row.querySelector( 'input[type="text"]' );
		const select = row.querySelector( 'select' );

		if ( input && value ) {
			input.value = value;
		}

		if ( select && status ) {
			select.value = status;
		}
	}

	function bind() {
		const el = card();

		if ( ! el || el._cbcStockBound ) {
			return;
		}

		el._cbcStockBound = true;

		el.addEventListener( 'change', function ( e ) {
			if ( e.target && e.target.name === 'cbc_stock_mode' ) {
				reflectMode();

				if ( e.target.value === 'values' ) {
					prefillValues();
				}

				el._cbcStockTouched = true;
				return;
			}

			if ( e.target && e.target.name && e.target.name.indexOf( 'cbc_stock_values' ) === 0 ) {
				el._cbcStockTouched = true;
			}
		} );

		el.addEventListener( 'input', function ( e ) {
			if ( e.target && e.target.name && e.target.name.indexOf( 'cbc_stock_values' ) === 0 ) {
				el._cbcStockTouched = true;
			}
		} );

		el.addEventListener( 'click', function ( e ) {
			const add = e.target.closest( '[data-cbc-stock-add]' );

			if ( add ) {
				e.preventDefault();
				el._cbcStockTouched = true;
				addRow();
				return;
			}

			const remove = e.target.closest( '[data-cbc-stock-remove]' );

			if ( ! remove ) {
				return;
			}

			e.preventDefault();
			el._cbcStockTouched = true;

			const row   = remove.closest( 'tr' );
			const tbody = document.getElementById( 'cbc-stock-value-rows' );
			const count = tbody ? tbody.querySelectorAll( 'tr' ).length : 0;

			if ( row && tbody && count > 1 ) {
				row.remove();
				return;
			}

			if ( row ) {
				row.querySelectorAll( 'input[type="text"]' ).forEach( function ( input ) {
					input.value = '';
				} );
			}
		} );

		document.addEventListener( 'change', function ( e ) {
			if ( e.target && e.target.matches( '#cbc-field-rows select[name*="[woo]"], #cbc-field-rows input[type="hidden"][name*="[woo]"]' ) ) {
				syncVisibility( e.target.value === 'stock' );
			}
		} );

		syncVisibility();
		paintTips();
		syncMode();
	}

	window.cbcStockCard = {
		bind: bind,
		addRow: addRow,
		reflect: reflectMode,
		paintTips: paintTips,
		sync: function ( scroll ) {
			syncVisibility( !! scroll );
		},
		setMeta: function ( meta ) {
			window.cbcStockMeta = meta || { uniques: {}, kinds: {} };

			const el = card();

			if ( el && meta && meta.slug ) {
				el.dataset.cbcSupplier = String( meta.slug );
			}

			syncVisibility( false );
			paintTips();
		},
	};

	bind();
} )();

( function () {
	'use strict';

	document.addEventListener( 'click', function ( e ) {
		const row = e.target.closest( '.cdc-data-table tbody tr.is-clickable[data-href]' );

		if ( ! row ) {
			return;
		}

		if ( e.target.closest( 'a, button, input, label, .cdc-data-table__checkbox, .cdc-data-table__actions' ) ) {
			return;
		}

		if ( window.getSelection && String( window.getSelection() ).length > 0 ) {
			return;
		}

		const url = row.getAttribute( 'data-href' );

		if ( ! url ) {
			return;
		}

		if ( e.metaKey || e.ctrlKey ) {
			window.open( url, '_blank' );
			return;
		}

		window.location.href = url;
	} );
} )();

( function () {
	'use strict';

	function supplierTable( bar ) {
		let node = bar.nextElementSibling;

		while ( node ) {
			if ( node.matches && node.matches( 'table.cdc-data-table' ) ) {
				return node;
			}

			const found = node.querySelector && node.querySelector( 'table.cdc-data-table' );

			if ( found ) {
				return found;
			}

			node = node.nextElementSibling;
		}

		return null;
	}

	function bindSupplierFilterBar( bar ) {
		const table = supplierTable( bar );

		if ( ! table || ! window.cbcDropdown ) {
			return;
		}

		const dropdown = bar.querySelector( '[data-supplier-filter]' );
		const search   = bar.querySelector( '.cdc-search input' );
		const rows     = table.querySelectorAll( 'tbody tr.is-clickable' );
		const empty    = table.querySelector( 'tbody tr.cdc-data-table__filter-empty' );
		const allBox   = table.querySelector( '[data-supplier-check-all]' );
		const bulk     = bar.querySelector( '[data-supplier-bulk]' );
		const pauseDlg = document.getElementById( 'cbc-bulk-pause' );
		const deleteDlg = document.getElementById( 'cbc-bulk-delete' );
		let filter     = 'all';

		function boxes( onlyVisible ) {
			return Array.prototype.filter.call( rows, function ( row ) {
				return ! onlyVisible || ! row.hidden;
			} ).map( function ( row ) {
				return row.querySelector( '[data-supplier-check]' );
			} ).filter( Boolean );
		}

		function chosen() {
			return boxes( true ).filter( function ( box ) {
				return box.checked;
			} );
		}

		function syncChecks() {
			const visible = boxes( true );
			const picked  = chosen();

			if ( allBox ) {
				allBox.checked = visible.length > 0 && picked.length === visible.length;
				allBox.indeterminate = picked.length > 0 && picked.length < visible.length;
			}

			if ( bulk ) {
				bulk.hidden = picked.length < 1;
			}
		}

		function apply() {
			const query = search ? search.value.trim().toLowerCase() : '';
			let visible = 0;

			rows.forEach( function ( row ) {
				const status   = ( row.getAttribute( 'data-status' ) || '' ).toLowerCase();
				const name     = ( row.getAttribute( 'data-name' ) || '' ).toLowerCase();
				const statusOk = 'all' === filter || status === filter;
				const searchOk = '' === query || name.indexOf( query ) !== -1;
				const show     = statusOk && searchOk;

				row.hidden = ! show;

				if ( show ) {
					visible += 1;
				} else {
					const box = row.querySelector( '[data-supplier-check]' );

					if ( box ) {
						box.checked = false;
					}
				}
			} );

			if ( empty ) {
				empty.hidden = visible > 0;
			}

			syncChecks();
		}

		function names( list ) {
			return list.map( function ( box ) {
				const row = box.closest( 'tr' );

				return row ? row.getAttribute( 'data-name' ) || box.value : box.value;
			} ).join( ', ' );
		}

		function fill( dialog, list ) {
			const holder = dialog.querySelector( '[data-supplier-fields]' );
			const line   = dialog.querySelector( '[data-supplier-names]' );

			if ( holder ) {
				holder.replaceChildren();
				list.forEach( function ( box ) {
					const input = document.createElement( 'input' );

					input.type = 'hidden';
					input.name = 'cbc_suppliers[]';
					input.value = box.value;
					holder.appendChild( input );
				} );
			}

			if ( line ) {
				line.textContent = names( list );
			}
		}

		function openDialog( dialog ) {
			const list = chosen();

			if ( ! dialog || list.length < 1 ) {
				return;
			}

			fill( dialog, list );

			if ( typeof dialog.showModal === 'function' ) {
				dialog.showModal();
			}
		}

		if ( dropdown ) {
			dropdown.addEventListener( 'click', function ( e ) {
				const trigger = e.target.closest( '.cdc-dropdown__trigger' );

				if ( trigger ) {
					e.preventDefault();
					e.stopPropagation();
					const open = dropdown.classList.contains( 'is-open' );

					window.cbcDropdown.close( dropdown );

					if ( ! open ) {
						dropdown.classList.add( 'is-open' );
						trigger.setAttribute( 'aria-expanded', 'true' );
						window.cbcDropdown.place( dropdown );
					}

					return;
				}

				const option = e.target.closest( '.cdc-dropdown__option' );

				if ( ! option ) {
					return;
				}

				filter = option.getAttribute( 'data-filter' ) || 'all';
				dropdown.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( other ) {
					const on = other === option;

					other.classList.toggle( 'is-selected', on );
					other.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				} );

				const text = dropdown.querySelector( '.cdc-dropdown__trigger-text' );

				if ( text ) {
					text.textContent = option.textContent.trim();
				}

				window.cbcDropdown.close( dropdown );
				apply();
			} );
		}

		if ( search ) {
			search.addEventListener( 'input', apply );
		}

		if ( allBox ) {
			allBox.addEventListener( 'change', function () {
				boxes( true ).forEach( function ( box ) {
					box.checked = allBox.checked;
				} );
				syncChecks();
			} );
		}

		table.addEventListener( 'change', function ( e ) {
			if ( e.target && e.target.matches( '[data-supplier-check]' ) ) {
				syncChecks();
			}
		} );

		const pauseBtn = bar.querySelector( '[data-supplier-pause]' );
		const deleteBtn = bar.querySelector( '[data-supplier-delete]' );

		if ( pauseBtn ) {
			pauseBtn.addEventListener( 'click', function () {
				openDialog( pauseDlg );
			} );
		}

		if ( deleteBtn ) {
			deleteBtn.addEventListener( 'click', function () {
				openDialog( deleteDlg );
			} );
		}

		document.querySelectorAll( '[data-supplier-dialog-close]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				const dialog = button.closest( 'dialog' );

				if ( dialog ) {
					dialog.close();
				}
			} );
		} );
	}

	document.querySelectorAll( '[data-supplier-tools]' ).forEach( bindSupplierFilterBar );

	document.addEventListener( 'click', function ( e ) {
		if ( e.target.closest( '[data-supplier-filter]' ) ) {
			return;
		}

		document.querySelectorAll( '[data-supplier-filter].is-open' ).forEach( function ( dropdown ) {
			window.cbcDropdown.close( dropdown );
		} );
	} );
} )();

( function () {
	'use strict';

	const form = document.querySelector( '.cdc-logs__tools' );

	if ( ! form || ! window.cbcDropdown ) {
		return;
	}

	form.addEventListener( 'click', function ( e ) {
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

		if ( ! option ) {
			return;
		}

		const dropdown    = option.closest( '.cdc-dropdown' );
		const menu        = option.closest( '.cdc-dropdown__menu' );
		const hiddenInput = dropdown && dropdown.querySelector( 'input[type="hidden"]' );
		const triggerText = dropdown && dropdown.querySelector( '.cdc-dropdown__trigger-text' );
		const nextValue   = option.dataset.value || '0';
		const prevValue   = hiddenInput ? hiddenInput.value : '';

		if ( menu ) {
			menu.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( o ) {
				o.classList.remove( 'is-selected' );
				o.setAttribute( 'aria-selected', 'false' );
			} );
		}

		option.classList.add( 'is-selected' );
		option.setAttribute( 'aria-selected', 'true' );

		if ( hiddenInput ) {
			hiddenInput.value = nextValue;
		}

		if ( triggerText ) {
			triggerText.textContent = option.textContent.trim();
		}

		if ( dropdown ) {
			window.cbcDropdown.close( dropdown );
		}

		if ( nextValue !== prevValue ) {
			form.submit();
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
} )();

( function () {
	'use strict';

	function emptyLabel( nameEl ) {
		return ( nameEl && nameEl.getAttribute( 'data-empty' ) ) || 'Nije odabrana datoteka';
	}

	function syncFilePicker( input ) {
		const wrap = input.closest( '.cdc-form-file' );

		if ( ! wrap ) {
			return;
		}

		const nameEl = wrap.querySelector( '.cdc-form-file__name' );
		const remove = wrap.querySelector( '.cdc-form-file-remove' );
		const file   = input.files && input.files[ 0 ];
		const stored = nameEl ? ( nameEl.getAttribute( 'data-stored' ) || '' ) : '';

		if ( nameEl ) {
			nameEl.textContent = file ? file.name : ( stored || emptyLabel( nameEl ) );
		}

		wrap.classList.toggle( 'has-file', !! file || '' !== stored );

		if ( remove ) {
			remove.hidden = ! file;
		}
	}

	document.addEventListener( 'change', function ( e ) {
		if ( e.target.classList.contains( 'cdc-form-file-input' ) ) {
			syncFilePicker( e.target );
		}
	} );

	document.addEventListener( 'click', function ( e ) {
		const remove = e.target.closest( '.cdc-form-file-remove' );

		if ( ! remove ) {
			return;
		}

		e.preventDefault();

		const wrap  = remove.closest( '.cdc-form-file' );
		const input = wrap && wrap.querySelector( '.cdc-form-file-input' );

		if ( ! input ) {
			return;
		}

		input.value = '';
		syncFilePicker( input );
	} );
} )();

/**
 * The choice of suppliers that work after a downgrade: none up to the plan's slots. It opens on its own
 * until the shop closes or saves it, and from the notice or the supplier's settings.
 */
( function () {
	'use strict';

	const dialog = document.getElementById( 'cbc-slots' );

	if ( ! dialog || typeof dialog.showModal !== 'function' ) {
		return;
	}

	const max   = parseInt( dialog.getAttribute( 'data-cbc-slots-max' ), 10 ) || 0;
	const boxes = Array.prototype.slice.call( dialog.querySelectorAll( 'input[name="cbc_keep[]"]' ) );
	const count = dialog.querySelector( '[data-cbc-slots-count]' );
	const save  = dialog.querySelector( '[data-cbc-slots-save]' );

	function sync() {
		const chosen = boxes.filter( function ( box ) {
			return box.checked;
		} ).length;

		boxes.forEach( function ( box ) {
			box.disabled = ! box.checked && chosen >= max;
			box.closest( '.cdc-pick__option' ).classList.toggle( 'is-disabled', box.disabled );
		} );

		save.textContent = save.getAttribute( chosen ? 'data-text' : 'data-none' );

		if ( count ) {
			count.textContent = count.getAttribute( 'data-text' ).replace( '%1$s', chosen ).replace( '%2$s', max );
		}
	}

	dialog.addEventListener( 'change', sync );

	dialog.addEventListener( 'click', function ( e ) {
		if ( e.target === dialog ) {
			dialog.close();
		}
	} );

	dialog.addEventListener( 'close', function () {
		if ( ! dialog.hasAttribute( 'data-cbc-slots-auto' ) ) {
			return;
		}

		const body = new FormData();

		body.append( 'action', 'cbc_slots_seen' );
		body.append( 'nonce', dialog.getAttribute( 'data-nonce' ) );
		dialog.removeAttribute( 'data-cbc-slots-auto' );

		window.fetch( dialog.getAttribute( 'data-cbc-slots-seen' ), { method: 'POST', body: body, credentials: 'same-origin' } );
	} );

	document.addEventListener( 'click', function ( e ) {
		if ( e.target.closest( '[data-cbc-slots-open]' ) ) {
			e.preventDefault();
			sync();
			dialog.showModal();
		} else if ( e.target.closest( '[data-cbc-slots-close]' ) ) {
			dialog.close();
		}
	} );

	sync();

	if ( dialog.hasAttribute( 'data-cbc-slots-auto' ) ) {
		dialog.showModal();
	}
} )();

( function () {
	const toggle = document.querySelector( '[data-cbc-loose-toggle]' );
	const panel  = document.getElementById( 'cbc-loose' );
	const label  = toggle && toggle.querySelector( '[data-cbc-loose-label]' );

	if ( ! toggle || ! panel || ! label ) {
		return;
	}

	toggle.addEventListener( 'click', function () {
		const open = panel.hidden;

		panel.hidden = ! open;
		toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		label.textContent = open ? toggle.getAttribute( 'data-cbc-loose-hide' ) : toggle.getAttribute( 'data-cbc-loose-show' );
	} );
} )();

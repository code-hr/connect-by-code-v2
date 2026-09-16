/**
 * Admin chrome for Connect by CODE screens.
 *
 * WordPress / Chromium start a View Transition on in-admin navigation.
 * A full page load skips it and logs: AbortError: Transition was skipped.
 */
( function () {
	'use strict';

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

		if ( menu ) {
			menu.style.maxHeight = '';
		}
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

		menu.style.maxHeight = '';

		const gap        = 4;
		const edge       = 32;
		const rect       = trigger.getBoundingClientRect();
		const menuHeight = menu.offsetHeight;
		const spaceBelow = Math.max( 0, window.innerHeight - rect.bottom - gap - edge );
		const spaceAbove = Math.max( 0, rect.top - gap - edge );
		const dropUp     = spaceBelow < menuHeight && spaceAbove > spaceBelow;
		const available  = dropUp ? spaceAbove : spaceBelow;
		const cssMax     = parseFloat( window.getComputedStyle( menu ).maxHeight );
		const cap        = Number.isFinite( cssMax ) ? cssMax : available;

		dropdown.classList.toggle( 'is-drop-up', dropUp );
		menu.style.maxHeight = Math.max( 0, Math.min( available, cap ) ) + 'px';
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

	function detectKind() {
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

	function applyKind( kind ) {
		const el      = card();
		const qtyBox  = el && el.querySelector( '[data-cbc-stock-quantity]' );
		const valBox  = el && el.querySelector( '[data-cbc-stock-values]' );
		const kindIn  = document.getElementById( 'cbc-stock-kind' );
		const valMode = el && el.querySelector( '[data-cbc-stock-values-mode]' );

		if ( ! el ) {
			return;
		}

		kind = kind === 'quantity' ? 'quantity' : 'values';
		el.dataset.cbcStockKind = kind;

		if ( kindIn ) {
			kindIn.value = kind;
		}

		if ( qtyBox ) {
			qtyBox.hidden = kind !== 'quantity';
			qtyBox.querySelectorAll( 'input[name="cbc_stock_mode"]' ).forEach( function ( input ) {
				input.disabled = kind !== 'quantity';
			} );
		}

		if ( valBox ) {
			valBox.hidden = kind !== 'values';
		}

		if ( valMode ) {
			valMode.disabled = kind !== 'values';
		}

		if ( kind === 'values' ) {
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
		const tbody = document.getElementById( 'cbc-stock-value-rows' );
		const src   = stockSource();
		const meta  = stockMeta();
		const key   = src ? src.key : '';
		const vals  = key && meta.uniques && meta.uniques[ key ] ? meta.uniques[ key ] : [];

		if ( ! tbody || ! vals.length ) {
			return;
		}

		const filled = tbody.querySelectorAll( 'input[type="text"]' );
		const hasVal = Array.prototype.some.call( filled, function ( input ) {
			return input.value.trim() !== '';
		} );

		if ( hasVal ) {
			return;
		}

		tbody.innerHTML = '';
		vals.forEach( function ( value ) {
			addRow( String( value ), defaultStatus( value ) );
		} );
	}

	function syncVisibility() {
		const el = card();

		if ( ! el ) {
			return;
		}

		const show = hasStockTarget();
		el.hidden = ! show;

		if ( show ) {
			applyKind( detectKind() );
		}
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
				syncMode();
			}
		} );

		el.addEventListener( 'click', function ( e ) {
			const add = e.target.closest( '[data-cbc-stock-add]' );

			if ( add ) {
				e.preventDefault();
				addRow();
				return;
			}

			const remove = e.target.closest( '[data-cbc-stock-remove]' );

			if ( ! remove ) {
				return;
			}

			e.preventDefault();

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
			if ( e.target && e.target.matches( '#cbc-field-rows select[name*="[woo]"]' ) ) {
				syncVisibility();
			}
		} );

		syncVisibility();
		syncMode();
	}

	window.cbcStockCard = {
		bind: bind,
		sync: function () {
			syncVisibility();
		},
		setMeta: function ( meta ) {
			window.cbcStockMeta = meta || { uniques: {}, kinds: {} };
			syncVisibility();
		},
	};

	bind();
} )();

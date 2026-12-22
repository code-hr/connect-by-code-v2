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

		if ( ! url.searchParams.has( 'cbc_slots' ) && ! url.searchParams.has( 'cbc_slots_error' ) && ! url.searchParams.has( 'cbc_catalog' ) ) {
			return;
		}

		url.searchParams.delete( 'cbc_catalog' );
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

	// ── Shared custom dropdown (.cdc-dropdown) ───────────────────────────────
	// An open list floats over the page (position: fixed, at its trigger), so no scrolling or clipping parent
	// (a dialog's scrolling fields) cuts it off or grows a scrollbar; it stays in its dropdown, so every
	// screen's own click and keyboard handlers keep working. Only one list is open at a time, wherever it is.

	const MENU_STYLE = [ 'position', 'left', 'right', 'top', 'bottom', 'width', 'minWidth', 'maxWidth', 'maxHeight' ];

	function resetMenu( dropdown ) {
		const menu = dropdown && dropdown.querySelector( '.cdc-dropdown__menu' );

		if ( menu ) {
			MENU_STYLE.forEach( function ( key ) {
				menu.style[ key ] = '';
			} );
		}
	}

	function closeCdcDropdown( dropdown ) {
		if ( ! dropdown ) {
			return;
		}

		dropdown.classList.remove( 'is-open', 'is-drop-up' );
		resetMenu( dropdown );

		const trigger = dropdown.querySelector( '.cdc-dropdown__trigger' );

		if ( trigger ) {
			trigger.setAttribute( 'aria-expanded', 'false' );
		}
	}

	function closeAll( except, within ) {
		( within || document ).querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( open ) {
			if ( open !== except && ! open.contains( except ) ) {
				closeCdcDropdown( open );
			}
		} );
	}

	// The nearest parent that cuts off what overflows it (a scrolling dialog body, a table…).
	function clipper( element ) {
		for ( let node = element.parentElement; node && node !== document.body; node = node.parentElement ) {
			const style = window.getComputedStyle( node );

			if ( /(auto|scroll|hidden|clip)/.test( style.overflowY + style.overflowX ) ) {
				return node;
			}
		}

		return null;
	}

	function placeCdcDropdown( dropdown ) {
		if ( ! dropdown ) {
			return;
		}

		const trigger = dropdown.querySelector( '.cdc-dropdown__trigger' );
		const menu    = dropdown.querySelector( '.cdc-dropdown__menu' );

		if ( ! dropdown.classList.contains( 'is-open' ) ) {
			dropdown.classList.remove( 'is-drop-up' );
			resetMenu( dropdown );
			return;
		}

		if ( ! trigger || ! menu ) {
			return;
		}

		const rect = trigger.getBoundingClientRect();
		const box  = clipper( dropdown );
		const view = box ? box.getBoundingClientRect() : null;

		// The trigger scrolled out of sight (page or its scrolling parent): the list closes with it.
		if ( rect.bottom < 0 || rect.top > window.innerHeight || ( view && ( rect.bottom < view.top || rect.top > view.bottom ) ) || ( 0 === rect.width && 0 === rect.height ) ) {
			closeCdcDropdown( dropdown );
			return;
		}

		MENU_STYLE.forEach( function ( key ) {
			menu.style[ key ] = '';
		} );

		// As wide as the dropdown; wider only where the screen's CSS allows it (max-width) for long one-line options.
		const cssWide = parseFloat( window.getComputedStyle( menu ).maxWidth );

		menu.style.position = 'fixed';
		menu.style.right    = 'auto';
		menu.style.left     = rect.left + 'px';
		menu.style.width    = rect.width + 'px';
		menu.style.minWidth = rect.width + 'px';

		const room  = Math.max( rect.width, window.innerWidth - rect.left - 16 );
		const wide  = Number.isFinite( cssWide ) && cssWide > rect.width && menu.scrollWidth > rect.width + 1
			? Math.min( menu.scrollWidth + 2, cssWide, room )
			: rect.width;

		menu.style.width    = wide + 'px';
		menu.style.maxWidth = wide + 'px';

		const gap        = 4;
		const edge       = 16;
		const menuHeight = menu.scrollHeight;
		const spaceBelow = Math.max( 0, window.innerHeight - rect.bottom - gap - edge );
		const spaceAbove = Math.max( 0, rect.top - gap - edge );
		const dropUp     = spaceBelow < menuHeight && spaceAbove > spaceBelow;
		const available  = dropUp ? spaceAbove : spaceBelow;
		const cssMax     = parseFloat( window.getComputedStyle( menu ).maxHeight );
		const cap        = Number.isFinite( cssMax ) ? Math.min( cssMax, available ) : available;

		dropdown.classList.toggle( 'is-drop-up', dropUp );
		menu.style.top       = dropUp ? 'auto' : rect.bottom + gap + 'px';
		menu.style.bottom    = dropUp ? window.innerHeight - rect.top + gap + 'px' : 'auto';
		menu.style.maxHeight = Math.max( 0, cap ) + 'px';

		// A transformed parent makes "fixed" relative to itself: move the list by what is off.
		const real = menu.getBoundingClientRect();
		const dx   = real.left - rect.left;

		if ( Math.abs( dx ) > 0.5 ) {
			menu.style.left = rect.left - dx + 'px';
		}

		if ( ! dropUp && Math.abs( real.top - ( rect.bottom + gap ) ) > 0.5 ) {
			menu.style.top = rect.bottom + gap - ( real.top - ( rect.bottom + gap ) ) + 'px';
		}
	}

	function replaceOpenDropdowns() {
		document.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( placeCdcDropdown );
	}

	// Whatever code opens a dropdown (each screen has its own), the shared rules follow: the other list
	// closes and this one is placed; a closed one loses its placement.
	const openNow = new WeakSet();

	new MutationObserver( function ( records ) {
		records.forEach( function ( record ) {
			const dropdown = record.target;

			if ( ! dropdown.classList || ! dropdown.classList.contains( 'cdc-dropdown' ) ) {
				return;
			}

			const open = dropdown.classList.contains( 'is-open' );

			if ( open && ! openNow.has( dropdown ) ) {
				openNow.add( dropdown );
				closeAll( dropdown );
				placeCdcDropdown( dropdown );

				const trigger = dropdown.querySelector( '.cdc-dropdown__trigger' );

				if ( trigger ) {
					trigger.setAttribute( 'aria-expanded', 'true' );
				}
			} else if ( ! open && openNow.has( dropdown ) ) {
				openNow.delete( dropdown );
				resetMenu( dropdown );
			}
		} );
	} ).observe( document.documentElement, { attributes: true, attributeFilter: [ 'class' ], subtree: true } );

	// A click outside every open list closes it (before the screen's own handlers, which may stop the click).
	document.addEventListener( 'pointerdown', function ( event ) {
		const target = event.target instanceof Element ? event.target : null;

		closeAll( target ? target.closest( '.cdc-dropdown' ) : null );
	}, true );

	// Escape closes the open list first; only the next Escape reaches the dialog.
	window.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' !== event.key ) {
			return;
		}

		const open = document.querySelectorAll( '.cdc-dropdown.is-open' );

		if ( ! open.length ) {
			return;
		}

		event.preventDefault();
		event.stopPropagation();

		open.forEach( function ( dropdown ) {
			const trigger = dropdown.querySelector( '.cdc-dropdown__trigger' );

			closeCdcDropdown( dropdown );

			if ( trigger && dropdown.contains( document.activeElement ) ) {
				trigger.focus( { preventScroll: true } );
			}
		} );
	}, true );

	// A dialog that closes takes its lists with it.
	document.addEventListener( 'close', function ( event ) {
		if ( event.target instanceof Element ) {
			closeAll( null, event.target );
		}
	}, true );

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

/**
 * Connect by CODE. admin screens: notices, dropdowns, the supplier table (search, filter, bulk
 * actions, run now) and progress of running cycles. Vanilla JS; data from wp_localize_script (cbcAdmin).
 */
( function () {
	'use strict';

	const cfg = window.cbcAdmin || {};

	function post( action, data ) {
		const body = new URLSearchParams( { action: action, nonce: cfg.nonce || '' } );

		Object.keys( data || {} ).forEach( function ( key ) {
			[].concat( data[ key ] ).forEach( function ( value ) {
				body.append( Array.isArray( data[ key ] ) ? key + '[]' : key, value );
			} );
		} );

		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json().catch( function () {
					return { success: false, data: {} };
				} );
			} )
			.then( function ( json ) {
				if ( ! json.success ) {
					throw new Error( ( json.data && json.data.message ) || cfg.error );
				}

				return json.data;
			} );
	}

	cfg.post = post;

	/* An element with attributes and children (nodes or text; 0 is a value to show, only a missing child is nothing). */
	cfg.el = function ( tag, attrs, children ) {
		const out = document.createElement( tag );

		Object.keys( attrs || {} ).forEach( ( key ) => out.setAttribute( key, attrs[ key ] ) );
		[].concat( undefined === children || null === children ? [] : children ).forEach( ( child ) => out.append( child instanceof Node ? child : String( child ) ) );

		return out;
	};

	/* Flags of a redirect are shown once: a reload does not show them again. */
	( function () {
		const url = new URL( window.location.href );

		[ 'cbc_done', 'cbc_count' ].forEach( ( key ) => url.searchParams.delete( key ) );
		window.history.replaceState( null, '', url.toString() );
	} )();

	/* Alerts: the close button sits in the alert it closes. */
	document.addEventListener( 'click', function ( event ) {
		const close = event.target.closest( '[data-cbc-alert-close]' );

		if ( close ) {
			close.parentElement.hidden = true;
		}
	} );

	/* A filter form marked data-cbc-autosubmit reloads as soon as one of its dropdowns changes. */
	document.addEventListener( 'cbc-select', function ( event ) {
		const filter = event.target.closest( 'form[data-cbc-autosubmit]' );

		if ( filter ) {
			filter.submit();
		}
	} );

	/* Dropdowns: [data-cbc-dropdown] with an optional hidden input; emits cbc-select on the dropdown. */
	function closeDropdowns( except ) {
		document.querySelectorAll( '[data-cbc-dropdown].is-open' ).forEach( function ( dropdown ) {
			if ( dropdown !== except ) {
				dropdown.classList.remove( 'is-open', 'is-drop-up' );
				dropdown.querySelector( '[data-cbc-dropdown-trigger]' ).setAttribute( 'aria-expanded', 'false' );
			}
		} );
	}

	function placeDropdown( dropdown ) {
		const rect = dropdown.querySelector( '[data-cbc-dropdown-trigger]' ).getBoundingClientRect();
		const menu = dropdown.querySelector( '[role="listbox"]' );
		const below = window.innerHeight - rect.bottom - 36;

		dropdown.classList.toggle( 'is-drop-up', below < menu.offsetHeight && rect.top > below );
	}

	document.addEventListener( 'click', function ( event ) {
		const trigger = event.target.closest( '[data-cbc-dropdown-trigger]' );
		const option = event.target.closest( '[data-cbc-dropdown] [role="option"]' );
		const dropdown = ( trigger || option ) && ( trigger || option ).closest( '[data-cbc-dropdown]' );

		closeDropdowns( dropdown );

		if ( trigger ) {
			const open = dropdown.classList.toggle( 'is-open' );

			trigger.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			if ( open ) {
				placeDropdown( dropdown );
			}
		} else if ( option ) {
			const input = dropdown.querySelector( 'input[type="hidden"]' );

			dropdown.querySelectorAll( '[role="option"]' ).forEach( function ( item ) {
				item.classList.toggle( 'is-selected', item === option );
				item.setAttribute( 'aria-selected', item === option ? 'true' : 'false' );
			} );
			dropdown.querySelector( '[data-cbc-dropdown-label]' ).textContent = option.textContent.trim();
			dropdown.classList.remove( 'is-open', 'is-drop-up' );

			if ( input ) {
				input.value = option.dataset.value;
			}

			dropdown.dispatchEvent( new CustomEvent( 'cbc-select', { bubbles: true, detail: option.dataset.value } ) );
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' === event.key ) {
			closeDropdowns( null );
		}
	} );

	/*
	 * A native <select> shown as the plugin's dropdown (cfg.select( select )): the select stays in the
	 * form, hidden, and keeps its value, options and change events; the menu is drawn from it each time
	 * it opens, so disabled options and optgroups (groups) are always current. A long list gets a
	 * search. Keyboard: arrows, Home, End, Enter, Escape, Tab. A label change made in code without a
	 * change event is shown after a 'cbc-paint' event on the select. A select with multiple shows its
	 * chosen options as chips over the trigger; a click toggles an option and the menu stays open. A
	 * chip's X (hover, focus; always on touch) removes it without opening the menu; a disabled option
	 * or select has none. Every change is a change event on the select (the form's unsaved changes).
	 */
	const fold = ( value ) => String( value ).toLowerCase().normalize( 'NFD' ).replace( /[̀-ͯ]/g, '' ).replace( /đ/g, 'd' );
	let selects = 0;

	cfg.select = function ( select ) {
		if ( select.closest( '[data-cbc-select]' ) ) {
			return;
		}

		const id = 'cbc-select-' + ++selects;
		const multiple = select.multiple;
		const named = select.id ? document.querySelector( 'label[for="' + select.id + '"]' ) : null;
		const label = select.getAttribute( 'aria-label' ) || ( named ? named.textContent.trim() : '' ) || ( select.closest( 'label' ) && select.closest( 'label' ).querySelector( 'span' ) ? select.closest( 'label' ).querySelector( 'span' ).textContent.trim() : '' );
		const trigger = cfg.el( 'button', { type: 'button', class: 'dropdown__trigger', 'aria-haspopup': 'listbox', 'aria-expanded': 'false', 'aria-controls': id }, cfg.el( 'span', {} ) );
		const list = cfg.el( 'ul', Object.assign( { role: 'listbox', id: id, tabindex: '-1' }, multiple ? { 'aria-multiselectable': 'true' } : {} ) );
		const menu = cfg.el( 'div', { class: 'dropdown__menu' }, list );
		const box = cfg.el( 'div', { class: 'dropdown dropdown--select' + ( multiple ? ' dropdown--multiple' : '' ), 'data-cbc-select': '' } );
		// Chips are not in the trigger: a button cannot hold the chips' remove buttons.
		const chips = multiple ? cfg.el( 'div', { class: 'dropdown__chips' } ) : null;
		let search = null;
		let active = null;

		if ( label ) {
			trigger.setAttribute( 'aria-label', label );
			list.setAttribute( 'aria-label', label );
		}

		select.before( box );
		box.append( ...[ select, trigger, chips, menu ].filter( Boolean ) );

		const items = () => [ ...list.querySelectorAll( '[role="option"]' ) ].filter( ( li ) => ! li.hidden && 'true' !== li.getAttribute( 'aria-disabled' ) );
		const paint = () => {
			const option = select.selectedOptions[ 0 ];

			if ( multiple ) {
				chips.replaceChildren( ...[ ...select.selectedOptions ].map( ( one ) => cfg.el( 'span', { class: 'dropdown__chip' }, [ cfg.el( 'span', {}, one.textContent.trim() ) ].concat( select.disabled || one.disabled ? [] : [
					cfg.el( 'button', { type: 'button', class: 'dropdown__remove', 'data-value': one.value, 'aria-label': ( cfg.removeText || '%s' ).replace( '%s', one.textContent.trim() ) } ),
				] ) ) ) );
			} else {
				trigger.firstChild.textContent = option ? option.textContent.trim() : '';
			}
			trigger.disabled = select.disabled;
		};

		function point( li ) {
			list.querySelectorAll( '.is-active' ).forEach( ( one ) => one.classList.remove( 'is-active' ) );
			active = li || null;

			if ( active ) {
				active.classList.add( 'is-active' );
				list.setAttribute( 'aria-activedescendant', active.id );
				active.scrollIntoView && active.scrollIntoView( { block: 'nearest' } );
			} else {
				list.removeAttribute( 'aria-activedescendant' );
			}
		}

		function build() {
			let n = 0;
			// An option's data-cbc-badge is a small tag after its label, its title the tooltip saying why.
			const option = ( node ) => cfg.el( 'li', Object.assign( {
				role: 'option',
				id: id + '-' + n++,
				'data-value': node.value,
				'data-text': node.textContent.trim(),
				'aria-selected': node.selected ? 'true' : 'false',
				'aria-disabled': node.disabled ? 'true' : 'false',
				class: node.selected ? 'is-selected' : '',
			}, node.title ? { title: node.title } : {} ), node.dataset.cbcBadge
				? [ cfg.el( 'span', {}, node.textContent.trim() ), cfg.el( 'span', { class: 'dropdown__badge' }, node.dataset.cbcBadge ) ]
				: node.textContent.trim() );

			list.replaceChildren( ...[ ...select.children ].flatMap( ( node ) => ( 'OPTGROUP' === node.tagName
				? [ cfg.el( 'li', { role: 'presentation', class: 'dropdown__group' }, node.label ) ].concat( [ ...node.children ].map( option ) )
				: [ option( node ) ] ) ) );

			// A long list gets a search, as the shop category picker.
			if ( ! search && select.options.length > 10 ) {
				search = cfg.el( 'input', { type: 'search', autocomplete: 'off', placeholder: cfg.searchText || '', 'aria-label': cfg.searchText || '', 'aria-controls': id } );
				menu.prepend( cfg.el( 'div', { class: 'search' }, search ) );
				search.addEventListener( 'input', filter );
			}

			if ( search ) {
				search.value = '';
			}
		}

		function filter() {
			const words = fold( search.value.trim() );
			let group = null;
			let shown = 0;

			[ ...list.children ].forEach( ( li ) => {
				if ( li.classList.contains( 'dropdown__group' ) ) {
					if ( group ) {
						group.hidden = ! shown;
					}
					group = li;
					shown = 0;
					return;
				}

				li.hidden = '' !== words && ! fold( li.dataset.text ).includes( words );
				shown += li.hidden ? 0 : 1;
			} );

			if ( group ) {
				group.hidden = ! shown;
			}

			point( items()[ 0 ] );
		}

		function open() {
			closeDropdowns( null );
			document.querySelectorAll( '[data-cbc-select].is-open' ).forEach( ( other ) => other !== box && other.cbcClose( false ) );
			build();
			box.classList.add( 'is-open' );
			trigger.setAttribute( 'aria-expanded', 'true' );

			const rect = trigger.getBoundingClientRect();
			const below = window.innerHeight - rect.bottom - 36;

			box.classList.toggle( 'is-drop-up', below < menu.offsetHeight && rect.top > below );
			point( list.querySelector( '.is-selected[aria-disabled="false"]' ) || items()[ 0 ] );
			( search || list ).focus();
		}

		function close( focus ) {
			box.classList.remove( 'is-open', 'is-drop-up' );
			trigger.setAttribute( 'aria-expanded', 'false' );

			if ( focus ) {
				trigger.focus();
			}
		}

		function pick( li ) {
			if ( ! li || 'true' === li.getAttribute( 'aria-disabled' ) ) {
				return;
			}

			if ( multiple ) {
				const option = [ ...select.options ].find( ( one ) => one.value === li.dataset.value );

				option.selected = ! option.selected;
				li.setAttribute( 'aria-selected', option.selected ? 'true' : 'false' );
				li.classList.toggle( 'is-selected', option.selected );
				select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				return;
			}

			close( true );

			if ( select.value !== li.dataset.value ) {
				select.value = li.dataset.value;
				select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		}

		// A chip's X: the option is no longer chosen; an open menu shows it at once.
		function unpick( button ) {
			const option = [ ...select.options ].find( ( one ) => one.value === button.dataset.value );

			if ( ! option || option.disabled || select.disabled ) {
				return;
			}

			option.selected = false;
			list.querySelectorAll( '[role="option"]' ).forEach( ( li ) => li.dataset.value === option.value && ( li.setAttribute( 'aria-selected', 'false' ), li.classList.remove( 'is-selected' ) ) );
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			trigger.focus();
		}

		box.cbcClose = close;

		if ( chips ) {
			// X removes; the rest of a chip is the field, as the space between chips.
			chips.addEventListener( 'click', ( event ) => ( event.target.closest( '.dropdown__remove' ) ? unpick( event.target.closest( '.dropdown__remove' ) ) : event.target.closest( '.dropdown__chip' ) && trigger.click() ) );
		}

		trigger.addEventListener( 'click', () => ( box.classList.contains( 'is-open' ) ? close( false ) : open() ) );
		list.addEventListener( 'click', ( event ) => pick( event.target.closest( '[role="option"]' ) ) );
		select.addEventListener( 'change', paint );
		select.addEventListener( 'cbc-paint', paint );

		box.addEventListener( 'keydown', ( event ) => {
			const openNow = box.classList.contains( 'is-open' );
			const all = items();
			const at = all.indexOf( active );

			if ( ! openNow ) {
				if ( event.target === trigger && [ 'ArrowDown', 'ArrowUp', 'Enter', ' ' ].includes( event.key ) ) {
					event.preventDefault();
					open();
				}
				return;
			}

			if ( 'ArrowDown' === event.key || 'ArrowUp' === event.key ) {
				event.preventDefault();
				point( all[ Math.min( Math.max( at + ( 'ArrowDown' === event.key ? 1 : -1 ), 0 ), all.length - 1 ) ] );
			} else if ( 'Home' === event.key || 'End' === event.key ) {
				event.preventDefault();
				point( all[ 'Home' === event.key ? 0 : all.length - 1 ] );
			} else if ( 'Enter' === event.key ) {
				event.preventDefault();
				pick( active );
			} else if ( 'Escape' === event.key ) {
				event.stopPropagation();
				close( true );
			} else if ( 'Tab' === event.key ) {
				close( false );
			}
		} );

		paint();
	};

	document.addEventListener( 'click', function ( event ) {
		document.querySelectorAll( '[data-cbc-select].is-open' ).forEach( ( box ) => ! box.contains( event.target ) && box.cbcClose( false ) );
	} );

	/* A select marked data-cbc-dropdown in a page (or in HTML loaded later: cfg.selects( scope )) is the plugin's dropdown. */
	cfg.selects = ( scope ) => scope.querySelectorAll( 'select[data-cbc-dropdown]' ).forEach( cfg.select );
	cfg.selects( document );

	/* A form marked data-cbc-dirty shows its data-cbc-dirty-note once changed and asks before leaving unsaved. */
	let dirty = null;

	document.addEventListener( 'change', function ( event ) {
		const form = event.target.closest( 'form[data-cbc-dirty]' );

		if ( form ) {
			dirty = form;
			form.querySelectorAll( '[data-cbc-dirty-note]' ).forEach( ( note ) => ( note.hidden = false ) );
		}
	} );

	document.addEventListener( 'submit', function ( event ) {
		if ( event.target === dirty ) {
			dirty = null;
		}
	} );

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( dirty ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	/* Clickable rows: the row opens its link unless a control inside it was clicked. */
	document.addEventListener( 'click', function ( event ) {
		const row = event.target.closest( 'tr[data-href]' );

		if ( row && ! event.target.closest( 'a, button, input, label, select, textarea' ) ) {
			window.location.href = row.dataset.href;
		}
	} );

	/* Supplier table: search, status filter, bulk selection and dialogs. */
	const tools = document.querySelector( '[data-supplier-tools]' );
	const table = document.querySelector( '[data-supplier-table]' );

	if ( tools && table ) {
		const rows = Array.prototype.slice.call( table.querySelectorAll( 'tr[data-supplier-id]' ) );
		const empty = table.querySelector( '[data-supplier-empty]' );
		const search = tools.querySelector( '[data-supplier-search]' );
		const bulk = tools.querySelector( '[data-supplier-bulk]' );
		const all = table.querySelector( '[data-supplier-check-all]' );
		let status = 'all';

		const checked = function () {
			return rows.filter( function ( row ) {
				return ! row.hidden && row.querySelector( '[data-supplier-check]' ).checked;
			} );
		};

		const syncBulk = function () {
			const count = checked().length;

			bulk.hidden = 0 === count;
			if ( all ) {
				all.checked = count > 0 && count === rows.filter( ( row ) => ! row.hidden ).length;
			}
		};

		const applyFilter = function () {
			const q = search.value.trim().toLowerCase();
			let shown = 0;

			rows.forEach( function ( row ) {
				row.hidden = ( 'all' !== status && row.dataset.status !== status ) || ( '' !== q && -1 === row.dataset.name.toLowerCase().indexOf( q ) );
				shown += row.hidden ? 0 : 1;
			} );

			if ( empty ) {
				empty.hidden = shown > 0;
			}
			syncBulk();
		};

		search.addEventListener( 'input', applyFilter );
		tools.addEventListener( 'cbc-select', function ( event ) {
			status = event.detail;
			applyFilter();
		} );
		table.addEventListener( 'change', function ( event ) {
			if ( event.target === all ) {
				rows.forEach( function ( row ) {
					if ( ! row.hidden ) {
						row.querySelector( '[data-supplier-check]' ).checked = all.checked;
					}
				} );
			}
			syncBulk();
		} );

		tools.addEventListener( 'click', function ( event ) {
			const button = event.target.closest( '[data-supplier-dialog]' );
			const dialog = button && document.getElementById( button.dataset.supplierDialog );

			if ( ! dialog ) {
				return;
			}

			const picked = checked();
			const fields = dialog.querySelector( '[data-supplier-fields]' );

			fields.textContent = '';
			picked.forEach( function ( row ) {
				const input = document.createElement( 'input' );

				input.type = 'hidden';
				input.name = 'cbc_suppliers[]';
				input.value = row.dataset.supplierId;
				fields.appendChild( input );
			} );
			dialog.querySelector( '[data-supplier-names]' ).textContent = picked.map( ( row ) => row.dataset.name ).join( ', ' );
			dialog.showModal();
		} );

		document.querySelectorAll( 'dialog [data-cbc-dialog-close]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				button.closest( 'dialog' ).close();
			} );
		} );
	}

	/* Run now and progress: polls while a cycle runs, reloads the list when one ends. */
	const bars = {};

	/* One progress bar (templates/partials/progress.php): busy is a moving bar without a percent (a probe shows its sources done, count). */
	cfg.progress = function ( el, p ) {
		const bar = el.querySelector( '[data-cbc-progress-bar]' );

		el.querySelector( '[data-cbc-progress-title]' ).textContent = p.title;
		el.querySelector( '[data-cbc-progress-phase]' ).textContent = p.phase;
		el.querySelector( '[data-cbc-progress-fill]' ).style.width = ( p.busy ? 30 : p.percent ) + '%';
		el.querySelector( '[data-cbc-progress-pct]' ).textContent = p.busy ? p.count || '' : p.percent + '%';
		bar.classList.toggle( 'is-busy', p.busy );
		bar.setAttribute( 'aria-valuenow', p.percent );
	};

	document.querySelectorAll( '[data-cbc-progress]:not([data-cbc-progress=""])' ).forEach( function ( bar ) {
		bars[ bar.dataset.cbcProgress ] = { el: bar, running: ! bar.hidden };
	} );

	const ids = Object.keys( bars );
	let timer = null;

	function showError( id, text ) {
		const notice = document.querySelector( '[data-cbc-progress-result="' + id + '"]' );

		if ( notice ) {
			notice.querySelector( '[data-cbc-progress-text]' ).textContent = text;
			notice.hidden = false;
		}
	}

	function paint( id, p ) {
		const bar = bars[ id ];

		bar.el.hidden = ! p.running;
		cfg.progress( bar.el, p );

		document.querySelectorAll( '[data-cbc-run="' + id + '"]' ).forEach( function ( button ) {
			button.disabled = p.running;
			button.classList.toggle( 'is-running', p.running );
		} );

		const ended = bar.running && ! p.running;

		bar.running = p.running;

		return ended;
	}

	function poll() {
		window.clearTimeout( timer );

		if ( ! ids.length ) {
			return;
		}

		post( 'cbc_progress', { ids: ids } )
			.then( function ( data ) {
				let ended = '';

				Object.keys( data ).forEach( function ( id ) {
					ended = paint( id, data[ id ] ) ? id : ended;
				} );

				if ( '' !== ended && document.querySelector( '[data-supplier-tools], [data-cbc-reload]' ) ) {
					// The rows (products, last cycle, status) and the run's result, once, come from the server.
					window.location.reload();
				}
			} )
			.catch( function () {} )
			.then( function () {
				const busy = ids.some( ( id ) => bars[ id ].running );

				timer = window.setTimeout( poll, busy ? 2000 : 15000 );
			} );
	}

	document.addEventListener( 'click', function ( event ) {
		const button = event.target.closest( '[data-cbc-run]' );

		if ( ! button ) {
			return;
		}

		const id = button.dataset.cbcRun;

		button.disabled = true;
		post( 'cbc_run', { supplier: id, kind: button.dataset.cbcRunKind } )
			.then( function ( p ) {
				if ( bars[ id ] ) {
					paint( id, p );
				}
				poll();
			} )
			.catch( function ( error ) {
				button.disabled = false;
				showError( id, error.message );
			} );
	} );

	if ( ids.length ) {
		timer = window.setTimeout( poll, ids.some( ( id ) => bars[ id ].running ) ? 2000 : 15000 );
	}
} )();

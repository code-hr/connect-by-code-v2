/**
 * Connect by CODE. admin screens: notices, dropdowns, the supplier table (search, filter, bulk
 * actions, run now) and progress of running cycles. Vanilla JS; data from wp_localize_script (cbcAdmin).
 */
( function () {
	'use strict';

	const cfg = window.cbcAdmin || {};

	/*
	 * A notice that shows the result of the user's action is brought into view (every screen, one
	 * mechanism): after a submit or a request the user started, the first alert that appears (added,
	 * shown, or its text changed) is revealed; after a redirect, the alert of its one-time flag.
	 * Opening a tab, a reload and background updates of lasting warnings move nothing. The page
	 * scrolls smoothly (instantly with prefers-reduced-motion) to the alert itself, below the
	 * WordPress admin bar, and not at all when the alert is fully visible. A field marked with the
	 * alert takes the focus without scrolling (focus( { preventScroll: true } )).
	 */
	let gesture = 0;
	let acted = 0;

	cfg.reveal = function ( alert ) {
		const bar = document.getElementById( 'wpadminbar' );
		const top = ( bar && 'fixed' === window.getComputedStyle( bar ).position ? bar.offsetHeight : 0 ) + 16;
		const rect = alert.getBoundingClientRect();

		if ( rect.top >= top && rect.bottom <= window.innerHeight ) {
			return;
		}

		window.scrollTo( {
			top: window.scrollY + rect.top - top,
			behavior: window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth',
		} );
	};

	// A new click or key replaces what was awaited; if it starts a request or a submit, that is awaited.
	[ 'click', 'keydown' ].forEach( ( type ) => document.addEventListener( type, () => {
		gesture = Date.now();
		acted = 0;
	}, true ) );
	document.addEventListener( 'submit', () => ( acted = Date.now() ), true );

	const shown = ( node ) => node && node.getClientRects().length > 0;

	new MutationObserver( function ( records ) {
		if ( ! acted || Date.now() - acted > 120000 ) {
			return;
		}

		// The alert itself shown or added, or the text in a shown one changed; not alerts inside larger content loaded again.
		const alert = records.map( ( record ) => {
			const node = 'attributes' === record.type ? record.target : [ ...record.addedNodes ].find( ( one ) => 1 === one.nodeType && one.matches( '.alert' ) ) || record.target;
			const element = 1 === node.nodeType ? node : node.parentElement;

			return element.closest( '.alert' ) || ( 'attributes' === record.type ? element.querySelector( ':scope > .alert' ) : null );
		} ).find( shown );

		if ( alert ) {
			acted = 0;
			cfg.reveal( alert );
		}
	} ).observe( document.body, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: [ 'hidden' ] } );

	function post( action, data ) {
		// A file (e.g. a logo) goes as multipart form data.
		const body = Object.values( data || {} ).some( ( value ) => value instanceof Blob ) ? new FormData() : new URLSearchParams();

		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce || '' );

		// A request the user started (a click or key just before) is an action; polls are not.
		if ( Date.now() - gesture < 1000 ) {
			acted = Date.now();
		}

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
					const error = new Error( ( json.data && json.data.message ) || cfg.error );

					// The field to correct, when the server names it, and the part of the request it is in.
					error.field = ( json.data && json.data.field ) || '';
					error.within = ( json.data && json.data.within ) || '';
					throw error;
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

	/*
	 * A redirect's one-time flags (the result of an action: saved, done, cleaned, activated, an
	 * activation error) are shown once: they leave the address as soon as the page has drawn their
	 * alert, so a reload does not show it again; every other parameter, the tab and the hash stay.
	 * A new action brings its own flag. Lasting warnings are not flags (Alerts: shown while their
	 * cause lasts). A new one-time flag is added here.
	 */
	( function () {
		const url = new URL( window.location.href );
		const once = [ 'cbc_done', 'cbc_count', 'cbc_saved', 'cbc_cleaned', 'cbc_activated', 'cbc_refreshed', 'cbc_error', 'cbc_imported' ].filter( ( key ) => url.searchParams.has( key ) );

		if ( once.length ) {
			once.forEach( ( key ) => url.searchParams.delete( key ) );
			window.history.replaceState( window.history.state, '', url.toString() );

			// The action's result (a success; an error flag has only an error) once the page is drawn.
			const alerts = [ ...document.querySelectorAll( '[data-cbc-root] .alert' ) ].filter( shown );

			window.addEventListener( 'load', () => {
				const alert = alerts.find( ( one ) => one.matches( '.alert--success' ) ) || alerts[ 0 ];

				if ( alert ) {
					cfg.reveal( alert );
				}
			} );
		}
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
	 * it opens, so disabled options and optgroups (groups) are always current; a hidden option is left out. A long list gets a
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

			list.replaceChildren( ...[ ...select.children ].filter( ( node ) => ! node.hidden ).flatMap( ( node ) => ( 'OPTGROUP' === node.tagName
				? [ cfg.el( 'li', { role: 'presentation', class: 'dropdown__group' }, node.label ) ].concat( [ ...node.children ].filter( ( one ) => ! one.hidden ).map( option ) )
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

	/*
	 * A source's link (partials/source-link.php), in the mapping and the source list: "Poveži s
	 * izvorom" shows the key menu of the chosen source only; the result of the chosen keys is the
	 * probe's sentence for that pair (data-link-pairs), or that they share no value. With another
	 * source chosen, "Izvor je stablo" opens the hierarchy's keys and lets "Puna putanja (stablo)"
	 * be this source's key; then the linked source gives the path by its keys in order (a list one
	 * can add to). "Pregledaj vezu" asks the screen (event cbc:link-preview, detail.answer: the
	 * request) and shows the paths and the match in an alert. box.cbcLink() gives { source, to,
	 * key, tree } (to: the other source's key path, or keys in order for the full path, '' with the
	 * main sku; key: this source's identifier path or #path; tree: its keys, or null);
	 * box.cbcLinkSet( link ) sets the same shape.
	 */
	cfg.link = function ( box ) {
		if ( box.cbcLink ) {
			return;
		}

		const pairs = JSON.parse( box.dataset.linkPairs || '[]' );
		const source = box.querySelector( '[data-link-source]' );
		const own = box.querySelector( '[data-link-key]' );
		const result = box.querySelector( '[data-link-result]' );
		const more = box.querySelector( '[data-link-more]' );
		const treeOn = box.querySelector( '[data-link-tree-on]' );
		const preview = box.querySelector( '[data-link-preview]' );
		const path = ( select ) => ( select && select.selectedOptions[ 0 ] ? select.selectedOptions[ 0 ].dataset.linkPath || '' : '' );
		const to = () => box.querySelector( '[data-link-to="' + source.value + '"]' );
		const parts = () => box.querySelector( '[data-link-parts="' + source.value + '"]' );
		const full = () => '#path' === path( own );
		const repaint = ( select ) => select.dispatchEvent( new Event( 'cbc-paint' ) );
		const chosenTo = () => {
			if ( ! source.value ) {
				return '';
			}

			return full() && parts() ? [ ...parts().querySelectorAll( '[data-link-part-key]' ) ].map( path ).filter( Boolean ) : path( to() );
		};
		const tree = () => ( source.value && treeOn.checked ? {
			id: path( box.querySelector( '[data-link-tree-key="id"]' ) ),
			parent: path( box.querySelector( '[data-link-tree-key="parent"]' ) ),
			name: path( box.querySelector( '[data-link-tree-key="name"]' ) ),
			root: box.querySelector( '[data-link-tree-root]' ).value,
			drop: box.querySelector( '[data-link-tree-drop]' ).checked,
			label: box.querySelector( '[data-link-tree-label]' ).checked,
		} : null );
		const paint = () => {
			const key = path( own );
			const pair = pairs.find( ( p ) => p.key === key && p.source === source.value && p.to === path( to() ) );
			const option = own.querySelector( '[data-link-full]' );

			// The full path is a key only of a tree.
			option.disabled = ! tree();

			if ( option.disabled && option.selected ) {
				own.value = '';
				repaint( own );
			}

			box.querySelectorAll( '[data-link-to-box]' ).forEach( ( one ) => ( one.hidden = one.dataset.linkToBox !== source.value || full() ) );
			box.querySelectorAll( '[data-link-parts]' ).forEach( ( one ) => ( one.hidden = one.dataset.linkParts !== source.value || ! full() ) );
			more.hidden = ! source.value;
			box.querySelector( '[data-link-tree]' ).hidden = ! tree();
			box.querySelector( '[data-link-preview-box]' ).hidden = ! tree() && ! full();
			result.textContent = source.value && key && ! full() && ! tree() && path( to() ) ? ( pair ? pair.text : box.dataset.linkNone ) : '';
			result.hidden = '' === result.textContent;
		};
		const show = ( type, lines, rows ) => {
			const list = ( rows || [] ).map( ( row ) => cfg.el( 'li', {}, row.path ? row.from + ' → ' + row.path : row.from ) );

			preview.replaceChildren( cfg.el( 'div', { class: 'alert' + ( 'info' === type ? '' : ' alert--' + type ), role: 'info' === type ? 'status' : 'alert' }, [
				cfg.el( 'span', { class: 'alert__icon', 'aria-hidden': 'true' } ),
				cfg.el( 'div', { class: 'link__lines' }, lines.map( ( line ) => cfg.el( 'p', {}, line ) ).concat( list.length ? [ cfg.el( 'ul', { class: 'link__examples' }, list ) ] : [] ) ),
			] ) );
			preview.hidden = false;
		};

		// One more key of the composite path: a copy of the last row, its plugin's dropdown built again around its bare select.
		const addPart = ( list ) => {
			const row = list.lastElementChild.cloneNode( true );
			const select = row.querySelector( 'select' );
			const wrap = row.querySelector( '[data-cbc-select]' );

			if ( wrap ) {
				wrap.replaceWith( select );
			}

			select.value = '';
			list.append( row );

			if ( select.hasAttribute( 'data-cbc-dropdown' ) ) {
				cfg.select( select );
			}

			return select;
		};
		const choose = ( select, value ) => {
			if ( select ) {
				select.value = [ ...select.options ].some( ( o ) => o.value === value ) ? value : '';
				repaint( select );
			}
		};

		box.cbcLink = () => ( { source: source.value, to: chosenTo(), key: path( own ), tree: tree() } );

		// The same shape back (the categories' settings show and apply a link of the mapping): keys not in the menus stay empty.
		box.cbcLinkSet = ( link ) => {
			const set = link.tree || {};

			choose( source, link.source || '' );
			treeOn.checked = !! link.tree;
			[ 'id', 'parent', 'name' ].forEach( ( part ) => choose( box.querySelector( '[data-link-tree-key="' + part + '"]' ), set[ part ] || '' ) );
			choose( box.querySelector( '[data-link-tree-root]' ), 'self' === set.root ? 'self' : 'empty' );
			box.querySelector( '[data-link-tree-drop]' ).checked = !! set.drop;
			box.querySelector( '[data-link-tree-label]' ).checked = !! set.label;
			paint();

			const key = [ ...own.options ].find( ( o ) => o.dataset.linkPath === link.key && ! o.disabled );

			own.value = key ? key.value : '';
			repaint( own );

			if ( Array.isArray( link.to ) && parts() ) {
				const list = parts().querySelector( '[data-link-part-list]' );

				while ( list.children.length > 1 ) {
					list.lastElementChild.remove();
				}

				link.to.forEach( ( one, i ) => choose( i ? addPart( list ) : list.querySelector( 'select' ), one ) );
			} else {
				choose( to(), Array.isArray( link.to ) ? '' : link.to || '' );
			}

			preview.hidden = true;
			paint();
		};

		box.addEventListener( 'change', ( event ) => {
			if ( ! event.target.closest( '[data-link-preview]' ) ) {
				preview.hidden = true;
			}

			paint();
		} );

		box.addEventListener( 'click', ( event ) => {
			const add = event.target.closest( '[data-link-part-add]' );
			const remove = event.target.closest( '[data-link-part-remove]' );
			const run = event.target.closest( '[data-link-preview-run]' );

			if ( add ) {
				addPart( add.parentElement.querySelector( '[data-link-part-list]' ) );
				paint();
			}

			if ( remove ) {
				const list = remove.closest( '[data-link-part-list]' );

				if ( list.children.length > 1 ) {
					remove.closest( '[data-link-part]' ).remove();
				} else {
					list.querySelector( 'select' ).value = '';
					repaint( list.querySelector( 'select' ) );
				}

				preview.hidden = true;
				paint();
			}

			if ( run ) {
				const ask = new CustomEvent( 'cbc:link-preview', { bubbles: true, detail: { id: box.dataset.linkId, link: JSON.stringify( box.cbcLink() ), answer: null } } );

				box.dispatchEvent( ask );

				if ( ! ask.detail.answer ) {
					return;
				}

				run.disabled = true;
				ask.detail.answer
					.then( ( data ) => {
						show( data.warn ? 'warning' : 'info', data.lines, data.found );

						if ( data.missing.length ) {
							preview.querySelector( '.link__lines' ).append( cfg.el( 'p', {}, cfg.linkMissing || '' ), cfg.el( 'ul', { class: 'link__examples' }, data.missing.map( ( row ) => cfg.el( 'li', {}, row.from ) ) ) );
						}
					} )
					.catch( ( e ) => show( 'error', [ e.message ] ) )
					.finally( () => ( run.disabled = false ) );
			}
		} );
		paint();
	};

	/* A select marked data-cbc-dropdown in a page (or in HTML loaded later: cfg.selects( scope )) is the plugin's dropdown. */
	cfg.selects = ( scope ) => {
		scope.querySelectorAll( 'select[data-cbc-dropdown]' ).forEach( cfg.select );
		scope.querySelectorAll( '[data-link]' ).forEach( cfg.link );
	};
	cfg.selects( document );

	/* Postavke → Cijene: the example of the price (cost 100, the default margin) with the shop's tax or the markup typed in. */
	document.querySelectorAll( '[data-tax-example]' ).forEach( ( box ) => {
		const form = box.closest( 'form' );
		const text = JSON.parse( box.querySelector( '[data-tax-text]' ).textContent );
		const money = ( v ) => v.toLocaleString( document.documentElement.lang || undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 } ) + ' ' + box.dataset.taxCurrency;
		const pct = ( v ) => v.toLocaleString( document.documentElement.lang || undefined, { maximumFractionDigits: 2 } );
		const step = ( name, value ) => ( box.querySelector( '[data-tax-step="' + name + '"]' ).textContent = value );
		const paint = () => {
			const margin = parseFloat( ( form.querySelector( '[name="margin"]' ) || {} ).value );
			const m = Number.isFinite( margin ) ? margin : 15;
			const on = box.querySelector( '[data-tax-markup]' );
			const markup = parseFloat( ( box.querySelector( '[data-tax-markup-rate]' ).value || '' ).replace( ',', '.' ) );
			const mode = box.dataset.taxMode;
			const rate = 'gross' === mode ? parseFloat( box.dataset.taxRate ) || 0 : ( 'off' === mode && on.checked && markup > 0 ? markup : 0 );
			const net = 100 * ( 1 + m / 100 );

			step( 'cost', money( 100 ) );
			box.querySelector( '[data-tax-label="margin"]' ).textContent = text.margin.replace( '%s', pct( m ) );
			step( 'net', money( net ) );
			box.querySelector( '[data-tax-label="tax"]' ).textContent = rate > 0 ? text[ 'gross' === mode ? 'gross' : 'manual' ].replace( '%s', pct( rate ) ) : text.none;
			step( 'tax', rate > 0 ? money( net * rate / 100 ) : '—' );
			step( 'price', money( Math.round( net * ( 1 + rate / 100 ) * 100 ) / 100 ) );
		};

		form.addEventListener( 'input', paint );
		form.addEventListener( 'change', paint );
		paint();
	} );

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

	/*
	 * A save the server refuses keeps everything the user sent (a form whose action input has
	 * data-cbc-keep, after the screen's own submit handlers): the form goes with fetch (cbc_keep),
	 * a refusal shows its reason in [data-cbc-save-error] and marks its field (aria-invalid), the
	 * form stays as it was and can be sent again; nothing was stored. A save goes on to its page.
	 */
	document.addEventListener( 'submit', function ( event ) {
		const form = event.target;
		// In a dialog its own slot: the page's is under the dialog.
		const box = form.closest( 'dialog' );
		const slot = ( box && box.querySelector( '[data-cbc-save-error]' ) ) || document.querySelector( '[data-cbc-save-error]' );

		if ( event.defaultPrevented || ! slot || ! form.querySelector( 'input[name="action"][data-cbc-keep]' ) ) {
			return;
		}

		event.preventDefault();

		const submitter = event.submitter;
		const body = new FormData( form );

		if ( submitter && submitter.name ) {
			body.append( submitter.name, submitter.value );
		}

		body.append( 'cbc_keep', '1' );
		form.querySelectorAll( '[aria-invalid="true"]' ).forEach( ( field ) => field.removeAttribute( 'aria-invalid' ) );

		if ( submitter ) {
			submitter.disabled = true;
		}

		// Not form.action: the form's input named "action" shadows it (the element, not the URL).
		fetch( form.getAttribute( 'action' ) || window.location.href, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( ( response ) => response.json() )
			.catch( () => ( { success: false, data: { message: cfg.error } } ) )
			.then( ( json ) => {
				if ( json.success ) {
					window.location.assign( json.data.redirect );
					return;
				}

				const field = json.data && json.data.field ? [ ...form.elements ].find( ( one ) => one.name === json.data.field ) : null;

				slot.replaceChildren( cfg.el( 'div', { class: 'alert alert--error', role: 'alert' }, [
					cfg.el( 'span', { class: 'alert__icon', 'aria-hidden': 'true' } ),
					cfg.el( 'p', {}, ( json.data && json.data.message ) || cfg.error ),
					cfg.el( 'button', { type: 'button', 'aria-label': cfg.closeText || '', 'data-cbc-alert-close': '' } ),
				] ) );
				slot.hidden = false;
				dirty = form.hasAttribute( 'data-cbc-dirty' ) ? form : dirty;

				// Sent again only after its confirmation again (confirm.js).
				if ( submitter ) {
					submitter.disabled = false;
					submitter.removeAttribute( 'data-cbc-confirmed' );
				}

				if ( field ) {
					const select = field.closest( '[data-cbc-select]' );

					field.setAttribute( 'aria-invalid', 'true' );

					// A field under a closed section ("Napredne postavke") is shown.
					for ( let section = field.closest( 'details' ); section; section = section.parentElement.closest( 'details' ) ) {
						section.open = true;
					}

					( select ? select.querySelector( '.dropdown__trigger' ) : field ).focus( { preventScroll: true } );
				}
			} );
	} );

	/*
	 * File fields (.upload): the input is hidden behind its button ("Odaberi datoteke"), the names of
	 * the files chosen beside it; a field emptied by code (cbc-paint) or a reset form says so again.
	 */
	const uploaded = ( input ) => {
		const name = input.parentElement.querySelector( '.upload__name' );

		if ( name ) {
			name.textContent = [ ...( input.files || [] ) ].map( ( file ) => file.name ).join( ', ' ) || name.dataset.cbcUploadEmpty;
		}
	};

	[ 'change', 'cbc-paint' ].forEach( ( type ) => document.addEventListener( type, ( event ) => event.target.matches && event.target.matches( '.upload__input' ) && uploaded( event.target ), true ) );
	document.addEventListener( 'reset', ( event ) => setTimeout( () => event.target.querySelectorAll( '.upload__input' ).forEach( uploaded ) ), true );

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
			window.cbcConfirm.show( dialog );
		} );

		document.querySelectorAll( 'dialog [data-cbc-dialog-close]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				button.closest( 'dialog' ).close();
			} );
		} );
	}

	/* Run now and progress: polls while a cycle runs, reloads the list when one ends. */
	const bars = {};

	/* One progress bar (templates/partials/progress.php): busy is a moving bar without a percent. */
	cfg.progress = function ( el, p ) {
		const bar = el.querySelector( '[data-cbc-progress-bar]' );

		el.querySelector( '[data-cbc-progress-title]' ).textContent = p.title;
		el.querySelector( '[data-cbc-progress-phase]' ).textContent = p.phase;
		el.querySelector( '[data-cbc-progress-fill]' ).style.width = ( p.busy ? 30 : p.percent ) + '%';
		el.querySelector( '[data-cbc-progress-pct]' ).textContent = p.busy ? '' : p.percent + '%';
		bar.classList.toggle( 'is-busy', p.busy );
		bar.setAttribute( 'aria-valuenow', p.percent );
	};

	/*
	 * Connecting to a supplier (templates/partials/connecting.php, Probe::view()): phase, bar, numbers
	 * and each source's state. Only what changed is written, in the same elements, so the card keeps
	 * its height and its animations run on; the bar slides to each measured share (CSS) and keeps
	 * the last one while nothing new is measured. A new pass (the first fill after a refresh, another
	 * source or step, a download started again) starts where it is, not animated.
	 */
	cfg.connecting = function ( el, v ) {
		const bar = el.querySelector( '[data-cbc-connecting-bar]' );
		const fill = bar.firstElementChild;
		const list = el.querySelector( '[data-cbc-connecting-sources]' );
		const set = ( node, value ) => node.textContent !== value && ( node.textContent = value );
		const sources = v.sources || [];

		set( el.querySelector( '[data-cbc-connecting-phase]' ), v.phase || '' );
		set( el.querySelector( '[data-cbc-connecting-detail]' ), v.detail || '' );

		const pass = [ v.source, v.step, !! v.busy, !! v.again ].join( ':' );

		if ( el.dataset.cbcConnectingPass !== pass ) {
			fill.style.transition = 'none';
			window.requestAnimationFrame( () => window.requestAnimationFrame( () => ( fill.style.transition = '' ) ) );
			el.dataset.cbcConnectingPass = pass;
		}

		bar.classList.toggle( 'is-busy', !! v.busy );
		fill.style.width = v.busy ? '' : v.percent + '%';

		if ( v.busy ) {
			bar.removeAttribute( 'aria-valuenow' );
		} else {
			bar.setAttribute( 'aria-valuenow', v.percent );
		}

		while ( list.children.length > sources.length ) {
			list.lastElementChild.remove();
		}

		sources.forEach( ( s, i ) => {
			const row = list.children[ i ] || list.appendChild( cfg.el( 'li', {}, [ cfg.el( 'strong' ), cfg.el( 'span' ) ] ) );
			const name = 'connecting__source is-' + s.state;

			if ( row.className !== name ) {
				row.className = name;
			}

			set( row.firstElementChild, s.label );
			set( row.lastElementChild, s.text );
		} );
	};

	/*
	 * A request about a probe's sources (cbc_wizard_preview, cbc_wizard_join) that the probe may
	 * answer only after reading them again (pending): its draft is followed until the probe is
	 * done, then the request is sent again; it fails with the probe.
	 */
	cfg.settled = function ( action, data, tries ) {
		return post( action, data ).then( ( result ) => {
			if ( ! result.pending ) {
				return result;
			}

			if ( ( tries || 0 ) > 3 ) {
				throw new Error( cfg.error );
			}

			return new Promise( ( resolve, reject ) => {
				const poll = () => post( 'cbc_wizard_poll', { token: data.token } )
					.then( ( probe ) => {
						if ( 'queued' === probe.status ) {
							return window.setTimeout( poll, 1500 );
						}

						if ( 'failed' === probe.status ) {
							throw new Error( probe.message );
						}

						resolve( cfg.settled( action, data, ( tries || 0 ) + 1 ) );
					} )
					.catch( reject );

				window.setTimeout( poll, 1000 );
			} );
		} );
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

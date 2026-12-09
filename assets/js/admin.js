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

	/* One progress bar (templates/partials/progress.php): busy is "Pokrećem…" with a moving bar. */
	cfg.progress = function ( el, p ) {
		const bar = el.querySelector( '[data-cbc-progress-bar]' );

		el.querySelector( '[data-cbc-progress-title]' ).textContent = p.title;
		el.querySelector( '[data-cbc-progress-phase]' ).textContent = p.phase;
		el.querySelector( '[data-cbc-progress-fill]' ).style.width = ( p.busy ? 30 : p.percent ) + '%';
		el.querySelector( '[data-cbc-progress-pct]' ).textContent = p.busy ? '' : p.percent + '%';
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

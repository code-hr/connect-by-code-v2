/**
 * Import progress on Pregled, Dobavljači and Sinkronizacija.
 *
 * Polls every 2 s while an import runs and every 10 s while only other work runs or waits (catalog,
 * price lists, photos, a supplier's interval), always after the previous answer arrived, never in a
 * hidden tab. The server takes a step during a poll only when the background queue left an import
 * standing.
 */
( function () {
	'use strict';

	const config = window.cbcImport;

	if ( ! config ) {
		return;
	}

	const POLL  = 2000;
	// Only other work (catalog, price lists, photos, a supplier's interval): a lighter pace.
	const IDLE  = 10000;
	const active = new Set();
	const RETRY = 5000;
	let failures = 0;
	const busy  = new Set();
	let timer   = 0;
	let waiting = false;

	function post( action, data ) {
		const body = new URLSearchParams( Object.assign( { action: action, nonce: config.nonce }, data || {} ) );

		return fetch( config.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( json && json.data && json.data.message ? json.data.message : config.texts.offline );
				}

				return json.data;
			} );
	}

	function number( value ) {
		return Number( value ).toLocaleString( 'hr-HR' );
	}

	function set( root, selector, text ) {
		const el = root ? root.querySelector( selector ) : null;

		if ( el ) {
			el.textContent = text;
		}
	}

	function pair( root, selector, lines ) {
		const cell = root ? root.querySelector( selector ) : null;
		const bits = cell ? cell.querySelectorAll( 'span' ) : [];

		if ( ! cell || bits.length < 2 || ! Array.isArray( lines ) ) {
			return;
		}

		bits[0].textContent = lines[0] || '—';
		bits[1].textContent = lines[1] || '';
		bits[1].hidden = ! lines[1];
	}

	function paintCard( row ) {
		const card  = document.querySelector( '[data-cbc-import="' + row.id + '"]' );
		const job   = row.import && row.import.busy ? row.import : null;
		const works = row.activity || [];
		const first = works[0] || null;

		if ( ! card ) {
			return;
		}

		card.hidden = ! first;

		if ( ! first ) {
			return;
		}

		const bar      = card.querySelector( '[data-cbc-import-bar]' );
		const fill     = card.querySelector( '[data-cbc-import-fill]' );
		const phaseKey = first.key + ( job ? ':' + ( job.phase_key || '' ) : '' );
		const prevKey  = card.getAttribute( 'data-cbc-phase' ) || '';
		const restarted = phaseKey !== '' && prevKey !== '' && phaseKey !== prevKey;

		// A real percentage only where a count stands behind it; otherwise the bar only shows it works.
		const counted = null !== first.percent && undefined !== first.percent;
		const percent = counted ? first.percent : 100;

		card.classList.toggle( 'is-soft', ! counted );
		// Waiting for the supplier's catalog: the reason and the moment, no bar (nothing is processed).
		card.classList.toggle( 'is-waiting', !! first.waiting );
		card.setAttribute( 'data-cbc-phase', phaseKey );

		set( card, '[data-cbc-import-title]', first.label + ': ' + row.label );
		set( card, '[data-cbc-import-phase]', first.detail || '' );
		set( card, '[data-cbc-import-pct]', counted ? percent + '%' : '' );
		set( card, '[data-cbc-import-elapsed]', job ? job.elapsed : '—' );
		set( card, '[data-cbc-import-remaining]', job ? job.remaining : '—' );

		// Prepared, waiting for their main photo, published (2.1.7).
		const counts = card.querySelector( '[data-cbc-import-counts]' );

		if ( counts ) {
			counts.hidden = ! first.counts;

			[ 'prepared', 'waiting', 'published' ].forEach( function ( name ) {
				set( counts, '[data-cbc-count="' + name + '"]', first.counts ? first.counts[ name ] : '—' );
			} );
		}

		if ( bar ) {
			if ( counted ) {
				bar.setAttribute( 'aria-valuenow', String( percent ) );
			} else {
				bar.removeAttribute( 'aria-valuenow' );
			}
		}

		if ( fill ) {
			if ( restarted ) {
				fill.style.transition = 'none';
				fill.style.width = '0%';
				// Force reflow so the next width change animates from 0.
				void fill.offsetWidth;
				fill.style.transition = '';
			}

			fill.style.width = percent + '%';
		}
	}

	function paintRow( row ) {
		const tr = document.querySelector( '.cdc-data-table tr[data-supplier-id="' + row.id + '"]' );

		if ( ! tr ) {
			return;
		}

		const running = !! ( row.import && row.import.busy );
		const status  = tr.querySelector( '[data-cbc-row-status]' );

		tr.setAttribute( 'data-status', row.status.key );
		set( tr, '[data-cbc-row-products]', row.products > 0 ? number( row.products ) : '—' );
		pair( tr, '[data-cbc-row-imported]', row.imported_lines );
		pair( tr, '[data-cbc-row-updated]', row.updated_lines );
		pair( tr, '[data-cbc-row-rhythm]', row.rhythm_lines );

		if ( status ) {
			status.className = 'cdc-data-table__status ' + row.status.class;
			set( status, 'span', row.status.label );

			if ( row.status.title ) {
				status.title = row.status.title;
			} else {
				status.removeAttribute( 'title' );
			}
		}

		tr.querySelectorAll( '[data-cbc-import-start]' ).forEach( function ( button ) {
			const label = button.getAttribute( 'data-cbc-import-label' ) || '';
			const hint  = running ? config.texts.running.replace( '%s', row.import.label ) : button.getAttribute( 'data-cbc-import-hint' ) || label;
			const tip   = button.closest( '[data-cbc-import-tip]' );

			button.disabled = running;
			button.classList.toggle( 'is-running', running && kindOf( button ) === row.import.kind );
			button.setAttribute( 'aria-label', label );

			if ( tip ) {
				tip.setAttribute( 'data-tooltip', hint );
			}
		} );
	}

	function kindOf( button ) {
		return button.getAttribute( 'data-cbc-import-kind' ) || 'full';
	}

	function announce( id, text, failed ) {
		const notice = document.querySelector( '[data-cbc-import-result="' + id + '"]' );

		if ( ! notice ) {
			return;
		}

		const icon = notice.querySelector( '.cdc-notice__icon' );

		notice.classList.toggle( 'cdc-notice--success', ! failed );
		notice.classList.toggle( 'cdc-notice--error', failed );
		notice.setAttribute( 'role', failed ? 'alert' : 'status' );

		if ( icon ) {
			icon.classList.toggle( 'dashicons-yes', ! failed );
			icon.classList.toggle( 'dashicons-warning', failed );
		}

		set( notice, '[data-cbc-import-result-text]', text );
		notice.hidden = false;
	}

	function paint( row ) {
		const running = !! ( row.import && row.import.busy );

		if ( busy.has( row.id ) && ! running && row.import ) {
			announce( row.id, row.import.phase, 'failed' === row.import.status );
		}

		if ( running ) {
			busy.add( row.id );
		} else {
			busy.delete( row.id );
		}

		if ( row.activity && row.activity.length > 0 ) {
			active.add( row.id );
		} else {
			active.delete( row.id );
		}

		paintCard( row );
		paintRow( row );
	}

	function schedule( delay ) {
		window.clearTimeout( timer );
		timer = window.setTimeout( poll, delay );
	}

	function poll() {
		// A hidden tab asks nothing; it asks at once when it is shown again.
		if ( waiting || document.hidden ) {
			return;
		}

		waiting = true;

		post( 'cbc_import_status' )
			.then( function ( data ) {
				waiting = false;
				failures = 0;
				( data.rows || [] ).forEach( paint );

				if ( busy.size > 0 ) {
					schedule( POLL );
				} else if ( active.size > 0 ) {
					schedule( IDLE );
				}
			} )
			.catch( function () {
				waiting = false;

				document.querySelectorAll( '[data-cbc-import]:not([hidden])' ).forEach( function ( card ) {
					set( card, '[data-cbc-import-phase]', config.texts.offline );
				} );

				// 5 s, 10 s, 20 s … at most a minute while the server does not answer.
				failures = Math.min( failures + 1, 4 );
				schedule( RETRY * Math.pow( 2, failures - 1 ) );
			} );
	}

	document.addEventListener( 'click', function ( e ) {
		const close = e.target.closest( '[data-cbc-import-result] .cdc-notice__close' );

		if ( close ) {
			close.closest( '[data-cbc-import-result]' ).hidden = true;
			return;
		}

		const button = e.target.closest( '[data-cbc-import-start]' );

		if ( ! button || button.disabled ) {
			return;
		}

		const id     = button.getAttribute( 'data-cbc-import-start' );
		const notice = document.querySelector( '[data-cbc-import-result="' + id + '"]' );

		if ( notice ) {
			notice.hidden = true;
		}

		button.disabled = true;
		button.classList.add( 'is-running' );

		post( 'cbc_import_start', { supplier: id, kind: kindOf( button ) } )
			.then( function ( data ) {
				paint( data.row );
				schedule( POLL );
			} )
			.catch( function ( error ) {
				button.disabled = false;
				button.classList.remove( 'is-running' );
				announce( id, error.message, true );
			} );
	} );

	document.addEventListener( 'cbc:import', function () {
		schedule( 0 );
	} );

	document.addEventListener( 'visibilitychange', function () {
		if ( ! document.hidden && ( busy.size > 0 || active.size > 0 ) ) {
			schedule( 0 );
		}
	} );

	document.querySelectorAll( '[data-cbc-import]' ).forEach( function ( card ) {
		if ( ! card.hidden ) {
			active.add( card.getAttribute( 'data-cbc-import' ) );
		}

		if ( ! card.hidden && card.hasAttribute( 'data-cbc-import-busy' ) ) {
			busy.add( card.getAttribute( 'data-cbc-import' ) );
		}
	} );

	if ( busy.size > 0 ) {
		schedule( POLL );
	} else if ( active.size > 0 ) {
		schedule( IDLE );
	}
} )();

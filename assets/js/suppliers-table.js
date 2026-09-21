/**
 * Table actions: catalog / prices spin + ellipsis menu (no overlay).
 */
( function () {
	'use strict';

	const settings = window.cbcTableSync || {};

	if ( ! settings.ajaxUrl ) {
		return;
	}

	const running = {};

	function jobKey( id, type ) {
		return id + ':' + type;
	}

	function siblingType( type ) {
		return type === 'prices' ? 'catalog' : 'prices';
	}

	function setTip( button, text ) {
		if ( ! button || ! text ) {
			return;
		}

		button.setAttribute( 'data-tooltip', text );
		button.setAttribute( 'aria-label', text );
	}

	function idleTip( type ) {
		return type === 'prices'
			? ( settings.pricesIdle || 'Sinkroniziraj cijene i zalihe' )
			: ( settings.catalogIdle || 'Sinkroniziraj katalog' );
	}

	function catalogFirstTip() {
		return settings.pricesNeedCatalog || 'Prvo sinkronizirajte katalog.';
	}

	function needsCatalog( button ) {
		return !!button && button.getAttribute( 'data-cbc-need-catalog' ) === '1';
	}

	function markCatalogReady( id ) {
		const prices = buttonFor( id, 'prices' );

		if ( ! prices ) {
			return;
		}

		prices.removeAttribute( 'data-cbc-need-catalog' );

		if ( prices.getAttribute( 'data-cbc-paused' ) === '1' || prices.getAttribute( 'data-cbc-locked-by' ) ) {
			return;
		}

		prices.disabled = false;
		setTip( prices, idleTip( 'prices' ) );

		if ( ! document.querySelector( '[data-cbc-need-catalog="1"]' ) ) {
			const banner = document.getElementById( 'cbc-catalog-first-notice' );

			if ( banner ) {
				banner.style.display = 'none';
			}
		}
	}

	function busyTip( type ) {
		return type === 'prices'
			? ( settings.pricesBusy || 'Sinkronizacija cijena je u tijeku.' )
			: ( settings.catalogBusy || 'Sinkronizacija kataloga je u tijeku.' );
	}

	function lockSibling( id, type ) {
		const otherType = siblingType( type );
		const other = buttonFor( id, otherType );

		if ( ! other || other.getAttribute( 'data-cbc-paused' ) === '1' ) {
			return;
		}

		other.disabled = true;
		other.setAttribute( 'data-cbc-locked-by', type );
		setTip( other, busyTip( type ) );
	}

	function unlockSibling( id, type ) {
		const otherType = siblingType( type );
		const other = buttonFor( id, otherType );

		if ( ! other || other.getAttribute( 'data-cbc-paused' ) === '1' ) {
			return;
		}

		if ( needsCatalog( other ) ) {
			other.disabled = true;
			setTip( other, catalogFirstTip() );
			return;
		}

		if ( running[ jobKey( id, otherType ) ] || other.classList.contains( 'is-running' ) ) {
			return;
		}

		other.removeAttribute( 'data-cbc-locked-by' );
		other.disabled = false;
		setTip( other, idleTip( otherType ) );
	}

	function noticeEl() {
		return document.querySelector( '[data-cbc-table-notice]' ) || document.getElementById( 'cbc-sync-error' );
	}

	function hideNotice() {
		const notice = noticeEl();
		const success = document.getElementById( 'cbc-sync-success' );

		if ( notice ) {
			if ( notice.hasAttribute( 'hidden' ) ) {
				notice.hidden = true;
			} else {
				notice.style.display = 'none';
			}
		}

		if ( success ) {
			success.style.display = 'none';
		}
	}

	function showError( message ) {
		const notice = noticeEl();

		if ( ! notice ) {
			return;
		}

		const text = notice.querySelector( '[data-cbc-table-notice-text], [data-cbc-error-text]' );

		if ( text ) {
			text.textContent = message || settings.genericError || 'Uvoz nije uspio.';
		}

		if ( notice.hasAttribute( 'hidden' ) ) {
			notice.hidden = false;
		} else {
			notice.style.display = 'flex';
		}
	}

	function buttonFor( id, type ) {
		return document.querySelector( '[data-cbc-sync-run="' + type + '"][data-supplier-id="' + id + '"]' );
	}

	function unlock( button ) {
		if ( ! button ) {
			return;
		}

		button.classList.remove( 'is-running' );

		if ( button.getAttribute( 'data-cbc-paused' ) === '1' ) {
			button.disabled = true;
			return;
		}

		if ( needsCatalog( button ) ) {
			button.disabled = true;
			setTip( button, catalogFirstTip() );
			return;
		}

		button.disabled = false;
		setTip( button, idleTip( button.getAttribute( 'data-cbc-sync-run' ) === 'prices' ? 'prices' : 'catalog' ) );
	}

	function applyIdle( id, type, payload ) {
		const button = buttonFor( id, type );
		unlock( button );
		unlockSibling( id, type );

		const row = button && button.closest( 'tr' );

		if ( ! row ) {
			return;
		}

		const last = row.querySelector( '[data-cbc-last-sync="' + type + '"]' );
		const label = payload && payload.last_run_label ? String( payload.last_run_label ) : '';

		if ( last && label ) {
			last.textContent = label;
		}
	}

	function post( action, id, type ) {
		const data = new FormData();
		data.set( 'action', action );
		data.set( 'nonce', settings.nonce || '' );

		if ( id ) {
			data.set( 'supplier_id', id );
		}

		if ( type ) {
			data.set( 'type', type );
		}

		return fetch( settings.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } ).then( function ( response ) {
			return response.json();
		} );
	}

	let boardTimer = null;
	const knownJobs = {};
	const motion = {
		shown: 0,
		target: 0,
		floor: 0,
		raf: 0,
		holdTimer: 0,
		active: false,
		empty: 0,
		outcomes: {},
		pending: [],
		finishing: false
	};

	function progressCard() {
		return document.querySelector( '[data-cbc-sync-progress]' );
	}

	function setText( el, text ) {
		if ( el ) {
			el.textContent = text;
		}
	}

	function formatDuration( seconds ) {
		seconds = Math.max( 0, Math.round( seconds ) );

		if ( seconds < 1 ) {
			return '0 s';
		}

		const hours = Math.floor( seconds / 3600 );
		const minutes = Math.floor( ( seconds % 3600 ) / 60 );
		const secs = seconds % 60;
		const parts = [];

		if ( hours > 0 ) {
			parts.push( hours + ' h' );
		}

		if ( minutes > 0 ) {
			parts.push( minutes + ' min' );
		}

		if ( secs > 0 || ! parts.length ) {
			parts.push( secs + ' s' );
		}

		return parts.join( ' ' );
	}

	function noteRate( combined ) {
		const phase = ( combined && combined.phase ) || '';
		const cursor = parseInt( combined && combined.cursor, 10 ) || 0;
		const total = parseInt( combined && combined.total, 10 ) || 0;

		if ( phase !== 'running' || total < 1 ) {
			motion.mark = null;
			motion.eta = null;
			return;
		}

		const now = Date.now();

		if ( ! motion.mark || motion.mark.total !== total ) {
			motion.mark = { t: now, cursor: cursor, total: total };
			return;
		}

		const dt = ( now - motion.mark.t ) / 1000;
		const dc = cursor - motion.mark.cursor;

		if ( dc < 5 || dt < 0.8 ) {
			return;
		}

		const eta = ( total - cursor ) / ( dc / dt );
		motion.eta = motion.eta == null ? eta : motion.eta * 0.72 + eta * 0.28;
		motion.mark = { t: now, cursor: cursor, total: total };
	}

	function hideSyncResult() {
		document.querySelectorAll( '[data-cbc-sync-result]' ).forEach( function ( el ) {
			el.hidden = true;
		} );
	}

	function showSyncResult( failed, message ) {
		hideNotice();
		hideSyncResult();

		const kind = failed ? 'fail' : 'ok';
		const notice = document.querySelector( '[data-cbc-sync-result="' + kind + '"]' );

		if ( ! notice ) {
			if ( failed ) {
				showError( message );
			}

			return;
		}

		const text = notice.querySelector( '[data-cbc-sync-result-text]' );

		if ( text ) {
			text.textContent = message;
		}

		notice.hidden = false;
	}

	function rememberOutcome( id, type, extra ) {
		const key = jobKey( id, type );
		const current = motion.outcomes[ key ] || { id: id, type: type, name: '', error: '', stats: {} };
		motion.outcomes[ key ] = Object.assign( current, extra || {} );
	}

	function resultMessage() {
		const items = Object.keys( motion.outcomes ).map( function ( key ) {
			return motion.outcomes[ key ];
		} );
		const failed = items.filter( function ( item ) {
			const stats = item && item.stats ? item.stats : {};
			return ( item && item.error ) || ( parseInt( stats.errors, 10 ) || 0 ) > 0;
		} );

		if ( failed.length ) {
			let errors = 0;

			failed.forEach( function ( item ) {
				errors += parseInt( item.stats && item.stats.errors, 10 ) || 0;
			} );

			return {
				failed: true,
				text: failed[ 0 ].error || ( errors > 0
					? 'Sinkronizacija je završena s greškama. ' + errors + ' proizvoda nije uspjelo. Provjerite logove.'
					: 'Sinkronizacija nije uspjela. Provjerite logove.' )
			};
		}

		let created = 0;
		let updated = 0;

		items.forEach( function ( item ) {
			const stats = item && item.stats ? item.stats : {};
			created += parseInt( stats.created, 10 ) || 0;
			updated += parseInt( stats.updated, 10 ) || 0;
		} );

		if ( created > 0 || updated > 0 ) {
			return {
				failed: false,
				text: 'Sinkronizacija je uspješno završena. Dodano ' + created + ', ažurirano ' + updated + ' proizvoda.'
			};
		}

		return {
			failed: false,
			text: 'Sinkronizacija je uspješno završena.'
		};
	}

	function resetMotion() {
		stopMotion();
		motion.shown = 0;
		motion.target = 0;
		motion.floor = 0;
		motion.empty = 0;
		motion.combined = {};
		motion.mark = null;
		motion.eta = null;
		motion.outcomes = {};
		motion.pending = [];
		motion.finishing = false;
	}

	function remainingText( combined, shown ) {
		if ( shown >= 99 || ! combined || combined.phase !== 'running' ) {
			return '—';
		}

		const total = parseInt( combined.total, 10 ) || 0;
		const cursor = parseInt( combined.cursor, 10 ) || 0;

		if ( total < 1 || cursor < 1 || cursor >= total || motion.eta == null || motion.eta < 1 ) {
			return '—';
		}

		return formatDuration( motion.eta );
	}

	function updateProgress( combined, active ) {
		const card = progressCard();

		if ( ! card ) {
			return;
		}

		if ( ! active ) {
			motion.empty += 1;

			if ( motion.shown < 0.5 && card.hidden ) {
				stopBoard();
				return;
			}

			if ( motion.empty < 3 ) {
				return;
			}

			finishProgress( card );
			return;
		}

		motion.empty = 0;
		motion.finishing = false;
		clearTimeout( motion.holdTimer );
		motion.active = true;
		card.hidden = false;
		hideSyncResult();

		let raw = Math.max( 0, Math.min( 100, parseFloat( combined && combined.pct ) || 0 ) );
		const phase = ( combined && combined.phase ) || '';
		const elapsed = parseInt( combined && combined.elapsed, 10 ) || 0;

		if ( phase === 'queued' ) {
			raw = Math.max( raw, Math.min( 8, 2 + elapsed * 0.4 ) );
		} else if ( phase === 'downloading' ) {
			raw = Math.max( raw, Math.min( 22, 4 + elapsed * 0.45 ) );
		} else if ( phase === 'preparing' ) {
			raw = Math.max( raw, 24 );
		}

		if ( raw + 6 < motion.target ) {
			motion.floor = Math.max( motion.floor, Math.min( motion.shown, 90 ) );
		}

		const span = Math.max( 8, 99 - motion.floor );
		let mapped = motion.floor + ( raw / 100 ) * span;
		mapped = Math.max( 0, Math.min( 99, mapped ) );

		if ( motion.shown > mapped + 12 ) {
			motion.shown = mapped;
			motion.floor = Math.min( motion.floor, mapped );
		}

		motion.target = Math.max( Math.min( motion.shown, 99 ), mapped );
		motion.combined = combined || {};
		noteRate( motion.combined );

		paintProgress( card, motion.shown, motion.combined );
		startMotion();
	}

	function finishProgress( card ) {
		if ( motion.finishing ) {
			return;
		}

		motion.finishing = true;
		motion.active = false;
		clearTimeout( motion.holdTimer );

		const pending = motion.pending.slice();

		Promise.all( pending ).then( function () {
			if ( motion.active ) {
				motion.finishing = false;
				return;
			}

			const result = resultMessage();
			stopMotion();
			card.hidden = true;
			showSyncResult( result.failed, result.text );
			resetMotion();
			stopBoard();
		} ).catch( function () {
			if ( motion.active ) {
				motion.finishing = false;
				return;
			}

			stopMotion();
			card.hidden = true;
			showSyncResult( true, 'Sinkronizacija nije uspjela. Provjerite logove.' );
			resetMotion();
			stopBoard();
		} );
	}

	function paintProgress( card, pct, combined ) {
		const fill = card.querySelector( '[data-cbc-sync-fill]' );
		const bar = card.querySelector( '[data-cbc-sync-bar]' );
		const shown = Math.max( 0, Math.min( 100, pct ) );

		if ( fill ) {
			fill.style.width = shown.toFixed( 2 ) + '%';
		}

		if ( bar ) {
			bar.setAttribute( 'aria-valuenow', String( Math.round( shown ) ) );
		}

		setText( card.querySelector( '[data-cbc-sync-pct]' ), Math.round( shown ) + '%' );

		if ( combined ) {
			setText( card.querySelector( '[data-cbc-sync-phase]' ), combined.phase_label || '' );
			setText( card.querySelector( '[data-cbc-sync-elapsed]' ), combined.elapsed_label || '0 s' );
			setText( card.querySelector( '[data-cbc-sync-remaining]' ), remainingText( combined, shown ) );
		}
	}

	function startMotion() {
		if ( motion.raf ) {
			return;
		}

		motion.raf = window.requestAnimationFrame( stepMotion );
	}

	function stopMotion() {
		if ( motion.raf ) {
			window.cancelAnimationFrame( motion.raf );
			motion.raf = 0;
		}
	}

	function stepMotion() {
		motion.raf = 0;
		const card = progressCard();

		if ( ! card ) {
			return;
		}

		const gap = motion.target - motion.shown;

		if ( Math.abs( gap ) < 0.15 ) {
			motion.shown = motion.target;
		} else {
			motion.shown += gap * 0.12;
		}

		paintProgress( card, motion.shown, motion.combined );

		if ( Math.abs( motion.target - motion.shown ) >= 0.15 ) {
			motion.raf = window.requestAnimationFrame( stepMotion );
		}
	}

	function markJobRunning( id, type ) {
		const button = buttonFor( id, type );

		if ( button ) {
			button.classList.add( 'is-running' );
			button.disabled = true;
			lockSibling( id, type );
		}

		running[ jobKey( id, type ) ] = running[ jobKey( id, type ) ] || { board: true };
	}

	function settleJob( id, type ) {
		const key = jobKey( id, type );

		stopJob( id, type );
		delete knownJobs[ key ];

		const request = post( 'cbc_sync_status', id, type )
			.then( function ( result ) {
				const payload = result && result.success && result.data ? result.data : {};

				rememberOutcome( id, type, {
					error: payload.error || '',
					stats: payload.stats || {}
				} );

				if ( type === 'catalog' && payload.catalog_done ) {
					markCatalogReady( id );
				}

				applyIdle( id, type, payload );
			} )
			.catch( function () {
				rememberOutcome( id, type, { error: settings.genericError || 'Uvoz nije uspio.' } );
				applyIdle( id, type, {} );
			} );

		motion.pending.push( request );
	}

	function applyBoard( data ) {
		const jobs = ( data && data.jobs ) || [];
		const combined = ( data && data.combined ) || {};
		const seen = {};

		jobs.forEach( function ( job ) {
			const id = String( job.id || '' );
			const type = job.type === 'prices' ? 'prices' : 'catalog';

			if ( ! id ) {
				return;
			}

			const key = jobKey( id, type );
			seen[ key ] = true;
			knownJobs[ key ] = true;
			rememberOutcome( id, type, { name: job.name || '' } );
			markJobRunning( id, type );
		} );

		Object.keys( knownJobs ).forEach( function ( key ) {
			if ( seen[ key ] ) {
				return;
			}

			const parts = key.split( ':' );
			settleJob( parts[ 0 ], parts[ 1 ] === 'prices' ? 'prices' : 'catalog' );
		} );

		updateProgress( combined, jobs.length > 0 );
	}

	function fetchBoard() {
		post( 'cbc_sync_board' )
			.then( function ( result ) {
				if ( ! result || ! result.success || ! result.data ) {
					return;
				}

				applyBoard( result.data );
			} )
			.catch( function () {} );
	}

	function startBoard() {
		fetchBoard();

		if ( boardTimer ) {
			return;
		}

		boardTimer = window.setInterval( fetchBoard, 1000 );
	}

	function stopBoard() {
		if ( ! boardTimer ) {
			return;
		}

		clearInterval( boardTimer );
		boardTimer = null;
	}

	function stopJob( id, type ) {
		const key = jobKey( id, type );
		const job = running[ key ];

		if ( job && job.timer ) {
			clearInterval( job.timer );
		}

		delete running[ key ];
	}

	function finish( id, type, payload, error ) {
		stopJob( id, type );

		if ( error ) {
			rememberOutcome( id, type, { error: error, stats: ( payload && payload.stats ) || {} } );
			unlock( buttonFor( id, type ) );
			unlockSibling( id, type );

			const card = progressCard();

			if ( ! card || card.hidden ) {
				showError( error );
			}

			return;
		}

		if ( payload ) {
			rememberOutcome( id, type, { error: payload.error || '', stats: payload.stats || {} } );
		}

		if ( type === 'catalog' && payload && payload.catalog_done ) {
			markCatalogReady( id );
		}

		applyIdle( id, type, payload || {} );
	}

	function handlePayload( id, type, payload ) {
		if ( ! payload ) {
			return;
		}

		if ( payload.status === 'error' || payload.error ) {
			finish( id, type, payload, payload.error || settings.genericError || 'Uvoz nije uspio.' );
			return;
		}

		if ( payload.status === 'idle' ) {
			finish( id, type, payload, '' );
		}
	}

	function poll( id, type ) {
		stopJob( id, type );

		const timer = window.setInterval( function () {
			post( 'cbc_sync_status', id, type )
				.then( function ( result ) {
					if ( ! result || ! result.success || ! result.data ) {
						return;
					}

					handlePayload( id, type, result.data );
				} )
				.catch( function () {} );
		}, 2000 );

		running[ jobKey( id, type ) ] = { timer: timer };
	}

	function tick( id, type ) {
		post( 'cbc_sync_tick', id, type )
			.then( function ( result ) {
				if ( ! result || ! result.success ) {
					finish(
						id,
						type,
						{},
						( result && result.data && result.data.message ) || settings.genericError || 'Uvoz nije uspio.'
					);
					return;
				}

				const payload = result.data || {};

				if ( payload.status === 'idle' || payload.status === 'error' ) {
					handlePayload( id, type, payload );
					return;
				}

				window.setTimeout( function () {
					tick( id, type );
				}, 50 );
			} )
			.catch( function () {
				finish( id, type, {}, settings.genericError || 'Uvoz nije uspio.' );
			} );
	}

	function follow( id, type, payload ) {
		if ( payload && ( payload.status === 'idle' || payload.status === 'error' || payload.error ) ) {
			handlePayload( id, type, payload );
			return;
		}

		startBoard();

		if ( payload && payload.has_as ) {
			return;
		}

		tick( id, type );
	}

	function startFromButton( button ) {
		if ( ! button ) {
			return;
		}

		const id = button.getAttribute( 'data-supplier-id' ) || '';
		const type = button.getAttribute( 'data-cbc-sync-run' ) === 'prices' ? 'prices' : 'catalog';
		const blocked = !!button.disabled || !!running[ jobKey( id, type ) ] || !!running[ jobKey( id, siblingType( type ) ) ];

		if ( blocked || ! id ) {
			return;
		}

		hideNotice();
		hideSyncResult();
		button.classList.add( 'is-running' );
		button.disabled = true;
		lockSibling( id, type );

		post( 'cbc_start_sync', id, type )
			.then( function ( result ) {
				if ( ! result || ! result.success ) {
					finish(
						id,
						type,
						{},
						( result && result.data && result.data.message ) || settings.genericError || 'Uvoz nije uspio.'
					);
					return;
				}

				follow( id, type, result.data || {} );
			} )
			.catch( function () {
				finish( id, type, {}, settings.genericError || 'Uvoz nije uspio.' );
			} );
	}

	function resumeRunning() {
		document.querySelectorAll( '[data-cbc-sync-run].is-running' ).forEach( function ( button ) {
			const id = button.getAttribute( 'data-supplier-id' ) || '';
			const type = button.getAttribute( 'data-cbc-sync-run' ) === 'prices' ? 'prices' : 'catalog';

			if ( ! id ) {
				return;
			}

			lockSibling( id, type );
			knownJobs[ jobKey( id, type ) ] = true;

			if ( settings.hasAs ) {
				running[ jobKey( id, type ) ] = running[ jobKey( id, type ) ] || { board: true };
				return;
			}

			if ( running[ jobKey( id, type ) ] ) {
				return;
			}

			tick( id, type );
		} );

		if ( progressCard() || document.querySelector( '[data-cbc-sync-run].is-running' ) ) {
			startBoard();
		}
	}

	document.addEventListener( 'click', function ( e ) {
		const close = e.target.closest( '.cdc-notice__close' );

		if ( close && close.closest( '[data-cbc-table-notice], [data-cbc-sync-result], #cbc-sync-error, #cbc-sync-success' ) ) {
			const notice = close.closest( '.cdc-notice' );

			if ( notice ) {
				if ( notice.hasAttribute( 'hidden' ) ) {
					notice.hidden = true;
				} else {
					notice.style.display = 'none';
				}
			}

			return;
		}

		const run = e.target.closest( '[data-cbc-sync-run]' );

		if ( run ) {
			e.preventDefault();
			startFromButton( run );
			return;
		}

		const trigger = e.target.closest( '.cdc-dropdown--icon > .cdc-dropdown__trigger' );

		if ( trigger ) {
			e.preventDefault();
			e.stopPropagation();

			const dropdown = trigger.closest( '.cdc-dropdown--icon' );
			const wasOpen = dropdown && dropdown.classList.contains( 'is-open' );

			document.querySelectorAll( '.cdc-dropdown--icon.is-open' ).forEach( function ( d ) {
				if ( window.cbcDropdown ) {
					window.cbcDropdown.close( d );
				}
			} );

			if ( dropdown && ! wasOpen && window.cbcDropdown ) {
				dropdown.classList.add( 'is-open' );
				trigger.setAttribute( 'aria-expanded', 'true' );
				window.cbcDropdown.place( dropdown );
			}

			return;
		}

		const option = e.target.closest( '.cdc-dropdown--icon .cdc-dropdown__option' );

		if ( option ) {
			const dropdown = option.closest( '.cdc-dropdown--icon' );

			if ( dropdown && window.cbcDropdown ) {
				window.cbcDropdown.close( dropdown );
			}

			return;
		}

		if ( e.target.closest( '.cdc-dropdown--icon' ) ) {
			return;
		}

		document.querySelectorAll( '.cdc-dropdown--icon.is-open' ).forEach( function ( d ) {
			if ( window.cbcDropdown ) {
				window.cbcDropdown.close( d );
			}
		} );
	} );

	resumeRunning();
} )();

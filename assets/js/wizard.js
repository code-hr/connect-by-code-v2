/**
 * Novi dobavljač: five steps over cbc_wizard_start, _poll, _preview and _save. A template skips
 * the field mapping (step 3) and keeps the category table folded. Vanilla JS; uses cbcAdmin.post.
 */
( function () {
	'use strict';

	const node = document.querySelector( '[data-wizard-data]' );
	const form = document.querySelector( '[data-wizard-form]' );

	if ( ! node || ! form ) {
		return;
	}

	const data = JSON.parse( node.textContent );
	const text = data.text;
	const post = window.cbcAdmin.post;
	const $ = ( selector ) => form.querySelector( selector );
	const state = { step: 1, token: '', custom: false, probe: null, mapping: {} };

	function el( tag, attrs, children ) {
		const out = document.createElement( tag );

		Object.keys( attrs || {} ).forEach( ( key ) => out.setAttribute( key, attrs[ key ] ) );
		// 0 is a value to show; only a missing child is nothing.
		[].concat( undefined === children || null === children ? [] : children ).forEach( ( child ) => out.append( child instanceof Node ? child : String( child ) ) );

		return out;
	}

	function error( message ) {
		const box = document.querySelector( '[data-wizard-error]' );

		box.querySelector( 'p' ).textContent = message || '';
		box.hidden = ! message;
	}

	function show( step ) {
		state.step = step;
		error( '' );
		form.querySelectorAll( '[data-wizard-panel]' ).forEach( ( panel ) => panel.classList.toggle( 'is-active', Number( panel.dataset.step ) === step ) );
		document.querySelectorAll( '[data-wizard-step]' ).forEach( ( item ) => {
			const n = Number( item.dataset.step );

			item.classList.toggle( 'is-active', n === step );
			item.classList.toggle( 'is-done', n < step );
			item.classList.toggle( 'is-skipped', 3 === n && ! state.custom && step > 1 );
		} );
		window.scrollTo( 0, 0 );
	}

	function busy( button, on ) {
		button.disabled = on;
		button.classList.toggle( 'is-loading', on );
	}

	/* Step 1: the mode opens its panel, a card opens its credentials, the test waits for a valid pick. */
	function creds( value ) {
		form.querySelectorAll( '[data-wizard-form]' ).forEach( ( set ) => {
			const on = set.dataset.wizardForm === value;

			set.hidden = ! on;
			set.disabled = ! on;
		} );
		$( '[data-wizard-note]' ).hidden = ! value;
	}

	/* A custom source: its type picks the address schemes and which access fields are sent. */
	const schemes = { http: [ 'http:', 'https:' ], ftp: [ 'ftp:', 'ftps:' ], sftp: [ 'sftp:' ], cert: [ 'https:' ] };
	const transport = () => ( $( '[data-wizard-transport]' ) || {} ).value || 'http';

	function validUrl( value ) {
		try {
			const url = new URL( value );

			return schemes[ transport() ].includes( url.protocol ) && !! url.hostname;
		} catch ( e ) {
			return false;
		}
	}

	function fields() {
		form.querySelectorAll( '[data-wizard-show]' ).forEach( ( field ) => {
			const on = field.dataset.wizardShow.split( ' ' ).includes( transport() );

			field.hidden = ! on;
			field.querySelectorAll( 'input' ).forEach( ( input ) => ( input.disabled = ! on ) );
		} );
	}

	/* A certificate travels as base64; the server checks it with its PIN and keeps only a file name. */
	// Certificate files (one .p12 or several PEM) as base64, comma-separated.
	function read( input ) {
		return Promise.all( [ ...( input.files || [] ) ].map( ( file ) => new Promise( ( resolve, reject ) => {
			const reader = new FileReader();

			reader.onload = () => resolve( String( reader.result ).replace( /^data:[^,]*,/, '' ) );
			reader.onerror = () => reject( new Error( text.certRead ) );
			reader.readAsDataURL( file );
		} ) ) ).then( ( files ) => files.join( ',' ) );
	}

	function ready() {
		const mode = $( 'input[name="cbc_source_mode"]:checked' );
		const pick = $( 'input[name="template"]:checked' );
		const hint = $( '[data-wizard-hint]' );
		let message = '';

		if ( ! pick ) {
			message = mode && 'template' === mode.value ? text.pickTemplate : text.pick;
		} else if ( 'custom' === pick.value && ! ( $( '[data-wizard-form="custom"] [name="values[name]"]' ).value.trim() && validUrl( $( '[data-wizard-form="custom"] [name="values[url]"]' ).value.trim() ) ) ) {
			message = text.needUrl;
		} else if ( 'custom' === pick.value && 'cert' === transport() && ! $( '[data-wizard-form="custom"] [data-wizard-cert]' ).files.length ) {
			message = text.needCert;
		}

		$( '[data-wizard="start"]' ).disabled = !! message;
		hint.textContent = message;
		hint.hidden = ! message;
	}

	form.addEventListener( 'change', ( event ) => {
		if ( 'cbc_source_mode' === event.target.name ) {
			const custom = 'custom' === event.target.value;
			const pick = $( 'input[name="template"]:checked' );

			form.querySelectorAll( '[data-wizard-mode]' ).forEach( ( panel ) => ( panel.hidden = panel.dataset.wizardMode !== event.target.value ) );

			if ( custom ) {
				$( 'input[name="template"][value="custom"]' ).checked = true;
			} else if ( pick && 'custom' === pick.value ) {
				pick.checked = false;
			}

			creds( custom ? 'custom' : '' );
		} else if ( 'template' === event.target.name ) {
			creds( event.target.value );
		} else if ( event.target.matches( '[data-wizard-transport]' ) ) {
			fields();
		}

		ready();
	} );
	fields();
	form.addEventListener( 'input', ( event ) => event.target.closest( '[data-wizard-form="custom"]' ) && ready() );
	ready();

	function start( button ) {
		const pick = form.querySelector( 'input[name="template"]:checked' );
		const values = {};

		if ( ! pick ) {
			return error( text.pick );
		}

		const inputs = [ ...form.querySelectorAll( '[data-wizard-form="' + pick.value + '"] [name^="values["]' ) ].filter( ( input ) => ! input.disabled );

		busy( button, true );
		Promise.all( inputs.map( ( input ) => ( 'file' === input.type ? read( input ) : Promise.resolve( input.value ) ) ) )
			.then( ( read ) => {
				inputs.forEach( ( input, i ) => ( values[ 'values[' + input.name.slice( 7, -1 ) + ']' ] = read[ i ] ) );

				return post( 'cbc_wizard_start', Object.assign( { template: pick.value }, values ) );
			} )
			.then( ( result ) => {
				state.token = result.token;
				state.custom = 'custom' === pick.value;
				show( 2 );
				poll( Date.now() );
			} )
			.catch( ( e ) => error( e.message ) )
			.finally( () => busy( button, false ) );
	}

	/* Step 2: the probe runs in Action Scheduler; poll until done or failed. */
	function poll( since ) {
		const panel = $( '[data-step="2"]' );
		const status = $( '[data-wizard-status]' );

		$( '[data-wizard-busy]' ).hidden = false;
		$( '[data-wizard-result]' ).replaceChildren();
		panel.querySelector( '[data-wizard="next"]' ).disabled = true;

		post( 'cbc_wizard_poll', { token: state.token } )
			.then( ( probe ) => {
				if ( 'queued' === probe.status || 'running' === probe.status ) {
					status.textContent = text[ probe.status ] + ( Date.now() - since > 15000 && 'queued' === probe.status ? ' ' + text.slow : '' );

					return window.setTimeout( () => 2 === state.step && poll( since ), 1500 );
				}

				$( '[data-wizard-busy]' ).hidden = true;

				if ( 'failed' === probe.status ) {
					return error( probe.message );
				}

				state.probe = probe;
				renderSample( probe );
				panel.querySelector( '[data-wizard="next"]' ).disabled = false;
			} )
			.catch( ( e ) => {
				$( '[data-wizard-busy]' ).hidden = true;
				error( e.message );
			} );
	}

	function sampleTable( scan ) {
		if ( ! scan.sample.length ) {
			return el( 'p', { class: 'wizard__empty' }, text.none );
		}

		const cols = [ [ 'sku', text.sku ], [ 'name', text.name ], [ 'cost', text.cost ], [ 'stock', text.stock ], [ 'category', text.category ] ];
		const value = ( row, key ) => {
			if ( 'stock' === key && undefined === row.stock && undefined !== row.in_stock ) {
				return row.in_stock ? text.yes : text.no;
			}

			return undefined === row[ key ] || null === row[ key ] || '' === row[ key ] ? '—' : row[ key ];
		};

		return el( 'table', { class: 'table' }, [
			el( 'thead', {}, el( 'tr', {}, cols.map( ( c ) => el( 'th', {}, c[ 1 ] ) ) ) ),
			el( 'tbody', {}, scan.sample.map( ( row ) => el( 'tr', {}, cols.map( ( c ) => el( 'td', {}, value( row, c[ 0 ] ) ) ) ) ) ),
		] );
	}

	function count( scan ) {
		return el( 'p', { class: 'wizard__count' }, [ el( 'strong', {}, text.records + ': ' ), ( scan.cut ? text.atLeast + ' ' : '' ) + scan.records.toLocaleString( 'hr-HR' ) ] );
	}

	function renderSample( probe ) {
		const out = $( '[data-wizard-result]' );

		out.replaceChildren( ...Object.keys( probe.sources ).map( ( id ) => {
			const scan = probe.sources[ id ];

			return el( 'div', { class: 'panel panel--spreadsheet' }, [
				el( 'div', { class: 'panel__head' }, [
					el( 'div', {}, [
						el( 'strong', {}, text.source + ' ' + id + ' ' ),
						el( 'span', { class: 'wizard__tag' }, String( scan.format ).toUpperCase() ),
						// A limited source answers from its last download instead of a new call.
						scan.age ? el( 'span', { class: 'wizard__tag', title: text.keptTip }, text.kept.replace( '%d', Math.max( 1, Math.round( scan.age / 60 ) ) ) ) : '',
					] ),
				] ),
				el( 'div', { class: 'panel__body' }, [ count( scan ), sampleTable( scan ) ] ),
			] );
		} ) );
	}

	/* Step 3: one row per detected field, preselected from the suggestion. */
	function renderFields() {
		const feed = state.probe.sources.feed;
		const same = ( a, b ) => JSON.stringify( a ) === JSON.stringify( b );
		const chosen = ( path ) => Object.keys( feed.suggestion ).find( ( target ) => [].concat( 'images' === target ? feed.suggestion[ target ] : [ feed.suggestion[ target ] ] ).some( ( p ) => same( p, path ) ) ) || '';

		$( '[data-wizard-fields]' ).replaceChildren( ...feed.fields.map( ( field, i ) => {
			const select = el( 'select', { 'data-field': i }, Object.keys( data.targets ).map( ( key ) => el( 'option', { value: key }, data.targets[ key ] ) ) );

			select.value = chosen( field.path );

			return el( 'tr', {}, [
				el( 'td', {}, el( 'code', {}, 'string' === typeof field.path ? field.path : field.path.path || JSON.stringify( field.path ) ) ),
				el( 'td', { class: 'wizard__values' }, field.examples.join( ' · ' ) || '—' ),
				el( 'td', {}, field.fill + ' %' ),
				el( 'td', {}, select ),
			] );
		} ) );
		$( '[data-wizard-preview]' ).replaceChildren( count( feed ), sampleTable( feed ) );
	}

	function readMapping() {
		const mapping = {};

		form.querySelectorAll( '[data-wizard-fields] select' ).forEach( ( select ) => {
			if ( select.value ) {
				( mapping[ select.value ] = mapping[ select.value ] || [] ).push( select.dataset.field );
			}
		} );

		const keys = Object.keys( mapping );

		if ( [ 'sku', 'name', 'cost' ].some( ( key ) => ! keys.includes( key ) ) || ! ( keys.includes( 'stock' ) || keys.includes( 'in_stock' ) ) ) {
			error( text.required );

			return null;
		}

		state.mapping = mapping;

		return mapping;
	}

	function preview( button ) {
		const mapping = readMapping();

		if ( ! mapping ) {
			return Promise.reject( new Error( text.required ) );
		}

		busy( button, true );

		return post( 'cbc_wizard_preview', { token: state.token, mapping: JSON.stringify( mapping ) } )
			.then( ( scan ) => {
				state.probe.sources.feed = Object.assign( state.probe.sources.feed, scan );
				$( '[data-wizard-preview]' ).replaceChildren( count( scan ), sampleTable( scan ) );
			} )
			.finally( () => busy( button, false ) );
	}

	/* Step 4: categories of every source, with a shop category and an own margin. */
	function renderCategories() {
		const rows = $( '[data-wizard-categories]' );
		const cats = {};

		Object.values( state.probe.sources ).forEach( ( scan ) => Object.assign( cats, scan.categories ) );
		$( '[data-wizard-detail]' ).checked = state.custom;
		$( '[data-wizard-detail-toggle]' ).hidden = state.custom;
		$( '[data-wizard-detail-table]' ).hidden = ! state.custom;

		if ( ! Object.keys( cats ).length ) {
			return rows.replaceChildren( el( 'tr', {}, el( 'td', { colspan: 4 }, text.noCats ) ) );
		}

		rows.replaceChildren( ...Object.keys( cats ).map( ( key ) => {
			const cat = cats[ key ];
			const select = el( 'select', { 'data-term': '' }, data.shopCats.map( ( c ) => el( 'option', { value: c[ 0 ] }, c[ 1 ] ) ) );

			return el( 'tr', { 'data-key': key, 'data-depth': cat.path.length }, [
				el( 'td', { style: 'padding-left:' + ( cat.path.length * 16 - 4 ) + 'px' }, cat.path[ cat.path.length - 1 ] ),
				el( 'td', {}, cat.count.toLocaleString( 'hr-HR' ) ),
				el( 'td', {}, select ),
				el( 'td', {}, el( 'input', { type: 'number', min: '0', max: '999', step: 'any', 'data-margin': '' } ) ),
			] );
		} ) );
		placeholders();
	}

	/* The grey number in an empty margin field: the nearest parent's margin, else the default. */
	function placeholders() {
		const inherited = [];

		form.querySelectorAll( '[data-wizard-categories] tr[data-key]' ).forEach( ( row ) => {
			const depth = Number( row.dataset.depth );
			const input = row.querySelector( '[data-margin]' );

			input.placeholder = inherited[ depth - 1 ] || $( '[data-wizard-margin]' ).value.trim();
			inherited[ depth ] = input.value.trim() || input.placeholder;
		} );
	}

	function readCategories() {
		return Array.from( form.querySelectorAll( '[data-wizard-categories] tr[data-key]' ) )
			.map( ( row ) => ( { key: row.dataset.key, term: row.querySelector( '[data-term]' ).value, margin: row.querySelector( '[data-margin]' ).value.trim() } ) )
			.filter( ( cat ) => cat.term || '' !== cat.margin );
	}

	/* Step 5: summary of what will be saved. */
	function renderSummary() {
		const cats = readCategories();
		const records = Object.values( state.probe.sources ).map( ( scan ) => ( scan.cut ? text.atLeast + ' ' : '' ) + scan.records.toLocaleString( 'hr-HR' ) );
		const lines = [
			[ text.supplier, state.probe.name ],
			[ text.records, records.join( ' / ' ) ],
			[ text.defaultMargin, $( '[data-wizard-margin]' ).value + ' %' ],
			[ text.categories, cats.length + ' ' + text.mapped ],
			[ text.unmapped, text[ $( '[data-wizard-unmapped]' ).value ] ],
		];

		$( '[data-wizard-summary]' ).replaceChildren( ...lines.flatMap( ( line ) => [ el( 'dt', {}, line[ 0 ] ), el( 'dd', {}, line[ 1 ] ) ] ) );
	}

	function save( button ) {
		busy( button, true );
		post( 'cbc_wizard_save', {
			token: state.token,
			margin: $( '[data-wizard-margin]' ).value,
			unmapped: $( '[data-wizard-unmapped]' ).value,
			categories: JSON.stringify( readCategories() ),
			mapping: JSON.stringify( state.mapping ),
			run: button.dataset.run,
		} )
			.then( ( result ) => window.location.assign( result.redirect ) )
			.catch( ( e ) => {
				error( e.message );
				busy( button, false );
			} );
	}

	function next() {
		if ( 2 === state.step && ! state.custom ) {
			renderCategories();

			return show( 4 );
		}

		if ( 2 === state.step ) {
			renderFields();

			return show( 3 );
		}

		if ( 3 === state.step ) {
			return preview( $( '[data-step="3"] [data-wizard="preview"]' ) )
				.then( () => {
					renderCategories();
					show( 4 );
				} )
				.catch( ( e ) => error( e.message ) );
		}

		if ( '' === $( '[data-wizard-margin]' ).value.trim() || Number( $( '[data-wizard-margin]' ).value ) < 0 ) {
			return error( text.margin );
		}

		renderSummary();
		show( 5 );
	}

	function back() {
		show( 4 === state.step && ! state.custom ? 2 : Math.max( 1, state.step - 1 ) );
	}

	form.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '[data-wizard]' );

		if ( ! button ) {
			return;
		}

		const actions = {
			start: () => start( button ),
			next: next,
			back: back,
			preview: () => preview( button ).catch( ( e ) => error( e.message ) ),
			save: () => save( button ),
		};

		actions[ button.dataset.wizard ]();
	} );

	$( '[data-wizard-detail]' ).addEventListener( 'change', ( event ) => {
		$( '[data-wizard-detail-table]' ).hidden = ! event.target.checked;
	} );
	form.addEventListener( 'input', ( event ) => event.target.matches( '[data-wizard-margin], [data-margin]' ) && placeholders() );
	form.addEventListener( 'submit', ( event ) => event.preventDefault() );
} )();

/**
 * Novi dobavljač: five steps over cbc_wizard_start, _poll, _preview and _save. Every step is shown,
 * also for a template: step 3 maps the fields (field-map.js), step 4 the categories
 * (category-tree.js). Vanilla JS; uses cbcAdmin.post.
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
	const state = { step: 1, token: '', custom: false, probe: null, mapping: {}, map: '', tree: '' };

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
		const bar = $( '[data-cbc-progress=""]' );

		$( '[data-wizard-busy]' ).hidden = false;
		$( '[data-wizard-result]' ).replaceChildren();
		panel.querySelector( '[data-wizard="next"]' ).disabled = true;

		post( 'cbc_wizard_poll', { token: state.token } )
			.then( ( probe ) => {
				if ( 'queued' === probe.status || 'running' === probe.status ) {
					window.cbcAdmin.progress( bar, Object.assign( { title: text.probe }, probe.progress ) );
					status.textContent = Date.now() - since > 90000 ? text.slow : '';

					return window.setTimeout( () => 2 === state.step && poll( since ), 1500 );
				}

				$( '[data-wizard-busy]' ).hidden = true;

				if ( 'failed' === probe.status ) {
					return error( probe.message );
				}

				state.probe = probe;
				scans( $( '[data-wizard-result]' ), probe );
				panel.querySelector( '[data-wizard="next"]' ).disabled = false;
			} )
			.catch( ( e ) => {
				$( '[data-wizard-busy]' ).hidden = true;
				error( e.message );
			} );
	}

	/* The first products, completed from every source (Probe::products()); only columns with a value. */
	function productTable( products ) {
		if ( ! products.length ) {
			return el( 'p', { class: 'wizard__empty' }, text.none );
		}

		const value = ( row, key ) => {
			if ( 'stock' === key && undefined === row.stock && undefined !== row.in_stock ) {
				return row.in_stock ? text.yes : text.no;
			}

			return undefined === row[ key ] ? '' : String( row[ key ] );
		};
		const cols = [ 'sku', 'ean', 'name', 'brand', 'cost', 'msrp', 'stock', 'category', 'images' ].filter( ( key ) => products.some( ( row ) => '' !== value( row, key ) ) );

		return el( 'div', { class: 'panel panel--spreadsheet' }, [
			el( 'div', { class: 'panel__head' }, el( 'strong', {}, text.products ) ),
			el( 'div', { class: 'panel__body' }, el( 'table', { class: 'table' }, [
				el( 'thead', {}, el( 'tr', {}, cols.map( ( key ) => el( 'th', {}, text[ key ] ) ) ) ),
				el( 'tbody', {}, products.map( ( row ) => el( 'tr', {}, cols.map( ( key ) => el( 'td', {}, value( row, key ) || '—' ) ) ) ) ),
			] ) ),
		] );
	}

	/* Seconds as "40 min" or "3 h 5 min". */
	function duration( seconds ) {
		const minutes = Math.max( 1, Math.ceil( ( seconds || 0 ) / 60 ) );
		const hours = Math.floor( minutes / 60 );

		return ( hours ? hours + ' h' : '' ) + ( minutes % 60 ? ( hours ? ' ' : '' ) + ( minutes % 60 ) + ' min' : '' );
	}

	/* Records of each source and one table of the first products: the probe (step 2) and the preview (step 3). */
	function scans( out, probe ) {
		const counts = Object.keys( probe.sources ).map( ( id ) => {
			const scan = probe.sources[ id ];

			return el( 'p', { class: 'wizard__count' }, [
				el( 'strong', {}, text.source + ' ' + id + ' ' ),
				el( 'span', { class: 'wizard__tag' }, String( scan.format ).toUpperCase() ),
				' ' + text.records + ': ' + ( scan.cut ? text.atLeast + ' ' : '' ) + scan.records.toLocaleString( 'hr-HR' ) + ' ',
				// A limited source answers from its last download instead of a new call.
				scan.age ? el( 'span', { class: 'wizard__tag', title: text.keptTip }, text.kept.replace( '%1$s', duration( scan.age ) ).replace( '%2$s', duration( scan.wait ) ) ) : '',
			] );
		} );

		out.replaceChildren( ...counts, productTable( probe.products || [] ) );
	}

	/* Step 3: the mapping of every source, from the template or the suggestion; a new probe starts it again. */
	const map = window.cbcFieldMap( $( '[data-fieldmap]' ) );

	function renderFields() {
		if ( state.map !== state.token ) {
			map.load( state.probe.map );
			state.map = state.token;
			$( '[data-wizard-template-note]' ).hidden = state.custom;
			scans( $( '[data-wizard-preview]' ), state.probe );
		}
	}

	function preview( button ) {
		try {
			state.mapping = map.read();
		} catch ( e ) {
			return Promise.reject( e );
		}

		busy( button, true );

		return post( 'cbc_wizard_preview', { token: state.token, mapping: JSON.stringify( state.mapping ) } )
			.then( ( result ) => {
				Object.keys( result.sources ).forEach( ( id ) => Object.assign( state.probe.sources[ id ], result.sources[ id ] ) );
				state.probe.products = result.products;
				scans( $( '[data-wizard-preview]' ), state.probe );
			} )
			.finally( () => busy( button, false ) );
	}

	/* Step 4: the categories of every source as a tree (category-tree.js). */
	const tree = window.cbcCategoryTree( $( '[data-cattree]' ), {
		margin: () => $( '[data-wizard-margin]' ).value.trim(),
		unmapped: () => $( '[data-wizard-unmapped]' ).value,
	} );

	function renderCategories() {
		const cats = {};

		Object.values( state.probe.sources ).forEach( ( scan ) => Object.assign( cats, scan.categories ) );

		// A new sample or mapping brings other categories; back and forward keep the ticks and choices.
		const keys = Object.keys( cats ).sort();

		if ( state.tree !== state.token + keys.join( '|' ) ) {
			state.tree = state.token + keys.join( '|' );
			tree.load( keys.map( ( key ) => Object.assign( { key }, cats[ key ] ) ) );
		}
	}

	function readCategories() {
		return tree.read().categories.filter( ( cat ) => cat.term || '' !== cat.margin );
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
			[ text.excluded, tree.read().excluded.length ],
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
			excluded: JSON.stringify( tree.read().excluded ),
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
		show( Math.max( 1, state.step - 1 ) );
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

	form.addEventListener( 'input', ( event ) => event.target.matches( '[data-wizard-margin]' ) && tree.refresh() );
	form.addEventListener( 'change', ( event ) => event.target.matches( '[data-wizard-unmapped]' ) && tree.refresh() );
	form.addEventListener( 'submit', ( event ) => event.preventDefault() );
} )();

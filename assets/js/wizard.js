/**
 * Novi dobavljač: the steps in their order (data.steps, from Wizard::steps(): five, or six with the
 * margins per brand) over cbc_wizard_start, _poll, _preview, _join and _save. Every step is shown,
 * also for a template: connect the sources (sources.js: add, change, main, remove) while the sample
 * is fetched; mapping the fields (field-map.js; going on reads the samples again with that mapping,
 * for the categories and brands); categories (category-tree.js), and optionally which keys of each
 * source they come from; brands (their margins); summary and save. Vanilla JS; uses cbcAdmin.post.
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
	const steps = data.steps;
	// category: corrected category sources by source id (levels, split), sent with the mapping.
	const state = { step: steps[ 0 ], token: '', custom: false, probe: null, mapping: {}, category: {}, map: '', tree: '', brands: '' };

	const el = window.cbcAdmin.el;

	function error( message ) {
		const box = document.querySelector( '[data-wizard-error]' );

		box.querySelector( 'p' ).textContent = message || '';
		box.hidden = ! message;
	}

	function show( step ) {
		state.step = step;
		error( '' );
		form.querySelectorAll( '[data-wizard-panel]' ).forEach( ( panel ) => panel.classList.toggle( 'is-active', panel.dataset.step === step ) );
		document.querySelectorAll( '[data-wizard-step]' ).forEach( ( item ) => {
			item.classList.toggle( 'is-active', item.dataset.step === step );
			item.classList.toggle( 'is-done', steps.indexOf( item.dataset.step ) < steps.indexOf( step ) );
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
		$( '[data-wizard-note]' ).hidden = 'custom' !== value;
	}

	/* A template card picked by the user: its credentials come into view, below the admin bar, once drawn. */
	function reveal( value ) {
		const set = $( '[data-wizard-form="' + value + '"]' );
		const bar = document.getElementById( 'wpadminbar' );

		window.requestAnimationFrame( () => {
			const below = bar && 'fixed' === window.getComputedStyle( bar ).position ? bar.offsetHeight : 0;

			window.scrollTo( {
				top: Math.max( 0, set.getBoundingClientRect().top + window.scrollY - below - 16 ),
				behavior: window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth',
			} );
		} );
	}

	/* A custom source: the source form (sources.js) picks the address schemes and which access fields are sent. */
	const source = window.cbcSourceForm;
	const custom = () => $( '[data-wizard-form="custom"]' );

	/* What a custom source lacks (its name, then the source form's sources.js lacks()), as [ field, message ] or null. */
	function lacks() {
		if ( ! $( '[data-wizard-form="custom"] [name="values[name]"]' ).value.trim() ) {
			return [ 'name', text.needName ];
		}

		return source.lacks( custom(), text, false, browser.paths().length ? browser.paths() : null );
	}

	function ready() {
		const mode = $( 'input[name="cbc_source_mode"]:checked' );
		const pick = $( 'input[name="template"]:checked' );
		const hint = $( '[data-wizard-hint]' );
		const lack = pick && 'custom' === pick.value ? lacks() : null;
		let message = '';

		if ( ! pick ) {
			message = mode && 'template' === mode.value ? text.pickTemplate : text.pick;
		} else if ( lack ) {
			message = lack[ 1 ];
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

			if ( 'custom' !== event.target.value ) {
				reveal( event.target.value );
			}
		}

		ready();
	} );
	source.bind( custom() );
	form.addEventListener( 'input', ( event ) => event.target.closest( '[data-wizard-form="custom"]' ) && ready() );

	// FTP, FTPS and SFTP: the server's files; several chosen are several sources (the first the main one, changed in the next step).
	const browser = source.browser( custom(), {
		where: () => ( {} ),
		id: () => '',
		single: () => false,
		add: () => start( $( '[data-wizard="start"]' ) ),
	} );
	custom().addEventListener( 'change', ( event ) => event.target.matches( '[data-source-browse-pick]' ) && ready() );
	ready();

	/*
	 * Step 1 → 2: a template's access data as typed, or a custom source's name, logo and source form
	 * (sources.js: only the fields shown, the address of the server and path) with the files chosen on the server.
	 */
	function start( button ) {
		const pick = form.querySelector( 'input[name="template"]:checked' );

		if ( ! pick ) {
			return error( text.pick );
		}

		const own = 'custom' === pick.value;
		const lack = own ? lacks() : null;

		if ( lack ) {
			source.mark( custom(), lack[ 0 ] );

			return error( lack[ 1 ] );
		}

		const inputs = [ ...form.querySelectorAll( '[data-wizard-form="' + pick.value + '"] [name^="values["]' ) ].filter( ( input ) => ! input.disabled && ( ! own || ! input.hasAttribute( 'data-source-field' ) ) );
		const typed = Promise.all( inputs.map( ( input ) => ( 'file' === input.type ? source.read( input, text.certRead ) : Promise.resolve( input.value ) ) ) )
			.then( ( read ) => Object.fromEntries( inputs.map( ( input, i ) => [ input.name.slice( 7, -1 ), read[ i ] ] ) ) );

		busy( button, true );
		Promise.all( [ typed, own ? source.values( custom(), text.certRead ) : {} ] )
			.then( ( [ mine, sent ] ) => {
				const values = {};

				Object.entries( Object.assign( mine, sent ) ).forEach( ( [ key, value ] ) => ( values[ 'values[' + key + ']' ] = value ) );

				return post( 'cbc_wizard_start', Object.assign( { template: pick.value }, values, own && browser.paths().length ? { paths: browser.paths() } : {} ) );
			} )
			.then( ( result ) => {
				state.token = result.token;
				state.custom = own;
				show( 'connect' );
				poll();
			} )
			.catch( ( e ) => {
				error( e.message );

				if ( own ) {
					source.mark( custom(), e.field || '' );
				}
			} )
			.finally( () => busy( button, false ) );
	}

	/* Connect: the sources; a change runs the probe again (only a new or changed source is fetched). */
	const sources = window.cbcSources( $( '[data-sources]' ), {
		token: () => state.token,
		changed: ( token ) => {
			state.token = token;
			poll();
		},
	} );

	/* Connect: the probe runs in Action Scheduler; poll until done or failed. The draft's token is in the address, so a reload goes on with it. */
	function poll() {
		const panel = $( '[data-step="connect"]' );
		const url = new URL( window.location.href );

		url.searchParams.set( 'cbc_draft', state.token );
		window.history.replaceState( null, '', url.toString() );
		panel.querySelector( '[data-wizard="next"]' ).disabled = true;

		post( 'cbc_wizard_poll', { token: state.token } )
			.then( ( probe ) => {
				sources.load( probe.list );
				state.custom = probe.custom;

				if ( sources.progress( probe ) ) {
					return window.setTimeout( () => 'connect' === state.step && poll(), 1500 );
				}

				if ( 'failed' === probe.status ) {
					return error( probe.message );
				}

				state.probe = probe;
				state.category = {};
				panel.querySelector( '[data-wizard="next"]' ).disabled = false;
			} )
			.catch( ( e ) => {
				url.searchParams.delete( 'cbc_draft' );
				window.history.replaceState( null, '', url.toString() );
				sources.progress( {} );
				error( e.message );
			} );
	}

	/* Mapping: every source's, from the template or the suggestion; a new probe starts it again. */
	const map = window.cbcFieldMap( $( '[data-fieldmap]' ), { join: ( key, links ) => window.cbcAdmin.settled( 'cbc_wizard_join', { token: state.token, key: key, links: JSON.stringify( links || {} ) } ), preview: ( id, link ) => window.cbcAdmin.post( 'cbc_wizard_link', { token: state.token, id: id, link: link } ), rules: ( id, target, key, rules ) => window.cbcAdmin.post( 'cbc_wizard_rules', { token: state.token, id: id, target: target, key: key, rules: rules } ) } );

	function renderFields() {
		// Only another sample or other sources load the tables again; back and forward keep the choices.
		if ( state.map !== state.probe.map ) {
			map.load( state.probe.map );
			state.map = state.probe.map;
			$( '[data-wizard-template-note]' ).hidden = state.custom;
		}
	}

	/* The mapping with the corrected category sources. */
	function mapping() {
		const out = JSON.parse( JSON.stringify( state.mapping ) );

		Object.keys( state.category ).forEach( ( id ) => ( out[ id ] = Object.assign( out[ id ] || {}, { category: state.category[ id ] } ) ) );

		return out;
	}

	/* Mapping → categories: the samples read again with the mapping, for their categories and brands. */
	function preview( button, read ) {
		try {
			state.mapping = read ? map.read() : state.mapping;
		} catch ( e ) {
			return Promise.reject( e );
		}

		busy( button, true );

		return window.cbcAdmin.settled( 'cbc_wizard_preview', { token: state.token, mapping: JSON.stringify( mapping() ) } )
			.then( ( result ) => Object.keys( result.sources ).forEach( ( id ) => Object.assign( state.probe.sources[ id ], result.sources[ id ] ) ) )
			.finally( () => busy( button, false ) );
	}

	/* Categories: every source's as a tree (category-tree.js). */
	const tree = window.cbcCategoryTree( $( '[data-step="categories"] [data-cattree]' ), {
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

	/* Categories come from one source: its levels as set now (a correction, or what was detected or the template's). */
	const current = ( cat ) => ( state.category[ cat.id ] ? state.category[ cat.id ] : { levels: cat.levels, split: cat.split } );
	const gives = ( cat ) => null === current( cat ).levels || current( cat ).levels.length > 0;

	/* The source select (the source giving the categories first picked) and that source's levels. */
	function renderSources() {
		const select = $( '[data-wizard-catsource-source]' );
		const from = state.probe.category.find( gives );

		$( '[data-wizard-catsource-now]' ).textContent = from ? text.catFrom.replace( '%s', from.name ) : text.catNone;
		select.replaceChildren( ...state.probe.category.map( ( cat ) => el( 'option', { value: cat.id }, cat.name ) ) );
		select.value = ( from || state.probe.category[ 0 ] || {} ).id || '';
		window.cbcAdmin.select( select );
		select.dispatchEvent( new Event( 'cbc-paint' ) );
		renderLevels();
	}

	function renderLevels() {
		const cat = state.probe.category.find( ( c ) => c.id === $( '[data-wizard-catsource-source]' ).value );
		const own = cat ? current( cat ) : { levels: [], split: '' };
		const rule = $( '[data-wizard-catsource-rule]' );
		const rows = $( '[data-levels]' );

		rule.textContent = cat && null === own.levels ? text.rule.replace( '%s', cat.rule ) : text.noCategory;
		rule.hidden = ! cat || ( null !== own.levels && own.levels.length > 0 );
		rows.replaceChildren( ...( own.levels && own.levels.length ? own.levels : [ '' ] ).map( ( key, i ) => level( cat, key, i + 1 ) ) );
		rows.querySelectorAll( 'select' ).forEach( window.cbcAdmin.select );
		$( '[data-split]' ).value = own.split || '';
	}

	/* One level: the source's keys, none first; a level after the first can be removed. */
	function level( cat, key, n ) {
		const keys = cat ? cat.keys : {};
		const select = el( 'select', { 'aria-label': text.level.replace( '%d', n ), 'data-level': '' }, [ el( 'option', { value: '' }, text.none ) ].concat( Object.keys( keys ).map( ( path ) => el( 'option', { value: path }, keys[ path ] ) ) ) );

		select.value = key || '';

		return el( 'div', { class: 'wizard__catsource-level' }, [ select, el( 'button', { type: 'button', class: 'btn btn--ghost btn--icon btn--trash', 'aria-label': text.removeLevel, 'data-tooltip': text.removeLevel, 'data-level-remove': '' } ) ] );
	}

	/**
	 * The corrections the form asks for: the picked source gets its levels (its template rule stays when
	 * none is picked), every other source that gives categories now gives none (a replacement).
	 *
	 * @return {Object} Corrections by source id, as state.category.
	 */
	function candidate() {
		const id = $( '[data-wizard-catsource-source]' ).value;
		const levels = [ ...$( '[data-levels]' ).querySelectorAll( '[data-level]' ) ].map( ( select ) => select.value ).filter( Boolean );
		const split = $( '[data-split]' ).value;
		const out = {};

		state.probe.category.forEach( ( cat ) => {
			let want = null;

			if ( cat.id === id && levels.length ) {
				want = { levels: levels, split: split };
			} else if ( cat.id === id && null === cat.levels ) {
				want = null;
			} else if ( cat.id === id ) {
				throw new Error( text.needLevel );
			} else if ( null === cat.levels || cat.levels.length ) {
				want = { levels: [], split: '' };
			}

			// The same as detected or the template's is no correction.
			if ( want && JSON.stringify( [ want.levels, want.split ] ) !== JSON.stringify( [ cat.levels, cat.split ] ) ) {
				out[ cat.id ] = want;
			}
		} );

		return out;
	}

	/* "Primijeni": the samples read again with the candidate; only then it becomes the state, else nothing changes. */
	function applySources( button ) {
		let next;

		try {
			next = candidate();
		} catch ( e ) {
			return error( e.message );
		}

		if ( JSON.stringify( next ) === JSON.stringify( state.category ) ) {
			return error( '' );
		}

		const run = () => {
			const was = state.category;
			const scans = JSON.parse( JSON.stringify( state.probe.sources ) );

			state.category = next;
			error( '' );
			preview( button, false )
				.then( () => {
					// Other categories: the trees start again (no rule goes to a category of a similar name).
					state.tree = '';
					state.brands = '';
					brandTree && brandTree.load( [] );
					renderCategories();
					renderSources();
				} )
				.catch( ( e ) => {
					state.category = was;
					state.probe.sources = scans;
					error( e.message );
				} );
		};

		// Choices already made in the trees go: say so first.
		if ( readCategories().length || tree.read().excluded.length || readBrands().length ) {
			return window.cbcConfirm.open( { title: text.catTitle, message: text.catChange, confirm: text.catChangeOk, danger: true, onConfirm: run } );
		}

		run();
	}

	/* Brands: those of the sample with products in the categories going into the shop, a margin each. */
	/* Brands: the sample's brands' tree (category-tree.js), without the categories left out of the shop. */
	const brandTree = $( '[data-wizard-brands] [data-cattree]' ) && window.cbcCategoryTree( $( '[data-wizard-brands] [data-cattree]' ), {
		margin: () => $( '[data-wizard-margin]' ).value.trim(),
		unmapped: () => '',
	} );

	function renderBrands() {
		const off = tree.read().excluded;
		const out = ( key ) => '' !== key && off.some( ( o ) => key === o || key.startsWith( o + ' > ' ) );
		const nodes = {};
		const branded = new Set();
		const shown = new Set();

		// Rows of the brands' tree (a draft from before has none: its next reading brings them).
		Object.values( state.probe.sources ).forEach( ( scan ) => Object.entries( scan.brands || {} ).forEach( ( [ key, node ] ) => Array.isArray( node.path ) && ( nodes[ key ] = node ) ) );
		Object.values( nodes ).filter( ( node ) => node.path.length > 1 ).forEach( ( node ) => {
			branded.add( node.path[ 0 ] );

			if ( ! out( node.category ) ) {
				shown.add( node.path[ 0 ] );
			}
		} );

		// A brand whose every category is left out goes too; one without categories (another source has them) stays.
		const keys = Object.keys( nodes ).sort().filter( ( key ) => ( nodes[ key ].path.length > 1 ? ! out( nodes[ key ].category ) : ! branded.has( nodes[ key ].path[ 0 ] ) || shown.has( nodes[ key ].path[ 0 ] ) ) );

		$( '[data-wizard-brands-none]' ).hidden = keys.length > 0;

		// A new sample, mapping or choice of categories brings other rows; back and forward keep the margins.
		if ( state.brands !== state.token + keys.join( '|' ) ) {
			const kept = Object.fromEntries( readBrands().map( ( row ) => [ row.key, row.margin ] ) );

			state.brands = state.token + keys.join( '|' );
			brandTree.load( keys.map( ( key ) => Object.assign( { key, margin: kept[ key ] || '' }, nodes[ key ] ) ) );
		}
	}

	/** @return {Object[]} Key and margin of the brands' rows with a margin (0 is one). */
	function readBrands() {
		return brandTree ? brandTree.read().categories.filter( ( row ) => '' !== row.margin ).map( ( row ) => ( { key: row.key, margin: row.margin } ) ) : [];
	}

	/* Summary of what will be saved. */
	function renderSummary() {
		const cats = readCategories();
		const records = Object.values( state.probe.sources ).map( ( scan ) => scan.records.toLocaleString( 'hr-HR' ) );
		const lines = [
			[ text.supplier, state.probe.name ],
			[ text.records, records.join( ' / ' ) ],
			[ text.defaultMargin, $( '[data-wizard-margin]' ).value + ' %' ],
			[ text.categories, cats.length + ' ' + text.mapped ],
			[ text.unmapped, text[ $( '[data-wizard-unmapped]' ).value ] ],
			[ text.excluded, tree.read().excluded.length ],
		].concat( steps.includes( 'brands' ) ? [ [ text.brands, readBrands().length ] ] : [] );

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
			brands: JSON.stringify( steps.includes( 'brands' ) ? readBrands() : [] ),
			mapping: JSON.stringify( mapping() ),
			run: button.dataset.run,
		} )
			.then( ( result ) => window.location.assign( result.redirect ) )
			.catch( ( e ) => {
				error( e.message );
				busy( button, false );
			} );
	}

	/* Entering a step draws it from what the earlier ones set; going back keeps what was chosen. */
	const enter = {
		mapping: renderFields,
		categories: () => {
			renderCategories();
			renderSources();
		},
		brands: renderBrands,
		summary: renderSummary,
	};

	/* Leaving a step forward checks it (a promise: the mapping reads the samples again). */
	const leave = {
		mapping: () => preview( $( '[data-step="mapping"] [data-wizard="next"]' ), true ),
		categories: () => ( '' === $( '[data-wizard-margin]' ).value.trim() || Number( $( '[data-wizard-margin]' ).value ) < 0 ? Promise.reject( new Error( text.margin ) ) : Promise.resolve() ),
	};

	function next() {
		const to = steps[ steps.indexOf( state.step ) + 1 ];

		( leave[ state.step ] || ( () => Promise.resolve() ) )()
			.then( () => {
				( enter[ to ] || ( () => {} ) )();
				show( to );
			} )
			.catch( ( e ) => error( e.message ) );
	}

	function back() {
		show( steps[ Math.max( 0, steps.indexOf( state.step ) - 1 ) ] );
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
			save: () => save( button ),
		};

		actions[ button.dataset.wizard ]();
	} );

	// Category source: another source shows its levels, a level more or less, and "Primijeni".
	form.addEventListener( 'click', ( event ) => {
		const add = event.target.closest( '[data-level-add]' );
		const remove = event.target.closest( '[data-level-remove]' );
		const apply = event.target.closest( '[data-wizard-catsource-apply]' );

		if ( add ) {
			const levels = $( '[data-levels]' );
			const row = level( state.probe.category.find( ( c ) => c.id === $( '[data-wizard-catsource-source]' ).value ), '', levels.children.length + 1 );

			levels.append( row );
			window.cbcAdmin.select( row.querySelector( 'select' ) );
		}

		if ( remove && remove.closest( '[data-levels]' ).children.length > 1 ) {
			remove.closest( '.wizard__catsource-level' ).remove();
		}

		if ( apply ) {
			applySources( apply );
		}
	} );

	form.addEventListener( 'change', ( event ) => event.target.matches( '[data-wizard-catsource-source]' ) && renderLevels() );
	form.addEventListener( 'input', ( event ) => event.target.matches( '[data-wizard-margin]' ) && tree.refresh() );
	form.addEventListener( 'change', ( event ) => event.target.matches( '[data-wizard-unmapped]' ) && tree.refresh() );
	form.addEventListener( 'submit', ( event ) => event.preventDefault() );

	// A reload during the connection (or a return to the page) goes on with the same draft.
	state.token = new URL( window.location.href ).searchParams.get( 'cbc_draft' ) || '';

	if ( state.token ) {
		show( 'connect' );
		poll();
	}
} )();

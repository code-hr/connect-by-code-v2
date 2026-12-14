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
	// auto: a test from Povezivanje goes on to the mapping once its analysis is done.
	// kept, brandsKept: choices of the category and brand rows by key, while other settings show other rows.
	const state = { step: steps[ 0 ], token: '', custom: false, auto: false, probe: null, mapping: {}, category: {}, map: '', catset: '', tree: '', brands: '', kept: {}, brandsKept: {} };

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
		// The progress and the sources are a part of Povezivanje: the stepper shows that step.
		const at = 'connect' === step ? 'source' : step;

		document.querySelectorAll( '[data-wizard-step]' ).forEach( ( item ) => {
			item.classList.toggle( 'is-active', item.dataset.step === at );
			item.classList.toggle( 'is-done', steps.indexOf( item.dataset.step ) < steps.indexOf( at ) );
		} );
		window.scrollTo( 0, 0 );
	}

	function busy( button, on ) {
		if ( ! button ) {
			return;
		}

		button.disabled = on;
		button.classList.toggle( 'is-loading', on );
	}

	/* Povezivanje: a supplier picked opens its form only; the test waits for a valid pick. */
	function creds( value ) {
		form.querySelectorAll( '[data-wizard-form]' ).forEach( ( set ) => {
			const on = set.dataset.wizardForm === value;

			set.hidden = ! on;
			set.disabled = ! on;
		} );
	}

	/* An optional group of sources (a template's toggle): its fields show and are sent only while it is on. */
	function group( toggle ) {
		const body = toggle.closest( '[data-wizard-group]' ).querySelector( '[data-wizard-group-body]' );

		if ( body ) {
			body.hidden = ! toggle.checked;
			body.disabled = ! toggle.checked;
		}
	}

	/* A supplier picked by the user: its form comes into view, below the admin bar, once drawn. */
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

	/*
	 * A custom supplier: its sources, each the source form (sources.js: the address schemes and which
	 * access fields are sent) with its own browser of the server; "Dodaj izvor" adds one, any transport.
	 */
	const source = window.cbcSourceForm;
	const custom = () => $( '[data-wizard-form="custom"]' );
	const blocks = () => [ ...custom().querySelectorAll( '[data-wizard-source]' ) ];
	const browsers = new Map();
	let added = 1;

	/* A source's name in messages and in "Prijava na poslužitelj": as typed, else its number. */
	const label = ( block, n ) => ( ( block.querySelector( '[data-source-field="name"]' ) || {} ).value || '' ).trim() || text.sourceN.replace( '%d', n + 1 );

	/* Each other source may sign in with the access data of a source above it of its transport (same: never a copy). */
	function shared() {
		const all = blocks();

		all.forEach( ( block, i ) => {
			const title = block.querySelector( '[data-wizard-source-title]' );

			if ( title ) {
				title.textContent = text.sourceN.replace( '%d', i + 1 );
			}

			if ( i ) {
				source.access( block, all.slice( 0, i ).map( ( one, n ) => ( { id: one.dataset.wizardSource, label: label( one, n ), transport: source.transport( one ) } ) ), '', block.querySelector( '[data-source-same]' ).value );
			}
		} );
	}

	function setup( block ) {
		source.bind( block );
		// FTP, FTPS and SFTP: the server's files; several chosen are several sources (the first the main one, changed later).
		browsers.set( block, source.browser( block, {
			where: () => ( {} ),
			id: () => '',
			single: () => false,
			add: () => start( $( '[data-wizard="start"]' ) ),
		} ) );
		block.addEventListener( 'change', ( event ) => event.target.matches( '[data-source-browse-pick]' ) && ready() );
	}

	/* What a custom supplier lacks (its name, then each source's sources.js lacks()), as [ field, message, source ] or null. */
	function lacks() {
		if ( ! $( '[data-wizard-form="custom"] [name="values[name]"]' ).value.trim() ) {
			return [ 'name', text.needName, null ];
		}

		for ( const [ i, block ] of blocks().entries() ) {
			const paths = browsers.get( block ).paths();
			const lack = source.lacks( block, text, false, paths.length ? paths : null );

			if ( lack ) {
				return [ lack[ 0 ], ( i ? label( block, i ) + ': ' : '' ) + lack[ 1 ], block ];
			}
		}

		return null;
	}

	function ready() {
		const pick = $( 'input[name="template"]:checked' );
		const hint = $( '[data-wizard-hint]' );
		const lack = pick && 'custom' === pick.value ? lacks() : null;
		let message = '';

		if ( ! pick ) {
			message = text.pick;
		} else if ( lack ) {
			message = lack[ 1 ];
		}

		$( '[data-wizard="start"]' ).disabled = !! message;
		hint.textContent = message;
		hint.hidden = ! message;
	}

	form.addEventListener( 'change', ( event ) => {
		if ( 'template' === event.target.name ) {
			creds( event.target.value );
			reveal( event.target.value );
		} else if ( event.target.matches( '[data-wizard-group-toggle]' ) ) {
			group( event.target );
		}

		ready();
	} );
	form.querySelectorAll( '[data-wizard-group-toggle]' ).forEach( group );
	blocks().forEach( setup );
	form.addEventListener( 'input', ( event ) => event.target.closest( '[data-wizard-form="custom"]' ) && ready() );
	// A source's name or transport changes what the sources below it may sign in with.
	custom().addEventListener( 'change', ( event ) => event.target.matches( '[data-source-transport], [data-source-part="tls"], [data-source-field="name"]' ) && shared() );
	custom().addEventListener( 'click', ( event ) => {
		const drop = event.target.closest( '[data-wizard-source-drop]' );

		if ( event.target.closest( '[data-wizard-source-add]' ) ) {
			const holder = document.createElement( 'div' );

			holder.innerHTML = $( '[data-wizard-source-template]' ).innerHTML.replaceAll( '__KEY__', 'more' + ++added ).trim();

			const block = holder.firstElementChild;

			$( '[data-wizard-source-list]' ).append( block );
			window.cbcAdmin.selects( block );
			setup( block );
		} else if ( drop ) {
			browsers.delete( drop.closest( '[data-wizard-source]' ) );
			drop.closest( '[data-wizard-source]' ).remove();
		} else {
			return;
		}

		shared();
		ready();
	} );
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
		const main = blocks()[ 0 ];

		if ( lack ) {
			source.mark( lack[ 2 ] || custom(), lack[ 0 ] );

			return error( lack[ 1 ] );
		}

		// What is sent: the fields shown (a group that is off, or a hidden field, is disabled), and each optional group on or off.
		const inputs = [ ...form.querySelectorAll( '[data-wizard-form="' + pick.value + '"] [name^="values["]' ) ].filter( ( input ) => ! input.matches( ':disabled' ) && ( ! own || ! input.hasAttribute( 'data-source-field' ) ) );
		const groups = Object.fromEntries( [ ...form.querySelectorAll( '[data-wizard-form="' + pick.value + '"] [data-wizard-group-toggle]' ) ].map( ( toggle ) => [ toggle.name, toggle.checked ? '1' : '0' ] ) );
		const typed = Promise.all( inputs.map( ( input ) => ( 'file' === input.type ? source.read( input, text.certRead ) : Promise.resolve( input.value ) ) ) )
			.then( ( read ) => Object.fromEntries( inputs.map( ( input, i ) => [ input.name.slice( 7, -1 ), read[ i ] ] ) ) );

		// A custom supplier's other sources: each its values, the files chosen on its server and its key (for same and for a field to correct).
		const more = own ? Promise.all( blocks().slice( 1 ).map( ( block ) => source.values( block, text.certRead ).then( ( values ) => ( { key: block.dataset.wizardSource, values: values, paths: browsers.get( block ).paths() } ) ) ) ) : [];

		busy( button, true );
		Promise.all( [ typed, own ? source.values( main, text.certRead ) : {}, more ] )
			.then( ( [ mine, sent, others ] ) => {
				const values = {};
				const paths = own ? browsers.get( main ).paths() : [];

				Object.entries( Object.assign( mine, sent ) ).forEach( ( [ key, value ] ) => ( values[ 'values[' + key + ']' ] = value ) );

				return post( 'cbc_wizard_start', Object.assign( { template: pick.value }, values, groups, paths.length ? { paths: paths } : {}, others.length ? { more: JSON.stringify( others ) } : {} ) );
			} )
			.then( ( result ) => {
				state.token = result.token;
				state.custom = own;
				state.auto = true;
				show( 'connect' );
				poll();
			} )
			.catch( ( e ) => {
				error( e.message );

				if ( own ) {
					source.mark( ( e.within && $( '[data-wizard-source="' + e.within + '"]' ) ) || main, e.field || '' );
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
					// A source needs the user (its server key, the file of a ZIP, another address): the sources stay open.
					state.auto = false;

					return error( probe.message );
				}

				state.probe = probe;
				state.category = {};

				// An optional group of sources that is not available: connected without it, said once and plainly.
				const warning = document.querySelector( '[data-wizard-warning]' );

				warning.querySelector( 'p' ).textContent = ( probe.skipped || [] ).join( ' ' );
				warning.hidden = ! ( probe.skipped || [] ).length;
				panel.querySelector( '[data-wizard="next"]' ).disabled = false;

				// Tested and analysed from Povezivanje: straight on to the mapping, no technical step between.
				if ( state.auto && 'connect' === state.step ) {
					state.auto = false;
					next();
				}
			} )
			.catch( ( e ) => {
				url.searchParams.delete( 'cbc_draft' );
				window.history.replaceState( null, '', url.toString() );
				sources.progress( {} );
				error( e.message );
			} );
	}

	/* Mapping: every source's, from the template or the suggestion; a new probe starts it again. */
	const map = window.cbcFieldMap( $( '[data-fieldmap]' ), { join: ( key, links ) => window.cbcAdmin.settled( 'cbc_wizard_join', { token: state.token, key: key, links: JSON.stringify( links || {} ) } ), preview: ( id, link ) => window.cbcAdmin.post( 'cbc_wizard_link', { token: state.token, id: id, link: link } ), rules: ( id, target, key, rules ) => window.cbcAdmin.post( 'cbc_wizard_rules', { token: state.token, id: id, target: target, key: key, rules: rules } ), value: ( id, target, key, value ) => window.cbcAdmin.post( 'cbc_wizard_value', { token: state.token, id: id, target: target, key: key, value: value } ), chain: ( id, target, chain ) => window.cbcAdmin.post( 'cbc_wizard_chain', { token: state.token, id: id, target: target, chain: chain } ), stock: ( id, key, stock ) => window.cbcAdmin.post( 'cbc_wizard_stock', { token: state.token, id: id, key: key, stock: stock } ) } );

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
			.then( ( result ) => {
				Object.keys( result.sources ).forEach( ( id ) => Object.assign( state.probe.sources[ id ], result.sources[ id ] ) );
				state.probe.setup = result.setup;
			} )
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
			// Choices stay by category key, also through other category settings and back (state.kept).
			if ( state.tree ) {
				const read = tree.read();
				const off = new Set( read.excluded );

				read.categories.forEach( ( cat ) => ( state.kept[ cat.key ] = { term: cat.term, margin: cat.margin, off: off.has( cat.key ) } ) );
			}

			state.tree = state.token + keys.join( '|' );
			tree.load( keys.map( ( key ) => Object.assign( { key }, cats[ key ], state.kept[ key ] || {} ) ) );
		}
	}

	function readCategories() {
		return tree.read().categories.filter( ( cat ) => cat.term || '' !== cat.margin );
	}

	/* The compact line over the step: the server's words (Field_Map::category_setup()), one for the tab and the wizard. */
	function renderSetup() {
		const setup = state.probe.setup || { ok: true, from: '', refs: '' };
		const box = $( '[data-category-setup]' );

		box.classList.toggle( 'is-ok', !! setup.ok );
		box.classList.toggle( 'is-warn', ! setup.ok );
		box.querySelector( '[data-category-setup-from]' ).textContent = setup.from;
		box.querySelector( '[data-category-setup-refs]' ).textContent = setup.refs;
	}

	/*
	 * "Postavke kategorija" (category-settings.js): the modal of the tab, from cbc_wizard_poll. The
	 * levels are corrections in state.category, the links those of the mapping (its Napredne
	 * postavke show them too); applied only when the samples, read again with them, give categories.
	 */
	const mapLink = ( id ) => $( '[data-fieldmap] [data-link][data-link-id="' + id + '"]' );
	let catset = null;

	function loadCatset() {
		const slot = $( '[data-wizard-catset]' );

		if ( state.catset === state.probe.catset ) {
			return;
		}

		slot.innerHTML = state.probe.catset;
		window.cbcAdmin.selects( slot );
		state.catset = state.probe.catset;
		catset = slot.querySelector( '[data-catset]' ) && window.cbcCategorySettings( slot.querySelector( '[data-catset]' ), {
			current: ( cat ) => state.category[ cat.id ] || { levels: cat.levels, split: cat.split },
			links: () => Object.fromEntries( Object.keys( state.mapping ).filter( ( id ) => state.mapping[ id ].link ).map( ( id ) => [ id, state.mapping[ id ].link ] ) ),
			chosen: () => {
				const read = tree.read();

				return read.categories.filter( ( cat ) => cat.term || '' !== cat.margin ).map( ( cat ) => cat.key ).concat( read.excluded );
			},
			preview: ( settings ) => window.cbcAdmin.settled( 'cbc_wizard_categories', { token: state.token, mapping: JSON.stringify( mapping() ), categories: JSON.stringify( settings ) } ),
			apply: applyCatset,
			linkPreview: ( id, link ) => post( 'cbc_wizard_link', { token: state.token, id: id, link: link } ),
		} );
	}

	function applyCatset( settings ) {
		const was = { category: state.category, links: {} };
		const category = Object.assign( {}, state.category );

		Object.keys( settings ).forEach( ( id ) => {
			const one = settings[ id ];
			const cat = state.probe.category.find( ( c ) => c.id === id );

			// The same as detected or the template's is no correction.
			if ( one.category && cat && JSON.stringify( [ one.category.levels, one.category.split ] ) === JSON.stringify( [ cat.levels, cat.split ] ) ) {
				delete category[ id ];
			} else if ( one.category ) {
				category[ id ] = one.category;
			}

			if ( one.link && mapLink( id ) ) {
				was.links[ id ] = mapLink( id ).cbcLink();
				mapLink( id ).cbcLinkSet( one.link );
			}
		} );

		state.category = category;

		return preview( null, true )
			.then( () => {
				// Choices made stay by their category (renderCategories()); brands follow the categories.
				renderCategories();
				renderSetup();
			} )
			.catch( ( e ) => {
				state.category = was.category;
				Object.keys( was.links ).forEach( ( id ) => mapLink( id ).cbcLinkSet( was.links[ id ] ) );
				state.mapping = map.read();
				throw e;
			} );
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
			if ( state.brands ) {
				brandTree.read().categories.forEach( ( row ) => ( state.brandsKept[ row.key ] = row.margin ) );
			}

			state.brands = state.token + keys.join( '|' );
			brandTree.load( keys.map( ( key ) => Object.assign( { key, margin: state.brandsKept[ key ] || '' }, nodes[ key ] ) ) );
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

	/* The currencies other than the shop's the prices are in (the profile's, the mapped ones): a rate each, kept while going back and forth. */
	function renderRates() {
		const box = $( '[data-wizard-rates]' );
		const shop = state.probe.shop_currency || '';
		const kept = Object.fromEntries( [ ...box.querySelectorAll( '[data-wizard-rate]' ) ].map( ( input ) => [ input.dataset.wizardRate, input.value ] ) );
		const codes = [ ...new Set( [ state.probe.currency || '' ].concat( ...Object.values( state.probe.sources ).map( ( scan ) => scan.currencies || [] ) ) ) ].filter( ( code ) => code && code !== shop ).sort();

		box.replaceChildren( ...codes.map( ( code ) => {
			const row = $( '[data-wizard-rate-row]' ).content.firstElementChild.cloneNode( true );
			const input = row.querySelector( '[data-wizard-rate]' );

			input.id = 'cbc-rate-' + code;
			input.dataset.wizardRate = code;
			input.name = 'rates[' + code + ']';
			input.value = kept[ code ] || '';
			row.querySelector( '[data-wizard-rate-label]' ).textContent = box.dataset.label.replace( '%s', code );
			row.querySelector( '[data-wizard-rate-label]' ).htmlFor = input.id;
			row.querySelector( '[data-wizard-rate-shop]' ).textContent = shop;

			return row;
		} ) );
	}

	const rates = () => Object.fromEntries( [ ...document.querySelectorAll( '[data-wizard-rate]' ) ].map( ( input ) => [ input.dataset.wizardRate, input.value.trim() ] ) );

	function save( button ) {
		busy( button, true );
		post( 'cbc_wizard_save', {
			rates: JSON.stringify( rates() ),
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
			renderRates();
			renderCategories();
			renderSetup();
			loadCatset();
		},
		brands: renderBrands,
		summary: renderSummary,
	};

	/* Leaving a step forward checks it (a promise: the mapping reads the samples again). */
	const leave = {
		mapping: () => preview( $( '[data-step="mapping"] [data-wizard="next"]' ), true ),
		categories: () => {
			const missing = [ ...document.querySelectorAll( '[data-wizard-rate]' ) ].find( ( input ) => ! ( parseFloat( input.value.replace( ',', '.' ) ) > 0 ) );

			if ( missing ) {
				missing.setAttribute( 'aria-invalid', 'true' );
				missing.focus( { preventScroll: true } );

				return Promise.reject( new Error( $( '[data-wizard-rates]' ).dataset.missing ) );
			}

			return '' === $( '[data-wizard-margin]' ).value.trim() || Number( $( '[data-wizard-margin]' ).value ) < 0 ? Promise.reject( new Error( text.margin ) ) : Promise.resolve();
		},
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

	/* Back from the mapping is Povezivanje (the sources are opened on their own button). */
	function back() {
		show( 'mapping' === state.step ? 'source' : steps[ Math.max( 0, steps.indexOf( state.step ) - 1 ) ] );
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
			sources: () => show( 'connect' ),
			'add-source': () => {
				show( 'connect' );
				$( '[data-step="connect"] [data-source-add]' ).click();
			},
		};

		actions[ button.dataset.wizard ]();
	} );

	// "Postavke" of the categories: the modal.
	form.addEventListener( 'click', ( event ) => event.target.closest( '[data-catset-open]' ) && catset && catset.open() );

	form.addEventListener( 'input', ( event ) => event.target.matches( '[data-wizard-margin]' ) && tree.refresh() );
	form.addEventListener( 'change', ( event ) => event.target.matches( '[data-wizard-unmapped]' ) && tree.refresh() );
	form.addEventListener( 'submit', ( event ) => event.preventDefault() );

	// A reload during the connection (or a return to the page) goes on with the same draft.
	state.token = new URL( window.location.href ).searchParams.get( 'cbc_draft' ) || '';

	if ( state.token ) {
		state.auto = true;
		show( 'connect' );
		poll();
	}
} )();

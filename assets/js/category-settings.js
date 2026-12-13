/**
 * "Postavke kategorija" (templates/partials/category-settings.php): one modal for the wizard's step
 * Kategorije and the tab Kategorije i marže. The source the categories come from and its levels,
 * optionally a source of the hierarchy and one of the display names (their links and trees are the
 * link component, admin.js link(), under "Stablo i veze izvora", which opens itself when one is not
 * complete), the hierarchy from the sample's local files, and Odustani / Primijeni postavke.
 *
 *     const set = window.cbcCategorySettings( dialog, {
 *         current: ( cat ) => ( { levels, split } ), // a source's levels as set now (default: the saved ones)
 *         links: () => ( { id: link } ),             // the sources' links as set now (default: as the page drew them)
 *         chosen: () => [ key ],                     // categories with choices of their own (shop category, margin, left out)
 *         preview: ( settings ) => Promise,          // { categories } from the local files
 *         apply: ( settings ) => Promise,            // rejected: the reason shows, the modal stays open
 *         linkPreview: ( id, link ) => Promise,      // "Pregledaj vezu" of a link
 *     } );
 *     set.open();
 *
 * Settings by source id: category (levels, split) for the sources whose categories change (the one
 * picked gets its levels, any other that gives categories none), link for the sources whose link
 * changes (one no longer picked as the hierarchy or names is joined plainly again). Odustani and Esc
 * change nothing: the next open starts from the configuration again. Vanilla JS.
 */
( function () {
	'use strict';

	const el = window.cbcAdmin.el;
	const plain = { source: '', to: '', key: '', tree: null };

	window.cbcCategorySettings = function ( dialog, options ) {
		const cats = JSON.parse( dialog.dataset.catsetCats || '[]' );
		const text = JSON.parse( dialog.dataset.catsetText || '{}' );
		const q = ( selector ) => dialog.querySelector( selector );
		const source = q( '[data-catset-source]' );
		const levels = q( '[data-catset-levels]' );
		const split = q( '[data-catset-split]' );
		const splitBox = q( '[data-catset-split-box]' );
		const rule = q( '[data-catset-rule]' );
		const advanced = q( '[data-catset-advanced]' );
		const paths = q( '[data-catset-paths]' );
		const note = q( '[data-catset-preview-note]' );
		const refs = [ ...dialog.querySelectorAll( '[data-catset-ref]' ) ];
		const boxes = Object.fromEntries( [ ...dialog.querySelectorAll( '[data-catset-link]' ) ].map( ( wrap ) => [ wrap.dataset.catsetLink, wrap.querySelector( '[data-link]' ) ] ) );
		const current = options.current || ( ( cat ) => ( { levels: cat.levels, split: cat.split } ) );
		const gives = ( cat ) => null === current( cat ).levels || current( cat ).levels.length > 0;
		const role = ( link ) => ( link && link.tree ? ( link.tree.label ? 'names' : 'tree' ) : '' );
		const paint = ( select ) => select.dispatchEvent( new Event( 'cbc-paint' ) );
		const complete = ( link ) => !! ( link.source && link.key && link.tree && link.tree.id && link.tree.parent && link.tree.name && ( Array.isArray( link.to ) ? link.to.length : link.to ) );
		const linksNow = () => Object.fromEntries( Object.keys( boxes ).map( ( id ) => [ id, boxes[ id ].cbcLink() ] ) );
		const note0 = note.textContent;

		Object.values( boxes ).forEach( window.cbcAdmin.link );

		const drawn = linksNow();
		let was = {};

		function error( message ) {
			q( '[data-catset-error]' ).replaceChildren( ...( message ? [ el( 'div', { class: 'alert alert--error', role: 'alert' }, [ el( 'span', { class: 'alert__icon', 'aria-hidden': 'true' } ), el( 'p', {}, message ) ] ) ] : [] ) );
		}

		/* One level: the source's keys, none first; a level after the first can be removed. */
		function level( cat, key, n ) {
			const keys = cat ? cat.keys : {};
			const select = el( 'select', { 'aria-label': text.level.replace( '%d', n ), 'data-catset-level': '' }, [ el( 'option', { value: '' }, text.none ) ].concat( Object.keys( keys ).map( ( path ) => el( 'option', { value: path }, keys[ path ] ) ) ) );

			select.value = key || '';

			return el( 'div', { class: 'catset__level' }, [ el( 'span', { class: 'catset__level-name' }, text.level.replace( '%d', n ) ), select, el( 'button', { type: 'button', class: 'btn btn--ghost btn--icon btn--trash', 'aria-label': text.removeLevel, 'data-tooltip': text.removeLevel, 'data-catset-level-remove': '' } ) ] );
		}

		/* Razina 1, 2… in order; the separator only for one key with the whole path (or one already set). */
		function number() {
			[ ...levels.children ].forEach( ( row, i ) => {
				row.querySelector( '.catset__level-name' ).textContent = text.level.replace( '%d', i + 1 );
				row.querySelector( 'select' ).setAttribute( 'aria-label', text.level.replace( '%d', i + 1 ) );
			} );
			splitBox.hidden = levels.children.length > 1 && '' === split.value;
		}

		function renderLevels() {
			const cat = cats.find( ( c ) => c.id === source.value );
			const now = cat ? current( cat ) : { levels: [], split: '' };

			rule.textContent = cat && null === now.levels ? text.rule.replace( '%s', cat.rule ) : text.noCategory;
			rule.hidden = ! cat || ( null !== now.levels && now.levels.length > 0 );
			levels.replaceChildren( ...( now.levels && now.levels.length ? now.levels : [ '' ] ).map( ( key, i ) => level( cat, key, i + 1 ) ) );
			levels.querySelectorAll( 'select' ).forEach( window.cbcAdmin.select );
			split.value = now.split || '';
			number();
		}

		/* The links of the sources picked as the hierarchy or names; open when one is not complete. */
		function renderRefs() {
			const picked = refs.map( ( select ) => select.value ).filter( Boolean );

			dialog.querySelectorAll( '[data-catset-link]' ).forEach( ( wrap ) => {
				const ref = refs.find( ( select ) => select.value === wrap.dataset.catsetLink );

				wrap.hidden = ! ref;
				wrap.open = !! ref && ! complete( boxes[ ref.value ].cbcLink() );
				wrap.querySelector( '[data-catset-link-role]' ).textContent = ref ? text[ ref.dataset.catsetRef ] : '';
			} );

			if ( advanced ) {
				advanced.hidden = ! picked.length;
				advanced.open = picked.some( ( id ) => ! complete( boxes[ id ].cbcLink() ) );
			}
		}

		/* A source picked for a part it has no tree for: a tree of that part, linked to the categories' source (names: to the hierarchy). */
		function preset( select ) {
			const id = select.value;
			const part = select.dataset.catsetRef;
			const other = refs.find( ( one ) => one !== select );

			if ( other && other.value === id ) {
				other.value = '';
				paint( other );
			}

			if ( ! id || role( boxes[ id ].cbcLink() ) === part ) {
				return;
			}

			const link = boxes[ id ].cbcLink();
			const parent = 'names' === part && other && other.value ? other.value : source.value;

			boxes[ id ].cbcLinkSet( {
				source: parent === id ? '' : parent,
				to: link.source === parent ? link.to : '',
				key: link.key,
				tree: Object.assign( { id: '', parent: '', name: '', root: 'empty', drop: false }, link.tree || {}, { label: 'names' === part } ),
			} );
		}

		/**
		 * The settings the form asks for (see above).
		 *
		 * @return {Object} By source id.
		 */
		function settings() {
			const picked = [ ...levels.querySelectorAll( '[data-catset-level]' ) ].map( ( select ) => select.value ).filter( Boolean );
			const parts = refs.map( ( select ) => select.value );
			const out = {};

			cats.forEach( ( cat ) => {
				if ( cat.id === source.value && picked.length ) {
					out[ cat.id ] = { category: { levels: picked, split: split.value } };
				} else if ( cat.id === source.value && null !== current( cat ).levels ) {
					throw new Error( text.needLevel );
				} else if ( cat.id !== source.value && gives( cat ) ) {
					out[ cat.id ] = { category: { levels: [], split: '' } };
				}
			} );

			Object.keys( was ).forEach( ( id ) => {
				const link = parts.includes( id ) ? boxes[ id ].cbcLink() : ( role( was[ id ] ) ? plain : was[ id ] );

				if ( JSON.stringify( link ) !== JSON.stringify( was[ id ] ) ) {
					out[ id ] = Object.assign( out[ id ] || {}, { link } );
				}
			} );

			return out;
		}

		/* The hierarchy as the sample gives it with these settings: every category under its parent, display names where there are. */
		function show( categories ) {
			const keys = Object.keys( categories );
			const chosen = options.chosen ? options.chosen() : [];
			const gone = chosen.filter( ( key ) => ! categories[ key ] ).length;
			const rows = keys.slice( 0, 40 ).map( ( key ) => {
				const cat = categories[ key ];
				const name = ( cat.label || cat.path )[ cat.path.length - 1 ];

				return el( 'li', { style: '--depth:' + ( cat.path.length - 1 ) }, [ el( 'span', {}, name ), el( 'span', { class: 'catset__count' }, Number( cat.count || 0 ).toLocaleString( 'hr-HR' ) ) ] );
			} );

			if ( keys.length > 40 ) {
				rows.push( el( 'li', { class: 'catset__rest' }, text.more.replace( '%d', ( keys.length - 40 ).toLocaleString( 'hr-HR' ) ) ) );
			}

			paths.replaceChildren( ...rows );
			paths.hidden = ! keys.length;
			note.textContent = [ keys.length ? text.total.replace( '%d', keys.length.toLocaleString( 'hr-HR' ) ) : text.empty, gone ? text.unmatched.replace( '%d', gone.toLocaleString( 'hr-HR' ) ) : '' ].filter( Boolean ).join( ' ' );
		}

		const close = () => ( dialog.close ? dialog.close() : dialog.removeAttribute( 'open' ) );

		function busy( button, on ) {
			button.disabled = on;
			button.classList.toggle( 'is-loading', on );
		}

		function run( button, action ) {
			let chosen;

			try {
				chosen = settings();
			} catch ( e ) {
				return error( e.message );
			}

			error( '' );
			busy( button, true );

			return action( chosen ).catch( ( e ) => error( e.message ) ).finally( () => busy( button, false ) );
		}

		dialog.addEventListener( 'click', ( event ) => {
			const target = event.target;

			if ( target.closest( '[data-catset-cancel]' ) ) {
				close();
			}

			if ( target.closest( '[data-catset-level-add]' ) ) {
				const row = level( cats.find( ( c ) => c.id === source.value ), '', levels.children.length + 1 );

				levels.append( row );
				window.cbcAdmin.select( row.querySelector( 'select' ) );
				number();
			}

			if ( target.closest( '[data-catset-level-remove]' ) && levels.children.length > 1 ) {
				target.closest( '.catset__level' ).remove();
				number();
			}

			if ( target.closest( '[data-catset-preview-run]' ) ) {
				run( target.closest( '[data-catset-preview-run]' ), ( chosen ) => options.preview( chosen ).then( ( result ) => show( result.categories || {} ) ) );
			}

			if ( target.closest( '[data-catset-apply]' ) ) {
				run( target.closest( '[data-catset-apply]' ), ( chosen ) => ( Object.keys( chosen ).length ? options.apply( chosen ) : Promise.resolve() ).then( close ) );
			}
		} );

		dialog.addEventListener( 'change', ( event ) => {
			if ( event.target === source ) {
				renderLevels();
			}

			if ( event.target.matches( '[data-catset-ref]' ) ) {
				preset( event.target );
				renderRefs();
			}
		} );

		// "Pregledaj vezu" of a link here is answered by the screen (the mapping's links answer their own).
		dialog.addEventListener( 'cbc:link-preview', ( event ) => {
			event.stopPropagation();
			event.detail.answer = options.linkPreview ? options.linkPreview( event.detail.id, event.detail.link ) : null;
		} );

		return {
			open() {
				const now = options.links ? options.links() : drawn;
				const from = cats.find( gives );

				Object.keys( boxes ).forEach( ( id ) => boxes[ id ].cbcLinkSet( now[ id ] || plain ) );
				was = linksNow();
				refs.forEach( ( select ) => {
					select.value = Object.keys( was ).find( ( id ) => role( was[ id ] ) === select.dataset.catsetRef ) || '';
					paint( select );
				} );
				source.value = ( from || cats[ 0 ] || {} ).id || '';
				paint( source );
				renderLevels();
				renderRefs();
				paths.hidden = true;
				note.textContent = note0;
				error( '' );

				if ( dialog.showModal ) {
					dialog.showModal();
				} else {
					dialog.setAttribute( 'open', '' );
				}
			},
		};
	};
} )();

/**
 * Category tree (templates/partials/category-tree.php) for the wizard's step 4 and the tab
 * Kategorije i marže. A tick per row: a parent ticks or clears its whole branch and is half-ticked
 * when only part of it is ticked. Parents open with their arrow; a row is made the first time it is
 * shown, so a large feed stays light. Search, empty categories on/off, one searchable picker for
 * the shop category, and margins and shop categories that show what they inherit, pale.
 *
 *     const tree = window.cbcCategoryTree( root, { margin: () => '20', unmapped: () => 'mirror' } );
 *     tree.load( nodes );  // [ { key, path, label?, count, available, term, margin, off } ], parents first
 *                          // label: display names of the levels (a tree source's); the path's own name shows beside it
 *     tree.read();         // { categories: [ { key, term, margin } ], excluded: [ key ] }
 *     tree.refresh();      // after the default margin or the unmapped rule changed
 *
 * The brands' tree (data kind 'brands', Marže po brendu) is the same without the tick and the shop
 * category: a brand per top row, its categories under it, a margin on any row.
 *
 * Vanilla JS.
 */
( function () {
	'use strict';

	const fold = ( value ) => String( value ).toLowerCase().normalize( 'NFD' ).replace( /[̀-ͯ]/g, '' ).replace( /đ/g, 'd' ).trim();
	const format = ( value ) => Number( value ).toLocaleString( 'hr-HR' );

	const el = window.cbcAdmin.el;

	window.cbcCategoryTree = function ( root, options ) {
		const data = JSON.parse( root.querySelector( '[data-cattree-data]' ).textContent );
		const text = data.text;
		const body = root.querySelector( '[data-cattree-body]' );
		const all = root.querySelector( '[data-cattree-all]' );
		const search = root.querySelector( '[data-cattree-search]' );
		const empty = root.querySelector( '[data-cattree-empty]' );
		const count = root.querySelector( '[data-cattree-count]' );
		const picker = root.querySelector( '[data-cattree-picker]' );
		const find = root.querySelector( '[data-cattree-find]' );
		const list = root.querySelector( '[data-cattree-options]' );
		const shop = new Map( data.shop.map( ( cat ) => [ String( cat[ 0 ] ), cat[ 1 ] ] ) );
		const brands = 'brands' === data.kind;
		const columns = brands ? 3 : 5;
		const open = new Set();
		const rows = new Map();
		let nodes = new Map();
		let roots = [];
		let query = '';
		let picking = null;

		const walk = ( branch, fn ) => branch.forEach( ( node ) => {
			fn( node );
			walk( node.children, fn );
		} );

		/* 'on', 'off' or 'some': a leaf is its own tick, a branch the ticks of its leaves. */
		function combine( branch ) {
			let seen = '';

			for ( const node of branch ) {
				const now = node.children.length ? combine( node.children ) : ( node.on ? 'on' : 'off' );

				if ( 'some' === now || ( seen && seen !== now ) ) {
					return 'some';
				}

				seen = now;
			}

			return seen || 'on';
		}

		const state = ( node ) => combine( [ node ] );
		const inherited = ( node, field ) => {
			for ( let up = node.parent; up; up = up.parent ) {
				if ( up[ field ] ) {
					return up[ field ];
				}
			}

			return '';
		};
		const filled = ( node ) => brands || empty.checked || ! ( node.available >= 0 ) || node.available > 0;
		const matches = ( node ) => '' === query || node.text.includes( query ) || node.children.some( matches );

		function visible() {
			const out = [];
			const add = ( branch ) => branch.forEach( ( node ) => {
				if ( filled( node ) && matches( node ) ) {
					out.push( node );

					if ( query || open.has( node.key ) ) {
						add( node.children );
					}
				}
			} );

			add( roots );

			return out;
		}

		function row( node ) {
			if ( ! rows.has( node.key ) ) {
				// The display name first, the path's own name under it only where the two differ.
				const same = ( v ) => String( v ).replace( /\s+/g, ' ' ).trim();
				const names = el( 'span', { class: 'cattree__names' }, [ node.name, same( node.source ) !== same( node.name ) ? el( 'span', { class: 'cattree__source' }, node.source ) : '' ] );
				const name = node.children.length
					? el( 'button', { type: 'button', class: 'cattree__toggle', 'aria-expanded': 'false', 'aria-label': text.open.replace( '%s', node.name ), 'data-cattree-toggle': '' }, names )
					: el( 'span', { class: 'cattree__name' }, names );
				const margin = el( 'input', { type: 'number', min: '0', max: '999', step: 'any', 'aria-label': '%', 'data-cattree-margin': '' } );

				margin.value = node.margin;
				rows.set( node.key, el( 'tr', { class: 'cattree__row', 'data-key': node.key, style: '--cattree-depth:' + ( node.path.length - 1 ) }, [
					brands ? '' : el( 'td', { class: 'cattree__check' }, el( 'input', { type: 'checkbox', 'aria-label': text.tick.replace( '%s', node.name ), 'data-cattree-check': '' } ) ),
					el( 'td', { class: 'cattree__label' }, name ),
					el( 'td', { class: 'cattree__count-cell' }, [ format( node.count ), node.available >= 0 ? el( 'span', { class: 'cattree__available' }, text.available.replace( '%s', format( node.available ) ) ) : '' ] ),
					brands ? '' : el( 'td', {}, el( 'div', { class: 'dropdown cattree__term' }, el( 'button', { type: 'button', class: 'dropdown__trigger', 'aria-haspopup': 'listbox', 'data-cattree-term': '' }, el( 'span', {} ) ) ) ),
					el( 'td', { class: 'cattree__margin' }, margin ),
				] ) );
			}

			return rows.get( node.key );
		}

		function paint( node ) {
			const tr = rows.get( node.key );
			const now = state( node );
			const check = tr.querySelector( '[data-cattree-check]' );
			const toggle = tr.querySelector( '[data-cattree-toggle]' );
			const term = tr.querySelector( '[data-cattree-term]' );
			const from = inherited( node, 'term' );
			const opened = node.children.length > 0 && ( '' !== query || open.has( node.key ) );

			tr.classList.toggle( 'is-open', opened );

			if ( toggle ) {
				toggle.setAttribute( 'aria-expanded', opened ? 'true' : 'false' );
			}

			// A brand's row without a margin follows the category's or the default one (options.margin).
			tr.querySelector( '[data-cattree-margin]' ).placeholder = inherited( node, 'margin' ) || options.margin();

			if ( brands ) {
				return;
			}

			check.checked = 'on' === now;
			check.indeterminate = 'some' === now;
			tr.classList.toggle( 'is-off', 'off' === now );

			// Own choice in full; the parent's or the rule for unmapped categories, pale.
			term.classList.toggle( 'is-inherited', ! node.term );
			term.firstChild.textContent = node.term
				? shop.get( node.term ) || '#' + node.term
				: ( from ? text.under.replace( '%s', shop.get( from ) || '#' + from ) : text[ 'mirror' === options.unmapped() ? 'mirror' : 'none' ] );
		}

		function repaint() {
			rows.forEach( ( tr, key ) => tr.isConnected && paint( nodes.get( key ) ) );

			if ( brands ) {
				count.textContent = text.count.replace( '%1$s', format( roots.length ) );

				return;
			}

			const now = combine( roots );
			let ticked = 0;

			walk( roots, ( node ) => ( ticked += 'off' === state( node ) ? 0 : 1 ) );
			all.checked = 'on' === now;
			all.indeterminate = 'some' === now;
			all.disabled = ! roots.length;
			count.textContent = text.count.replace( '%1$s', format( nodes.size ) ).replace( '%2$s', format( ticked ) );
		}

		function render() {
			const shown = visible();

			close();
			body.replaceChildren( ...( shown.length ? shown.map( row ) : [ el( 'tr', { class: 'cattree__none' }, el( 'td', { colspan: columns }, nodes.size ? text.noMatch : text.empty ) ) ] ) );
			repaint();
		}

		const tick = ( node, on ) => walk( [ node ], ( one ) => ( one.on = on ) );

		/* The shop category picker: one list for every row, built on first use. */
		let entries = null;

		function choices() {
			if ( ! entries ) {
				const parents = [];

				entries = [ { value: '', name: text.auto, depth: 0, up: null, li: null } ].concat( data.shop.map( ( cat ) => {
					const item = { value: String( cat[ 0 ] ), name: cat[ 1 ], depth: cat[ 2 ], up: parents[ cat[ 2 ] - 1 ] || null, li: null, kids: false, folded: true };

					parents[ cat[ 2 ] ] = item;
					parents.length = cat[ 2 ] + 1;

					if ( item.up ) {
						item.up.kids = true;
					}

					return item;
				} ) );
				entries.forEach( ( item ) => {
					item.text = fold( item.name );
					item.li = el( 'li', { role: 'option', class: 'cattree__option' + ( item.kids ? ' is-parent' : '' ), 'data-value': item.value, style: '--cattree-depth:' + item.depth }, [
						item.kids ? el( 'button', { type: 'button', class: 'cattree__branch', 'aria-label': text.open.replace( '%s', item.name ), 'data-cattree-branch': '' } ) : '',
						el( 'span', {}, item.name ),
					] );
				} );
				list.replaceChildren( ...entries.map( ( item ) => item.li ) );
			}

			return entries;
		}

		function filter() {
			const words = fold( find.value );
			const hit = new Set();

			choices().forEach( ( item ) => {
				if ( words && item.text.includes( words ) ) {
					for ( let up = item; up; up = up.up ) {
						hit.add( up );
					}
				}
			} );
			choices().forEach( ( item ) => {
				let shown = ! words || hit.has( item );

				for ( let up = item.up; up && ! words; up = up.up ) {
					shown = shown && ! up.folded;
				}

				item.li.hidden = ! shown;
				item.li.classList.toggle( 'is-open', item.kids && ( !! words || ! item.folded ) );
				item.li.classList.toggle( 'is-selected', !! picking && item.value === picking.term );
			} );
		}

		function pick( node, trigger ) {
			const holder = trigger.parentElement;
			const below = window.innerHeight - trigger.getBoundingClientRect().bottom;

			close();
			picking = node;
			choices().forEach( ( item ) => ( item.folded = true ) );

			for ( let item = choices().find( ( one ) => one.value === node.term ); item; item = item.up ) {
				item.folded = item.value === node.term;
			}

			find.value = '';
			filter();
			holder.append( picker );
			holder.classList.add( 'is-open' );
			holder.classList.toggle( 'is-drop-up', below < 320 && trigger.getBoundingClientRect().top > below );
			find.focus();
		}

		function close() {
			if ( picking ) {
				picker.parentElement.classList.remove( 'is-open', 'is-drop-up' );
				root.append( picker );
				picking = null;
			}
		}

		body.addEventListener( 'click', ( event ) => {
			const tr = event.target.closest( 'tr[data-key]' );
			const node = tr && nodes.get( tr.dataset.key );

			if ( ! node ) {
				return;
			}

			if ( event.target.closest( '[data-cattree-toggle]' ) ) {
				open[ open.has( node.key ) ? 'delete' : 'add' ]( node.key );
				render();
			} else if ( event.target.closest( '[data-cattree-term]' ) && ! picker.contains( event.target ) ) {
				( picking === node ? close : () => pick( node, event.target.closest( '[data-cattree-term]' ) ) )();
			}
		} );

		body.addEventListener( 'change', ( event ) => {
			const tr = event.target.matches( '[data-cattree-check]' ) && event.target.closest( 'tr[data-key]' );

			if ( tr ) {
				tick( nodes.get( tr.dataset.key ), event.target.checked );
				repaint();
			}
		} );

		body.addEventListener( 'input', ( event ) => {
			const tr = event.target.matches( '[data-cattree-margin]' ) && event.target.closest( 'tr[data-key]' );

			if ( tr ) {
				nodes.get( tr.dataset.key ).margin = event.target.value.trim();
				repaint();
			}
		} );

		search.addEventListener( 'input', () => {
			query = fold( search.value );
			render();
		} );

		// The brands' tree stops here: no tick, no empty categories, no shop category.
		if ( ! brands ) {
			/* With a search on, only the categories it shows. */
			all.addEventListener( 'change', () => {
				( query ? visible().filter( ( node ) => ! node.children.length ) : roots ).forEach( ( node ) => tick( node, all.checked ) );
				repaint();
			} );

			empty.addEventListener( 'change', render );
			find.addEventListener( 'input', filter );
			list.addEventListener( 'click', pickOption );
			document.addEventListener( 'click', ( event ) => picking && ! event.target.closest( '.cattree__term' ) && close() );
			document.addEventListener( 'keydown', ( event ) => 'Escape' === event.key && close() );
		}

		function pickOption( event ) {
			const li = event.target.closest( '[role="option"]' );
			const item = li && choices().find( ( one ) => one.li === li );

			if ( item && event.target.closest( '[data-cattree-branch]' ) ) {
				item.folded = ! item.folded;
				filter();
			} else if ( item && picking ) {
				picking.term = item.value;
				close();
				repaint();
			}
		}

		return {
			load( items ) {
				const byPath = new Map();

				nodes = new Map();
				roots = [];
				rows.clear();
				open.clear();
				items.forEach( ( item ) => {
					// Levels match folded, as the server's keys: one name written two ways is one parent.
					const parent = byPath.get( item.path.slice( 0, -1 ).map( fold ).join( '\u0000' ) ) || null;
					const node = {
						key: item.key,
						path: item.path,
						name: ( item.label || item.path )[ item.path.length - 1 ],
						source: item.path[ item.path.length - 1 ],
						text: fold( item.path.concat( item.label || [] ).join( ' ' ) ),
						count: item.count,
						available: item.available,
						term: item.term ? String( item.term ) : '',
						margin: item.margin || '',
						on: ! item.off && ( ! parent || parent.on ),
						parent,
						children: [],
					};

					( parent ? parent.children : roots ).push( node );
					byPath.set( item.path.map( fold ).join( '\u0000' ), node );
					nodes.set( node.key, node );
				} );
				render();
			},
			read() {
				const excluded = [];
				const collect = ( branch ) => branch.forEach( ( node ) => ( 'off' === state( node ) ? excluded.push( node.key ) : collect( node.children ) ) );

				collect( roots );

				return { categories: Array.from( nodes.values() ).map( ( node ) => ( { key: node.key, term: node.term, margin: node.margin } ) ), excluded };
			},
			refresh: repaint,
		};
	};
} )();

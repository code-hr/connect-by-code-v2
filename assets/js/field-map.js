/**
 * Field mapping (templates/partials/field-map.php) for the wizard's step Mapiranje and the supplier
 * page's tab Mapiranje. The tables come from the server (partials/field-map-sources.php): per source
 * one row per feed key with "Uvozi kao", and rows added under it ("Dodaj još jedno polje",
 * data-fieldmap-more) that map any key to one more field. A field of one value goes to one key of
 * the whole supplier; only the lists take more (data.multi in a source, data.gather across sources).
 * A taken field stays in the other rows' menus, disabled, with the tag "Zauzeto" and the key (and
 * source) in its tooltip; a target the licence does not include stays disabled with its own text
 * (data-fieldmap-locked). A field a saved mapping has on two keys of a source or in more than one
 * source is named over the tables (data-fieldmap-dupes) until one is let go, and read() refuses it. Every select is the
 * plugin's dropdown (cbcAdmin.select).
 * Every source but the main one has its link (partials/source-link.php, cbcAdmin.link): the main sku
 * or another source's key, and its product identifier (data-fieldmap-join-select); a new sku in the
 * main source looks for the identifiers again, and with another link the example (options.join).
 * With the sample's example products (data-fieldmap-examples) every table shows the same product:
 * the main source its own record, another source the record of that product by the identifier
 * chosen (none: why); a key the product lacks shows "—", never a value of another record. A new
 * main sku brings the product's records again.
 * The source whose key is "Količina" shows its stock under the table (data-fieldmap-stock): the
 * mode, what the sample holds of that key (data-fieldmap-values) and the rules. Another key or mode
 * starts the rules again: a status from what the key's values suggest (data-fieldmap-suggest), a
 * quantity without rules. A rule without a status is said before sending (read() throws, its row
 * focused); the server checks them all (Stock::check(), Field_Map::apply()).
 * A row whose field takes rules (data.ruled) has a gear (data-fieldmap-gear): it opens the mapping's
 * rules under the row (partials/field-map-rules.php: filter, grouping, sorting, selection, unique),
 * filled from what the row keeps (data-fieldmap-records) and read back into it when it closes; only
 * what the choices need is shown and sent (a hidden field is disabled). "Pregledaj rezultat" asks the
 * screen (options.rules) what the rules give the example product; nothing is saved. read() sends a
 * row's rules with it and says what is missing on its field (Record_Rules::check() on the server).
 *
 *     const map = window.cbcFieldMap( root, { join: ( key, links ) => post( 'cbc_wizard_join', … ), rules: ( id, target, key, rules ) => post( 'cbc_wizard_rules', … ) } );
 *     map.load( html ); // the tables from cbc_wizard_poll
 *     map.read();       // { id: { keys: { index: { key, as, rules? } }, more: [ { i, key, as, rules? } ], join, stock: { mode, rules } } }; throws one sentence of what is missing (a stock rule without a status, a mapping's rules)
 *
 * Vanilla JS.
 */
( function () {
	'use strict';

	window.cbcFieldMap = function ( root, options ) {
		const data = JSON.parse( root.querySelector( '[data-fieldmap-data]' ).textContent );
		const target = ( choice ) => ( choice.startsWith( 'keep:' ) ? choice.slice( 5 ) : data.choices[ choice ] );
		const live = '[data-fieldmap-key], [data-fieldmap-more]:not([data-fieldmap-template])';
		const rows = ( section ) => [ ...section.querySelectorAll( live ) ];
		const every = () => [ ...root.querySelectorAll( live ) ];
		const choice = ( tr ) => tr.querySelector( '[data-fieldmap-as]' ).value;
		const source = ( tr ) => tr.closest( '[data-fieldmap-source]' );
		const label = ( section ) => section.querySelector( 'h3' ).textContent.trim();
		// The key of a row: its own, or the one picked in an added row.
		const key = ( tr ) => tr.querySelector( '[data-fieldmap-more-key]' ).selectedOptions[ 0 ];
		const name = ( tr ) => ( tr.hasAttribute( 'data-fieldmap-key' ) ? tr.cells[ 0 ] : key( tr ) ).textContent.trim();
		// A template stays a plain select: its clone is enhanced when added.
		const enhance = ( box ) => {
			if ( window.cbcAdmin && window.cbcAdmin.select ) {
				[ ...box.querySelectorAll( 'select' ) ].filter( ( select ) => ! select.closest( '[data-fieldmap-template]' ) ).forEach( window.cbcAdmin.select );
				box.querySelectorAll( '[data-link]' ).forEach( window.cbcAdmin.link );
			}
		};
		// The links as chosen: { id: { source, to } } (the main sku: source '').
		const links = () => Object.fromEntries( [ ...root.querySelectorAll( '[data-fieldmap-source] [data-link]' ) ].filter( ( box ) => box.cbcLink ).map( ( box ) => [ box.closest( '[data-fieldmap-source]' ).dataset.fieldmapSource, box.cbcLink() ] ) );

		let examples = null;

		/* ---- A mapping's rules (Record_Rules) ---- */

		const panelOf = ( tr ) => ( tr.nextElementSibling && tr.nextElementSibling.matches( '[data-fieldmap-panel]:not([data-fieldmap-template])' ) ? tr.nextElementSibling : null );
		const ruled = ( tr ) => data.ruled.includes( choice( tr ) );
		const keyPath = ( tr ) => ( tr.hasAttribute( 'data-fieldmap-key' ) ? tr.dataset.fieldmapPath : key( tr ).dataset.fieldmapPath );
		const repaint = ( select ) => select.dispatchEvent( new Event( 'cbc-paint' ) );
		const shown = ( node, on ) => {
			// Hidden is disabled: it is neither sent nor checked.
			node.hidden = ! on;
			[ ...node.querySelectorAll( 'select, input' ) ].filter( ( field ) => ! field.closest( '[data-fieldmap-template]' ) ).forEach( ( field ) => {
				field.disabled = ! on;
				if ( 'SELECT' === field.tagName ) {
					repaint( field );
				}
			} );
		};

		/* A row of a rules table (conditions, group keys, sort criteria): its template, cloned. */
		function ruleRow( panel, kind, values ) {
			const template = panel.querySelector( '[data-rules-' + kind + '][data-fieldmap-template]' );
			const tr = template.cloneNode( true );

			tr.removeAttribute( 'data-fieldmap-template' );
			tr.hidden = false;
			tr.querySelectorAll( 'select, input' ).forEach( ( field ) => {
				field.disabled = false;
			} );
			Object.keys( values || {} ).forEach( ( name ) => {
				const field = tr.querySelector( '[data-rules-' + name + ']' );

				if ( field && undefined !== values[ name ] ) {
					field.value = values[ name ];
				}
			} );
			template.before( tr );
			enhance( tr );

			return tr;
		}

		/* What the panel's choices need is shown: the value of a condition, grouping, N, the second key of a product, unique for a list. */
		function refresh( panel ) {
			const tr = panel.previousElementSibling;
			const grouped = panel.querySelector( '[data-rules-group]' ).checked;
			const mode = panel.querySelector( '[data-rules-mode]' );

			panel.querySelectorAll( '[data-rules-when]:not([data-fieldmap-template])' ).forEach( ( row ) => {
				const op = row.querySelector( '[data-rules-op]' ).value;
				const value = row.querySelector( '[data-rules-value]' );
				const none = 'empty' === op || 'not_empty' === op;

				value.hidden = none;
				value.disabled = none;
				value.placeholder = 'in' === op || 'not_in' === op ? data.rules.list : '';
			} );
			panel.querySelectorAll( '[data-rules-sort]:not([data-fieldmap-template])' ).forEach( ( row ) => {
				shown( row.querySelector( '[data-rules-by-cell]' ).firstElementChild, 'product' === row.querySelector( '[data-rules-type]' ).value );
			} );
			shown( panel.querySelector( '[data-rules-group-box]' ), grouped );
			mode.querySelectorAll( '[data-rules-grouped]' ).forEach( ( option ) => {
				option.disabled = ! grouped;
			} );

			if ( ! grouped && mode.selectedOptions[ 0 ] && mode.selectedOptions[ 0 ].hasAttribute( 'data-rules-grouped' ) ) {
				mode.value = 'all';
			}

			repaint( mode );
			shown( panel.querySelector( '[data-rules-n-box]' ), mode.value.endsWith( '_n' ) );
			shown( panel.querySelector( '[data-rules-unique-box]' ), data.lists.includes( choice( tr ) ) );
		}

		/* The panel under a row, filled from the rules it keeps. */
		function openPanel( tr ) {
			const template = source( tr ).querySelector( '[data-fieldmap-panel][data-fieldmap-template]' );
			const panel = template.cloneNode( true );
			const rules = JSON.parse( tr.dataset.fieldmapRecords || '{}' );
			const filter = rules.filter || {};
			const group = rules.group || {};
			const select = rules.select || {};

			panel.removeAttribute( 'data-fieldmap-template' );
			panel.hidden = false;
			panel.querySelectorAll( 'select, input' ).forEach( ( field ) => {
				field.disabled = !! field.closest( '[data-fieldmap-template]' );
			} );
			tr.after( panel );
			panel.querySelector( '[data-rules-match]' ).value = filter.match || 'all';
			panel.querySelector( '[data-rules-group]' ).checked = !! ( group.keys && group.keys.length );
			panel.querySelector( '[data-rules-empty]' ).value = group.empty || 'keep';
			panel.querySelector( '[data-rules-mode]' ).value = select.mode || 'all';
			panel.querySelector( '[data-rules-n]' ).value = select.n || 1;
			panel.querySelector( '[data-rules-unique]' ).checked = false !== rules.unique;
			( filter.when || [] ).forEach( ( c ) => ruleRow( panel, 'when', { key: c.key, op: c.op, value: [].concat( undefined === c.value ? '' : c.value ).join( ', ' ) } ) );
			( group.keys || [] ).forEach( ( k ) => ruleRow( panel, 'by', { key: k } ) );
			( rules.sort || [] ).forEach( ( c ) => ruleRow( panel, 'sort', { key: c.key, type: c.type, times: c.by, dir: c.dir } ) );
			enhance( panel );
			refresh( panel );
			tr.querySelector( '[data-fieldmap-gear]' ).setAttribute( 'aria-expanded', 'true' );

			return panel;
		}

		/* The rules as the panel says them, in the form Record_Rules::check() takes; {} for none. */
		function readPanel( panel ) {
			const tr = panel.previousElementSibling;
			const live = ( kind ) => [ ...panel.querySelectorAll( '[data-rules-' + kind + ']:not([data-fieldmap-template])' ) ];
			const out = {};
			const when = live( 'when' ).map( ( row ) => {
				const op = row.querySelector( '[data-rules-op]' ).value;
				const value = row.querySelector( '[data-rules-value]' ).value;
				const one = { key: row.querySelector( '[data-rules-key]' ).value, op: op };

				if ( 'in' === op || 'not_in' === op ) {
					one.value = value.split( ',' ).map( ( v ) => v.trim() ).filter( Boolean );
				} else if ( 'empty' !== op && 'not_empty' !== op ) {
					one.value = value;
				}

				return one;
			} );
			const sort = live( 'sort' ).map( ( row ) => {
				const type = row.querySelector( '[data-rules-type]' ).value;
				const one = { key: row.querySelector( '[data-rules-key]' ).value, type: type, dir: row.querySelector( '[data-rules-dir]' ).value };

				if ( 'product' === type ) {
					one.by = row.querySelector( '[data-rules-times]' ).value;
				}

				return one;
			} );
			const mode = panel.querySelector( '[data-rules-mode]' ).value;

			if ( when.length ) {
				out.filter = { match: panel.querySelector( '[data-rules-match]' ).value, when: when };
			}

			if ( panel.querySelector( '[data-rules-group]' ).checked && live( 'by' ).length ) {
				out.group = { keys: live( 'by' ).map( ( row ) => row.querySelector( '[data-rules-key]' ).value ), empty: panel.querySelector( '[data-rules-empty]' ).value };
			}

			if ( sort.length ) {
				out.sort = sort;
			}

			if ( 'all' !== mode ) {
				out.select = { mode: mode };

				if ( mode.endsWith( '_n' ) ) {
					out.select.n = Number( panel.querySelector( '[data-rules-n]' ).value );
				}
			}

			if ( data.lists.includes( choice( tr ) ) && ! panel.querySelector( '[data-rules-unique]' ).checked ) {
				out.unique = false;
			}

			return out;
		}

		/* A row's rules: its open panel's, else what it keeps; none for a field without rules. */
		const rulesOf = ( tr ) => {
			if ( ! ruled( tr ) ) {
				return {};
			}

			return panelOf( tr ) ? readPanel( panelOf( tr ) ) : JSON.parse( tr.dataset.fieldmapRecords || '{}' );
		};

		/* The panel goes, its rules stay in the row. */
		function closePanel( tr ) {
			const panel = panelOf( tr );

			if ( panel ) {
				keep( tr, readPanel( panel ) );
				panel.remove();
			}

			tr.querySelector( '[data-fieldmap-gear]' ).setAttribute( 'aria-expanded', 'false' );
		}

		const keep = ( tr, rules ) => {
			if ( Object.keys( rules ).length ) {
				tr.dataset.fieldmapRecords = JSON.stringify( rules );
			} else {
				delete tr.dataset.fieldmapRecords;
			}
		};

		/* The gear of every row: shown for a field that takes rules, active while the row has some. */
		function gears() {
			every().forEach( ( tr ) => {
				const gear = tr.querySelector( '[data-fieldmap-gear]' );

				if ( ! ruled( tr ) ) {
					if ( panelOf( tr ) ) {
						panelOf( tr ).remove();
					}

					delete tr.dataset.fieldmapRecords;
					gear.setAttribute( 'aria-expanded', 'false' );
				} else if ( panelOf( tr ) ) {
					refresh( panelOf( tr ) );
				}

				const set = ruled( tr ) && Object.keys( rulesOf( tr ) ).length > 0;

				gear.hidden = ! ruled( tr );
				gear.classList.toggle( 'is-active', set );
				gear.setAttribute( 'aria-label', set ? data.rules.set : data.rules.open );
				gear.dataset.tooltip = set ? data.rules.set : data.rules.open;
			} );
		}

		/* What the panel misses before it is sent, said on its field: throws one sentence. */
		function checkPanel( panel ) {
			const rules = readPanel( panel );
			const say = ( text, field ) => {
				const shownField = field.closest( '[data-cbc-select]' );

				( shownField ? shownField.querySelector( '.dropdown__trigger' ) : field ).focus( { preventScroll: true } );
				throw new Error( text );
			};
			const bad = [ ...panel.querySelectorAll( '[data-rules-when]:not([data-fieldmap-template])' ) ].find( ( row ) => {
				const op = row.querySelector( '[data-rules-op]' ).value;
				const value = row.querySelector( '[data-rules-value]' ).value.trim();

				return ( [ 'gt', 'gte', 'lt', 'lte', 'num_eq', 'num_ne' ].includes( op ) && ! /^[+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)$/.test( value ) ) || ( [ 'in', 'not_in' ].includes( op ) && ! value );
			} );

			if ( bad ) {
				say( [ 'in', 'not_in' ].includes( bad.querySelector( '[data-rules-op]' ).value ) ? data.rules.value : data.rules.number, bad.querySelector( '[data-rules-value]' ) );
			}

			if ( rules.select && ! rules.sort ) {
				say( data.rules.sort, panel.querySelector( '[data-rules-add="sort"]' ) );
			}

			if ( rules.select && rules.select.mode.startsWith( 'group_' ) && ! rules.group ) {
				say( data.rules.group, panel.querySelector( '[data-rules-add="by"]' ) );
			}

			if ( rules.select && rules.select.mode.endsWith( '_n' ) && ! ( Number.isInteger( rules.select.n ) && rules.select.n >= 1 && rules.select.n <= 1000 ) ) {
				say( data.rules.n, panel.querySelector( '[data-rules-n]' ) );
			}

			return rules;
		}

		/* "Pregledaj rezultat": the example product's counts and values (options.rules), in an alert. */
		function preview( panel, button ) {
			const tr = panel.previousElementSibling;
			const slot = panel.querySelector( '[data-rules-result]' );
			const show = ( type, lines, values ) => {
				const list = values && values.length ? [ cfg( 'p', {}, data.rules.values ), cfg( 'ul', { class: 'fieldmap__values' }, values.map( ( v ) => cfg( 'li', {}, v ) ) ) ] : [];

				slot.replaceChildren( cfg( 'div', { class: 'alert' + ( 'info' === type ? '' : ' alert--' + type ), role: 'info' === type ? 'status' : 'alert' }, [
					cfg( 'span', { class: 'alert__icon', 'aria-hidden': 'true' } ),
					cfg( 'div', { class: 'fieldmap__lines' }, lines.map( ( line ) => cfg( 'p', {}, line ) ).concat( list ) ),
				] ) );
				slot.hidden = false;
			};
			let rules;

			try {
				rules = checkPanel( panel );
			} catch ( e ) {
				show( 'error', [ e.message ] );
				return;
			}

			if ( ! options || ! options.rules ) {
				return;
			}

			button.disabled = true;
			show( 'info', [ data.rules.loading ] );
			options.rules( source( tr ).dataset.fieldmapSource, data.choices[ choice( tr ) ], keyPath( tr ), JSON.stringify( rules ) )
				.then( ( result ) => show( result.warn ? 'warning' : 'info', result.lines, result.values ) )
				.catch( ( e ) => show( 'error', [ e.message ] ) )
				.finally( () => ( button.disabled = false ) );
		}

		const cfg = ( tag, attrs, children ) => window.cbcAdmin.el( tag, attrs, children );

		// "Pregledaj vezu" of a source's link (admin.js link()): the screen's request (options.preview).
		root.addEventListener( 'cbc:link-preview', ( event ) => {
			event.detail.answer = options && options.preview ? options.preview( event.detail.id, event.detail.link ) : null;
		} );

		/* The example product from the tables' HTML. */
		const readExamples = () => {
			const node = root.querySelector( '[data-fieldmap-examples]' );

			examples = node ? JSON.parse( node.textContent ) : null;
		};

		/* The shown product's record in a source: values by key, and why there is none ('' when there is one). */
		function record( section ) {
			const item = examples.pool[ 0 ];

			if ( section.hasAttribute( 'data-fieldmap-main' ) ) {
				return { values: item.main, state: '' };
			}

			const option = section.querySelector( '[data-fieldmap-join-select]' ).selectedOptions[ 0 ];
			const path = option && '' !== option.value ? option.dataset.fieldmapPath : '';
			const values = path ? ( item.found[ section.dataset.fieldmapSource ] || {} )[ path ] : null;

			return { values: values || null, state: path ? ( values ? '' : 'none' ) : 'pick' };
		}

		/*
		 * A key's value in a record, with its unit (9,1 kg); '' when the record has none. Records of one
		 * product that give a key of one value differently (#conflict, Probe::examples()) show all their
		 * values marked as a conflict, as the import leaves such a value out.
		 */
		const valueOf = ( values, path, unit ) => {
			const value = values && values[ path ] ? values[ path ].join( values[ '#conflict' ] && values[ '#conflict' ][ path ] ? ' | ' : ', ' ) : '';

			return value && unit && values[ unit ] ? value + ' ' + values[ unit ][ 0 ] : value;
		};
		const clashes = ( values, path ) => Boolean( values && values[ '#conflict' ] && values[ '#conflict' ][ path ] );

		/* An example cell: a long value cut, whole in its tooltip; none "—"; a conflict marked, its reason in the tooltip. */
		function cell( td, value, conflict ) {
			const inner = document.createElement( 'span' );
			const span = document.createElement( 'span' );

			span.className = 'fieldmap__value' + ( conflict ? ' fieldmap__value--conflict' : '' );
			inner.textContent = '' !== value ? value : '—';
			span.append( inner );

			if ( value.length > 30 || conflict ) {
				span.tabIndex = 0;
				span.dataset.tooltip = conflict ? examples.text.conflict.replace( '%s', value ) : value;
			}

			td.replaceChildren( span );
		}

		/* The example product in every table. */
		function paint() {
			if ( ! examples || ! examples.pool.length ) {
				return;
			}

			root.querySelectorAll( '[data-fieldmap-source]' ).forEach( ( section ) => {
				const found = record( section );
				const note = section.querySelector( '[data-fieldmap-example-state]' );

				const state = found.state || ( found.values && found.values[ '#conflict' ] ? 'clash' : '' );

				note.textContent = state ? examples.text[ state ] : '';
				note.hidden = ! state;
				section.querySelectorAll( '[data-fieldmap-key]' ).forEach( ( tr ) => cell( tr.querySelector( '.fieldmap__example' ), valueOf( found.values, tr.dataset.fieldmapPath, tr.dataset.fieldmapUnit ), clashes( found.values, tr.dataset.fieldmapPath ) ) );
				section.querySelectorAll( '[data-fieldmap-more]:not([data-fieldmap-template])' ).forEach( example );
			} );
		}

		/* Every row's choice once: its field and source. */
		const picks = () => every().map( ( tr ) => ( { tr: tr, value: choice( tr ), field: choice( tr ) ? target( choice( tr ) ) : '', source: source( tr ) } ) );

		/* Who took a choice: another row of a field of one value, the main source's sku too (a list: another key of its source, when it takes one key only). */
		function taker( tr, value, all ) {
			const field = target( value );
			const mine = source( tr );

			return all.find( ( pick ) => {
				if ( pick.tr === tr || ! pick.value || pick.field !== field ) {
					return false;
				}

				return value.startsWith( 'keep:' ) || pick.value.startsWith( 'keep:' ) || ! ( pick.source === mine ? data.multi.includes( value ) : data.gather.includes( field ) );
			} );
		}

		/* The sentence for a field of one value chosen on two keys of a source or in more than one source, or ''. */
		function dupe( all ) {
			const by = {};
			const twice = all.find( ( pick ) => pick.value && ! data.multi.includes( pick.value ) && all.some( ( other ) => other !== pick && other.source === pick.source && other.value === pick.value ) );

			if ( twice ) {
				const pair = all.filter( ( pick ) => pick.source === twice.source && pick.value === twice.value );

				return data.parts.twice.replace( '%1$s', data.labels[ twice.field ] || twice.field ).replace( '%2$s', name( pair[ 0 ].tr ) ).replace( '%3$s', name( pair[ 1 ].tr ) );
			}

			all.filter( ( pick ) => pick.value && 'sku' !== pick.field && ! data.gather.includes( pick.field ) ).forEach( ( pick ) => {
				( by[ pick.field ] = by[ pick.field ] || new Set() ).add( label( pick.source ) );
			} );

			const field = Object.keys( by ).find( ( f ) => by[ f ].size > 1 );

			return field ? data.parts.dupe.replace( '%1$s', data.labels[ field ] || field ).replace( '%2$s', [ ...by[ field ] ].join( ', ' ) ) : '';
		}

		/* Options other rows took are disabled, tagged "Zauzeto", with who took them in the tooltip. */
		function sync() {
			const all = picks();
			const warn = root.querySelector( '[data-fieldmap-dupes]' );

			all.forEach( ( pick ) => {
				pick.tr.querySelectorAll( '[data-fieldmap-as] option' ).forEach( ( option ) => {
					const locked = option.hasAttribute( 'data-fieldmap-locked' );
					const by = '' === option.value || option.value === pick.value || locked ? null : taker( pick.tr, option.value, all );
					const reason = by ? data.why.taken.replace( '%s', name( by.tr ) + ( by.source === pick.source ? '' : ' · ' + label( by.source ) ) ) : '';

					option.disabled = locked || '' !== reason;

					if ( ! locked ) {
						option.toggleAttribute( 'data-cbc-badge', '' !== reason );
						option.title = reason;

						if ( reason ) {
							option.dataset.cbcBadge = data.why.badge;
						}
					}
				} );
			} );

			if ( warn ) {
				warn.querySelector( 'p' ).textContent = dupe( all );
				warn.hidden = '' === warn.querySelector( 'p' ).textContent;
			}

			root.querySelectorAll( '[data-fieldmap-as]' ).forEach( ( select ) => select.dispatchEvent( new Event( 'cbc-paint' ) ) );
			stock();
			gears();
		}

		/* The stock block of each source: shown with "Količina", the chosen key's values, the mode's lines. */
		function stock() {
			root.querySelectorAll( '[data-fieldmap-source]' ).forEach( ( section ) => {
				const box = section.querySelector( '[data-fieldmap-stock]' );
				const tr = rows( section ).find( ( row ) => 'stock' === choice( row ) );

				box.hidden = ! tr;

				if ( ! tr ) {
					return;
				}

				const path = tr.hasAttribute( 'data-fieldmap-key' ) ? tr.dataset.fieldmapPath : key( tr ).dataset.fieldmapPath;
				const mode = box.querySelector( '[data-fieldmap-stock-mode]' ).value;
				const shown = [ ...box.querySelectorAll( '[data-fieldmap-values]' ) ].find( ( v ) => v.dataset.fieldmapValues === path );

				box.querySelectorAll( '[data-fieldmap-values]' ).forEach( ( v ) => {
					v.hidden = v !== shown;
				} );
				box.querySelector( '[data-fieldmap-values-none]' ).hidden = !! shown;
				box.querySelectorAll( '[data-fieldmap-stock-for]' ).forEach( ( line ) => {
					line.hidden = line.dataset.fieldmapStockFor !== mode;
				} );

				// Another key: its rules start from what its values suggest.
				if ( undefined !== box.dataset.fieldmapStockKey && box.dataset.fieldmapStockKey !== path ) {
					fill( box );
				}

				box.dataset.fieldmapStockKey = path;
			} );
		}

		/* The rules again: a status's from the values of its key, a quantity's none. */
		function fill( box ) {
			const shown = [ ...box.querySelectorAll( '[data-fieldmap-values]' ) ].find( ( v ) => ! v.hidden );
			const status = 'status' === box.querySelector( '[data-fieldmap-stock-mode]' ).value;

			box.querySelectorAll( '[data-fieldmap-rule]:not([data-fieldmap-template])' ).forEach( ( tr ) => tr.remove() );
			( status && shown ? JSON.parse( shown.dataset.fieldmapSuggest ) : [] ).forEach( ( rule ) => ruleAdd( box, rule ) );
		}

		/* A rule row: the template, cloned, with its values. */
		function ruleAdd( box, rule ) {
			const template = box.querySelector( '[data-fieldmap-rule][data-fieldmap-template]' );
			const tr = template.cloneNode( true );

			tr.removeAttribute( 'data-fieldmap-template' );
			tr.hidden = false;
			tr.querySelectorAll( 'select, input' ).forEach( ( field ) => {
				field.disabled = false;
			} );
			tr.querySelector( '[data-fieldmap-rule-op]' ).value = rule.op;
			tr.querySelector( '[data-fieldmap-rule-value]' ).value = rule.value;
			tr.querySelector( '[data-fieldmap-rule-status]' ).value = rule.status;
			template.before( tr );
			enhance( tr );

			return tr;
		}

		/* What a source's stock block sends, or undefined without "Količina". */
		function stockRead( section ) {
			const box = section.querySelector( '[data-fieldmap-stock]' );

			if ( ! box || box.hidden ) {
				return undefined;
			}

			return {
				mode: box.querySelector( '[data-fieldmap-stock-mode]' ).value,
				rules: [ ...box.querySelectorAll( '[data-fieldmap-rule]:not([data-fieldmap-template])' ) ].map( ( tr ) => ( {
					op: tr.querySelector( '[data-fieldmap-rule-op]' ).value,
					value: tr.querySelector( '[data-fieldmap-rule-value]' ).value,
					status: tr.querySelector( '[data-fieldmap-rule-status]' ).value,
				} ) ),
			};
		}

		/* An identifier: chosen, or asked for with why. */
		function join( section, value, note ) {
			const box = section.querySelector( '[data-fieldmap-join]' );
			const select = box.querySelector( '[data-fieldmap-join-select]' );
			const found = null !== value && undefined !== value && select.querySelector( 'option[value="' + value + '"]' );

			select.value = found ? String( value ) : '';
			select.dispatchEvent( new Event( 'cbc-paint' ) );

			if ( undefined !== note ) {
				box.querySelector( '[data-fieldmap-join-note]' ).textContent = note;
			}

			box.querySelector( '[data-fieldmap-join-ask]' ).hidden = !! found || '' === box.querySelector( '[data-fieldmap-join-note]' ).textContent;
		}

		/*
		 * The main source's sku or a link changed: every other source looks for its identifier again
		 * and the example product's records are found by the links as chosen (nothing is read again
		 * when the probe has them).
		 */
		function rejoin() {
			const main = root.querySelector( '[data-fieldmap-main]' );
			const sku = main && rows( main ).find( ( tr ) => 'sku' === choice( tr ) );

			if ( ! sku || ! options || ! options.join ) {
				return;
			}

			options.join( Number( sku.dataset.fieldmapKey ?? key( sku ).value ), links() ).then( ( result ) => {
				if ( examples && result.example ) {
					examples.pool = result.example;
				}

				Object.keys( result.joins || {} ).forEach( ( id ) => {
					const section = root.querySelector( '[data-fieldmap-source="' + id + '"]' );
					const check = ( result.checks || {} )[ id ];

					if ( section ) {
						// Why the identifier is asked for: the samples share too few values, or none.
						join( section, result.joins[ id ], check && 'ok' !== check.status ? check.note : '' );
					}
				} );
				paint();
			} ).catch( () => {} );
		}

		/* A row at the end of a source's table: its template, cloned. */
		function add( section ) {
			const template = section.querySelector( '[data-fieldmap-more][data-fieldmap-template]' );
			const tr = template.cloneNode( true );

			tr.removeAttribute( 'data-fieldmap-template' );
			tr.hidden = false;
			tr.querySelector( '[data-fieldmap-more-key]' ).disabled = false;
			template.before( tr );
			example( tr );
			enhance( tr );
			sync();
			tr.querySelector( '[data-fieldmap-more-key]' ).focus();
		}

		/* An added row's key changed: its example follows (the shown product's, when there is one). */
		function example( tr ) {
			const option = key( tr );
			const shown = examples && examples.pool.length ? record( source( tr ) ).values : undefined;

			cell( tr.querySelector( '[data-fieldmap-more-example]' ), undefined === shown ? option.dataset.fieldmapExample || '' : valueOf( shown, option.dataset.fieldmapPath, option.dataset.fieldmapUnit ), clashes( shown, option.dataset.fieldmapPath ) );
		}

		function load( html ) {
			root.querySelectorAll( '[data-fieldmap-source], [data-fieldmap-dupes], [data-fieldmap-examples]' ).forEach( ( node ) => node.remove() );
			root.insertAdjacentHTML( 'beforeend', html );
			readExamples();
			sync();
			enhance( root );
			paint();
		}

		function read() {
			const out = {};
			const filled = new Set();
			const missing = [];

			root.querySelectorAll( '[data-fieldmap-source]' ).forEach( ( section ) => {
				const keys = {};
				const more = [];
				const joined = section.querySelector( '[data-fieldmap-join-select]' );

				rows( section ).forEach( ( tr ) => {
					const as = choice( tr );

					if ( ! as ) {
						return;
					}

					const rules = panelOf( tr ) ? checkPanel( panelOf( tr ) ) : rulesOf( tr );
					const row = Object.keys( rules ).length ? { as: as, rules: rules } : { as: as };

					if ( tr.hasAttribute( 'data-fieldmap-key' ) ) {
						keys[ tr.dataset.fieldmapKey ] = Object.assign( { key: tr.dataset.fieldmapPath }, row );
					} else {
						more.push( Object.assign( { i: Number( key( tr ).value ), key: key( tr ).dataset.fieldmapPath }, row ) );
					}

					filled.add( target( as ) );
				} );

				const link = section.querySelector( '[data-link]' );

				out[ section.dataset.fieldmapSource ] = { keys: keys, more: more, join: joined ? joined.value : '', stock: stockRead( section ) };

				if ( link && link.cbcLink ) {
					out[ section.dataset.fieldmapSource ].link = link.cbcLink();

					if ( link.cbcLink().source && ! [].concat( link.cbcLink().to ).length ) {
						missing.push( 'link:' + label( section ) );
					}
				}

				if ( section.hasAttribute( 'data-fieldmap-main' ) && ! filled.has( 'sku' ) ) {
					missing.unshift( 'sku' );
				}

				if ( joined && ! joined.value ) {
					missing.push( 'join:' + label( section ) );
				}
			} );

			const absent = data.required.filter( ( field ) => ! filled.has( field ) );

			missing.splice( 'sku' === missing[ 0 ] ? 1 : 0, 0, ...absent );

			if ( ! root.querySelector( '[data-fieldmap-source]' ) || missing.length ) {
				const names = missing.map( ( m ) => ( /^(join|link):/.test( m ) ? data.parts[ m.split( ':' )[ 0 ] ].replace( '%s', m.slice( 5 ) ) : data.parts[ m ] ) );

				throw new Error( data.parts.sentence.replace( '%s', names.join( ', ' ) ) );
			}

			if ( dupe( picks() ) ) {
				throw new Error( dupe( picks() ) );
			}

			// A stock rule without a status is said on its row before the form goes (Stock::check() refuses it).
			const bare = [ ...root.querySelectorAll( '[data-fieldmap-stock]:not([hidden]) [data-fieldmap-rule]:not([data-fieldmap-template])' ) ].find( ( tr ) => ! tr.querySelector( '[data-fieldmap-rule-status]' ).value );

			if ( bare ) {
				const status = bare.querySelector( '[data-fieldmap-rule-status]' );
				const value = bare.querySelector( '[data-fieldmap-rule-value]' );
				const shown = status.closest( '[data-cbc-select]' );

				( shown ? shown.querySelector( '.dropdown__trigger' ) : status ).focus( { preventScroll: true } );
				throw new Error( data.parts.status.replace( '%s', ( bare.querySelector( '[data-fieldmap-rule-op]' ).value + ' ' + ( value.value.trim() || value.placeholder ) ).trim() + ' → ' ) );
			}

			return out;
		}

		root.addEventListener( 'change', ( event ) => {
			const as = event.target.closest( '[data-fieldmap-as]' );
			const moved = event.target.closest( '[data-fieldmap-more-key]' );
			const pick = event.target.closest( '[data-fieldmap-join-select]' );
			const mode = event.target.closest( '[data-fieldmap-stock-mode]' );
			const panel = event.target.closest( '[data-fieldmap-panel]' );

			// A rules panel: what its choices need is shown, an earlier preview no longer holds.
			if ( panel ) {
				refresh( panel );
				panel.querySelector( '[data-rules-result]' ).hidden = true;
				gears();
				return;
			}

			// Another mode: its rules start again (a status from the values of its key, a quantity without).
			if ( mode ) {
				stock();
				fill( mode.closest( '[data-fieldmap-stock]' ) );
			}

			if ( moved ) {
				example( moved.closest( '[data-fieldmap-more]' ) );
			}

			if ( as || moved ) {
				const section = event.target.closest( '[data-fieldmap-source]' );

				// Fields go across sources: every table is synced.
				sync();

				if ( section.hasAttribute( 'data-fieldmap-main' ) && 'sku' === choice( event.target.closest( live ) ) ) {
					rejoin();
				}
			}

			if ( pick ) {
				join( pick.closest( '[data-fieldmap-source]' ), pick.value || null );
			}

			// Another identifier finds the product's record by it; another link (source or its key) asks the probe.
			if ( pick ) {
				paint();
			}

			if ( event.target.closest( '[data-link-source], [data-link-to]' ) ) {
				rejoin();
			}
		} );

		root.addEventListener( 'click', ( event ) => {
			const plus = event.target.closest( '[data-fieldmap-more-add]' );
			const remove = event.target.closest( '[data-fieldmap-more-remove]' );
			const rule = event.target.closest( '[data-fieldmap-rule-add]' );
			const drop = event.target.closest( '[data-fieldmap-rule-remove]' );
			const gear = event.target.closest( '[data-fieldmap-gear]' );
			const more = event.target.closest( '[data-rules-add]' );
			const less = event.target.closest( '[data-rules-remove]' );
			const look = event.target.closest( '[data-rules-preview]' );

			if ( gear ) {
				const tr = gear.closest( live );

				if ( panelOf( tr ) ) {
					closePanel( tr );
				} else {
					openPanel( tr );
				}

				gears();
			}

			if ( more ) {
				const panel = more.closest( '[data-fieldmap-panel]' );
				const row = ruleRow( panel, more.dataset.rulesAdd, 'sort' === more.dataset.rulesAdd ? { dir: 'desc' } : {} );

				refresh( panel );
				panel.querySelector( '[data-rules-result]' ).hidden = true;
				gears();
				( row.querySelector( '[data-cbc-select] .dropdown__trigger' ) || row.querySelector( 'select, input' ) ).focus();
			}

			// A rule's row goes; the focus returns to its table's add button.
			if ( less ) {
				const panel = less.closest( '[data-fieldmap-panel]' );
				const add = less.closest( 'fieldset' ).querySelector( '[data-rules-add]' );

				less.closest( 'tr' ).remove();
				refresh( panel );
				panel.querySelector( '[data-rules-result]' ).hidden = true;
				gears();
				add.focus();
			}

			if ( look ) {
				preview( look.closest( '[data-fieldmap-panel]' ), look );
			}

			if ( rule ) {
				ruleAdd( rule.closest( '[data-fieldmap-stock]' ), { op: '=', value: '', status: '' } ).querySelector( '[data-fieldmap-rule-value]' ).focus();
			}

			// A rule goes; the focus returns to the button.
			if ( drop ) {
				const box = drop.closest( '[data-fieldmap-stock]' );

				drop.closest( '[data-fieldmap-rule]' ).remove();
				box.querySelector( '[data-fieldmap-rule-add]' ).focus();
			}

			if ( plus ) {
				add( plus.closest( '[data-fieldmap-source]' ) );
			}

			// An added row goes; the focus returns to the button.
			if ( remove ) {
				const section = source( remove );

				const row = remove.closest( '[data-fieldmap-more]' );

				if ( panelOf( row ) ) {
					panelOf( row ).remove();
				}

				row.remove();
				sync();
				section.querySelector( '[data-fieldmap-more-add]' ).focus();
			}
		} );

		// The search hides keys of its table; added rows stay.
		root.addEventListener( 'input', ( event ) => {
			const search = event.target.closest( '[data-fieldmap-search]' );

			if ( search ) {
				const term = search.value.trim().toLowerCase();

				[ ...source( search ).querySelectorAll( '[data-fieldmap-key]' ) ].forEach( ( tr ) => {
					tr.hidden = !! term && ! ( tr.cells[ 0 ].textContent + ' ' + tr.cells[ 1 ].textContent ).toLowerCase().includes( term );

					if ( panelOf( tr ) ) {
						panelOf( tr ).hidden = tr.hidden;
					}
				} );
			}
		} );

		readExamples();
		sync();
		enhance( root );
		paint();

		return { load: load, read: read };
	};
} )();

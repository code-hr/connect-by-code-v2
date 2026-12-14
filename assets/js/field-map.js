/**
 * Field mapping (templates/partials/field-map.php) for the wizard's step Mapiranje and the supplier
 * page's tab Mapiranje. The table comes from the server (partials/field-map-sources.php): one row per
 * key of every source (data-fieldmap-of) with "Uvezi kao" ("Ne uvozi" lets a mapping go, the key
 * stays), and rows added at its end ("Dodaj mapiranje", data-fieldmap-more: source, key, field,
 * remove) that map a key to one more field. Over it one status (needs(): ready, or each missing
 * required field as a button that adds its row; how many keys are mapped); Svi / Mapirani /
 * Nemapirani (counted), Svi izvori and the search only hide rows (filter()). A source only for the
 * categories' hierarchy or names (data-fieldmap-reference) is left out of the table, the counts and
 * Svi izvori until its toggle in Napredne postavke asks for its keys; its rows are still sent. The sources' links are in Napredne postavke, opened by themselves only for a source that
 * still needs one (open()). One key goes into one field once, a list too (taker(), dupe()). A field of one value goes to one key of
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
 * source's statistics by the rules on screen (stats(), options.stock), the mode, the rules, and
 * what the sample holds of that key (data-fieldmap-values, closed). Another key or mode
 * starts the rules again: a status from what the key's values suggest (data-fieldmap-suggest), a
 * quantity without rules. A rule without a status is said before sending (read() throws, its row
 * focused); the server checks them all (Stock::check(), Field_Map::apply()).
 * A row whose field takes rules (data.ruled) has a gear (data-fieldmap-gear): it opens the mapping's
 * settings in one dialog (data-fieldmap-dialog): key → field, the example, what the mapping does
 * in words (describe()), and closed "Napredna obrada zapisa" with the rules' panel
 * (partials/field-map-rules.php: filter, grouping, sorting, selection, unique) filled from what the
 * row keeps (data-fieldmap-records). "Primijeni postavke" keeps the checked rules in the row (the
 * form is saved later); Odustani, the cross and Escape change nothing. Only what the choices need
 * is shown and sent (a hidden field is disabled). "Pregledaj rezultat" asks the
 * screen (options.rules) what the rules give the example product; nothing is saved. read() sends a
 * row's rules with it and says what is missing on its field (Record_Rules::check() on the server).
 * A row whose field's value may be processed (data.shaped, Field_Map::shapes()) has the gear too: the
 * dialog's Obrada vrijednosti (partials/field-map-value.php) shows only the parts its field takes
 * (spaces, text before and after, decimal separator, the unit's key and unit of a size by
 * data.measure, how photo addresses are given, replacements) filled from what the row keeps
 * (data-fieldmap-value), and the example product's value before and after them, read from its record
 * in the source's download as the import reads it (options.value, nothing saved); "Način obrade" lists
 * what is set, and a changed identifier's processing is warned of. "Primijeni postavke" keeps them in the row; read()
 * sends them with every row of such a field (none set: {}), so taking one off is saved too.
 *
 *     const map = window.cbcFieldMap( root, { join: ( key, links ) => post( 'cbc_wizard_join', … ), rules: ( id, target, key, rules ) => post( 'cbc_wizard_rules', … ), stock: ( id, key, stock ) => post( 'cbc_wizard_stock', … ) } );
 *     map.load( html ); // the tables from cbc_wizard_poll
 *     map.read();       // { id: { keys: { index: { key, as, rules?, value? } }, more: [ { i, key, as, rules?, value? } ], join, stock: { mode, rules } } }; throws one sentence of what is missing (a stock rule without a status, a mapping's rules)
 *
 * Vanilla JS.
 */
( function () {
	'use strict';

	window.cbcFieldMap = function ( root, options ) {
		const data = JSON.parse( root.querySelector( '[data-fieldmap-data]' ).textContent );
		const target = ( choice ) => ( choice.startsWith( 'keep:' ) ? choice.slice( 5 ) : data.choices[ choice ] );
		const live = '[data-fieldmap-key], [data-fieldmap-more]:not([data-fieldmap-template])';
		// Rows, their rules, templates and stock name their source (data-fieldmap-of); the source's own block is in Napredne postavke.
		const of = ( section ) => '[data-fieldmap-of="' + section.dataset.fieldmapSource + '"]';
		const rows = ( section ) => [ ...root.querySelectorAll( of( section ) ) ].filter( ( tr ) => tr.matches( live ) );
		const every = () => [ ...root.querySelectorAll( live ) ];
		const choice = ( tr ) => tr.querySelector( '[data-fieldmap-as]' ).value;
		const sectionOf = ( id ) => root.querySelector( '[data-fieldmap-source="' + id + '"]' );
		const source = ( node ) => sectionOf( node.closest( '[data-fieldmap-of]' ).dataset.fieldmapOf );
		const roleOf = ( id ) => ( root.querySelector( '[data-fieldmap-source="' + id + '"]' ) || {} ).dataset.fieldmapRole || '';
		// Catalog status already stored beside a source that already supplies the quantity.
		const stockKept = ( pick, all ) => 'stock' === pick.field && pick.tr.hasAttribute( 'data-fieldmap-stock-kept' ) && all.some( ( other ) => other !== pick && 'stock' === other.field && other.tr.hasAttribute( 'data-fieldmap-stock-kept' ) && ( 'catalog' === roleOf( pick.source ) ) !== ( 'catalog' === roleOf( other.source ) ) );
		const own = ( section, selector ) => root.querySelector( selector + of( section ) );
		const label = ( section ) => section.querySelector( 'h3' ).textContent.trim();
		// A source only for the categories' hierarchy or names is in the table only when its toggle in Napredne postavke asks.
		const listed = ( section ) => ! section.hasAttribute( 'data-fieldmap-reference' ) || section.querySelector( '[data-fieldmap-reference-show]' ).checked;
		// The key of a row: its own, or the one picked in an added row.
		const key = ( tr ) => tr.querySelector( '[data-fieldmap-more-key]' ).selectedOptions[ 0 ];
		const name = ( tr ) => ( tr.hasAttribute( 'data-fieldmap-key' ) ? tr.querySelector( '.fieldmap__key' ) : key( tr ) ).textContent.trim();
		// A key of name–value pairs (properties): taken whole by the choices of data.pairs only; into a text it has no settings of its own.
		const pairs = ( tr ) => ( tr.hasAttribute( 'data-fieldmap-key' ) ? tr : key( tr ) || tr ).hasAttribute( 'data-fieldmap-pairs' );
		const whole = ( tr ) => pairs( tr ) && 'attribute' !== choice( tr );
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

		// The row whose settings the dialog shows, and its panel of rules there (one at a time).
		let editing = null;
		const panelOf = ( tr ) => ( editing && editing.tr === tr ? editing.panel : null );
		const rowOf = () => editing.tr;
		const ruled = ( tr ) => ! whole( tr ) && data.ruled.includes( choice( tr ) );
		const keyPath = ( tr ) => ( tr.hasAttribute( 'data-fieldmap-key' ) ? tr.dataset.fieldmapPath : key( tr ).dataset.fieldmapPath );
		const repaint = ( select ) => select.dispatchEvent( new Event( 'cbc-paint' ) );
		const shown = ( node, on ) => {
			// Hidden is disabled: it is neither sent nor checked.
			node.hidden = ! on;
			[ ...node.querySelectorAll( 'select, input, textarea' ) ].filter( ( field ) => ! field.closest( '[data-fieldmap-template]' ) ).forEach( ( field ) => {
				field.disabled = ! on;
				if ( 'SELECT' === field.tagName ) {
					repaint( field );
				}
			} );
		};

		/* ---- A mapping's value processing (Field_Map::shapes()) ---- */

		const shaped = ( tr ) => ( whole( tr ) ? [] : data.shaped[ choice( tr ) ] || [] );
		const valueBox = () => root.querySelector( '[data-value-box]' );
		// The keys a row keeps of each part (Field_Map::value_of()).
		const valueKeys = { spaces: [ 'spaces' ], replace: [ 'replace' ], affix: [ 'before', 'after' ], decimal: [ 'decimal' ], unit: [ 'unit', 'unit_key' ], base: [ 'base_mode', 'base' ], tax: [ 'tax', 'vat_rate' ], split: [ 'split' ], taxonomies: [ 'taxonomies' ], specs: [ 'to', 'skip', 'global' ] };
		// What a row keeps of its field's parts (another field's are left).
		const processing = ( tr ) => {
			const kept = JSON.parse( tr.dataset.fieldmapValue || '{}' );
			const keys = shaped( tr ).flatMap( ( part ) => valueKeys[ part ] );

			return Object.fromEntries( Object.entries( kept ).filter( ( [ k ] ) => keys.includes( k ) ) );
		};
		// Set: something other than the defaults (no unit key and full addresses are no processing).
		const processed = ( value ) => Object.entries( value ).some( ( [ k, v ] ) => {
			if ( 'taxonomies' === k ) {
				return 'product_brand' !== v.join( ',' );
			}

			if ( Array.isArray( v ) ) {
				return v.length > 0;
			}

			return 'base_mode' === k ? 'full' !== v : '' !== v && false !== v;
		} );
		const keepValue = ( tr, value ) => {
			if ( Object.keys( value ).length ) {
				tr.dataset.fieldmapValue = JSON.stringify( value );
			} else {
				delete tr.dataset.fieldmapValue;
			}
		};
		// A field of the box that is shown (a hidden one is disabled).
		const valueField = ( name ) => [ ...valueBox().querySelectorAll( '[data-value-' + name + ']' ) ].find( ( field ) => ! field.disabled );
		const base = ( value ) => /^https?:\/\/[^\s{}]+$/i.test( value );
		const optionText = ( select ) => ( select && select.selectedOptions[ 0 ] ? select.selectedOptions[ 0 ].textContent.trim() : '' );
		let valueTimer = null;
		let valueAsk = 0;

		/* A replacement's row: the text to find and the text put in its place. */
		function pairRow( pair ) {
			const row = cfg( 'div', { class: 'fieldmap__value-pair', 'data-value-pair': '' }, [
				cfg( 'input', { type: 'text', maxlength: '200', 'aria-label': data.value.from, placeholder: data.value.from, 'data-value-from': '' } ),
				cfg( 'input', { type: 'text', maxlength: '200', 'aria-label': data.value.to, placeholder: data.value.to, 'data-value-to': '' } ),
				cfg( 'button', { type: 'button', class: 'btn btn--ghost btn--icon btn--trash', 'aria-label': data.value.remove, 'data-tooltip': data.value.remove, 'data-value-pair-remove': '' } ),
			] );

			row.querySelector( '[data-value-from]' ).value = pair[ 0 ] || '';
			row.querySelector( '[data-value-to]' ).value = pair[ 1 ] || '';
			valueBox().querySelector( '[data-value-pairs]' ).append( row );

			return row;
		}

		/* A property of a global attribute: its name and the shop's attribute (Field_Map::value()). */
		function globalRow( pair ) {
			const options = valueBox().querySelector( '[data-value-global-options]' );
			const select = cfg( 'select', { 'aria-label': data.value.specs_global.replace( '%s', '' ), 'data-value-global-attr': '' } );

			select.append( ...[ ...options.content.children ].map( ( o ) => o.cloneNode( true ) ) );

			const row = cfg( 'div', { class: 'fieldmap__value-pair', 'data-value-global': '' }, [
				cfg( 'input', { type: 'text', maxlength: '200', 'aria-label': data.value.property, placeholder: data.value.property, 'data-value-global-name': '' } ),
				select,
				cfg( 'button', { type: 'button', class: 'btn btn--ghost btn--icon btn--trash', 'aria-label': data.value.remove, 'data-tooltip': data.value.remove, 'data-value-global-remove': '' } ),
			] );

			row.querySelector( 'input' ).value = pair[ 0 ] || '';
			select.value = pair[ 1 ] || '';
			valueBox().querySelector( '[data-value-globals]' ).append( row );

			return row;
		}

		/* A menu of keys (unit, base): the source's keys (the rules' menu of the row's source), then data of the whole feed, the chosen one kept. */
		function keyMenu( select, tr, extra, chosen ) {
			const first = select.hasAttribute( 'data-value-unit-key' ) ? [ select.options[ 0 ].cloneNode( true ) ] : [];
			const template = own( source( tr ), '[data-fieldmap-panel][data-fieldmap-template] [data-rules-key]' );
			const options = [ ...first, ...( template ? [ ...template.options ].map( ( o ) => o.cloneNode( true ) ) : [] ) ];

			[ ...extra, chosen ].filter( ( path ) => path && ! options.some( ( o ) => o.value === path ) ).forEach( ( path ) => options.push( cfg( 'option', { value: path }, path ) ) );
			select.replaceChildren( ...options );
			select.value = chosen && options.some( ( o ) => o.value === chosen ) ? chosen : ( options[ 0 ] ? options[ 0 ].value : '' );
			repaint( select );
		}

		/* What the base mode shows: the address typed in, or the key; a price's rate only with VAT. */
		function baseShown() {
			const mode = valueField( 'base-mode' );
			const tax = valueField( 'tax' );

			valueBox().querySelectorAll( '[data-value-base-for]' ).forEach( ( part ) => shown( part, !! mode && part.dataset.valueBaseFor === mode.value ) );
			valueBox().querySelectorAll( '[data-value-tax-for]' ).forEach( ( part ) => shown( part, !! tax && part.dataset.valueTaxFor === tax.value ) );
		}

		/* The box for a row: only its field's parts, filled from what the row keeps. */
		function valueOpen( tr, kept ) {
			const box = valueBox();
			const parts = shaped( tr );
			const value = kept || processing( tr );
			// A new row of a size: the unit's key beside its key, as saving makes it (Field_Map::build()).
			const unitKey = undefined === value.unit_key ? ( tr.hasAttribute( 'data-fieldmap-key' ) ? tr.dataset.fieldmapUnit : key( tr ).dataset.fieldmapUnit ) || '' : value.unit_key;

			box.hidden = ! parts.length;
			box.querySelectorAll( '[data-value-part]' ).forEach( ( part ) => shown( part, parts.includes( part.dataset.valuePart ) && ( ! part.dataset.valueKind || part.dataset.valueKind === data.measure[ choice( tr ) ] ) ) );
			box.querySelectorAll( '[aria-invalid]' ).forEach( ( field ) => field.removeAttribute( 'aria-invalid' ) );
			box.querySelector( '[data-value-pairs]' ).replaceChildren();
			( value.replace || [] ).forEach( pairRow );
			box.querySelector( '[data-value-spaces]' ).checked = !! value.spaces;
			box.querySelector( '[data-value-before]' ).value = value.before || '';
			box.querySelector( '[data-value-after]' ).value = value.after || '';
			box.querySelector( '[data-value-decimal]' ).value = value.decimal || 'auto';
			box.querySelector( '[data-value-tax]' ).value = value.tax || '';
			box.querySelector( '[data-value-vat-rate]' ).value = value.vat_rate || '';
			box.querySelector( '[data-value-split]' ).value = value.split || '';
			box.querySelector( '[data-value-to]' ).value = value.to || 'attributes';
			box.querySelector( '[data-value-skip]' ).value = ( value.skip || [] ).join( '\n' );

			if ( box.querySelector( '[data-value-globals]' ) ) {
				box.querySelector( '[data-value-globals]' ).replaceChildren();
				( value.global || [] ).forEach( globalRow );
				enhance( box.querySelector( '[data-value-globals]' ) );
			}

			box.querySelectorAll( '[data-value-taxonomy]' ).forEach( ( check ) => ( check.checked = ( value.taxonomies && value.taxonomies.length ? value.taxonomies : [ 'product_brand' ] ).includes( check.value ) ) );
			box.querySelectorAll( '[data-value-unit]' ).forEach( ( select ) => ( select.value = value.unit || '' ) );
			box.querySelector( '[data-value-base-mode]' ).value = value.base_mode || 'full';
			box.querySelector( '[data-value-base]' ).value = 'manual' === value.base_mode ? value.base || '' : '';
			keyMenu( box.querySelector( '[data-value-unit-key]' ), tr, [], unitKey );
			keyMenu( box.querySelector( '[data-value-base-key]' ), tr, [], 'key' === value.base_mode ? value.base : '' );
			box.querySelectorAll( 'select' ).forEach( repaint );
			baseShown();
			box.querySelector( '[data-value-raw]' ).textContent = '…';
			box.querySelector( '[data-value-final]' ).textContent = '…';
			// The processing as it was: an identifier's change is warned of.
			box.dataset.valueStart = JSON.stringify( readValue() );
			root.querySelector( '[data-fieldmap-dialog-sample]' ).hidden = ! box.hidden;
			valueShow();
		}

		/* The box's processing as the row keeps it: only what is shown. */
		function readValue() {
			const out = {};
			const spaces = valueField( 'spaces' );
			const decimal = valueField( 'decimal' );
			const unit = valueField( 'unit' );
			const unitKey = valueField( 'unit-key' );
			const mode = valueField( 'base-mode' );
			const pairs = valueBox().querySelector( '[data-value-part="replace"]:not([hidden]) [data-value-pairs]' );

			if ( spaces && spaces.checked ) {
				out.spaces = true;
			}

			[ 'before', 'after' ].forEach( ( name ) => {
				const field = valueField( name );

				if ( field && '' !== field.value ) {
					out[ name ] = field.value;
				}
			} );

			if ( decimal && 'auto' !== decimal.value ) {
				out.decimal = decimal.value;
			}

			if ( unit && unit.value ) {
				out.unit = unit.value;
			}

			const tax = valueField( 'tax' );

			if ( tax && tax.value ) {
				out.tax = tax.value;

				if ( 'gross' === tax.value && valueField( 'vat-rate' ) && '' !== valueField( 'vat-rate' ).value.trim() ) {
					out.vat_rate = valueField( 'vat-rate' ).value.trim();
				}
			}

			const split = valueField( 'split' );

			if ( split && '' !== split.value ) {
				out.split = split.value;
			}

			// Properties: where they go (attributes is the default), the names left out, those of a global attribute.
			const to = valueField( 'to' );

			if ( to ) {
				if ( 'attributes' !== to.value ) {
					out.to = to.value;
				}

				const skip = valueField( 'skip' ).value.split( '\n' ).map( ( n ) => n.trim() ).filter( Boolean );
				const globals = [ ...valueBox().querySelectorAll( '[data-value-part="specs"]:not([hidden]) [data-value-global]' ) ].map( ( row ) => [ row.querySelector( '[data-value-global-name]' ).value.trim(), row.querySelector( '[data-value-global-attr]' ).value ] ).filter( ( pair ) => pair[ 0 ] || pair[ 1 ] );

				if ( skip.length ) {
					out.skip = skip;
				}

				if ( globals.length ) {
					out.global = globals;
				}
			}

			// Always sent while shown: the brand's taxonomies as ticked.
			const ticked = valueBox().querySelector( '[data-value-part="taxonomies"]:not([hidden])' );

			if ( ticked ) {
				out.taxonomies = [ ...ticked.querySelectorAll( '[data-value-taxonomy]:checked' ) ].map( ( check ) => check.value );
			}

			// Always sent for a size: "" takes the key of the unit off.
			if ( unitKey ) {
				out.unit_key = unitKey.value;
			}

			if ( mode ) {
				out.base_mode = mode.value;

				if ( 'manual' === mode.value ) {
					out.base = valueField( 'base' ).value.trim();
				} else if ( 'key' === mode.value ) {
					out.base = valueField( 'base-key' ).value;
				}
			}

			const replace = pairs ? [ ...pairs.querySelectorAll( '[data-value-pair]' ) ].map( ( row ) => [ row.querySelector( '[data-value-from]' ).value, row.querySelector( '[data-value-to]' ).value ] ).filter( ( pair ) => '' !== pair[ 0 ] ) : [];

			if ( replace.length ) {
				out.replace = replace;
			}

			return out;
		}

		/* The processing in words (Način obrade): only what is set. */
		function valueLines( value ) {
			const box = valueBox();
			const lines = [];
			const say = ( text, what ) => lines.push( text.replace( '%s', what ) );

			if ( value.spaces ) {
				lines.push( data.value.spaces );
			}

			if ( value.replace ) {
				say( data.value.replaced, value.replace.map( ( pair ) => '„' + pair[ 0 ] + '” → ' + ( '' === pair[ 1 ] ? data.value.nothing : '„' + pair[ 1 ] + '”' ) ).join( ', ' ) );
			}

			if ( value.before ) {
				say( data.value.before, value.before );
			}

			if ( value.after ) {
				say( data.value.after, value.after );
			}

			if ( value.decimal ) {
				say( data.value.decimal, optionText( valueField( 'decimal' ) ) );
			}

			if ( value.tax ) {
				lines.push( 'gross' === value.tax ? data.value.gross : data.value.net );
			}

			if ( value.vat_rate ) {
				say( data.value.rate, value.vat_rate );
			}

			if ( value.split ) {
				say( data.value.split, value.split );
			}

			if ( value.to ) {
				say( data.value.specs_to, optionText( valueField( 'to' ) ) );
			}

			if ( value.skip && value.skip.length ) {
				say( data.value.specs_skip, value.skip.join( ', ' ) );
			}

			if ( value.global && value.global.length ) {
				const names = valueBox().querySelector( '[data-value-global-options]' );
				const label = ( id ) => ( names ? [ ...names.content.children ].find( ( o ) => o.value === id ) : null );

				say( data.value.specs_global, value.global.map( ( pair ) => pair[ 0 ] + ' → ' + ( label( pair[ 1 ] ) ? label( pair[ 1 ] ).textContent.trim() : pair[ 1 ] ) ).join( ', ' ) );
			}

			if ( value.taxonomies && 'product_brand' !== value.taxonomies.join( ',' ) ) {
				say( data.value.taxonomies, [ ...valueBox().querySelectorAll( '[data-value-taxonomy]' ) ].filter( ( check ) => value.taxonomies.includes( check.value ) ).map( ( check ) => check.parentNode.textContent.trim() ).join( ', ' ) );
			}

			if ( value.unit_key ) {
				say( data.rules.unit, optionText( valueField( 'unit-key' ) ) );
			}

			if ( undefined !== value.unit_key ) {
				say( data.value.unit, optionText( valueField( 'unit' ) ) );
				say( data.value.shop, data.value.shops[ data.measure[ choice( rowOf() ) ] ] || '' );
			}

			if ( 'manual' === value.base_mode ) {
				say( data.value.base_manual, value.base );
			} else if ( 'key' === value.base_mode ) {
				say( data.value.base_key, optionText( valueField( 'base-key' ) ) );
			}

			box.querySelector( '[data-value-identity]' ).hidden = ! ( 'sku' === data.choices[ choice( rowOf() ) ] && JSON.stringify( value ) !== box.dataset.valueStart );

			return lines;
		}

		/* The example product's value after the box's processing (options.value: its record in the download), a moment after the last change. */
		function valueShow() {
			const box = valueBox();
			const tr = rowOf();
			const raw = box.querySelector( '[data-value-raw]' );
			const final = box.querySelector( '[data-value-final]' );
			const note = box.querySelector( '[data-value-note]' );
			const say = ( lines, warn ) => {
				note.replaceChildren( ...lines.map( ( line ) => cfg( 'li', {}, line ) ) );
				note.hidden = ! lines.length;
				note.classList.toggle( 'is-warning', !! warn );
			};

			clearTimeout( valueTimer );

			if ( box.hidden || ! options || ! options.value ) {
				return;
			}

			const value = readValue();

			if ( 'manual' === value.base_mode && ! base( value.base ) ) {
				final.textContent = '—';
				say( [ data.value.base ], true );
				return;
			}

			final.textContent = data.value.loading;
			valueTimer = setTimeout( () => {
				const ask = ++valueAsk;

				options.value( source( tr ).dataset.fieldmapSource, choice( tr ), keyPath( tr ), JSON.stringify( value ) )
					.then( ( result ) => {
						if ( ask !== valueAsk ) {
							return;
						}

						raw.textContent = '' !== result.raw ? result.raw : '—';
						final.textContent = result.values.length ? result.values.join( ', ' ) : '—';
						say( result.lines.length || result.values.length || '' === result.raw ? result.lines : [ data.value.empty ], result.warn );

						// Data of the whole feed a base may come from (XML: above the records).
						if ( result.keys.length ) {
							const menu = box.querySelector( '[data-value-base-key]' );

							keyMenu( menu, tr, result.keys, menu.value );
						}
					} )
					.catch( ( e ) => {
						if ( ask === valueAsk ) {
							raw.textContent = '—';
							final.textContent = '—';
							say( [ e.message ], true );
						}
					} );
			}, 300 );
		}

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
			const tr = rowOf();
			const has = ( kind ) => !! panel.querySelector( '[data-rules-' + kind + ']:not([data-fieldmap-template])' );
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
			// Step by step: a table once it has a row, all or any once there are two conditions.
			shown( panel.querySelector( '[data-rules-match-box]' ), panel.querySelectorAll( '[data-rules-when]:not([data-fieldmap-template])' ).length > 1 );
			[ 'when', 'by', 'sort' ].forEach( ( kind ) => ( panel.querySelector( '[data-rules-' + kind + '][data-fieldmap-template]' ).closest( 'table' ).hidden = ! has( kind ) ) );
			panel.querySelector( '[data-rules-sort-note]' ).hidden = ! has( 'sort' );
			describe();
		}

		/* The settings of a row's mapping in the dialog: what it maps, its example, its rules' panel filled from what the row keeps. */
		/* ---- Values in a field's place, in order (Profile::chains(), Postavke mapiranja) ---- */

		const chained = ( tr ) => ! whole( tr ) && data.chained.includes( choice( tr ) );
		const chainBox = () => root.querySelector( '[data-chain-box]' );
		const chainOf = ( tr ) => JSON.parse( tr.dataset.fieldmapChain || '[]' );
		const chainSet = ( chain ) => chain.some( ( c ) => ! c.self );
		const keepChain = ( tr, chain ) => {
			if ( chained( tr ) && chainSet( chain ) ) {
				tr.dataset.fieldmapChain = JSON.stringify( chain );
			} else {
				delete tr.dataset.fieldmapChain;
			}
		};
		// The analysed sources and their keys, as the table lists them.
		const chainSources = () => [ ...root.querySelectorAll( '[data-fieldmap-source]' ) ].map( ( section ) => ( {
			id: section.dataset.fieldmapSource,
			label: label( section ),
			keys: [ ...root.querySelectorAll( '[data-fieldmap-key]' + of( section ) ) ].filter( ( tr ) => ! /^[{[]/.test( tr.dataset.fieldmapPath || '' ) ).map( ( tr ) => ( { path: tr.dataset.fieldmapPath, name: tr.querySelector( '.fieldmap__key' ).textContent.trim() } ) ),
		} ) );
		const chainButton = ( kind, text ) => cfg( 'button', { type: 'button', class: 'btn btn--ghost btn--icon btn--' + ( 'remove' === kind ? 'trash' : kind ), 'aria-label': text, 'data-tooltip': text, [ 'data-chain-' + kind ]: '' } );

		function chainKeys( li ) {
			const found = chainSources().find( ( src ) => src.id === li.querySelector( '[data-chain-source]' ).value );
			const select = li.querySelector( '[data-chain-key]' );
			const was = select.value || li.cbcChain.path || '';

			select.replaceChildren( cfg( 'option', { value: '' }, data.chain.pick ), ...( found ? found.keys : [] ).map( ( k ) => cfg( 'option', { value: k.path }, k.name ) ) );
			select.value = found && found.keys.some( ( k ) => k.path === was ) ? was : '';
			repaint( select );
		}

		/* One item of the list: the row's own key, a candidate of an analysed source, or one of a source that is off (kept as it is). */
		function chainItem( c, tr ) {
			const sources = chainSources();
			const moves = [ chainButton( 'up', data.chain.up ), chainButton( 'down', data.chain.down ) ];
			const li = cfg( 'li', { class: 'fieldmap__chain-item' + ( c.self ? ' is-self' : '' ), 'data-chain-item': '' } );

			li.cbcChain = c;

			if ( c.self ) {
				li.append( cfg( 'span', { class: 'fieldmap__chain-what' }, [ cfg( 'strong', {}, data.chain.self ), ' · ' + name( tr ) ] ), ...moves );
			} else if ( ! sources.some( ( src ) => src.id === c.source ) ) {
				li.append( cfg( 'span', { class: 'fieldmap__chain-what' }, [ data.chain.off.replace( '%s', c.source ) + ' · ' + c.path ] ), ...moves, chainButton( 'remove', data.chain.remove ) );
			} else {
				const pick = cfg( 'select', { 'data-chain-source': '', 'aria-label': data.chain.source }, sources.map( ( src ) => cfg( 'option', { value: src.id }, src.label ) ) );

				pick.value = c.source || source( tr ).dataset.fieldmapSource;

				// Its own settings (the value's processing, the rules): the same dialog, for this key.
				const gear = cfg( 'button', { type: 'button', class: 'btn btn--ghost btn--icon btn--settings', 'aria-label': data.chain.settings, 'data-tooltip': data.chain.settings, 'data-chain-gear': '' } );

				gear.classList.toggle( 'is-active', processed( c.value || {} ) || Object.keys( c.records || {} ).length > 0 );
				li.append( pick, cfg( 'select', { 'data-chain-key': '', 'aria-label': data.chain.key } ), gear, ...moves, chainButton( 'remove', data.chain.remove ) );
				enhance( li );
				chainKeys( li );
			}

			return li;
		}

		function chainOpen( tr, kept, open ) {
			const box = chainBox();
			const chain = kept || chainOf( tr );

			// A key of the chain being edited has no chain of its own.
			box.hidden = ! chained( tr ) || editing.candidate;
			box.open = open || chainSet( chain );
			box.querySelector( '[data-chain-result]' ).replaceChildren();
			box.querySelector( '[data-chain-list]' ).replaceChildren( ...( chain.length ? chain : [ { self: true } ] ).map( ( c ) => chainItem( c, tr ) ) );
		}

		/* The list as the row keeps it: in order, each candidate's own processing kept while its source and key stay. */
		function readChain() {
			return [ ...chainBox().querySelectorAll( '[data-chain-item]' ) ].map( ( li ) => {
				const c = li.cbcChain;
				const pick = li.querySelector( '[data-chain-source]' );

				if ( c.self || ! pick ) {
					return c;
				}

				const key = li.querySelector( '[data-chain-key]' );

				if ( ! key.value ) {
					key.setAttribute( 'aria-invalid', 'true' );
					throw new Error( data.chain.missing );
				}

				// Its own settings stay while its source and key do.
				return pick.value === c.source && key.value === c.path ? c : { source: pick.value, path: key.value, value: {}, records: {} };
			} );
		}

		function chainSay( type, nodes ) {
			chainBox().querySelector( '[data-chain-result]' ).replaceChildren( cfg( 'div', { class: 'alert' + ( 'info' === type ? '' : ' alert--' + type ), role: 'info' === type ? 'status' : 'alert' }, [
				cfg( 'span', { class: 'alert__icon', 'aria-hidden': 'true' } ),
				cfg( 'div', { class: 'fieldmap__lines' }, nodes ),
			] ) );
		}

		/* Which value the example product gets, read from the downloads as the import reads it (Probe::chain_preview()). */
		function chainPreview( button ) {
			const tr = rowOf();
			let chain;

			try {
				chain = readChain().filter( ( c ) => c.self || chainSources().some( ( src ) => src.id === c.source ) ).map( ( c ) => ( c.self ? { self: true, path: keyPath( tr ), value: readValue(), records: ruled( tr ) ? readPanel( editing.panel ) : {} } : c ) );
			} catch ( e ) {
				chainSay( 'error', [ cfg( 'p', {}, e.message ) ] );
				return;
			}

			if ( ! options || ! options.chain ) {
				return;
			}

			button.disabled = true;
			chainSay( 'info', [ cfg( 'p', {}, data.value.loading ) ] );
			options.chain( source( tr ).dataset.fieldmapSource, choice( tr ), JSON.stringify( chain ) )
				.then( ( result ) => chainSay( null === result.won ? 'warning' : 'info', [
					cfg( 'ul', { class: 'fieldmap__values' }, result.items.map( ( item, n ) => cfg( 'li', { class: n === result.won ? 'is-won' : '' }, [ cfg( 'strong', {}, item.label + ': ' ), item.values.length ? item.values.join( ', ' ) : item.why || data.chain.empty, n === result.won ? cfg( 'span', { class: 'fieldmap__chain-won' }, data.chain.won ) : '' ] ) ) ),
					...( null === result.won ? [ cfg( 'p', {}, data.chain.none ) ] : [] ),
				] ) )
				.catch( ( e ) => chainSay( 'error', [ cfg( 'p', {}, e.message ) ] ) )
				.finally( () => ( button.disabled = false ) );
		}

		/*
		 * A key of the chain edited in the same dialog: a row that is not in the table (its source,
		 * key, example and unit as the table has them), opened over the row whose dialog it came from.
		 * Primijeni keeps its settings in that row's chain, Odustani changes nothing; both return to the
		 * row with what was on screen (back), saved only by the row's own Primijeni.
		 */
		let back = null;

		function candidateRow( c, tr ) {
			const row = [ ...root.querySelectorAll( '[data-fieldmap-key][data-fieldmap-of="' + c.source + '"]' ) ].find( ( r ) => r.dataset.fieldmapPath === c.path );
			const out = cfg( 'tr', { 'data-fieldmap-of': c.source, 'data-fieldmap-key': '', 'data-fieldmap-path': c.path }, [ cfg( 'th', { class: 'fieldmap__key' }, row ? name( row ) : c.path ), cfg( 'input', { type: 'hidden', value: choice( tr ), 'data-fieldmap-as': '' } ) ] );
			const example = row && row.querySelector( '.fieldmap__example' );

			if ( example ) {
				out.append( example.cloneNode( true ) );
			}

			if ( row && row.dataset.fieldmapUnit ) {
				out.dataset.fieldmapUnit = row.dataset.fieldmapUnit;
			}

			keepValue( out, c.value || {} );

			if ( Object.keys( c.records || {} ).length ) {
				out.dataset.fieldmapRecords = JSON.stringify( c.records );
			}

			return out;
		}

		function candidateOpen( li ) {
			const list = [ ...chainBox().querySelectorAll( '[data-chain-item]' ) ];
			let chain;

			try {
				chain = readChain();
			} catch ( e ) {
				chainSay( 'error', [ cfg( 'p', {}, e.message ) ] );
				return;
			}

			const tr = editing.tr;

			back = { tr: tr, value: readValue(), records: ruled( tr ) ? readPanel( editing.panel ) : {}, chain: chain, at: list.indexOf( li ) };
			openPanel( candidateRow( chain[ back.at ], tr ), chain[ back.at ] );
		}

		/* Back to the row: with the key's settings (kept) or as it was. */
		function candidateBack( kept ) {
			const was = back;

			back = null;

			if ( kept ) {
				was.chain[ was.at ] = Object.assign( {}, was.chain[ was.at ], kept );
			}

			openPanel( was.tr, null, was );
			chainBox().querySelectorAll( '[data-chain-gear]' )[ was.chain.slice( 0, was.at ).filter( ( c ) => ! c.self && chainSources().some( ( src ) => src.id === c.source ) ).length ]?.focus( { preventScroll: true } );
		}

		/* Odustani, the cross and Escape: a key of the chain returns to its row, a row closes the dialog. */
		function dismiss() {
			if ( back ) {
				candidateBack( null );
			} else {
				closePanel();
			}
		}

		function openPanel( tr, candidate, restore ) {
			const dialog = root.querySelector( '[data-fieldmap-dialog]' );
			const template = own( source( tr ), '[data-fieldmap-panel][data-fieldmap-template]' );
			const panel = template.cloneNode( true );
			const rules = restore ? restore.records : JSON.parse( tr.dataset.fieldmapRecords || '{}' );
			const filter = rules.filter || {};
			const group = rules.group || {};
			const select = rules.select || {};
			const as = tr.querySelector( '[data-fieldmap-as]' );
			const example = tr.querySelector( '.fieldmap__example .fieldmap__value' );

			panel.removeAttribute( 'data-fieldmap-template' );
			panel.hidden = false;
			panel.querySelectorAll( 'select, input' ).forEach( ( field ) => {
				field.disabled = !! field.closest( '[data-fieldmap-template]' );
			} );
			editing = { tr: tr, panel: panel, candidate: candidate || null };
			dialog.querySelector( '[data-fieldmap-dialog-slot]' ).replaceChildren( panel );
			dialog.querySelector( '[data-fieldmap-dialog-more]' ).open = false;
			dialog.querySelector( '[data-fieldmap-dialog-more]' ).hidden = ! ruled( tr );
			dialog.querySelector( '[data-fieldmap-dialog-what]' ).textContent = candidate
				? data.chain.what.replace( '%1$s', name( tr ) ).replace( '%2$s', label( source( tr ) ) ).replace( '%3$s', name( back.tr ) )
				: data.rules.what.replace( '%1$s', name( tr ) ).replace( '%2$s', as.selectedOptions ? ( as.selectedOptions[ 0 ] ? as.selectedOptions[ 0 ].textContent : '' ) : '' );
			dialog.querySelector( '[data-fieldmap-dialog-example]' ).textContent = example ? ( example.dataset.tooltip || example.textContent ).trim() : '—';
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
			valueOpen( tr, restore ? restore.value : null );
			chainOpen( tr, restore ? restore.chain : null, !! restore );
			refresh( panel );
			dialog.querySelector( '[data-fieldmap-dialog-apply]' ).textContent = candidate ? data.chain.apply : data.chain.applyRow;

			if ( dialog.open ) {
				return panel;
			}

			if ( dialog.showModal ) {
				dialog.showModal();
			} else {
				dialog.setAttribute( 'open', '' );
			}

			return panel;
		}

		/* The dialog closes; only "Primijeni postavke" has kept its rules in the row before. */
		function closePanel() {
			const dialog = root.querySelector( '[data-fieldmap-dialog]' );
			const tr = editing ? editing.tr : null;

			editing = null;
			back = null;
			clearTimeout( valueTimer );
			++valueAsk;

			if ( dialog ) {
				dialog.querySelector( '[data-fieldmap-dialog-slot]' ).replaceChildren();

				if ( dialog.open ) {
					dialog.close ? dialog.close() : dialog.removeAttribute( 'open' );
				}
			}

			if ( tr && tr.isConnected ) {
				tr.querySelector( '[data-fieldmap-gear]' ).focus( { preventScroll: true } );
			}
		}

		/* "Primijeni postavke": the panel's rules, checked, into the row (the form is saved later); a missing part is said in the panel. */
		function apply() {
			const panel = editing.panel;
			const value = readValue();

			// A base address that is not one is said on its field (the server refuses it too).
			if ( 'manual' === value.base_mode && ! base( value.base ) ) {
				valueField( 'base' ).setAttribute( 'aria-invalid', 'true' );
				valueField( 'base' ).focus( { preventScroll: true } );
				valueShow();
				return;
			}

			// A key of the chain: its settings, checked, back into the row's chain on screen.
			if ( editing.candidate ) {
				let records;

				try {
					records = ruled( editing.tr ) ? checkPanel( panel ) : {};
				} catch ( e ) {
					root.querySelector( '[data-fieldmap-dialog-more]' ).open = true;
					say( panel, 'error', [ e.message ] );
					return;
				}

				keepValue( editing.tr, value );
				candidateBack( { value: processing( editing.tr ), records: records } );
				return;
			}

			let chain;

			try {
				chain = chained( editing.tr ) ? readChain() : [];
			} catch ( e ) {
				chainBox().open = true;
				chainSay( 'error', [ cfg( 'p', {}, e.message ) ] );
				return;
			}

			try {
				keep( editing.tr, ruled( editing.tr ) ? checkPanel( panel ) : {} );
			} catch ( e ) {
				root.querySelector( '[data-fieldmap-dialog-more]' ).open = true;
				say( panel, 'error', [ e.message ] );
				return;
			}

			keepValue( editing.tr, value );
			keepChain( editing.tr, chain );

			closePanel();
			gears();
		}

		/*
		 * What the mapping does, in words: the field's own way (a list gathers, one value is not
		 * written when records differ, a unit's key), then the panel's rules as they stand
		 * (conditions, grouping, sorting, selection, duplicates), from the panel's own labels.
		 */
		function describe() {
			const dialog = root.querySelector( '[data-fieldmap-dialog]' );
			const tr = rowOf();
			const panel = editing.panel;
			const rules = readPanel( panel );
			const list = data.lists.includes( choice( tr ) );
			const text = ( selector, value ) => {
				const option = panel.querySelector( selector + ' option[value="' + value + '"]' );

				return option ? option.textContent.trim() : String( value );
			};
			const lines = [ list ? data.rules.gathers : data.rules.single ];
			// The value's processing as the box has it (none for a field without one).
			const value = valueBox().hidden ? {} : readValue();
			const processing = valueLines( value );

			if ( rules.filter ) {
				lines.push( data.rules.filter.replace( '%s', rules.filter.when.map( ( c ) => [ text( '[data-rules-key]', c.key ), text( '[data-rules-op]', c.op ), [].concat( undefined === c.value ? [] : c.value ).join( ', ' ) ].join( ' ' ).trim() ).join( 'any' === rules.filter.match ? data.rules.or : data.rules.and ) ) );
			}

			if ( rules.group ) {
				lines.push( data.rules.grouped.replace( '%s', rules.group.keys.map( ( k ) => text( '[data-rules-key]', k ) ).join( ', ' ) ) );
			}

			if ( rules.sort ) {
				lines.push( data.rules.sorted.replace( '%s', rules.sort.map( ( c ) => text( '[data-rules-key]', c.key ) + ( c.by ? ' × ' + text( '[data-rules-times]', c.by ) : '' ) + ' (' + text( '[data-rules-type]', c.type ) + ', ' + text( '[data-rules-dir]', c.dir ) + ')' ).join( ', ' ) ) );
			}

			if ( rules.select ) {
				lines.push( data.rules.pick.replace( '%s', text( '[data-rules-mode]', rules.select.mode ) + ( rules.select.n ? ' (N = ' + rules.select.n + ')' : '' ) ) );
			}

			if ( list && ruled( tr ) ) {
				lines.push( false === rules.unique ? data.rules.repeat : data.rules.unique );
			}

			const custom = ruled( tr ) && !! ( rules.filter || rules.group || rules.sort || rules.select );
			const changed = processed( value );

			lines.push( ...processing );

			// The values in its place, as the list stands (each item but the row's own key).
			const others = chained( tr ) && ! editing.candidate ? chainBox().querySelectorAll( '[data-chain-item]:not(.is-self)' ).length : 0;

			if ( others ) {
				lines.push( data.chain.summary.replace( '%s', others ) );
			}

			dialog.querySelector( '[data-fieldmap-dialog-mode]' ).classList.toggle( 'is-custom', custom || changed );
			dialog.querySelector( '[data-fieldmap-dialog-title]' ).textContent = custom ? data.rules.custom : ( changed ? data.value.title : data.rules.plain );
			dialog.querySelector( '[data-fieldmap-dialog-lines]' ).replaceChildren( ...( custom || changed ? [] : [ cfg( 'li', {}, data.rules.normal ) ] ), ...lines.map( ( line ) => cfg( 'li', {}, line ) ) );
		}

		/* The rules as the panel says them, in the form Record_Rules::check() takes; {} for none. */
		function readPanel( panel ) {
			const tr = rowOf();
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

		/* A row's rules: what it keeps (the dialog's only once applied); none for a field without rules. */
		const rulesOf = ( tr ) => ( ruled( tr ) ? JSON.parse( tr.dataset.fieldmapRecords || '{}' ) : {} );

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

				const settings = ruled( tr ) || shaped( tr ).length > 0 || chained( tr );

				if ( ! settings && panelOf( tr ) ) {
					closePanel();
				}

				if ( ! ruled( tr ) ) {
					delete tr.dataset.fieldmapRecords;
				}

				// Another field keeps only the processing it takes (and values in its place only if it takes them).
				keepValue( tr, processing( tr ) );
				keepChain( tr, chainOf( tr ) );

				const set = ( ruled( tr ) && Object.keys( rulesOf( tr ) ).length > 0 ) || chainSet( chainOf( tr ) );
				const changed = processed( processing( tr ) );
				const text = set ? data.rules.set : ( changed ? data.value.set : data.rules.open );

				gear.hidden = ! settings;
				gear.classList.toggle( 'is-active', set || changed );
				gear.setAttribute( 'aria-label', text );
				gear.dataset.tooltip = text;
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
		/* An alert of the panel (the preview, or what "Primijeni postavke" misses). */
		function say( panel, type, lines, values ) {
			const slot = panel.querySelector( '[data-rules-result]' );
			const list = values && values.length ? [ cfg( 'p', {}, data.rules.values ), cfg( 'ul', { class: 'fieldmap__values' }, values.map( ( v ) => cfg( 'li', {}, v ) ) ) ] : [];

			slot.replaceChildren( cfg( 'div', { class: 'alert' + ( 'info' === type ? '' : ' alert--' + type ), role: 'info' === type ? 'status' : 'alert' }, [
				cfg( 'span', { class: 'alert__icon', 'aria-hidden': 'true' } ),
				cfg( 'div', { class: 'fieldmap__lines' }, lines.map( ( line ) => cfg( 'p', {}, line ) ).concat( list ) ),
			] ) );
			slot.hidden = false;
		}

		function preview( panel, button ) {
			const tr = rowOf();
			const show = ( type, lines, values ) => say( panel, type, lines, values );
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

			const select = section.querySelector( '[data-fieldmap-join-select]' );

			// Joined by itself (a source read one product at a time): no key to choose.
			if ( ! select ) {
				return { values: null, state: 'none' };
			}

			const option = select.selectedOptions[ 0 ];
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
				rows( section ).forEach( ( tr ) => ( tr.hasAttribute( 'data-fieldmap-key' ) ? cell( tr.querySelector( '.fieldmap__example' ), valueOf( found.values, tr.dataset.fieldmapPath, tr.dataset.fieldmapUnit ), clashes( found.values, tr.dataset.fieldmapPath ) ) : example( tr ) ) );
			} );
		}

		/* Every row's choice once: its field and source. */
		const picks = () => every().map( ( tr ) => ( { tr: tr, value: choice( tr ), field: choice( tr ) ? target( choice( tr ) ) : '', source: source( tr ) } ) );

		/* Who took a choice: another row of a field of one value, the main source's sku too (a list: another key of its source, when it takes one key only). */
		function taker( tr, value, all ) {
			const field = target( value );
			const mine = source( tr );

			return all.find( ( pick ) => {
				if ( pick.tr === tr || ! pick.value || pick.field !== field || ( 'stock' === field && stockKept( { tr: tr, field: field, source: mine }, all ) && stockKept( pick, all ) ) ) {
					return false;
				}

				// One key into one field once (a list too): never written twice.
				if ( pick.source === mine && pick.value === value && keyPath( pick.tr ) === keyPath( tr ) ) {
					return true;
				}

				return value.startsWith( 'keep:' ) || pick.value.startsWith( 'keep:' ) || ! ( pick.source === mine ? data.multi.includes( value ) : data.gather.includes( field ) );
			} );
		}

		/* The sentence for a field of one value chosen on two keys of a source or in more than one source, or ''. */
		function dupe( all ) {
			const by = {};
			const twice = all.find( ( pick ) => pick.value && all.some( ( other ) => other !== pick && other.source === pick.source && other.value === pick.value && ( ! data.multi.includes( pick.value ) || keyPath( other.tr ) === keyPath( pick.tr ) ) ) );

			if ( twice ) {
				const pair = all.filter( ( pick ) => pick.source === twice.source && pick.value === twice.value && ( ! data.multi.includes( pick.value ) || keyPath( pick.tr ) === keyPath( twice.tr ) ) );

				if ( keyPath( pair[ 0 ].tr ) === keyPath( pair[ 1 ].tr ) ) {
					return data.parts.again.replace( '%1$s', data.labels[ twice.field ] || twice.field ).replace( '%2$s', name( pair[ 0 ].tr ) );
				}

				return data.parts.twice.replace( '%1$s', data.labels[ twice.field ] || twice.field ).replace( '%2$s', name( pair[ 0 ].tr ) ).replace( '%3$s', name( pair[ 1 ].tr ) );
			}

			all.filter( ( pick ) => pick.value && 'sku' !== pick.field && ! data.gather.includes( pick.field ) && ! stockKept( pick, all ) ).forEach( ( pick ) => {
				( by[ pick.field ] = by[ pick.field ] || new Set() ).add( label( pick.source ) );
			} );

			const field = Object.keys( by ).find( ( f ) => by[ f ].size > 1 );

			return field ? data.parts.dupe.replace( '%1$s', data.labels[ field ] || field ).replace( '%2$s', [ ...by[ field ] ].join( ', ' ) ) : '';
		}

		/* Options other rows took are disabled, tagged "Zauzeto", with who took them in the tooltip. */
		function sync() {
			// An added row's key of pairs offers only what takes it whole (a table row's menu is drawn so).
			every().filter( ( tr ) => tr.hasAttribute( 'data-fieldmap-more' ) ).forEach( ( tr ) => {
				const select = tr.querySelector( 'select[data-fieldmap-as]' );

				if ( ! select ) {
					return;
				}

				select.querySelectorAll( 'optgroup' ).forEach( ( group ) => {
					[ ...group.children ].forEach( ( option ) => ( option.hidden = pairs( tr ) && ! data.pairs.includes( option.value ) ) );
					group.hidden = ! [ ...group.children ].some( ( option ) => ! option.hidden );
				} );

				if ( select.selectedOptions[ 0 ] && select.selectedOptions[ 0 ].hidden ) {
					select.value = '';
				}
			} );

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
			needs( all );
			filter();
		}

		/* Over the table: the required fields (one missing adds its row), how many are mapped; with none, the empty table says what to do. */
		/* One status over the table: ready, or the required fields still missing (each a button to its mapping), and how many keys are mapped. */
		function needs( all ) {
			const box = root.querySelector( '[data-fieldmap-needs]' );

			if ( ! box ) {
				return;
			}

			const filled = new Set( all.filter( ( pick ) => pick.value ).map( ( pick ) => pick.field ) );
			const missing = [ 'sku', ...data.required ].filter( ( field ) => ! filled.has( field ) );
			const keys = [ ...root.querySelectorAll( '[data-fieldmap-key]' ) ].filter( ( tr ) => listed( source( tr ) ) );
			const text = box.querySelector( '[data-fieldmap-status-text]' );

			box.classList.toggle( 'is-ready', ! missing.length );
			box.classList.toggle( 'is-missing', !! missing.length );
			box.querySelector( '[data-fieldmap-status-title]' ).textContent = missing.length ? data.texts.missing : data.texts.ready;
			box.querySelector( '[data-fieldmap-status-count]' ).textContent = data.texts.count.replace( '%1$s', keys.filter( ( tr ) => tr.querySelector( '[data-fieldmap-as]' ).value ).length ).replace( '%2$s', keys.length );
			text.replaceChildren( ...( missing.length ? [ data.texts.pick + ' ', ...missing.flatMap( ( field, i ) => {
				const item = cfg( 'button', { type: 'button', class: 'fieldmap__need', 'data-fieldmap-need': field }, data.labels[ field ] || field );

				item.setAttribute( 'aria-label', data.texts.add.replace( '%s', item.textContent ) );

				return i ? [ ', ', item ] : [ item ];
			} ) ] : [ data.texts.done ] ) );
		}

		/*
		 * Svi ključevi / Mapirani / Nemapirani, Svi izvori and the search (key, source, field) together:
		 * they only hide rows (every row is still read and sent); each filter counts what the source and
		 * the search leave. A row's rules follow it; nothing shown says why.
		 */
		function filter() {
			const search = root.querySelector( '[data-fieldmap-search]' );
			const term = search ? search.value.trim().toLowerCase() : '';
			const on = root.querySelector( '[data-fieldmap-filter][aria-pressed="true"]' );
			const mode = on ? on.dataset.fieldmapFilter : 'all';
			const from = root.querySelector( '[data-fieldmap-filter-source]' );
			const counts = { all: 0, mapped: 0, unmapped: 0 };
			let shown = 0;

			// Svi izvori offers the sources the table shows.
			if ( from ) {
				[ ...from.options ].forEach( ( option ) => ( option.hidden = !! option.value && ! listed( sectionOf( option.value ) ) ) );

				if ( from.selectedOptions[ 0 ] && from.selectedOptions[ 0 ].hidden ) {
					from.value = '';
				}

				repaint( from );
			}

			const only = from ? from.value : '';

			every().forEach( ( tr ) => {
				const as = tr.querySelector( '[data-fieldmap-as]' );
				const mapped = !! as.value;
				const text = [ name( tr ), label( source( tr ) ), as.selectedOptions[ 0 ] ? as.selectedOptions[ 0 ].textContent : '' ].join( ' ' ).toLowerCase();
				const kept = listed( source( tr ) ) && ( ! only || tr.dataset.fieldmapOf === only ) && ( ! term || text.includes( term ) );

				if ( kept ) {
					counts.all++;
					counts[ mapped ? 'mapped' : 'unmapped' ]++;
				}

				tr.hidden = ! kept || ( 'mapped' === mode && ! mapped ) || ( 'unmapped' === mode && mapped );
				shown += tr.hidden ? 0 : 1;
			} );

			root.querySelectorAll( '[data-fieldmap-filter]' ).forEach( ( button ) => {
				button.querySelector( '[data-fieldmap-filter-count]' ).textContent = counts[ button.dataset.fieldmapFilter ];
			} );

			const empty = root.querySelector( '[data-fieldmap-empty]' );

			if ( empty ) {
				empty.hidden = shown > 0;
				empty.querySelector( '[data-fieldmap-empty-text]' ).textContent = 'mapped' === mode && ! counts.mapped && ! term && ! only ? data.texts.none : data.texts.empty;
			}
		}

		/* A new row is shown whatever the filters said: they start again. */
		function unfilter() {
			const from = root.querySelector( '[data-fieldmap-filter-source]' );
			const search = root.querySelector( '[data-fieldmap-search]' );

			root.querySelectorAll( '[data-fieldmap-filter]' ).forEach( ( button ) => button.setAttribute( 'aria-pressed', 'all' === button.dataset.fieldmapFilter ? 'true' : 'false' ) );

			if ( from && from.value ) {
				from.value = '';
				repaint( from );
			}

			if ( search ) {
				search.value = '';
			}
		}

		/* A link or an identifier still to choose: Napredne postavke and that source open by themselves. */
		function open() {
			const advanced = root.querySelector( '[data-fieldmap-advanced]' );

			root.querySelectorAll( '[data-fieldmap-source]' ).forEach( ( section ) => {
				const joined = section.querySelector( '[data-fieldmap-join-select]' );
				const link = section.querySelector( '[data-link]' );
				const linked = link && link.cbcLink ? link.cbcLink() : null;

				if ( ( joined && ! joined.value ) || ( linked && linked.source && ! [].concat( linked.to ).length ) ) {
					section.open = true;
					advanced.open = true;
				}
			} );
		}

		/* The stock block of each source: shown with "Količina", the chosen key's values, the mode's lines. */
		function stock() {
			root.querySelectorAll( '[data-fieldmap-source]' ).forEach( ( section ) => {
				const box = own( section, '[data-fieldmap-stock]' );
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
				box.querySelector( '[data-fieldmap-stock-key]' ).textContent = name( tr );
				stats( box );
			} );
		}

		/*
		 * The source's statistics of the stock key by the mode and the rules on screen (options.stock,
		 * Stock::outcome() of the analysis): records, in stock, out of stock, and on backorder and
		 * unknown when there are any; a rule still without a status does not count yet. A later
		 * change wins over an answer still on its way. Without an analysis of the key: none.
		 */
		function stats( box ) {
			const panel = box.querySelector( '[data-fieldmap-stock-stats]' );
			const values = [ ...box.querySelectorAll( '[data-fieldmap-values]' ) ].some( ( v ) => ! v.hidden );
			const asked = ( box.cbcStats || 0 ) + 1;

			box.cbcStats = asked;

			if ( ! values || ! options || ! options.stock ) {
				panel.hidden = true;
				return;
			}

			const sent = stockRead( source( box ) );

			sent.rules = sent.rules.filter( ( rule ) => rule.status );
			window.clearTimeout( box.cbcStatsWait );
			box.cbcStatsWait = window.setTimeout( () => options.stock( box.dataset.fieldmapOf, box.dataset.fieldmapStockKey, JSON.stringify( sent ) )
				.then( ( result ) => {
					if ( box.cbcStats !== asked ) {
						return;
					}

					const note = panel.querySelector( '[data-fieldmap-stats-note]' );

					panel.querySelectorAll( '[data-fieldmap-stat]' ).forEach( ( stat ) => {
						const kind = stat.dataset.fieldmapStat;
						const count = Number( result[ kind ] || 0 );

						stat.hidden = ( 'onbackorder' === kind || 'unknown' === kind ) && ! count;
						stat.querySelector( 'strong' ).textContent = 'records' === kind || result.exact ? count.toLocaleString( document.documentElement.lang || undefined ) : '—';
					} );
					note.textContent = result.exact ? note.dataset.exact : note.dataset.inexact;
					panel.hidden = false;
				} )
				.catch( () => {
					if ( box.cbcStats === asked ) {
						panel.hidden = true;
					}
				} ), 250 );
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
			const box = own( section, '[data-fieldmap-stock]' );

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

			if ( ! box ) {
				return;
			}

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
				open();
				paint();
			} ).catch( () => {} );
		}

		/*
		 * A row at the end of the table: the source's template, cloned; in place of another row when its
		 * source changed (its choice kept when this source takes it), or with a field chosen (as).
		 */
		function add( section, instead, as ) {
			const template = own( section, '[data-fieldmap-more][data-fieldmap-template]' );
			const tr = template.cloneNode( true );
			const keep = instead ? choice( instead ) : as || '';

			tr.removeAttribute( 'data-fieldmap-template' );
			tr.hidden = false;
			tr.querySelectorAll( '[data-fieldmap-more-key], [data-fieldmap-more-source]' ).forEach( ( select ) => {
				select.disabled = false;
			} );

			if ( instead ) {
				if ( panelOf( instead ) ) {
					closePanel();
				}

				instead.replaceWith( tr );
			} else {
				template.before( tr );
			}

			if ( keep && tr.querySelector( '[data-fieldmap-as] option[value="' + keep + '"]' ) ) {
				tr.querySelector( '[data-fieldmap-as]' ).value = keep;
			}

			example( tr );
			enhance( tr );
			unfilter();
			sync();
			( tr.querySelector( '[data-cbc-select] .dropdown__trigger' ) || tr.querySelector( 'select' ) ).focus();

			return tr;
		}

		/* An added row's key changed: its example follows (the shown product's, when there is one). */
		function example( tr ) {
			const option = key( tr );
			const shown = examples && examples.pool.length ? record( source( tr ) ).values : undefined;

			cell( tr.querySelector( '[data-fieldmap-more-example]' ), undefined === shown ? option.dataset.fieldmapExample || '' : valueOf( shown, option.dataset.fieldmapPath, option.dataset.fieldmapUnit ), clashes( shown, option.dataset.fieldmapPath ) );
		}

		function load( html ) {
			closePanel();
			root.querySelector( '[data-fieldmap-body]' ).innerHTML = html;
			readExamples();
			sync();
			enhance( root );
			paint();
			open();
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

					const rules = rulesOf( tr );
					const row = Object.keys( rules ).length ? { as: as, rules: rules } : { as: as };

					// Every row of a field with processing sends it (none: {}), so one taken off is saved.
					if ( shaped( tr ).length ) {
						row.value = processing( tr );
					}

					// Every row of a field that takes values in its place sends them (none: [{ self }]), so a list taken off is saved.
					if ( chained( tr ) ) {
						row.chain = chainOf( tr ).length ? chainOf( tr ) : [ { self: true } ];
					}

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
				open();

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
			if ( event.target.matches( '[data-chain-source]' ) ) {
				chainKeys( event.target.closest( '[data-chain-item]' ) );
			}

			if ( event.target.matches( '[data-chain-key]' ) ) {
				event.target.removeAttribute( 'aria-invalid' );
			}

			// A menu of the processing (decimal separator, unit) says itself by change only.
			if ( editing && event.target.matches( '[data-value-box] select' ) ) {
				baseShown();
				valueShow();
				describe();
			}

			const as = event.target.closest( '[data-fieldmap-as]' );
			const moved = event.target.closest( '[data-fieldmap-more-key]' );
			const pick = event.target.closest( '[data-fieldmap-join-select]' );
			const mode = event.target.closest( '[data-fieldmap-stock-mode]' );
			const panel = event.target.closest( '[data-fieldmap-panel]' );
			const from = event.target.closest( '[data-fieldmap-more-source]' );

			if ( event.target.closest( '[data-fieldmap-filter-source]' ) ) {
				filter();
				return;
			}

			// A reference source's keys asked for in the table, or let go again: the counts and filters follow.
			if ( event.target.closest( '[data-fieldmap-reference-show]' ) ) {
				sync();
				return;
			}

			// Another source for an added row: that source's row in its place.
			if ( from ) {
				add( sectionOf( from.value ), from.closest( '[data-fieldmap-more]' ) );
				return;
			}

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

			// A rule changed: the statistics follow.
			if ( event.target.closest( '[data-fieldmap-rule]' ) || mode ) {
				stats( event.target.closest( '[data-fieldmap-stock]' ) );
			}

			if ( moved ) {
				example( moved.closest( '[data-fieldmap-more]' ) );
			}

			if ( as || moved ) {
				const section = source( event.target );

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

		// Escape closes the dialog as Odustani does ("cancel" does not bubble: caught on its way down).
		root.addEventListener( 'cancel', ( event ) => {
			if ( event.target.matches( '[data-fieldmap-dialog]' ) ) {
				event.preventDefault();
				dismiss();
			}
		}, true );

		root.addEventListener( 'click', ( event ) => {
			const plus = event.target.closest( '[data-fieldmap-more-add]' );
			const remove = event.target.closest( '[data-fieldmap-more-remove]' );
			const rule = event.target.closest( '[data-fieldmap-rule-add]' );
			const drop = event.target.closest( '[data-fieldmap-rule-remove]' );
			const gear = event.target.closest( '[data-fieldmap-gear]' );
			const more = event.target.closest( '[data-rules-add]' );
			const less = event.target.closest( '[data-rules-remove]' );
			const look = event.target.closest( '[data-rules-preview]' );
			const need = event.target.closest( '[data-fieldmap-need]' );
			const show = event.target.closest( '[data-fieldmap-filter]' );
			const pair = event.target.closest( '[data-value-pair-add]' );
			const unpair = event.target.closest( '[data-value-pair-remove]' );

			if ( pair ) {
				pairRow( [] ).querySelector( 'input' ).focus();
			}

			if ( event.target.closest( '[data-value-global-add]' ) ) {
				const row = globalRow( [] );

				enhance( row );
				row.querySelector( 'input' ).focus();
			}

			if ( event.target.closest( '[data-value-global-remove]' ) ) {
				event.target.closest( '[data-value-global]' ).remove();
				valueBox().querySelector( '[data-value-global-add]' ).focus();
				valueShow();
				describe();
			}

			if ( unpair ) {
				unpair.closest( '[data-value-pair]' ).remove();
				valueBox().querySelector( '[data-value-pair-add]' ).focus();
				valueShow();
				describe();
			}

			if ( show ) {
				root.querySelectorAll( '[data-fieldmap-filter]' ).forEach( ( button ) => button.setAttribute( 'aria-pressed', button === show ? 'true' : 'false' ) );
				filter();
			}

			// A required field not mapped yet: a row of the main source with that field, its key to choose.
			if ( need ) {
				add( root.querySelector( '[data-fieldmap-main]' ), null, Object.keys( data.choices ).find( ( c ) => data.choices[ c ] === need.dataset.fieldmapNeed ) );
			}

			if ( gear ) {
				openPanel( gear.closest( live ) );
			}

			const item = event.target.closest( '[data-chain-item]' );

			if ( event.target.closest( '[data-chain-add]' ) ) {
				const li = chainItem( { source: source( rowOf() ).dataset.fieldmapSource, path: '' }, rowOf() );

				chainBox().querySelector( '[data-chain-list]' ).append( li );
				( li.querySelector( '[data-cbc-select] .dropdown__trigger' ) || li.querySelector( 'select' ) ).focus();
				describe();
			}

			if ( item && event.target.closest( '[data-chain-up]' ) && item.previousElementSibling ) {
				item.after( item.previousElementSibling );
				event.target.closest( 'button' ).focus();
			}

			if ( item && event.target.closest( '[data-chain-down]' ) && item.nextElementSibling ) {
				item.before( item.nextElementSibling );
				event.target.closest( 'button' ).focus();
			}

			if ( item && event.target.closest( '[data-chain-remove]' ) ) {
				item.remove();
				chainBox().querySelector( '[data-chain-add]' ).focus();
				describe();
			}

			if ( item && event.target.closest( '[data-chain-gear]' ) ) {
				candidateOpen( item );
			}

			if ( event.target.closest( '[data-chain-preview]' ) ) {
				chainPreview( event.target.closest( '[data-chain-preview]' ) );
			}

			// The dialog: "Primijeni postavke" keeps its rules in the row; Odustani and the cross change nothing.
			if ( event.target.closest( '[data-fieldmap-dialog-apply]' ) ) {
				apply();
			}

			if ( event.target.closest( '[data-fieldmap-dialog-cancel]' ) ) {
				dismiss();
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
				stats( box );
			}

			// A new row of the main source (another source is chosen in the row).
			if ( plus ) {
				add( root.querySelector( '[data-fieldmap-main]' ) );
			}

			// An added row goes; the focus returns to the button.
			if ( remove ) {
				const row = remove.closest( '[data-fieldmap-more]' );

				if ( panelOf( row ) ) {
					closePanel();
				}

				row.remove();
				sync();
				root.querySelector( '[data-fieldmap-more-add]' ).focus();
			}
		} );

		root.addEventListener( 'input', ( event ) => {
			if ( event.target.closest( '[data-fieldmap-search]' ) ) {
				filter();
			}

			if ( editing && event.target.closest( '[data-value-box]' ) ) {
				event.target.removeAttribute( 'aria-invalid' );
				valueShow();
				describe();
			}

			if ( event.target.closest( '[data-fieldmap-rule-value]' ) ) {
				stats( event.target.closest( '[data-fieldmap-stock]' ) );
			}
		} );

		readExamples();
		sync();
		enhance( root );
		paint();
		open();

		return { load: load, read: read };
	};
} )();

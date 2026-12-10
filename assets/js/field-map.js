/**
 * Field mapping (templates/partials/field-map.php) for the wizard's step 3 and the supplier page's
 * tab Mapiranje. The tables come from the server (partials/field-map-sources.php): per source one
 * row per feed key with "Uvozi kao". Within a source a choice goes to one key only (besides the
 * lists: Galerija, Oznake, Svojstvo), so it is disabled in the other rows, as is a choice whose
 * field may not go with one taken (data.clash: the first photos and the new ones); a saved clash
 * shows its warning (data-fieldmap-clash) until it is resolved, and read() names it. The settings a choice
 * needs wait in the next row (data-fieldmap-extra; data-fieldmap-setting: the choices a setting is
 * for; data-fieldmap-if="vat": only with VAT included), opened by the gear beside the select, shown
 * only when the choice has settings and marked (is-active) when one differs from its default
 * (data-fieldmap-default, else empty). Closing keeps them: the choice's settings are sent opened or
 * not (data-fieldmap-opt). A rule that cannot be read (a line without "=", a rate that is no number
 * and no key) opens its row and is named before anything is sent. Every select is the plugin's
 * dropdown (cbcAdmin.select).
 * Another source than the main one is joined by a key: shown, changeable, or asked for; a new sku
 * in the main source looks for the joins again (options.join). An emptied key of a saved mapping
 * shows that products keep their old value.
 *
 *     const map = window.cbcFieldMap( root, { join: ( key ) => post( 'cbc_wizard_join', … ) } );
 *     map.load( html ); // the tables from cbc_wizard_poll
 *     map.read();       // { id: { keys: { index: { key, as, …settings } }, vat, join } }; throws one sentence of what is missing
 *
 * Vanilla JS.
 */
( function () {
	'use strict';

	window.cbcFieldMap = function ( root, options ) {
		const data = JSON.parse( root.querySelector( '[data-fieldmap-data]' ).textContent );
		const target = ( choice ) => ( choice.startsWith( 'keep:' ) ? choice.slice( 5 ) : data.choices[ choice ] );
		const rows = ( section ) => [ ...section.querySelectorAll( '[data-fieldmap-key]' ) ];
		const choice = ( tr ) => tr.querySelector( '[data-fieldmap-as]' ).value;
		// Two fields that may not be mapped together (the first photos and the new ones).
		const clash = ( a, b ) => ( data.clash[ a ] || [] ).includes( b );
		const clashes = ( targets ) => targets.flatMap( ( a ) => targets.filter( ( b ) => clash( a, b ) ).map( ( b ) => [ a, b ] ) )[ 0 ];
		const extra = ( tr ) => tr.nextElementSibling;
		const gear = ( tr ) => tr.querySelector( '[data-fieldmap-gear]' );
		const shown = ( tr ) => [ ...extra( tr ).querySelectorAll( '[data-fieldmap-setting]' ) ].filter( ( setting ) => ! setting.hidden );
		const enhance = ( box ) => window.cbcAdmin && window.cbcAdmin.select && box.querySelectorAll( 'select' ).forEach( window.cbcAdmin.select );

		/* The settings row of a key opened or closed; closing changes no value. */
		function open( tr, on ) {
			extra( tr ).hidden = ! on;
			gear( tr ).setAttribute( 'aria-expanded', on ? 'true' : 'false' );
			gear( tr ).classList.toggle( 'is-open', on );
		}

		/* Options other rows took are disabled; each row shows the settings of its choice. */
		function sync( section ) {
			const all = rows( section );

			all.forEach( ( tr ) => {
				const mine = choice( tr );
				const others = all.filter( ( other ) => other !== tr ).map( choice ).filter( Boolean );
				const dropped = tr.querySelector( '[data-fieldmap-dropped]' );

				tr.querySelectorAll( '[data-fieldmap-as] option' ).forEach( ( option ) => {
					const value = option.value;
					const taken = value.startsWith( 'keep:' )
						? others.some( ( other ) => target( other ) === target( value ) )
						: others.includes( 'keep:' + target( value ) ) || ( ! data.multi.includes( value ) && others.includes( value ) );
					const excluded = others.some( ( other ) => clash( target( value ), target( other ) ) );

					option.disabled = '' !== value && ( taken || excluded ) && value !== mine;
				} );

				extra( tr ).querySelectorAll( '[data-fieldmap-setting]' ).forEach( ( setting ) => {
					const kind = setting.dataset.fieldmapSetting;
					const vat = extra( tr ).querySelector( '[data-fieldmap-opt="vat"]' );

					setting.hidden = ! ( 'msrp' === kind ? 'msrp' === target( mine || 'x' ) : kind.split( ' ' ).includes( mine ) ) || ( setting.hasAttribute( 'data-fieldmap-if' ) && '1' !== vat.value );
				} );

				// The gear only for a choice with settings; marked when one is set (a saved rule is one).
				const settings = shown( tr );
				const set = settings.some( ( setting ) => 'P' === setting.tagName || [ ...setting.querySelectorAll( 'input, select, textarea' ) ].some( ( input ) => input.value.trim() !== ( input.dataset.fieldmapDefault || '' ) ) );

				gear( tr ).hidden = ! settings.length;
				gear( tr ).classList.toggle( 'is-active', set );

				if ( ! settings.length ) {
					open( tr, false );
				}

				if ( dropped ) {
					dropped.hidden = '' !== mine;
				}
			} );

			// A saved clash says so until one of the two is let go.
			const warn = section.querySelector( '[data-fieldmap-clash]' );

			if ( warn ) {
				warn.hidden = ! clashes( all.map( choice ).filter( Boolean ).map( target ) );
			}
		}

		/* A join key: shown with "Promijeni", or the question when there is none. */
		function join( section, key ) {
			const box = section.querySelector( '[data-fieldmap-join]' );
			const select = box.querySelector( '[data-fieldmap-join-select]' );
			const found = null !== key && undefined !== key && select.querySelector( 'option[value="' + key + '"]' );

			select.value = found ? String( key ) : '';
			select.dispatchEvent( new Event( 'cbc-paint' ) );
			box.querySelector( '[data-fieldmap-join-name]' ).textContent = found ? found.textContent : '';
			box.querySelector( '[data-fieldmap-joined]' ).hidden = ! found;
			box.querySelector( '[data-fieldmap-join-ask]' ).hidden = !! found;
			box.querySelector( '[data-fieldmap-join-pick]' ).hidden = !! found;
		}

		/* The main source's sku changed: every other source looks for its join key again. */
		function rejoin( main ) {
			const sku = rows( main ).find( ( tr ) => 'sku' === choice( tr ) );

			if ( ! sku || ! options || ! options.join ) {
				return;
			}

			options.join( Number( sku.dataset.fieldmapKey ) ).then( ( result ) => {
				Object.keys( result.joins || {} ).forEach( ( id ) => {
					const section = root.querySelector( '[data-fieldmap-source="' + id + '"]' );
					const check = ( result.checks || {} )[ id ];

					if ( section ) {
						join( section, result.joins[ id ] );

						// Why the key is asked for: the samples share too few values, or none.
						if ( check && 'ok' !== check.status ) {
							section.querySelector( '[data-fieldmap-join-note]' ).textContent = check.note;
						}
					}
				} );
			} ).catch( () => {} );
		}

		function load( html ) {
			root.querySelectorAll( '[data-fieldmap-source]' ).forEach( ( section ) => section.remove() );
			root.insertAdjacentHTML( 'beforeend', html );
			root.querySelectorAll( '[data-fieldmap-source]' ).forEach( sync );
			enhance( root );
		}

		/* A rule the server could not read: its row opens and the field is named. */
		function check( tr, input ) {
			const value = input.value.trim();
			const name = input.dataset.fieldmapOpt;
			const keys = [ ...tr.closest( '[data-fieldmap-source]' ).querySelectorAll( '[data-fieldmap-key]' ) ].map( ( row ) => row.dataset.fieldmapPath );
			let wrong = '';

			if ( 'map' === name || 'levels' === name ) {
				wrong = value.split( /\r?\n/ ).find( ( line ) => {
					const parts = line.split( '=' );

					return '' !== line.trim() && ( parts.length < 2 || '' === parts[ 0 ].trim() || ( 'levels' === name && ! /^\d*$/.test( parts.slice( 1 ).join( '=' ).trim() ) ) );
				} );
				wrong = wrong ? data.parts.rule.replace( '%s', wrong ) : '';
			} else if ( 'rate' === name && '' !== value && ! ( /^\d+([.,]\d+)?$/.test( value ) || keys.includes( value ) ) ) {
				wrong = data.parts.rate;
			}

			input.setAttribute( 'aria-invalid', wrong ? 'true' : 'false' );

			if ( wrong ) {
				open( tr, true );
				input.focus();
				throw new Error( wrong );
			}
		}

		function read() {
			const out = {};
			const filled = new Set();
			const missing = [];

			root.querySelectorAll( '[data-fieldmap-source]' ).forEach( ( section ) => {
				const id = section.dataset.fieldmapSource;
				const keys = {};
				const joined = section.querySelector( '[data-fieldmap-join-select]' );
				let vat = 1;

				rows( section ).forEach( ( tr ) => {
					const as = choice( tr );

					if ( ! as ) {
						return;
					}

					keys[ tr.dataset.fieldmapKey ] = { key: tr.dataset.fieldmapPath, as: as };

					// The settings of the choice, opened or not, each by its name (Field_Map::OPTS).
					extra( tr ).querySelectorAll( '[data-fieldmap-opt]' ).forEach( ( input ) => {
						if ( ! input.closest( '[data-fieldmap-setting][hidden]' ) ) {
							check( tr, input );
							keys[ tr.dataset.fieldmapKey ][ input.dataset.fieldmapOpt ] = input.value;
						}
					} );
					filled.add( target( as ) );

					if ( 'msrp' === target( as ) ) {
						vat = '1' === extra( tr ).querySelector( '[data-fieldmap-vat]' ).value ? 1 : 0;
					}
				} );

				out[ id ] = { keys: keys, vat: vat, join: joined ? joined.value : '' };

				if ( section.hasAttribute( 'data-fieldmap-main' ) && ! filled.has( 'sku' ) ) {
					missing.unshift( 'sku' );
				}

				if ( joined && ! joined.value ) {
					missing.push( 'join:' + id );
				}
			} );

			const absent = data.required.filter( ( key ) => ! filled.has( key ) );
			const pair = clashes( [ ...filled ] );

			missing.splice( 'sku' === missing[ 0 ] ? 1 : 0, 0, ...absent );

			if ( ! root.querySelector( '[data-fieldmap-source]' ) || missing.length ) {
				const names = missing.map( ( m ) => ( m.startsWith( 'join:' ) ? data.parts.join.replace( '%s', m.slice( 5 ) ) : data.parts[ m ] ) );

				throw new Error( data.parts.sentence.replace( '%s', names.join( ', ' ) ) );
			}

			if ( pair ) {
				throw new Error( data.parts.clash.replace( '%1$s', data.labels[ pair[ 0 ] ] ).replace( '%2$s', data.labels[ pair[ 1 ] ] ) );
			}

			return out;
		}

		root.addEventListener( 'change', ( event ) => {
			const as = event.target.closest( '[data-fieldmap-as]' );
			const pick = event.target.closest( '[data-fieldmap-join-select]' );

			if ( as || event.target.matches( '[data-fieldmap-opt], [data-fieldmap-vat]' ) ) {
				const section = event.target.closest( '[data-fieldmap-source]' );

				sync( section );

				if ( as && section.hasAttribute( 'data-fieldmap-main' ) && 'sku' === as.value ) {
					rejoin( section );
				}
			}

			if ( pick ) {
				join( pick.closest( '[data-fieldmap-source]' ), pick.value || null );
			}
		} );

		root.addEventListener( 'click', ( event ) => {
			const change = event.target.closest( '[data-fieldmap-join-change]' );
			const toggle = event.target.closest( '[data-fieldmap-gear]' );

			if ( toggle ) {
				const tr = toggle.closest( '[data-fieldmap-key]' );

				open( tr, extra( tr ).hidden );
			}

			if ( change ) {
				change.closest( '[data-fieldmap-join]' ).querySelector( '[data-fieldmap-join-pick]' ).hidden = false;
			}
		} );

		root.addEventListener( 'input', ( event ) => {
			const search = event.target.closest( '[data-fieldmap-search]' );

			const rule = event.target.closest( '[data-fieldmap-opt]' );

			// The search hides keys; an opened settings row goes with its key (CSS) and comes back as it was.
			if ( search ) {
				const term = search.value.trim().toLowerCase();

				rows( search.closest( '[data-fieldmap-source]' ) ).forEach( ( tr ) => {
					tr.hidden = !! term && ! ( tr.cells[ 0 ].textContent + ' ' + tr.cells[ 1 ].textContent ).toLowerCase().includes( term );
				} );
			}

			// A set or cleared rule marks the gear at once; a corrected one is no longer wrong.
			if ( rule ) {
				rule.removeAttribute( 'aria-invalid' );
				sync( rule.closest( '[data-fieldmap-source]' ) );
			}
		} );

		root.querySelectorAll( '[data-fieldmap-source]' ).forEach( sync );
		enhance( root );

		return { load: load, read: read };
	};
} )();

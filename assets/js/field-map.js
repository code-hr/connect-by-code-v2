/**
 * Field mapping (templates/partials/field-map.php) for the wizard's step 3 and the supplier page's
 * tab Mapiranje. The tables come from the server (partials/field-map-sources.php): per source one
 * row per feed key with "Uvozi kao". Within a source a choice goes to one key only (besides Slika
 * and Svojstvo), so it is disabled in the other rows; a choice shows the settings it needs under it
 * (data-fieldmap-setting: the choices it is for; data-fieldmap-if="vat": only with VAT included)
 * and sends the shown ones (data-fieldmap-opt).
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

					option.disabled = '' !== value && taken && value !== mine;
				} );

				tr.querySelectorAll( '[data-fieldmap-setting]' ).forEach( ( setting ) => {
					const kind = setting.dataset.fieldmapSetting;
					const vat = tr.querySelector( '[data-fieldmap-opt="vat"]' );

					setting.hidden = ! ( 'msrp' === kind ? 'msrp' === target( mine || 'x' ) : kind.split( ' ' ).includes( mine ) ) || ( setting.hasAttribute( 'data-fieldmap-if' ) && '1' !== vat.value );
				} );

				if ( dropped ) {
					dropped.hidden = '' !== mine;
				}
			} );
		}

		/* A join key: shown with "Promijeni", or the question when there is none. */
		function join( section, key ) {
			const box = section.querySelector( '[data-fieldmap-join]' );
			const select = box.querySelector( '[data-fieldmap-join-select]' );
			const found = null !== key && undefined !== key && select.querySelector( 'option[value="' + key + '"]' );

			select.value = found ? String( key ) : '';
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

					// The settings shown with the choice, each by its name (Field_Map::OPTS).
					tr.querySelectorAll( '[data-fieldmap-opt]' ).forEach( ( input ) => {
						if ( ! input.closest( '[data-fieldmap-setting][hidden]' ) ) {
							keys[ tr.dataset.fieldmapKey ][ input.dataset.fieldmapOpt ] = input.value;
						}
					} );
					filled.add( target( as ) );

					if ( 'msrp' === target( as ) ) {
						vat = '1' === tr.querySelector( '[data-fieldmap-vat]' ).value ? 1 : 0;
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

			missing.splice( 'sku' === missing[ 0 ] ? 1 : 0, 0, ...absent );

			if ( ! root.querySelector( '[data-fieldmap-source]' ) || missing.length ) {
				const names = missing.map( ( m ) => ( m.startsWith( 'join:' ) ? data.parts.join.replace( '%s', m.slice( 5 ) ) : data.parts[ m ] ) );

				throw new Error( data.parts.sentence.replace( '%s', names.join( ', ' ) ) );
			}

			return out;
		}

		root.addEventListener( 'change', ( event ) => {
			const as = event.target.closest( '[data-fieldmap-as]' );
			const pick = event.target.closest( '[data-fieldmap-join-select]' );

			if ( as || event.target.matches( '[data-fieldmap-opt="vat"]' ) ) {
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

			if ( change ) {
				change.closest( '[data-fieldmap-join]' ).querySelector( '[data-fieldmap-join-pick]' ).hidden = false;
			}
		} );

		root.addEventListener( 'input', ( event ) => {
			const search = event.target.closest( '[data-fieldmap-search]' );

			if ( search ) {
				const term = search.value.trim().toLowerCase();

				rows( search.closest( '[data-fieldmap-source]' ) ).forEach( ( tr ) => {
					tr.hidden = !! term && ! ( tr.cells[ 0 ].textContent + ' ' + tr.cells[ 1 ].textContent ).toLowerCase().includes( term );
				} );
			}
		} );

		root.querySelectorAll( '[data-fieldmap-source]' ).forEach( sync );

		return { load: load, read: read };
	};
} )();

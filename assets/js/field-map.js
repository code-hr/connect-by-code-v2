/**
 * Field mapping (templates/partials/field-map.php) for the wizard's step 3. The tables come from the
 * server (partials/field-map-sources.php); this reads them and keeps them in step: the examples
 * and the conversion follow the chosen feed field, "Dodaj polje" adds a field for category levels
 * and images, the template's own spec ("Prema predlošku") takes no extra fields, and a feed field
 * from "Polja u feedu koja se ne koriste" goes into the row picked for it.
 *
 *     const map = window.cbcFieldMap( root );
 *     map.load( html );  // the tables from cbc_wizard_poll
 *     map.read();        // { id: { fields: { target: { keep | paths, split, stock } }, vat } }; throws without the required fields
 *
 * Vanilla JS.
 */
( function () {
	'use strict';

	window.cbcFieldMap = function ( root ) {
		const data = JSON.parse( root.querySelector( '[data-fieldmap-data]' ).textContent );

		const picks = ( tr ) => [ ...tr.querySelectorAll( '[data-fieldmap-pick]' ) ];

		/* A row after a change: its examples, its conversion (only with a field) and the unused fields. */
		function sync( tr ) {
			const option = picks( tr )[ 0 ].selectedOptions[ 0 ];
			const convert = tr.querySelector( '[data-fieldmap-convert]' );

			tr.querySelector( '[data-fieldmap-examples]' ).textContent = ( option && option.dataset.examples ) || '—';

			if ( convert ) {
				convert.hidden = ! picks( tr ).some( ( select ) => select.value );
			}

			unused( tr.closest( '[data-fieldmap-source]' ) );
		}

		function unused( section ) {
			const used = new Set();
			let count = 0;

			section.querySelectorAll( '[data-fieldmap-target]' ).forEach( ( tr ) => {
				const values = picks( tr ).map( ( select ) => select.value );

				( 'keep' === values[ 0 ] ? tr.dataset.fieldmapUses.split( ',' ) : values ).forEach( ( value ) => used.add( value ) );
			} );

			section.querySelectorAll( '[data-fieldmap-field]' ).forEach( ( li ) => {
				li.hidden = used.has( li.dataset.fieldmapField );
				count += li.hidden ? 0 : 1;
			} );

			const out = section.querySelector( '[data-fieldmap-unused-count]' );

			if ( out ) {
				out.textContent = count;
			}
		}

		/* One more field for a list row (category levels, images), without the template's own spec. */
		function add( tr, value ) {
			const first = picks( tr )[ 0 ];
			const pick = first.cloneNode( true );
			const keep = pick.querySelector( 'option[value="keep"]' );

			if ( keep ) {
				keep.remove();
			}

			if ( 'keep' === first.value ) {
				first.value = '';
			}

			pick.value = value;
			tr.querySelector( '[data-fieldmap-add]' ).before( pick );
			sync( tr );
		}

		function load( html ) {
			root.querySelectorAll( '[data-fieldmap-source]' ).forEach( ( section ) => section.remove() );
			root.insertAdjacentHTML( 'beforeend', html );
		}

		function read() {
			const out = {};
			const all = new Set();
			let sku = true;

			root.querySelectorAll( '[data-fieldmap-source]' ).forEach( ( section ) => {
				const fields = {};
				const vat = section.querySelector( '[data-fieldmap-vat]' );

				section.querySelectorAll( '[data-fieldmap-target]' ).forEach( ( tr ) => {
					const picks = [ ...tr.querySelectorAll( '[data-fieldmap-pick]' ) ].map( ( select ) => select.value ).filter( Boolean );
					const split = tr.querySelector( '[data-fieldmap-split]' );
					const stock = tr.querySelector( '[data-fieldmap-stock]' );

					if ( ! picks.length ) {
						return;
					}

					fields[ tr.dataset.fieldmapTarget ] = Object.assign(
						'keep' === picks[ 0 ] ? { keep: 1 } : { paths: picks.filter( ( value ) => 'keep' !== value ).map( Number ) },
						split ? { split: split.value } : {},
						stock ? { stock: stock.value } : {}
					);
					all.add( tr.dataset.fieldmapTarget );
				} );

				sku = sku && !! fields.sku;
				out[ section.dataset.fieldmapSource ] = { fields: fields, vat: vat && '1' === vat.value ? 1 : 0 };
			} );

			if ( ! root.querySelector( '[data-fieldmap-source]' ) || ! sku || data.required.some( ( key ) => ! all.has( key ) ) || ! ( all.has( 'stock' ) || all.has( 'in_stock' ) ) ) {
				throw new Error( data.error );
			}

			return out;
		}

		root.addEventListener( 'change', ( event ) => {
			const select = event.target.closest( '[data-fieldmap-pick]' );
			const use = event.target.closest( '[data-fieldmap-use]' );

			if ( select ) {
				const tr = select.closest( '[data-fieldmap-target]' );

				if ( 'keep' === select.value ) {
					picks( tr ).slice( 1 ).forEach( ( extra ) => extra.remove() );
				}

				sync( tr );
			}

			if ( use && use.value ) {
				const tr = use.closest( '[data-fieldmap-source]' ).querySelector( '[data-fieldmap-target="' + use.value + '"]' );
				const first = picks( tr )[ 0 ];
				const field = use.closest( '[data-fieldmap-field]' ).dataset.fieldmapField;
				const more = tr.closest( 'details' );

				use.value = '';

				if ( more ) {
					more.open = true;
				}

				if ( tr.querySelector( '[data-fieldmap-add]' ) && first.value && 'keep' !== first.value ) {
					return add( tr, field );
				}

				picks( tr ).slice( 1 ).forEach( ( extra ) => extra.remove() );
				first.value = field;
				sync( tr );
			}
		} );

		root.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( '[data-fieldmap-add]' );

			if ( button ) {
				add( button.closest( '[data-fieldmap-target]' ), '' );
			}
		} );

		return { load: load, read: read };
	};
} )();

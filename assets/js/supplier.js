/**
 * Dobavljač. Povezivanje: the units'
 * dialogs (their access data, an optional group's toggle); the sources (sources.js). Mapiranje: the
 * field mapping (field-map.js) on a sample that "Osvježi uzorak" fetches with the wizard's probe
 * (cbc_supplier_sample, then cbc_wizard_poll); a new main sku looks for the joins in that sample
 * (cbc_wizard_join); the form sends the mapping as JSON. Marže po brendu: the brands' tree (category-tree.js), every row's margin as JSON. Kategorije i marže: the category tree (category-tree.js), sent
 * as two JSON fields: every row's shop category and margin, and the unticked categories. Postavke:
 * the custom product rules open only when chosen. Vanilla JS.
 */
( function () {
	'use strict';

	// Povezivanje: a template's "Dodaj izvor" is under Napredne postavke: a source's "Uredi" opens them for its form.
	document.addEventListener( 'click', ( event ) => {
		const section = event.target.closest( '[data-source-edit]' ) && document.querySelector( '[data-sources]' );

		if ( section && section.closest( 'details' ) ) {
			section.closest( 'details' ).open = true;
		}
	} );

	// Povezivanje: "Uredi" of a unit opens its dialog; Odustani or the cross closes it as it was (the
	// form reset); a source's "Uredi" in it closes it for the source form under it (sources.js).
	document.addEventListener( 'click', ( event ) => {
		const open = event.target.closest( '[data-unit-open]' );
		const dialog = open ? document.querySelector( '[data-unit="' + open.dataset.unitOpen + '"]' ) : event.target.closest( 'dialog[data-unit]' );

		if ( ! dialog ) {
			return;
		}

		if ( open ) {
			if ( dialog.showModal ) {
				dialog.showModal();
			} else {
				dialog.setAttribute( 'open', '' );
			}
		} else if ( event.target.closest( '[data-unit-close], [data-source-edit]' ) ) {
			if ( event.target.closest( '[data-unit-close]' ) ) {
				const form = dialog.querySelector( 'form' );

				form.reset();
				form.querySelectorAll( '[data-unit-toggle]' ).forEach( toggle );
				form.querySelectorAll( '[aria-invalid="true"]' ).forEach( ( field ) => field.removeAttribute( 'aria-invalid' ) );
				dialog.querySelector( '[data-cbc-save-error]' ).hidden = true;
			}

			if ( dialog.close ) {
				dialog.close();
			} else {
				dialog.removeAttribute( 'open' );
			}
		}
	} );

	// An optional group's toggle: its fields are shown (and sent) only while it is on.
	function toggle( input ) {
		const fields = input.form.querySelector( '[data-unit-fields]' );

		if ( fields ) {
			fields.hidden = ! input.checked;
			fields.disabled = ! input.checked;
		}
	}

	document.addEventListener( 'change', ( event ) => {
		if ( event.target.matches( '[data-unit-toggle]' ) ) {
			toggle( event.target );
		}
	} );

	// Postavke: the product rules' own fields are open (and sent) only with the custom rules.
	document.addEventListener( 'change', ( event ) => {
		const radio = event.target.closest( '[data-supplier-rules]' );
		const fields = radio && radio.form.querySelector( '[data-supplier-rules-fields]' );

		if ( fields ) {
			fields.hidden = 'custom' !== radio.value;
			fields.disabled = fields.hidden;
		}
	} );

	// Povezivanje: sources tested in the sample and saved one by one (sources.js).
	const sources = document.querySelector( '[data-sources]' );

	if ( sources ) {
		window.cbcSources( sources, {} );
	}

	const mapping = document.querySelector( '[data-supplier-mapping]' );

	if ( mapping ) {
		const post = window.cbcAdmin.post;
		let token = mapping.dataset.token;
		const map = window.cbcFieldMap( mapping.querySelector( '[data-fieldmap]' ), { join: ( key, links ) => window.cbcAdmin.settled( 'cbc_wizard_join', { token: token, key: key, links: JSON.stringify( links || {} ) } ), preview: ( id, link ) => window.cbcAdmin.post( 'cbc_wizard_link', { token: token, id: id, link: link } ), rules: ( id, target, key, rules ) => window.cbcAdmin.post( 'cbc_wizard_rules', { token: token, id: id, target: target, key: key, rules: rules } ), value: ( id, target, key, value ) => window.cbcAdmin.post( 'cbc_wizard_value', { token: token, id: id, target: target, key: key, value: value } ), chain: ( id, target, chain ) => window.cbcAdmin.post( 'cbc_wizard_chain', { token: token, id: id, target: target, chain: chain } ), stock: ( id, key, stock ) => window.cbcAdmin.post( 'cbc_wizard_stock', { token: token, id: id, key: key, stock: stock } ) } );
		const text = JSON.parse( mapping.querySelector( '[data-supplier-mapping-text]' ).textContent );
		const box = mapping.querySelector( '[data-supplier-sample-box]' );
		const title = box.querySelector( '[data-supplier-sample-title]' );
		const status = box.querySelector( '[data-supplier-sample-status]' );
		const refresh = box.querySelector( '[data-supplier-sample]' );
		const card = mapping.querySelector( '[data-cbc-connecting]' );
		const sample = mapping.querySelector( '[data-supplier-mapping-sample]' );
		const alert = mapping.querySelector( '[data-supplier-mapping-error]' );
		// The last valid sample: the mapping goes on with it when a new one fails (the server kept it too).
		let good = sample.value;
		let fresh = false;

		const error = ( message ) => {
			alert.querySelector( 'p' ).textContent = message || '';
			alert.hidden = ! message;
		};

		// The compact line (done, failed: a warning, none), or the shared connecting progress while the probe runs.
		const show = ( state, head, meta ) => {
			card.hidden = true;
			delete card.dataset.cbcConnectingPass;
			box.hidden = false;
			box.className = 'supplier__sample is-' + state;
			title.textContent = head;
			status.textContent = meta;
			refresh.disabled = false;
		};
		const busy = ( progress ) => {
			box.hidden = true;
			card.hidden = false;
			refresh.disabled = true;
			window.cbcAdmin.connecting( card, progress );
		};
		const failed = ( message ) => {
			token = good;
			show( 'warn', text.failed, [ message, good ? text.kept : text.none ].filter( Boolean ).join( ' ' ) );
		};

		// The sample's probe runs in Action Scheduler: follow it until it is done or failed.
		const poll = () => post( 'cbc_wizard_poll', { token: token } )
			.then( ( data ) => {
				if ( 'queued' === data.status || 'running' === data.status ) {
					busy( data.progress || { busy: true, phase: text.start } );

					return window.setTimeout( poll, 1500 );
				}

				if ( 'failed' === data.status ) {
					return failed( data.message );
				}

				map.load( data.map );
				sample.value = token;
				good = token;

				// Followed to the end here (refreshed, or still on its way when the page opened): the success line.
				if ( fresh || box.hidden ) {
					show( 'done', text.fresh, text.now );
				}
			} )
			.catch( ( e ) => failed( e.message ) );

		refresh.addEventListener( 'click', () => {
			if ( refresh.disabled ) {
				return;
			}

			error( '' );
			fresh = true;
			busy( { busy: true, phase: text.start } );
			post( 'cbc_supplier_sample', { supplier: mapping.dataset.supplier } )
				.then( ( data ) => {
					token = data.token;
					poll();
				} )
				.catch( ( e ) => failed( e.message ) );
		} );

		mapping.addEventListener( 'submit', ( event ) => {
			if ( event.submitter && 'reset' === event.submitter.name ) {
				return;
			}

			try {
				mapping.querySelector( '[data-supplier-mapping-json]' ).value = JSON.stringify( map.read() );
			} catch ( e ) {
				event.preventDefault();
				error( e.message );
			}
		} );

		// A sample from before (or still on its way) is shown again.
		if ( token ) {
			poll();
		}
	}

	// Marže po brendu: the brands' tree (category-tree.js), every row's margin as JSON.
	const brands = document.querySelector( '[data-supplier-brands]' );

	if ( brands ) {
		const fallback = brands.querySelector( '[data-supplier-default]' ).value;
		const brandTree = window.cbcCategoryTree( brands.querySelector( '[data-cattree]' ), { margin: () => fallback, unmapped: () => '' } );

		brandTree.load( JSON.parse( brands.querySelector( '[data-cattree-data]' ).textContent ).nodes || [] );
		brands.addEventListener( 'submit', () => {
			brands.querySelector( '[data-supplier-json]' ).value = JSON.stringify( brandTree.read().categories.map( ( row ) => ( { key: row.key, margin: row.margin } ) ) );
		} );
	}

	// "Postavke kategorija" (category-settings.js): previewed from the sample (when it is done), saved by itself; the page then shows the categories processed again.
	const catset = document.querySelector( '[data-supplier-catset]' );
	let catTree = null;

	if ( catset && catset.querySelector( '[data-catset]' ) ) {
		const token = catset.dataset.token;
		const settings = window.cbcCategorySettings( catset.querySelector( '[data-catset]' ), {
			chosen: () => {
				const read = catTree ? catTree.read() : { categories: [], excluded: [] };

				return read.categories.filter( ( cat ) => cat.term || '' !== cat.margin ).map( ( cat ) => cat.key ).concat( read.excluded );
			},
			preview: ( chosen ) => window.cbcAdmin.settled( 'cbc_wizard_categories', { token: token, categories: JSON.stringify( chosen ) } ),
			apply: ( chosen ) => window.cbcAdmin.post( 'cbc_supplier_categories', { supplier: catset.dataset.supplier, categories: JSON.stringify( chosen ) } ).then( ( result ) => result.redirect && window.location.assign( result.redirect ) ),
			linkPreview: token ? ( id, link ) => window.cbcAdmin.post( 'cbc_wizard_link', { token: token, id: id, link: link } ) : null,
		} );

		document.addEventListener( 'click', ( event ) => event.target.closest( '[data-catset-open]' ) && settings.open() );
	}

	const form = document.querySelector( '[data-supplier-categories]' );
	const root = form && form.querySelector( '[data-cattree]' );

	if ( ! root ) {
		return;
	}

	const margin = form.querySelector( '[data-supplier-default]' );
	const unmapped = form.querySelector( '[name="unmapped"]' );
	const tree = window.cbcCategoryTree( root, {
		margin: () => margin.value.trim() || margin.placeholder,
		unmapped: () => unmapped.value,
	} );

	tree.load( JSON.parse( root.querySelector( '[data-cattree-data]' ).textContent ).nodes || [] );
	catTree = tree;
	margin.addEventListener( 'input', tree.refresh );
	unmapped.addEventListener( 'change', tree.refresh );
	form.addEventListener( 'submit', () => {
		const read = tree.read();
		const excluded = form.querySelector( '[data-supplier-excluded]' );

		form.querySelector( '[data-supplier-json]' ).value = JSON.stringify( read.categories );
		excluded.value = JSON.stringify( read.excluded );
		excluded.disabled = false;
	} );
} )();

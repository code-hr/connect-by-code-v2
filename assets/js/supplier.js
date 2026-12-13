/**
 * Dobavljač. Povezivanje: the eye button shows what was typed into a secret field; the sources
 * (sources.js). Mapiranje: the
 * field mapping (field-map.js) on a sample that "Osvježi uzorak" fetches with the wizard's probe
 * (cbc_supplier_sample, then cbc_wizard_poll); a new main sku looks for the joins in that sample
 * (cbc_wizard_join); the form sends the mapping as JSON. Marže po brendu: the brands' tree (category-tree.js), every row's margin as JSON. Kategorije i marže: the category tree (category-tree.js), sent
 * as two JSON fields: every row's shop category and margin, and the unticked categories. Postavke:
 * the custom product rules open only when chosen. Vanilla JS.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '[data-supplier-reveal]' );
		const input = button && button.parentElement.querySelector( 'input' );

		if ( input ) {
			input.type = 'password' === input.type ? 'text' : 'password';
			button.setAttribute( 'aria-pressed', 'text' === input.type ? 'true' : 'false' );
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
		const map = window.cbcFieldMap( mapping.querySelector( '[data-fieldmap]' ), { join: ( key, links ) => window.cbcAdmin.settled( 'cbc_wizard_join', { token: token, key: key, links: JSON.stringify( links || {} ) } ), preview: ( id, link ) => window.cbcAdmin.post( 'cbc_wizard_link', { token: token, id: id, link: link } ), rules: ( id, target, key, rules ) => window.cbcAdmin.post( 'cbc_wizard_rules', { token: token, id: id, target: target, key: key, rules: rules } ) } );
		const text = JSON.parse( mapping.querySelector( '[data-supplier-mapping-text]' ).textContent );
		const status = mapping.querySelector( '[data-supplier-sample-status]' );
		const refresh = mapping.querySelector( '[data-supplier-sample]' );
		const sample = mapping.querySelector( '[data-supplier-mapping-sample]' );
		const alert = mapping.querySelector( '[data-supplier-mapping-error]' );
		let fresh = false;

		const error = ( message ) => {
			alert.querySelector( 'p' ).textContent = message || '';
			alert.hidden = ! message;
		};

		// The sample's probe runs in Action Scheduler: follow it until it is done or failed.
		const poll = () => post( 'cbc_wizard_poll', { token: token } )
			.then( ( data ) => {
				if ( 'queued' === data.status || 'running' === data.status ) {
					status.textContent = text.loading + ( data.progress && data.progress.phase ? ' ' + data.progress.phase : '' );

					return window.setTimeout( poll, 1500 );
				}

				refresh.disabled = false;

				if ( 'failed' === data.status ) {
					status.textContent = text.none;

					return error( data.message );
				}

				map.load( data.map );
				sample.value = token;

				if ( fresh ) {
					status.textContent = text.fresh;
				}
			} )
			.catch( ( e ) => {
				refresh.disabled = false;
				error( e.message );
			} );

		refresh.addEventListener( 'click', () => {
			error( '' );
			refresh.disabled = true;
			status.textContent = text.loading;
			fresh = true;
			post( 'cbc_supplier_sample', { supplier: mapping.dataset.supplier } )
				.then( ( data ) => {
					token = data.token;
					poll();
				} )
				.catch( ( e ) => {
					refresh.disabled = false;
					error( e.message );
				} );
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

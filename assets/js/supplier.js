/**
 * Dobavljač. Povezivanje: the eye button shows what was typed into a secret field. Mapiranje: the
 * field mapping (field-map.js) on a sample that "Osvježi uzorak" fetches with the wizard's probe
 * (cbc_supplier_sample, then cbc_wizard_poll); the preview reads that sample (cbc_wizard_preview);
 * the form sends the mapping as JSON. Kategorije i marže: the category tree (category-tree.js), sent
 * as two JSON fields: every row's shop category and margin, and the unticked categories. Vanilla JS.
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

	const mapping = document.querySelector( '[data-supplier-mapping]' );

	if ( mapping ) {
		const post = window.cbcAdmin.post;
		const map = window.cbcFieldMap( mapping.querySelector( '[data-fieldmap]' ) );
		const text = JSON.parse( mapping.querySelector( '[data-supplier-mapping-text]' ).textContent );
		const status = mapping.querySelector( '[data-supplier-sample-status]' );
		const refresh = mapping.querySelector( '[data-supplier-sample]' );
		const run = mapping.querySelector( '[data-supplier-preview-run]' );
		const out = mapping.querySelector( '[data-supplier-preview]' );
		const sample = mapping.querySelector( '[data-supplier-mapping-sample]' );
		const alert = mapping.querySelector( '[data-supplier-mapping-error]' );
		let token = mapping.dataset.token;
		let probe = null;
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

				probe = data;
				map.load( data.map );
				map.scans( out, probe );
				sample.value = token;
				run.disabled = false;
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
			run.disabled = true;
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

		run.addEventListener( 'click', () => {
			error( '' );

			try {
				run.disabled = true;
				post( 'cbc_wizard_preview', { token: token, mapping: JSON.stringify( map.read() ) } )
					.then( ( data ) => {
						Object.keys( data.sources ).forEach( ( id ) => Object.assign( probe.sources[ id ], data.sources[ id ] ) );
						probe.products = data.products;
						map.scans( out, probe );
					} )
					.catch( ( e ) => error( e.message ) )
					.finally( () => {
						run.disabled = false;
					} );
			} catch ( e ) {
				run.disabled = false;
				error( e.message );
			}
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

/**
 * Sources of a supplier (partials/sources.php), the same in the wizard's step 2 and the supplier's
 * tab Povezivanje, and the source form (partials/source-form.php), also in the wizard's step 1.
 *
 *     window.cbcSourceForm.fields( scope );   // shows the fields of the chosen transport only
 *     window.cbcSourceForm.values( scope );   // Promise of { key: value }, certificates as base64
 *     const sources = window.cbcSources( root, { token: () => state.token, changed: ( token ) => poll() } );
 *     sources.load( html );                   // the list from cbc_wizard_poll (list)
 *     sources.progress( probe );              // the connecting screen while the probe runs; true if it does
 *
 * "Dodaj izvor" and "Uredi" (any source, a template's too) open the form; "Testiraj izvor" sends it
 * (cbc_source_put): only that source is fetched again. In the wizard a name is saved when it changes (cbc_source_name), and
 * "Postavi kao glavni" (cbc_source_main) and "Ukloni" (cbc_source_drop) ask first; options.changed
 * follows the probe. On the supplier page the list holds the tested sources not saved yet: this
 * file follows the sample's probe itself, and "Spremi izvor" (cbc_source_commit) saves one with its
 * join key. A secret field left empty keeps the stored value. Vanilla JS; uses cbcAdmin.post.
 */
( function () {
	'use strict';

	const schemes = { http: [ 'http:', 'https:' ], ftp: [ 'ftp:', 'ftps:' ], sftp: [ 'sftp:' ], cert: [ 'https:' ] };
	const transport = ( scope ) => ( scope.querySelector( '[data-source-transport]' ) || {} ).value || 'http';

	/* Only the fields of the chosen transport are shown and sent. */
	function fields( scope ) {
		scope.querySelectorAll( '[data-source-show]' ).forEach( ( field ) => {
			const on = field.dataset.sourceShow.split( ' ' ).includes( transport( scope ) );

			field.hidden = ! on;
			field.querySelectorAll( 'input' ).forEach( ( input ) => ( input.disabled = ! on ) );
		} );
	}

	function validUrl( scope, value ) {
		try {
			const url = new URL( value );

			return schemes[ transport( scope ) ].includes( url.protocol ) && !! url.hostname;
		} catch ( e ) {
			return false;
		}
	}

	/* Certificate files (one .p12 or several PEM) as base64, comma-separated; the server keeps only a file name. */
	function read( input, failed ) {
		return Promise.all( [ ...( input.files || [] ) ].map( ( file ) => new Promise( ( resolve, reject ) => {
			const reader = new FileReader();

			reader.onload = () => resolve( String( reader.result ).replace( /^data:[^,]*,/, '' ) );
			reader.onerror = () => reject( new Error( failed ) );
			reader.readAsDataURL( file );
		} ) ) ).then( ( files ) => files.join( ',' ) );
	}

	function values( scope, failed ) {
		const inputs = [ ...scope.querySelectorAll( '[data-source-field]' ) ].filter( ( input ) => ! input.disabled );

		return Promise.all( inputs.map( ( input ) => ( 'file' === input.type ? read( input, failed ) : Promise.resolve( input.value ) ) ) )
			.then( ( all ) => Object.fromEntries( inputs.map( ( input, i ) => [ input.dataset.sourceField, all[ i ] ] ) ) );
	}

	window.cbcSourceForm = { fields: fields, validUrl: validUrl, read: read, values: values, transport: transport };

	window.cbcSources = function ( root, options ) {
		const post = window.cbcAdmin.post;
		const text = JSON.parse( root.querySelector( '[data-sources-text]' ).textContent );
		const form = root.querySelector( '[data-source-form]' );
		const list = root.querySelector( '[data-sources-list]' );
		const add = root.querySelector( '[data-source-add]' );
		const card = root.querySelector( '[data-cbc-connecting]' );
		const supplier = root.dataset.supplier;
		let editing = '';

		const where = () => ( supplier ? { supplier: supplier } : { token: options.token() } );

		function error( message ) {
			const box = root.querySelector( '[data-sources-error]' );

			box.querySelector( 'p' ).textContent = message || '';
			box.hidden = ! message;
		}

		function load( html ) {
			list.innerHTML = html || '';
			window.cbcAdmin.selects( list );
		}

		/* The form, empty for a new source or with what an edited one shows (never a secret). */
		function open( id, data ) {
			editing = id || '';
			form.hidden = false;
			form.disabled = false;
			add.hidden = true;
			form.querySelector( '[data-source-title]' ).textContent = editing ? text.edit : text.add;
			form.querySelectorAll( '[data-source-field]' ).forEach( ( input ) => {
				const key = input.dataset.sourceField;
				const secret = 'password' === input.type || 'file' === input.type;

				input.value = secret || ! data || undefined === data[ key ] ? ( 'transport' === key ? 'http' : '' ) : data[ key ];
				input.placeholder = secret && editing ? text.keep : '';
				input.dispatchEvent( new Event( 'cbc-paint' ) );
			} );
			const shared = form.querySelector( '[data-source-shared]' );

			shared.textContent = data && data.shared ? text.shared.replace( '%s', data.shared ) : '';
			shared.hidden = ! shared.textContent;
			fields( form );
			error( '' );
		}

		function close() {
			editing = '';
			form.hidden = true;
			form.disabled = true;
			add.hidden = false;
		}

		/* While a probe runs: the connecting screen in place of the list (cbc_wizard_poll's probe; returns whether it runs). */
		function progress( probe ) {
			const running = 'queued' === probe.status || 'running' === probe.status;

			card.hidden = ! running;
			list.hidden = running;
			add.hidden = running || ! form.hidden;

			if ( running ) {
				window.cbcAdmin.connecting( card, probe.progress );
			} else {
				delete card.dataset.cbcConnectingPass;
			}

			return running;
		}

		/* The supplier page follows its sample's probe until the list is final. */
		function follow( token ) {
			post( 'cbc_wizard_poll', { token: token } )
				.then( ( probe ) => {
					load( probe.list );

					if ( progress( probe ) ) {
						return window.setTimeout( () => follow( token ), 1500 );
					}

					error( 'failed' === probe.status ? probe.message : '' );
				} )
				.catch( ( e ) => {
					progress( {} );
					error( e.message );
				} );
		}

		function changed( result ) {
			close();

			return supplier ? follow( result.token ) : options.changed( result.token );
		}

		function test( button ) {
			const url = form.querySelector( '[data-source-field="url"]' ).value.trim();

			if ( ( url || ! editing ) && ! validUrl( form, url ) ) {
				return error( text.needUrl );
			}

			button.disabled = true;
			error( '' );
			values( form, text.certRead )
				.then( ( all ) => {
					const sent = Object.assign( where(), { id: editing } );

					Object.keys( all ).forEach( ( key ) => ( sent[ 'values[' + key + ']' ] = all[ key ] ) );

					return post( 'cbc_source_put', sent );
				} )
				.then( changed )
				.catch( ( e ) => error( e.message ) )
				.finally( () => ( button.disabled = false ) );
		}

		function act( button ) {
			const row = button.closest( '[data-source-row]' );
			const action = button.dataset.sourceAction;
			const sent = Object.assign( where(), { id: row.dataset.sourceRow } );

			if ( 'edit' === action ) {
				return open( row.dataset.sourceRow, JSON.parse( row.dataset.sourceData ) );
			}

			if ( 'commit' === action ) {
				const key = row.querySelector( '[data-source-key]' );
				const join = row.querySelector( '[data-source-join]' );

				if ( join && 'ok' !== join.dataset.sourceJoin && ! key.value ) {
					return error( text.needKey );
				}

				sent.key = key ? key.value : '';
			}

			const run = () => post( 'cbc_source_' + action, sent )
				.then( ( result ) => ( result.redirect ? window.location.assign( result.redirect ) : changed( result ) ) )
				.catch( ( e ) => error( e.message ) );

			if ( ! supplier && ( 'drop' === action || 'main' === action ) ) {
				return window.cbcConfirm.open( { message: text[ action ], danger: 'drop' === action, onConfirm: run } );
			}

			run();
		}

		root.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( '[data-source-action], [data-source-add], [data-source-cancel], [data-source-test]' );

			if ( ! button ) {
				return;
			}

			if ( button.hasAttribute( 'data-source-add' ) ) {
				open( '', null );
			} else if ( button.hasAttribute( 'data-source-cancel' ) ) {
				close();
			} else if ( button.hasAttribute( 'data-source-test' ) ) {
				test( button );
			} else {
				act( button );
			}
		} );

		// "Uredi" of a saved source (the supplier page's table) opens the same form.
		document.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( '[data-source-edit]' );

			if ( button ) {
				open( button.dataset.sourceEdit, JSON.parse( button.dataset.sourceData ) );
				form.scrollIntoView( { block: 'nearest' } );
			}
		} );

		root.addEventListener( 'change', ( event ) => {
			const row = event.target.closest( '[data-source-row]' );

			if ( event.target.matches( '[data-source-transport]' ) ) {
				fields( form );
			} else if ( row && event.target.matches( '[data-source-name]' ) ) {
				post( 'cbc_source_name', { token: options.token(), id: row.dataset.sourceRow, name: event.target.value } )
					.then( ( result ) => load( result.sources ) )
					.catch( ( e ) => error( e.message ) );
			}
		} );

		// Enter in the form tests the source; it never sends the page's own form.
		form.addEventListener( 'keydown', ( event ) => {
			if ( 'Enter' === event.key && 'INPUT' === event.target.tagName ) {
				event.preventDefault();
				test( form.querySelector( '[data-source-test]' ) );
			}
		} );

		if ( supplier && root.dataset.token ) {
			follow( root.dataset.token );
		}

		return { load: load, error: error, progress: progress };
	};
} )();

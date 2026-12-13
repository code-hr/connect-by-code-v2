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
 * join key. "Potvrdi ključ" (an SFTP server's fingerprint offered on the test) asks with the
 * fingerprint and sends cbc_source_trust: the source is tested again, now signing in. "Koristi
 * datoteku" (a ZIP with several data files) sends the chosen one (cbc_source_entry): it is read from
 * the archive already downloaded. A secret field
 * left empty keeps the stored value. Vanilla JS; uses cbcAdmin.post.
 *
 * FTP, FTPS and SFTP: "Pristupni podaci" (same) offers the access data of the supplier's other
 * sources of the transport (their fields are then not asked), and the browser lists the server
 * read-only:
 *
 *     const browser = window.cbcSourceForm.browser( scope, { where, id, single, add } );
 *     browser.paths();                        // the files chosen, in every folder
 *
 * "Odaberi datoteke" asks cbc_source_browse for one folder at a time (an SFTP key not confirmed yet is
 * confirmed in the dialog first, then asked again); a folder read once is shown again without a
 * request until "Osvježi" or a change of the access data. The choice stays while folders change;
 * "Dodaj izvore (X)" calls add( paths ): one source per file (an edited source takes one).
 */
( function () {
	'use strict';

	const schemes = { http: [ 'http:', 'https:' ], ftp: [ 'ftp:', 'ftps:' ], sftp: [ 'sftp:' ], cert: [ 'https:' ] };
	const transport = ( scope ) => ( scope.querySelector( '[data-source-transport]' ) || {} ).value || 'http';
	const part = ( scope, key ) => scope.querySelector( '[data-source-part="' + key + '"]' );
	const net = ( scope ) => [ 'ftp', 'sftp' ].includes( transport( scope ) );
	const list = ( value ) => String( value ).split( ' ' );

	/* The sign-in the form asks for: none or a password (URL), a password (FTP), a password or a key (SFTP). */
	function auth( scope ) {
		const t = transport( scope );

		if ( 'http' === t || 'sftp' === t ) {
			return part( scope, t + '_auth' ).value;
		}

		return 'ftp' === t ? 'pass' : '';
	}

	/*
	 * Only the fields of the chosen transport and sign-in are shown and sent (see source-form.php):
	 * data-source-show (transports), -auth (sign-ins), -own (not with another source's access data),
	 * -manual (under "Znam točnu putanju"), -format (formats; with "Prepoznaj automatski" only when it
	 * has a value). A hidden field is disabled, so it is neither sent nor checked.
	 */
	function fields( scope ) {
		const same = scope.querySelector( '[data-source-same]' );
		const shared = !! ( same && same.value && net( scope ) && same.options.length > 1 );
		const manual = part( scope, 'manual' );
		const format = ( scope.querySelector( '[data-source-field="format"]' ) || {} ).value || '';
		const port = part( scope, 'port' );

		scope.querySelectorAll( '[data-source-show], [data-source-auth], [data-source-format], [data-source-manual], [data-source-own]' ).forEach( ( field ) => {
			const d = field.dataset;
			const input = field.querySelector( '[data-source-field], [data-source-part]' );
			const on = ( undefined === d.sourceShow || list( d.sourceShow ).includes( transport( scope ) ) ) &&
				( undefined === d.sourceAuth || list( d.sourceAuth ).includes( auth( scope ) ) ) &&
				! ( undefined !== d.sourceAccess && same.options.length < 2 ) &&
				! ( shared && undefined !== d.sourceOwn ) &&
				( undefined === d.sourceManual || ( manual && manual.checked ) ) &&
				( undefined === d.sourceFormat || list( d.sourceFormat ).includes( format ) || ( '' === format && input && '' !== input.value ) );

			field.hidden = ! on;
		} );

		// A field is sent when nothing around it in the form is hidden; a dropdown follows its select.
		scope.querySelectorAll( '[data-source-field], [data-source-part]' ).forEach( ( one ) => {
			let off = false;

			for ( let node = one.parentElement; node && node !== scope && ! off; node = node.parentElement ) {
				off = node.hidden;
			}

			if ( one.disabled !== off ) {
				one.disabled = off;
				one.dispatchEvent( new Event( 'cbc-paint' ) );
			}
		} );

		if ( port ) {
			port.placeholder = 'sftp' === transport( scope ) ? '22' : '21';
		}

		// The way of connecting as chosen (URL, FTP, FTPS, SFTP or a certificate): its button is pressed.
		const tls = part( scope, 'tls' );
		const now = 'ftp' === transport( scope ) && tls && 'ftps' === tls.value ? 'ftps' : transport( scope );

		scope.querySelectorAll( '[data-source-mode]' ).forEach( ( button ) => button.setAttribute( 'aria-pressed', String( button.dataset.sourceMode === now ) ) );
	}
	/*
	 * The choice of access data: new (or, for an edited source, its own) or another source's of the
	 * same transport. sources: [ { id, label, transport } ]; pick: the value to choose.
	 */
	function access( scope, sources, editing, pick ) {
		const same = scope.querySelector( '[data-source-same]' );
		const text = JSON.parse( scope.querySelector( '[data-source-browse-text]' ).textContent );
		const mine = sources.filter( ( s ) => s.id !== editing && s.transport === transport( scope ) );

		same.replaceChildren(
			window.cbcAdmin.el( 'option', { value: '' }, editing ? text.own : text.new ),
			...mine.map( ( s ) => window.cbcAdmin.el( 'option', { value: s.id }, text.as.replace( '%s', s.label ) ) )
		);
		same.value = mine.some( ( s ) => s.id === pick ) ? pick : '';
		same.dispatchEvent( new Event( 'cbc-paint' ) );
		fields( scope );
	}

	/* FTP, FTPS and SFTP: the server's address from the server, port and connection (no path). */
	function server( scope ) {
		const host = part( scope, 'host' );
		const name = host && ! host.disabled ? host.value.trim() : '';
		const port = part( scope, 'port' ).value.trim();
		const scheme = 'sftp' === transport( scope ) ? 'sftp' : part( scope, 'tls' ).value;

		return name ? scheme + '://' + name + ( port ? ':' + port : '' ) : '';
	}

	/*
	 * What the form sends as the address: the URL typed, or for FTP, FTPS and SFTP the server's address
	 * (none when an edited source's server is as it was: the stored address stays) and the path typed.
	 */
	function address( scope ) {
		if ( ! net( scope ) ) {
			const url = scope.querySelector( '[data-source-field="url"]' );

			return { url: url && ! url.disabled ? url.value.trim() : '', path: '' };
		}

		const path = part( scope, 'path' );
		const url = server( scope );

		return { url: url === scope.dataset.sourceServer ? '' : url, path: path && ! path.disabled ? path.value.trim() : '' };
	}

	/*
	 * A whole address pasted or typed in "Poslužitelj" (ftps://korisnik@poslužitelj:2121/izvoz/katalog.xml)
	 * fills the server, port, connection, user and path; a password in it goes to its field.
	 */
	function split( scope ) {
		const host = part( scope, 'host' );
		let value = host.value.trim();

		if ( ! /[/:@]/.test( value ) ) {
			return;
		}

		if ( ! /^[a-z][a-z0-9+.-]*:\/\//i.test( value ) ) {
			value = transport( scope ) + '://' + value;
		}

		let url;

		try {
			url = new URL( value.replace( /^sftp:/i, 'ftp:' ) );
		} catch ( e ) {
			return;
		}

		const scheme = value.slice( 0, value.indexOf( ':' ) ).toLowerCase();
		const set = ( key, v ) => {
			const one = scope.querySelector( '[data-source-field="' + key + '"]' );

			if ( one && v ) {
				one.value = decodeURIComponent( v );
			}
		};

		if ( [ 'ftp', 'ftps', 'sftp' ].includes( scheme ) && ( 'sftp' === scheme ) !== ( 'sftp' === transport( scope ) ) ) {
			const select = scope.querySelector( '[data-source-transport]' );

			select.value = 'sftp' === scheme ? 'sftp' : 'ftp';
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}

		if ( 'ftp' === scheme || 'ftps' === scheme ) {
			part( scope, 'tls' ).value = scheme;
			part( scope, 'tls' ).dispatchEvent( new Event( 'cbc-paint' ) );
		}

		host.value = url.hostname;
		part( scope, 'port' ).value = url.port;
		set( 'user', url.username );
		set( 'pass', url.password );

		if ( url.pathname && '/' !== url.pathname ) {
			part( scope, 'manual' ).checked = true;
			part( scope, 'path' ).value = decodeURIComponent( url.pathname );
		}

		fields( scope );
	}

	/*
	 * A field the user has to correct: marked (aria-invalid) and focused without scrolling, its
	 * "Napredne postavke" opened. key: a sent field, or url for the server's address.
	 */
	function mark( scope, key ) {
		scope.querySelectorAll( '[aria-invalid="true"]' ).forEach( ( one ) => one.removeAttribute( 'aria-invalid' ) );

		if ( ! key ) {
			return;
		}

		const one = ( 'url' === key && net( scope ) && ! part( scope, 'host' ).disabled ? part( scope, 'host' ) : null ) ||
			scope.querySelector( '[data-source-field="' + key + '"]:not(:disabled), [data-source-part="' + key + '"]:not(:disabled), [name$="[' + key + ']"]:not(:disabled)' );

		if ( ! one ) {
			return;
		}

		one.setAttribute( 'aria-invalid', 'true' );

		if ( one.closest( 'details' ) ) {
			one.closest( 'details' ).open = true;
		}

		( one.closest( '.dropdown' )?.querySelector( '[data-cbc-dropdown-trigger], .dropdown__trigger' ) || one ).focus( { preventScroll: true } );
	}

	/*
	 * What the form lacks before it is sent, as [ field, message ] or null: the address, for FTP,
	 * FTPS and SFTP a file (chosen on the server or its path), an SFTP key, a certificate. editing:
	 * an edited source (an empty field keeps what it has); paths: files chosen on the server.
	 */
	function lacks( scope, text, editing, paths ) {
		const a = address( scope );
		const same = scope.querySelector( '[data-source-same]' );
		const shared = !! ( same && same.value && ! same.disabled );
		const key = scope.querySelector( '[data-source-field="key"]' );
		const cert = scope.querySelector( '[data-source-cert]' );

		if ( a.url ? ! validUrl( scope, a.url ) : ! editing && ! shared ) {
			return [ 'url', net( scope ) ? text.needHost : text.needUrl ];
		}

		if ( net( scope ) && ! paths && ! a.path && ( a.url || ! editing ) ) {
			return [ 'path', text.needPath ];
		}

		// A key file, as for a new source, unless the edited source already signs in with a stored key.
		if ( key && ! key.disabled && ! key.files.length && ( ! editing || ! scope.dataset.sourceKeyed ) ) {
			return [ 'key', text.needKey ];
		}

		if ( cert && ! cert.disabled && ! cert.files.length && ! editing ) {
			return [ 'cert', text.needCert ];
		}

		return null;
	}

	/*
	 * The form's own changes: the transport, sign-in, connection, path and format show their fields;
	 * a whole address in "Poslužitelj" is split; a corrected field is no longer marked.
	 */
	function bind( scope ) {
		// A way of connecting chosen on its button: the transport (and for FTP or FTPS the connection) as the selects have them.
		scope.addEventListener( 'click', ( event ) => {
			const mode = event.target.closest( '[data-source-mode]' );
			const select = scope.querySelector( '[data-source-transport]' );
			const tls = part( scope, 'tls' );

			if ( ! mode || ! select ) {
				return;
			}

			select.value = mode.dataset.transport;
			select.dispatchEvent( new Event( 'cbc-paint' ) );

			if ( tls && mode.dataset.tls ) {
				tls.value = mode.dataset.tls;
				tls.dispatchEvent( new Event( 'cbc-paint' ) );
			}

			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		scope.addEventListener( 'change', ( event ) => {
			if ( event.target.matches( '[data-source-part="host"]' ) ) {
				split( scope );
			} else if ( event.target.matches( '[data-source-part], [data-source-transport], [data-source-same], [data-source-field="format"]' ) ) {
				fields( scope );
			}
		} );
		scope.addEventListener( 'input', ( event ) => event.target.removeAttribute( 'aria-invalid' ) );
		fields( scope );
	}

	const size = ( bytes ) => {
		const units = [ 'B', 'KB', 'MB', 'GB' ];
		let n = bytes;
		let u = 0;

		while ( n >= 1024 && u < units.length - 1 ) {
			n /= 1024;
			u++;
		}

		return new Intl.NumberFormat( 'hr-HR', { maximumFractionDigits: u ? 1 : 0 } ).format( n ) + ' ' + units[ u ];
	};

	/* The server's folders in the form (see the top): one folder at a time, the choice across folders. */
	function browser( scope, options ) {
		const box = scope.querySelector( '[data-source-browser]' );
		const text = JSON.parse( box.querySelector( '[data-source-browse-text]' ).textContent );
		const panel = box.querySelector( '[data-source-browse-panel]' );
		const rows = box.querySelector( '[data-source-browse-rows]' );
		const search = box.querySelector( '[data-source-browse-search]' );
		const alert = box.querySelector( '[data-source-browse-error]' );
		const add = box.querySelector( '[data-source-browse-add]' );
		const more = box.querySelector( '[data-source-browse-more]' );
		const note = box.querySelector( '[data-source-browse-note]' );
		const el = window.cbcAdmin.el;
		const step = 200;
		const seen = new Map();
		const picked = new Set();
		let here = null;
		let limit = step;
		let busy = false;
		let asked = 0;

		const join = ( dir, name ) => ( '/' === dir ? '' : dir ) + '/' + name;

		function error( message, warning ) {
			alert.querySelector( 'p' ).textContent = message || '';
			alert.classList.toggle( 'alert--warning', !! warning );
			alert.classList.toggle( 'alert--error', ! warning );
			alert.hidden = ! message;
		}

		function count() {
			const single = options.single();

			box.querySelector( '[data-source-browse-count]' ).textContent = text.count.replace( '%s', picked.size );
			add.textContent = single ? text.use : text.add.replace( '%s', picked.size );
			add.disabled = ! picked.size || ( single && picked.size > 1 );
		}

		/* The folder as rows: folders first (the server's order is kept), search over names, a part at a time. */
		function draw() {
			const words = search.value.trim().toLowerCase();
			const all = here.entries.filter( ( e ) => ! words || e.name.toLowerCase().includes( words ) );

			rows.replaceChildren( ...all.slice( 0, limit ).map( ( e ) => {
				const path = join( here.dir, e.name );
				const check = el( 'input', { type: 'checkbox', value: path, 'aria-label': text.pick.replace( '%s', e.name ), 'data-source-browse-pick': '' } );
				const ext = e.name.includes( '.' ) ? e.name.split( '.' ).pop().toUpperCase() : '';
				const name = [ e.open
					? el( 'button', { type: 'button', class: 'btn btn--link', 'aria-label': text.open.replace( '%s', e.name ), 'data-source-browse-open': e.name }, e.name )
					: el( 'span', {}, e.name ) ];

				check.checked = picked.has( path );
				check.disabled = ! e.pick;
				check.hidden = 'file' !== e.type;

				if ( e.data ) {
					name.push( el( 'span', { class: 'sample__tag' }, ext ) );
				}

				if ( 'link' === e.type ) {
					name.push( el( 'span', { class: 'sample__tag' }, text.link ) );
				}

				if ( e.why ) {
					name.push( el( 'span', { class: 'hint hint--info', tabindex: '0', role: 'img', 'aria-label': e.why, 'data-tooltip': e.why } ) );
				}

				return el( 'tr', { class: 'browse__row browse__row--' + e.type + ( e.pick || e.open ? '' : ' is-off' ) }, [
					el( 'td', { class: 'browse__check' }, check ),
					el( 'th', { scope: 'row' }, el( 'span', { class: 'browse__name' }, name ) ),
					el( 'td', {}, null === e.size ? ( 'dir' === e.type ? text.folder : '—' ) : size( e.size ) ),
					el( 'td', {}, e.mtime ? new Date( e.mtime * 1000 ).toLocaleString( 'hr-HR', { dateStyle: 'short', timeStyle: 'short' } ) : '—' ),
				] );
			} ) );

			const notes = [];

			if ( ! here.entries.length ) {
				notes.push( text.empty );
			} else if ( ! all.length ) {
				notes.push( text.none );
			} else if ( all.length > limit ) {
				notes.push( text.shown.replace( '%1$s', limit ).replace( '%2$s', all.length ) );
			}

			if ( here.more ) {
				notes.push( text.more.replace( '%s', here.entries.length ) );
			}

			note.textContent = notes.join( ' ' );
			note.hidden = ! notes.length;
			more.hidden = all.length <= limit;
			box.querySelector( '[data-source-browse-path]' ).textContent = here.dir;
			box.querySelector( '[data-source-browse-up]' ).disabled = '/' === here.dir;
			count();
		}

		function show( result ) {
			here = result;
			limit = step;
			search.value = '';
			panel.hidden = false;
			draw();
		}

		/* One folder: shown again from what was read, else asked (one request at a time). */
		function open( dir, refresh ) {
			if ( busy ) {
				return;
			}

			if ( ! refresh && seen.has( dir ) ) {
				return show( seen.get( dir ) );
			}

			const url = address( scope ).url;
			const same = scope.querySelector( '[data-source-same]' );

			if ( url ? ! validUrl( scope, url ) : ! options.id() && ! ( same && same.value && ! same.disabled ) ) {
				mark( scope, 'url' );

				return error( text.needUrl );
			}

			busy = true;
			box.querySelectorAll( 'button' ).forEach( ( b ) => b.setAttribute( 'aria-busy', 'true' ) );
			error( '' );
			values( scope, '' )
				.then( ( all ) => {
					const sent = Object.assign( options.where(), { id: options.id(), dir: dir, refresh: refresh ? 1 : '' } );

					delete all.path;
					Object.keys( all ).forEach( ( key ) => ( sent[ 'values[' + key + ']' ] = all[ key ] ) );

					return window.cbcAdmin.post( 'cbc_source_browse', sent );
				} )
				.then( ( result ) => {
					if ( result.host_key ) {
						asked = Date.now();

						return window.cbcConfirm.open( {
							title: text.trustTitle,
							message: text.trust.replace( '%s', result.host_key ),
							confirm: text.trustOk,
							// The server is asked again once its short pause between connections has passed.
							onConfirm: () => {
								scope.querySelector( '[data-source-field="host_key"]' ).value = result.host_key;
								window.setTimeout( () => open( dir, true ), Math.max( 0, 2100 - ( Date.now() - asked ) ) );
							},
						} );
					}

					seen.set( dir, result );
					seen.set( result.dir, result );
					show( result );
				} )
				.catch( ( e ) => error( e.message, /pregled/i.test( e.message ) ) )
				.finally( () => {
					busy = false;
					box.querySelectorAll( '[aria-busy]' ).forEach( ( b ) => b.removeAttribute( 'aria-busy' ) );
				} );
		}

		/* Other access data or server: what was read and chosen no longer holds. */
		function reset() {
			seen.clear();
			picked.clear();
			here = null;
			panel.hidden = true;
			error( '' );
		}

		box.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( 'button' );

			if ( ! button || button.disabled ) {
				return;
			}

			if ( button.hasAttribute( 'data-source-browse' ) ) {
				open( here ? here.dir : '', false );
			} else if ( button.hasAttribute( 'data-source-browse-open' ) ) {
				open( join( here.dir, button.dataset.sourceBrowseOpen ), false );
			} else if ( button.hasAttribute( 'data-source-browse-up' ) ) {
				open( here.dir.replace( /\/[^/]*$/, '' ) || '/', false );
			} else if ( button.hasAttribute( 'data-source-browse-refresh' ) ) {
				open( here.dir, true );
			} else if ( button.hasAttribute( 'data-source-browse-more' ) ) {
				limit += step;
				draw();
			} else if ( button.hasAttribute( 'data-source-browse-add' ) ) {
				options.add( [ ...picked ], button );
			}
		} );

		box.addEventListener( 'change', ( event ) => {
			if ( ! event.target.matches( '[data-source-browse-pick]' ) ) {
				return;
			}

			// An edited source reads one file: another choice replaces it.
			if ( event.target.checked && options.single() ) {
				picked.clear();
				rows.querySelectorAll( '[data-source-browse-pick]' ).forEach( ( one ) => one !== event.target && ( one.checked = false ) );
			}

			picked[ event.target.checked ? 'add' : 'delete' ]( event.target.value );
			count();
		} );

		search.addEventListener( 'input', () => {
			limit = step;
			draw();
		} );

		// Enter in the search never sends a form.
		search.addEventListener( 'keydown', ( event ) => 'Enter' === event.key && event.preventDefault() );

		// A change of the server or the access data starts again.
		const again = '[data-source-field="url"], [data-source-field="user"], [data-source-field="pass"], [data-source-field="key_pass"], [data-source-part="host"], [data-source-part="port"]';

		scope.addEventListener( 'input', ( event ) => event.target.matches( again ) && reset() );
		scope.addEventListener( 'change', ( event ) => event.target.matches( '[data-source-transport], [data-source-same], [data-source-field="key"], [data-source-part="tls"], [data-source-part="sftp_auth"]' ) && reset() );

		return { paths: () => [ ...picked ], reset: reset, error: error };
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

	/* What the form sends ({ key: value }, files as base64): its shown fields, and for FTP, FTPS and SFTP the address made of the server and the path. */
	function values( scope, failed ) {
		const inputs = [ ...scope.querySelectorAll( '[data-source-field]' ) ].filter( ( input ) => ! input.disabled );

		return Promise.all( inputs.map( ( input ) => ( 'file' === input.type ? read( input, failed ) : Promise.resolve( input.value ) ) ) )
			.then( ( all ) => {
				const out = Object.fromEntries( inputs.map( ( input, i ) => [ input.dataset.sourceField, all[ i ] ] ) );
				const a = address( scope );

				if ( net( scope ) ) {
					Object.assign( out, a.url ? { url: a.url } : {}, a.path ? { path: a.path } : {} );
				}

				// SFTP: how it signs in, so the server checks the key as the form asked (Source_Edit::build()).
				if ( 'sftp' === transport( scope ) && ! ( scope.querySelector( '[data-source-same]' ) || {} ).value ) {
					out.sftp_auth = auth( scope );
				}

				return out;
			} );
	}

	window.cbcSourceForm = { fields: fields, validUrl: validUrl, read: read, values: values, transport: transport, access: access, browser: browser, address: address, server: server, lacks: lacks, mark: mark, bind: bind };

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

		/* The supplier's sources whose access data a source may use: those listed here and, on the supplier page, the saved ones. */
		const known = () => {
			const out = new Map();

			document.querySelectorAll( '[data-source-edit], [data-source-row]' ).forEach( ( node ) => {
				const data = JSON.parse( node.dataset.sourceData || '{}' );
				const id = node.dataset.sourceEdit || node.dataset.sourceRow;

				out.set( id, { id: id, label: data.label || data.name || id, transport: data.transport } );
			} );

			return [ ...out.values() ];
		};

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
				input.dataset.sourceHint = input.dataset.sourceHint ?? input.placeholder ?? '';
				input.placeholder = secret && editing ? text.keep : input.dataset.sourceHint;
				input.dispatchEvent( new Event( 'cbc-paint' ) );
			} );
			// The server, port, connection and sign-in an edited source has; the path is typed only to change it.
			form.querySelectorAll( '[data-source-part]' ).forEach( ( one ) => {
				const value = data && undefined !== data[ one.dataset.sourcePart ] ? String( data[ one.dataset.sourcePart ] ) : '';

				if ( 'checkbox' === one.type ) {
					one.checked = false;
				} else {
					one.value = value || ( 'SELECT' === one.tagName ? one.options[ 0 ].value : '' );
				}

				one.dispatchEvent( new Event( 'cbc-paint' ) );
			} );
			form.querySelectorAll( '[aria-invalid]' ).forEach( ( one ) => one.removeAttribute( 'aria-invalid' ) );
			form.querySelector( '[data-source-advanced]' ).open = false;
			const shared = form.querySelector( '[data-source-shared]' );

			shared.textContent = data && data.shared ? text.shared.replace( '%s', data.shared ) : '';
			shared.hidden = ! shared.textContent;
			delete form.dataset.sourceServer;
			browse.reset();
			choose( true );
			form.dataset.sourceServer = editing ? server( form ) : '';
			form.dataset.sourceKeyed = editing && data && 'key' === data.sftp_auth ? '1' : '';
			sync();
			local();
			error( '' );
		}

		/* The upload of "Podaci za analizu" shows only for an uploaded file. */
		function local() {
			const data = form.querySelector( '[data-source-part="data"]' );

			if ( data ) {
				const field = form.querySelector( '[data-source-part="data_file"]' ).closest( '.connect__field' );

				field.hidden = 'file' !== data.value;
				field.querySelector( 'input' ).disabled = field.hidden;
			}
		}

		form.addEventListener( 'change', ( event ) => event.target.matches( '[data-source-part="data"]' ) && local() );

		/* The form's button: a new FTP, FTPS or SFTP source is added from the server's files, or tested with the path typed. */
		function sync() {
			form.querySelector( '[data-source-test]' ).hidden = net( form ) && ! editing && ! part( form, 'manual' ).checked;
		}

		/* Access data of another source: a new source of FTP or SFTP starts with those of the first of its transport. */
		function choose( first ) {
			const others = known();
			const same = form.querySelector( '[data-source-same]' ).value;
			const pick = first && ! editing ? ( others.find( ( s ) => s.transport === transport( form ) ) || {} ).id : same;

			access( form, others, editing, pick || '' );
		}

		bind( form );

		const browse = browser( form, {
			where: where,
			id: () => editing,
			single: () => !! editing,
			add: ( paths, button ) => send( button, paths ),
		} );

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

		/* "Testiraj izvor", or the files chosen on the server (paths: one source each, the address made by the server). */
		function send( button, paths ) {
			const lack = lacks( form, text, editing, paths );

			if ( lack ) {
				mark( form, lack[ 0 ] );

				return error( lack[ 1 ] );
			}

			// "Podaci za analizu": the kept local copy or an uploaded file instead of a download (no call to the supplier).
			const data = form.querySelector( '[data-source-part="data"]' );
			const upload = form.querySelector( '[data-source-part="data_file"]' );

			if ( data && 'file' === data.value && ! upload.files.length ) {
				mark( form, 'data_file' );

				return error( text.needFile );
			}

			button.disabled = true;
			error( '' );
			values( form, text.certRead )
				.then( ( all ) => {
					const sent = Object.assign( where(), { id: editing }, paths ? { paths: paths } : {} );

					Object.keys( all ).forEach( ( key ) => ( sent[ 'values[' + key + ']' ] = all[ key ] ) );

					if ( data && data.value && ! paths ) {
						sent.data = data.value;

						if ( 'file' === data.value ) {
							sent.data_file = upload.files[ 0 ];
						}
					}

					return post( 'cbc_source_put', sent );
				} )
				.then( changed )
				.catch( ( e ) => {
					error( e.message );
					mark( form, e.field || '' );
				} )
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
				const link = row.querySelector( '[data-link]' );
				const chosen = link && link.cbcLink ? link.cbcLink() : { source: '', to: '' };

				if ( ( join && 'ok' !== join.dataset.sourceJoin && ! key.value ) || ( chosen.source && ( ! key.value || ! [].concat( chosen.to ).length ) ) ) {
					return error( chosen.source ? text.needLink : text.needJoin );
				}

				sent.key = key ? key.value : '';
				sent.link = JSON.stringify( chosen );
			}

			if ( 'entry' === action ) {
				sent.entry = row.querySelector( '[data-source-entry]' ).value;
			}

			const run = () => post( 'cbc_source_' + action, sent )
				.then( ( result ) => ( result.redirect ? window.location.assign( result.redirect ) : changed( result ) ) )
				.catch( ( e ) => error( e.message ) );

			if ( 'trust' === action ) {
				return window.cbcConfirm.open( { title: text.trustTitle, message: text.trust.replace( '%s', button.dataset.sourceHostkey ), confirm: text.trustOk, onConfirm: run } );
			}

			if ( ! supplier && ( 'drop' === action || 'main' === action ) ) {
				return window.cbcConfirm.open( { message: text[ action ], danger: 'drop' === action, onConfirm: run } );
			}

			run();
		}

		// "Pregledaj vezu" of a source's link (admin.js link()): from this list's draft.
		root.addEventListener( 'cbc:link-preview', ( event ) => {
			event.detail.answer = post( 'cbc_wizard_link', Object.assign( where(), { id: event.detail.id, link: event.detail.link } ) );
		} );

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
				send( button );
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
				choose( true );
				sync();
			} else if ( event.target.matches( '[data-source-same]' ) ) {
				fields( form );
			} else if ( event.target.matches( '[data-source-part="manual"]' ) ) {
				sync();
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

				if ( ! event.target.closest( '[data-source-browser]' ) ) {
					send( form.querySelector( '[data-source-test]' ) );
				}
			}
		} );

		if ( supplier && root.dataset.token ) {
			follow( root.dataset.token );
		}

		return { load: load, error: error, progress: progress };
	};

	/*
	 * An own supplier's logo (partials/logo.php): an image picked is checked (PNG, JPG or WebP, its
	 * size), uploaded (cbc_logo) and shown at once; on the tab Povezivanje (data-supplier) it is stored
	 * for the supplier, in the wizard its id goes with the new supplier (data-logo-id). "Ukloni" only
	 * unsets it: the image stays in the media library.
	 */
	document.querySelectorAll( '[data-logo]' ).forEach( ( box ) => {
		const text = JSON.parse( box.querySelector( '[data-logo-text]' ).textContent );
		const file = box.querySelector( '[data-logo-file]' );
		const tile = box.querySelector( '[data-logo-tile]' );
		const image = box.querySelector( '[data-logo-image]' );
		const remove = box.querySelector( '[data-logo-remove]' );
		const id = box.querySelector( '[data-logo-id]' );
		const alert = box.querySelector( '[data-logo-alert]' );
		const supplier = box.dataset.supplier;

		function say( message, ok ) {
			alert.querySelector( 'p' ).textContent = message || '';
			alert.classList.toggle( 'alert--success', !! ok );
			alert.classList.toggle( 'alert--error', ! ok );
			alert.hidden = ! message;
		}

		function paint( result ) {
			image.src = result.url || '';
			image.hidden = ! result.url;
			box.querySelector( '[data-logo-empty]' ).hidden = !! result.url;
			remove.hidden = ! result.url;
			tile.classList.toggle( 'is-set', !! result.url );
			tile.dataset.tooltip = result.url ? text.replace : text.add;

			if ( id ) {
				id.value = result.id || '';
			}
		}

		function send( data, done ) {
			tile.classList.add( 'is-loading' );
			file.disabled = true;
			remove.disabled = true;
			say( '' );
			window.cbcAdmin.post( 'cbc_logo', Object.assign( { supplier: supplier }, data ) )
				.then( ( result ) => {
					paint( result );

					if ( supplier ) {
						say( done, true );
					}
				} )
				.catch( ( e ) => say( e.message ) )
				.finally( () => {
					tile.classList.remove( 'is-loading' );
					file.disabled = false;
					remove.disabled = false;
					file.value = '';
				} );
		}

		file.addEventListener( 'change', () => {
			const picked = file.files[ 0 ];

			if ( ! picked ) {
				return;
			}

			if ( ! [ 'image/png', 'image/jpeg', 'image/webp' ].includes( picked.type ) || picked.size > Number( box.dataset.max ) ) {
				file.value = '';

				return say( text.invalid );
			}

			send( { logo: picked }, text.saved );
		} );

		remove.addEventListener( 'click', () => {
			if ( ! supplier ) {
				say( '' );

				return paint( {} );
			}

			send( { remove: 1 }, text.removed );
		} );
	} );
} )();

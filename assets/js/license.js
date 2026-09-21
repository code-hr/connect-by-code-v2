/**
 * License page: dismiss alerts and banners.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		const closeAlert = event.target.closest( '.cdc-license__alert-close' );

		if ( closeAlert ) {
			const alert = closeAlert.closest( '.cdc-license__alert' );

			if ( alert ) {
				alert.hidden = true;
			}

			return;
		}

		const closeBanner = event.target.closest( '.cdc-banner__close' );

		if ( closeBanner ) {
			const banner = closeBanner.closest( '.cdc-banner' );

			if ( banner ) {
				banner.remove();
			}
		}
	} );
} )();

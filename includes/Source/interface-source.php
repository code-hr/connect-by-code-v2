<?php
/**
 * A transport: brings one source of a profile into a local file. Http and File now; Cert, Ftp,
 * Sftp and Soap are further implementations registered in Sources, nothing else changes.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

interface Source_Interface {

	/**
	 * Never loads the response into memory: it is written to a file.
	 *
	 * @param array   $source  The source from the profile.
	 * @param Profile $profile For variables.
	 * @param array   $state   The source's state: etag, modified.
	 */
	public function fetch( array $source, Profile $profile, array $state ): Fetched;
}

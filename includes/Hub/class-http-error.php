<?php
/**
 * An error answer of the hub's API: HTTP status, code and the message the shop shows as it is.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

defined( 'ABSPATH' ) || exit;

class Http_Error extends \RuntimeException {

	public int $status;

	public string $error;

	public function __construct( int $status, string $error, string $message = '' ) {
		parent::__construct( $message );

		$this->status = $status;
		$this->error  = $error;
	}
}

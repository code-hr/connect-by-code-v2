<?php
/**
 * The job has to wait, e.g. for a supplier's access limit. The wait does not use up an attempt.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

defined( 'ABSPATH' ) || exit;

class Retry_Later extends \RuntimeException {

	public int $seconds;

	public function __construct( int $seconds, string $message ) {
		parent::__construct( $message );

		$this->seconds = $seconds;
	}
}

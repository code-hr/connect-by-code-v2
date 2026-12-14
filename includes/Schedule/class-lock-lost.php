<?php
/**
 * A job's supplier lock went to someone else: the job stops at once and writes, commits and
 * applies nothing more (Lock::check()). Its work goes on from the last saved state.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

defined( 'ABSPATH' ) || exit;

class Lock_Lost extends \RuntimeException {

	public function __construct( public string $supplier ) {
		/* translators: %s: supplier id */
		parent::__construct( sprintf( __( 'Zaključavanje dobavljača %s preuzeo je drugi zadatak; ovaj zadatak staje bez upisa.', 'connect-by-code' ), $supplier ) );
	}
}

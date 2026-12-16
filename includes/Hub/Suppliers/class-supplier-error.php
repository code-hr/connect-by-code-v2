<?php
/**
 * A supplier refused the credentials or did not answer. The message is shown to the shop owner.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

defined( 'ABSPATH' ) || exit;

class Supplier_Error extends \RuntimeException {

	/**
	 * @param string $reason Short code, e.g. cert_p12, rejected, supplier_offline.
	 * @param bool   $retry  True when the same call may work a bit later.
	 */
	public function __construct( public string $reason, string $message, public bool $retry = false ) {
		parent::__construct( $message );
	}
}

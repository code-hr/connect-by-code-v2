<?php
/**
 * The job stops without another try, e.g. because the shop paused the supplier.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

defined( 'ABSPATH' ) || exit;

class Permanent_Failure extends \RuntimeException {
}

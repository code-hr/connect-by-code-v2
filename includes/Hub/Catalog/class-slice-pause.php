<?php
/**
 * A refresh used up its slice and continues in its next action (Run). Not a wait and not an attempt.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Retry_Later;

defined( 'ABSPATH' ) || exit;

final class Slice_Pause extends Retry_Later {

	public function __construct() {
		parent::__construct( 0, 'Nastavljam u sljedećem koraku.' );
	}
}

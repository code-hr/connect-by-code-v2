<?php
/**
 * A setting that shapes product writes was saved while a job wrote: the job reads its work again.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

defined( 'ABSPATH' ) || exit;

final class Config_Changed extends \RuntimeException {
}

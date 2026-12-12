<?php
/**
 * A refused value with the form field it came from (its name attribute): the form marks that field.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

defined( 'ABSPATH' ) || exit;

class Invalid_Field extends \InvalidArgumentException {

	public string $field;

	public function __construct( string $message, string $field ) {
		parent::__construct( $message );
		$this->field = $field;
	}
}

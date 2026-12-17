<?php
/**
 * Techmall regression (korak-r15-techmall.sh): the shop's two ACF fields, as Techmall has them.
 *
 * @package ConnectByCode
 */

add_action(
	'acf/init',
	static function (): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}

		acf_add_local_field_group(
			array(
				'key'      => 'group_cbc_techmall',
				'title'    => 'Podaci proizvoda',
				'fields'   => array(
					array( 'key' => 'field_cbc_tm_jamstvo', 'label' => 'Jamstvo', 'name' => 'jamstvo', 'type' => 'text' ),
					array( 'key' => 'field_cbc_tm_teh', 'label' => 'Tehničke karakteristike', 'name' => 'tehnicke_karakteristike', 'type' => 'wysiwyg' ),
				),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'product' ) ) ),
			)
		);
	}
);

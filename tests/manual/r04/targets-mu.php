<?php
/**
 * R04e, only in the isolated WordPress of korak-r04.sh (copied to its mu-plugins): what other plugins of
 * a shop register for products. An ACF field group (types with and without a write in Connect), product
 * meta (a public single value, a protected one, a list) and a taxonomy without an interface.
 *
 * @package ConnectByCode
 */

add_action(
	'acf/init',
	static function (): void {
		acf_add_local_field_group(
			array(
				'key'      => 'group_cbc_r04e',
				'title'    => 'Podaci R04e',
				'fields'   => array(
					array( 'key' => 'field_cbc_note', 'label' => 'Napomena', 'name' => 'cbc_note', 'type' => 'text' ),
					array( 'key' => 'field_cbc_power', 'label' => 'Snaga', 'name' => 'cbc_power', 'type' => 'number' ),
					array( 'key' => 'field_cbc_color', 'label' => 'Boja ACF', 'name' => 'cbc_color', 'type' => 'select', 'choices' => array( 'red' => 'Crvena', 'blue' => 'Plava' ) ),
					array( 'key' => 'field_cbc_many', 'label' => 'Više boja', 'name' => 'cbc_many', 'type' => 'select', 'multiple' => 1, 'choices' => array( 'red' => 'Crvena' ) ),
					array( 'key' => 'field_cbc_pics', 'label' => 'Galerija ACF', 'name' => 'cbc_pics', 'type' => 'gallery' ),
				),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'product' ) ) ),
			)
		);
	}
);

add_action(
	'init',
	static function (): void {
		register_post_meta( 'product', 'cbc_test_note', array( 'single' => true, 'type' => 'string', 'label' => 'Bilješka testa' ) );
		register_post_meta( 'product', 'cbc_test_count', array( 'single' => true, 'type' => 'integer', 'description' => 'Broj testa' ) );
		register_post_meta( 'product', '_cbc_hidden', array( 'single' => true, 'type' => 'string' ) );
		register_post_meta( 'product', 'cbc_list', array( 'single' => false, 'type' => 'string' ) );
		register_post_meta( 'product', 'cbc_object', array( 'single' => true, 'type' => 'object' ) );
		register_taxonomy( 'cbc_hidden_tax', 'product', array( 'public' => false, 'show_ui' => false ) );
	}
);

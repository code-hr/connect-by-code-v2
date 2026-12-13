<?php
/**
 * What the categories come from, in one compact line (tab Kategorije i marže, the wizard's step
 * Kategorije): the source and its levels, the sources of their hierarchy and display names
 * (Field_Map::category_setup()), and "Postavke": the same modal on both screens, "Postavke
 * kategorija" (partials/category-settings.php, category-settings.js). Nothing is configured here.
 *
 * @var array  $cbc_cat_setup Field_Map::category_setup(); empty in the wizard (wizard.js fills it from cbc_wizard_poll).
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_cat_setup = (array) ( $cbc_cat_setup ?? array() );
?>
<div class="catsetup<?php echo empty( $cbc_cat_setup ) || ! empty( $cbc_cat_setup['ok'] ) ? ' is-ok' : ' is-warn'; ?>" data-category-setup>
	<span class="catsetup__icon" aria-hidden="true"></span>
	<strong><?php echo esc_html__( 'Izvor kategorija', 'connect-by-code' ); ?></strong>
	<span class="catsetup__meta" data-category-setup-from><?php echo esc_html( $cbc_cat_setup['from'] ?? '' ); ?></span>
	<span class="catsetup__meta" data-category-setup-refs><?php echo esc_html( $cbc_cat_setup['refs'] ?? '' ); ?></span>
	<button type="button" class="btn btn--ghost btn--settings" aria-haspopup="dialog" data-catset-open><?php echo esc_html__( 'Postavke', 'connect-by-code' ); ?></button>
</div>

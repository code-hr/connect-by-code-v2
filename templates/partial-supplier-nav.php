<?php
/**
 * Tabovi na stranici dobavljača. Bez ispravnog profila otvaraju se samo Pregled i Postavke.
 *
 * @var string       $cbc_supplier_id
 * @var string       $cbc_supplier_tab
 * @var Profile|null $cbc_profile
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_Page;

defined( 'ABSPATH' ) || exit;
?>
<ul class="navigation">
	<?php
	foreach ( Supplier_Page::tabs() as $cbc_nav_slug => $cbc_nav_item ) :
		$cbc_nav_open = null !== $cbc_profile || in_array( $cbc_nav_slug, array( 'overview', 'settings' ), true );
		?>
	<li class="navigation__item<?php echo esc_attr( ( $cbc_supplier_tab === $cbc_nav_slug ? ' active' : '' ) . ( $cbc_nav_open ? '' : ' is-disabled' ) ); ?>">
		<?php if ( $cbc_nav_open ) : ?>
		<a href="<?php echo esc_url( Supplier_Page::url( $cbc_supplier_id, $cbc_nav_slug ) ); ?>">
		<?php else : ?>
		<span class="navigation__lock">
		<?php endif; ?>
			<span class="dashicons <?php echo esc_attr( $cbc_nav_item[0] ); ?>" aria-hidden="true"></span>
			<?php echo esc_html( $cbc_nav_item[1] ); ?>
		<?php echo $cbc_nav_open ? '</a>' : '</span>'; ?>
	</li>
	<?php endforeach; ?>
</ul>

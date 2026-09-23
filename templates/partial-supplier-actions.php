<?php
/**
 * Action cell: catalog sync, prices/stock sync, more dropdown.
 *
 * @var array<string, mixed> $cbc_row
 * @var bool                 $cbc_actions_nested  Inside another form (Sinkronizacija).
 * @var bool                 $cbc_actions_on_sync On the shop sync table.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Sync\Runner;

defined( 'ABSPATH' ) || exit;

$cbc_actions_id      = (int) ( $cbc_row['id'] ?? 0 );
$cbc_actions_name    = (string) ( $cbc_row['name'] ?? '' );
$cbc_actions_nested  = ! empty( $cbc_actions_nested );
$cbc_actions_on_sync = ! empty( $cbc_actions_on_sync );
$cbc_actions_ready   = Wizard_Controller::sync_readiness( $cbc_row );
$cbc_actions_paused  = ! empty( $cbc_actions_ready['paused'] );
$cbc_cat_running     = Runner::is_running( $cbc_row, 'catalog' );
$cbc_price_running   = Runner::is_running( $cbc_row, 'prices' );
$cbc_need_catalog    = ! Runner::prices_ready( $cbc_row );
$cbc_no_categories   = (bool) Runner::catalog_needs_categories_error( $cbc_row, 'catalog' );
$cbc_pair_busy       = $cbc_cat_running || $cbc_price_running;
$cbc_cat_lock        = $cbc_actions_paused || $cbc_pair_busy;
$cbc_price_lock      = $cbc_actions_paused || $cbc_pair_busy || $cbc_need_catalog;
$cbc_catalog_first   = Runner::catalog_first_message();
$cbc_base            = admin_url( 'admin.php?page=connect-by-code-supplier&id=' . $cbc_actions_id );
$cbc_delete_form_id  = 'cbc-delete-supplier-' . $cbc_actions_id;
$cbc_delete_label    = sprintf(
	/* translators: %s: supplier name */
	__( 'Trajno obrisati %s? Woo proizvodi se ne diraju.', 'connect-by-code' ),
	$cbc_actions_name
);
$cbc_paused_tip = __( 'Dobavljač je pauziran.', 'connect-by-code' );
$cbc_cat_tip    = $cbc_actions_paused
	? $cbc_paused_tip
	: ( $cbc_cat_running
		? __( 'Sinkronizacija kataloga je u tijeku.', 'connect-by-code' )
		: ( $cbc_price_running
			? __( 'Sinkronizacija cijena je u tijeku.', 'connect-by-code' )
			: __( 'Sinkroniziraj katalog', 'connect-by-code' ) ) );
$cbc_price_tip  = $cbc_actions_paused
	? $cbc_paused_tip
	: ( $cbc_need_catalog
		? $cbc_catalog_first
		: ( $cbc_price_running
			? __( 'Sinkronizacija cijena je u tijeku.', 'connect-by-code' )
			: ( $cbc_cat_running
				? __( 'Sinkronizacija kataloga je u tijeku.', 'connect-by-code' )
				: __( 'Sinkroniziraj cijene i zalihe', 'connect-by-code' ) ) ) );
$cbc_fourth_url = $cbc_actions_on_sync
	? admin_url( 'admin.php?page=connect-by-code-logs&supplier=' . $cbc_actions_id )
	: admin_url( 'admin.php?page=connect-by-code-sync' );
$cbc_fourth_lbl = $cbc_actions_on_sync
	? __( 'Logovi', 'connect-by-code' )
	: __( 'Sinkronizacija', 'connect-by-code' );
?>
<div class="cdc-table-actions">
	<span class="cdc-table-actions__hit" data-tooltip="<?php echo esc_attr( $cbc_cat_tip ); ?>">
		<button type="button"
			class="cdc-btn cdc-btn--ghost cdc-table-actions__btn<?php echo $cbc_cat_running ? ' is-running' : ''; ?>"
			data-cbc-sync-run="catalog"
			data-supplier-id="<?php echo esc_attr( (string) $cbc_actions_id ); ?>"
			<?php echo $cbc_actions_paused ? 'data-cbc-paused="1"' : ''; ?>
			<?php echo $cbc_no_categories ? 'data-cbc-no-categories="1"' : ''; ?>
			aria-label="<?php echo esc_attr( $cbc_cat_tip ); ?>"
			<?php disabled( $cbc_cat_lock ); ?>>
			<span class="dashicons dashicons-update" aria-hidden="true"></span>
		</button>
	</span>
	<span class="cdc-table-actions__hit" data-tooltip="<?php echo esc_attr( $cbc_price_tip ); ?>">
		<button type="button"
			class="cdc-btn cdc-btn--ghost cdc-table-actions__btn<?php echo $cbc_price_running ? ' is-running' : ''; ?>"
			data-cbc-sync-run="prices"
			data-supplier-id="<?php echo esc_attr( (string) $cbc_actions_id ); ?>"
			<?php echo $cbc_actions_paused ? 'data-cbc-paused="1"' : ''; ?>
			<?php echo $cbc_need_catalog ? 'data-cbc-need-catalog="1"' : ''; ?>
			aria-label="<?php echo esc_attr( $cbc_price_tip ); ?>"
			<?php disabled( $cbc_price_lock ); ?>>
			<span class="dashicons dashicons-tag" aria-hidden="true"></span>
		</button>
	</span>
	<div class="cdc-dropdown cdc-dropdown--icon">
		<button type="button" class="cdc-dropdown__trigger cdc-btn cdc-btn--ghost cdc-table-actions__btn"
			aria-haspopup="true" aria-expanded="false"
			aria-label="<?php echo esc_attr__( 'Više radnji', 'connect-by-code' ); ?>">
			<span class="dashicons dashicons-ellipsis" aria-hidden="true"></span>
		</button>
		<ul class="cdc-dropdown__menu" role="menu">
			<li>
				<a class="cdc-dropdown__option" role="menuitem" href="<?php echo esc_url( $cbc_base ); ?>">
					<?php echo esc_html__( 'Otvori dobavljača', 'connect-by-code' ); ?>
				</a>
			</li>
			<li>
				<a class="cdc-dropdown__option" role="menuitem" href="<?php echo esc_url( $cbc_base . '&tab=connection' ); ?>">
					<?php echo esc_html__( 'Uredi vezu', 'connect-by-code' ); ?>
				</a>
			</li>
			<li>
				<a class="cdc-dropdown__option" role="menuitem" href="<?php echo esc_url( $cbc_base . '&tab=categories' ); ?>">
					<?php echo esc_html__( 'Uredi mapiranja', 'connect-by-code' ); ?>
				</a>
			</li>
			<li>
				<a class="cdc-dropdown__option" role="menuitem" href="<?php echo esc_url( $cbc_fourth_url ); ?>">
					<?php echo esc_html( $cbc_fourth_lbl ); ?>
				</a>
			</li>
			<li>
				<button class="cdc-dropdown__option is-danger" type="submit" form="<?php echo esc_attr( $cbc_delete_form_id ); ?>"
					data-cdc-confirm-title="<?php echo esc_attr__( 'Obriši dobavljača', 'connect-by-code' ); ?>"
					data-cdc-confirm="<?php echo esc_attr( $cbc_delete_label ); ?>"
					data-cdc-confirm-ok="<?php echo esc_attr__( 'Obriši', 'connect-by-code' ); ?>"
					data-cdc-confirm-danger>
					<?php echo esc_html__( 'Obriši', 'connect-by-code' ); ?>
				</button>
			</li>
		</ul>
	</div>
</div>
<?php if ( ! $cbc_actions_nested ) : ?>
<form id="<?php echo esc_attr( $cbc_delete_form_id ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
	<input type="hidden" name="action" value="cbc_delete_supplier">
	<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
	<input type="hidden" name="cbc_supplier_id" value="<?php echo esc_attr( (string) $cbc_actions_id ); ?>">
</form>
<?php endif; ?>

<?php
/**
 * Dobavljač: the shell (header, tabs, alerts, progress) around one tab from single-supplier/.
 * Every tab is drawn on the server; its forms post to cbc_supplier_save (Supplier_Page::save).
 * Without a valid profile only Pregled, Raspored (pause and resume) and Postavke open.
 *
 * @var string        $cbc_supplier_id
 * @var string        $cbc_supplier_tab
 * @var array[]       $cbc_rows    Supplier_List::rows() of this supplier only.
 * @var Profile|null  $cbc_profile Null when the stored profile is not valid.
 * @var Rules|null    $cbc_rules
 * @var string        $cbc_saved   After a save: saved, rewrite (the content is written again), rules, preview,
 *                                 apply, adopt, or ''.
 * @var string        $cbc_error   Why the last save was refused, or ''.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Import\Rules;
use ConnectByCode\Migration\Gate;
use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

$cbc_row             = $cbc_rows[0];
$cbc_head_title      = $cbc_row['label'];
$cbc_head_subtitle   = __( 'Povezivanje, raspored, kategorije, marže i ponuda ovog dobavljača.', 'connect-by-code' );
$cbc_head_brand_logo = $cbc_row['logo'];
$cbc_post_url        = admin_url( 'admin-post.php' );
$cbc_hint            = static fn ( string $text ): string => '<button type="button" class="hint" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
$cbc_hidden          = static function ( string $section ) use ( $cbc_supplier_id ): void {
	echo '<input type="hidden" name="action" value="cbc_supplier_save" data-cbc-keep><input type="hidden" name="cbc_section" value="' . esc_attr( $section ) . '"><input type="hidden" name="cbc_supplier" value="' . esc_attr( $cbc_supplier_id ) . '">';
	wp_nonce_field( Admin::NONCE, 'cbc_nonce' );
};
// A margin (a share) as the percent the forms show.
$cbc_pct             = static fn( $v ): string => null === $v ? '' : rtrim( rtrim( number_format( (float) $v * 100, 2, '.', '' ), '0' ), '.' );
$cbc_open            = static fn ( string $tab ): bool => null !== $cbc_profile || in_array( $tab, array( 'summary', 'schedule', 'settings' ), true );
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, after pause or resume.
$cbc_done = sanitize_key( wp_unslash( $_GET['cbc_done'] ?? '' ) );

if ( ! $cbc_open( $cbc_supplier_tab ) ) {
	$cbc_supplier_tab = 'summary';
}

$cbc_alerts = array(
	array( 'error', $cbc_row['error'] ),
	array( 'error', $cbc_error ),
	Supplier_List::result_alert( $cbc_supplier_id ) ?? array( 'success', '' ),
	array(
		'success',
		array(
			''        => '',
			'rewrite' => __( 'Spremljeno. Promjena vrijedi za sve proizvode pri sljedećem uvozu sadržaja: po rasporedu ili odmah gumbom „Sadržaj kataloga” ili „Puni uvoz” na Pregledu.', 'connect-by-code' ),
			'rules'   => __( 'Spremljeno. Pravila vrijede od sljedećeg ciklusa uvoza; proizvode koji su već bez ponude mijenja tek „Primijeni” ispod.', 'connect-by-code' ),
			'preview' => __( 'Učinak je izračunan; ništa nije promijenjeno.', 'connect-by-code' ),
			'apply'   => __( 'Pravila se primjenjuju u pozadini. Rezultat se upisuje u Logove.', 'connect-by-code' ),
			'categories_setup' => __( 'Postavke kategorija su spremljene. Kategorije se lokalno obrađuju iz preuzetih datoteka, bez novog dohvata; stablo se osvježava kad obrada završi. Spremljene marže, kategorije trgovine i isključenja ostaju spremljeni.', 'connect-by-code' ),
			'adopt'   => __( 'Povezivanje je potvrđeno: proizvodi trgovine povezuju se u sljedećem ciklusu uvoza.', 'connect-by-code' ),
		)[ $cbc_saved ] ?? __( 'Spremljeno. Cijene i kategorije se preračunavaju u sljedećem ciklusu cijena i zaliha.', 'connect-by-code' ),
	),
	array( 'success', 'paused' === $cbc_done ? __( 'Dobavljač je pauziran: raspored je isključen.', 'connect-by-code' ) : ( 'resumed' === $cbc_done ? __( 'Dobavljač opet radi po rasporedu.', 'connect-by-code' ) : ( 'released' === $cbc_done ? __( 'Razlike su potvrđene. Raspored se uključuje zasebno, na kartici Raspored.', 'connect-by-code' ) : '' ) ) ),
	array( 'warning', implode( ' ', Gate::of( $cbc_supplier_id ) ) ),
);
?>
<div class="wrap cbc" data-cbc-root data-cbc-reload>
	<div class="supplier">
		<div class="container">
			<div class="supplier__inner">
				<?php include CBC_PATH . 'templates/partials/header.php'; ?>

				<hr class="wp-header-end">

				<ul class="supplier__tabs">
					<?php foreach ( Supplier_Page::tabs() as $cbc_tab => $cbc_label ) : ?>
					<li<?php echo $cbc_supplier_tab === $cbc_tab ? ' class="is-active"' : ''; ?>>
						<?php if ( $cbc_open( $cbc_tab ) ) : ?>
						<a class="supplier__tab supplier__tab--<?php echo esc_attr( $cbc_tab ); ?>" href="<?php echo esc_url( Supplier_Page::url( $cbc_supplier_id, $cbc_tab ) ); ?>" data-supplier-tab="<?php echo esc_attr( $cbc_tab ); ?>"<?php echo $cbc_supplier_tab === $cbc_tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $cbc_label ); ?></a>
						<?php else : ?>
						<span class="supplier__tab supplier__tab--<?php echo esc_attr( $cbc_tab ); ?> is-disabled" data-supplier-tab="<?php echo esc_attr( $cbc_tab ); ?>"><?php echo esc_html( $cbc_label ); ?></span>
						<?php endif; ?>
					</li>
					<?php endforeach; ?>
				</ul>

				<?php
				foreach ( $cbc_alerts as [ $cbc_alert_type, $cbc_alert_message ] ) {
					include CBC_PATH . 'templates/partials/alert.php';
				}
				?>
				<div data-cbc-save-error hidden></div>

				<?php if ( Gate::of( $cbc_supplier_id ) && current_user_can( Admin::ADMIN ) ) : ?>
				<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" class="panel__row">
					<input type="hidden" name="action" value="cbc_migration_release">
					<input type="hidden" name="cbc_supplier" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
					<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
					<button type="submit" class="btn btn--ghost"><?php echo esc_html__( 'Potvrđujem razlike i želim uključiti sinkronizaciju', 'connect-by-code' ); ?></button>
				</form>
				<?php endif; ?>
				<?php include CBC_PATH . 'templates/partials/progress.php'; ?>
				<?php include CBC_PATH . "templates/single-supplier/{$cbc_supplier_tab}.php"; ?>

				<?php include CBC_PATH . 'templates/partials/footer.php'; ?>
			</div>
		</div>
	</div>
</div>

<?php
/**
 * Dobavljači.
 *
 * @var list<array<string, mixed>>    $cbc_rows     Supplier_List::rows().
 * @var string                        $cbc_can_add  Why a supplier cannot be added now, or ''.
 * @var string[]                      $cbc_removing Suppliers being removed in the background.
 * @var array{0: string, 1: int}|null $cbc_done     Bulk action just done and how many suppliers.
 * @var array|false                   $cbc_result   Progress of the supplier whose manual run just ended.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\License\License;
use ConnectByCode\Support\Links;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = __( 'Dobavljači', 'connect-by-code' );
$cbc_head_subtitle = __( 'Povezani dobavljači, njihov raspored i stanje uvoza.', 'connect-by-code' );
$cbc_wizard_url    = Admin::url( Admin::NEW_PAGE );
$cbc_head_new_url  = '' === $cbc_can_add ? $cbc_wizard_url : '';
$cbc_done_texts    = array(
	/* translators: %s: number of suppliers */
	'added'   => __( 'Dobavljač je dodan (%s) i raspored je uključen. Ako si pokrenuo uvoz, napredak se vidi ispod.', 'connect-by-code' ),
	/* translators: %s: number of suppliers */
	'paused'  => __( 'Pauzirano dobavljača: %s. Raspored je isključen; uvoz pokrećeš ručno ili nastavkom rada.', 'connect-by-code' ),
	/* translators: %s: number of suppliers */
	'resumed' => __( 'Nastavljen rad dobavljača: %s. Raspored je uključen.', 'connect-by-code' ),
	/* translators: %s: number of suppliers */
	'deleted' => __( 'Obrisano dobavljača: %s. Njihovi proizvodi obrađuju se u pozadini.', 'connect-by-code' ),
);
?>
<div class="wrap">
    <?php include CBC_PATH . 'templates/partial-header.php'; ?>

    <?php
	if ( null !== $cbc_done ) {
		$cbc_notice_type    = 'success';
		$cbc_notice_message = sprintf( $cbc_done_texts[ $cbc_done[0] ], number_format_i18n( $cbc_done[1] ) );
		include CBC_PATH . 'templates/partial-notice.php';
	}

	if ( $cbc_result ) {
		$cbc_notice_type    = $cbc_result['ok'] ? 'success' : 'error';
		$cbc_notice_message = $cbc_result['result'];
		include CBC_PATH . 'templates/partial-notice.php';
	}

	if ( $cbc_removing ) {
		$cbc_notice_type    = 'info';
		/* translators: %s: supplier names */
		$cbc_notice_message = sprintf( __( 'Uklanjanje u tijeku: %s. Proizvodi se obrađuju u pozadini.', 'connect-by-code' ), implode( ', ', $cbc_removing ) );
		include CBC_PATH . 'templates/partial-notice.php';
	}
	?>

    <hr class="wp-header-end">

    <?php include CBC_PATH . 'templates/partial-import-progress.php'; ?>

<div class="cdc-new-suppliers">
        <div class="cdc-new-suppliers__item">
            <div class="cdc-new-suppliers__item-wrap">
                <span class="dashicons dashicons-plus-alt2"></span>
                <div class="cdc-new-suppliers__item-content">
                    <h3><?php echo esc_html__( 'Dodaj novog dobavljača', 'connect-by-code' ); ?></h3>
                    <p><?php echo esc_html__( 'Poveži novog dobavljača i proširi ponudu proizvoda.', 'connect-by-code' ); ?></p>
                </div>
            </div>

            <div class="cdc-new-suppliers__item-actions">
                <?php if ( '' === $cbc_can_add ) : ?>
                <a href="<?php echo esc_url( $cbc_wizard_url ); ?>" class="cdc-btn cdc-btn--primary">
                    <span class="dashicons dashicons-plus-alt2"></span>
                    <span><?php echo esc_html__( 'Dodaj dobavljača', 'connect-by-code' ); ?></span>
                </a>
                <?php else : ?>
                <button type="button" class="cdc-btn cdc-btn--primary" disabled aria-describedby="cbc-add-blocked">
                    <span class="dashicons dashicons-plus-alt2"></span>
                    <span><?php echo esc_html__( 'Dodaj dobavljača', 'connect-by-code' ); ?></span>
                </button>
                <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( License::is_active() ? Links::PRICING : License::page_url() ); ?>">
                    <?php echo esc_html( License::is_active() ? __( 'Prijeđi na veći plan', 'connect-by-code' ) : __( 'Licenca', 'connect-by-code' ) ); ?>
                </a>
                <?php endif; ?>
                <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( Links::SUPPLIERS ); ?>" target="_blank" rel="noopener noreferrer">
                    <?php echo esc_html__( 'Pogledaj podržane dobavljače', 'connect-by-code' ); ?>
                </a>
            </div>
            <?php if ( '' !== $cbc_can_add ) : ?>
            <p class="cdc-new-suppliers__note" id="cbc-add-blocked"><?php echo esc_html( $cbc_can_add ); ?></p>
            <?php endif; ?>
        </div>
        <div class="cdc-new-suppliers__item">
            <div class="cdc-new-suppliers__item-wrap">
                <span class="cbc-icon cbc-icon-book"></span>
                <div class="cdc-new-suppliers__item-content">
                    <h3><?php echo esc_html__( 'Vodič', 'connect-by-code' ); ?></h3>
                    <p><?php echo esc_html__( 'Detaljne upute za povezivanje i postavke dobavljača.', 'connect-by-code' ); ?></p>
                </div>
            </div>

            <div class="cdc-new-suppliers__item-actions">
                <a class="cdc-btn cdc-btn--ghost" href="<?php echo esc_url( Links::GUIDE ); ?>" target="_blank" rel="noopener noreferrer">
                    <span class="dashicons dashicons-media-document"></span>
                    <span><?php echo esc_html__( 'Pogledaj vodič', 'connect-by-code' ); ?></span>
                </a>
                <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( Links::CONTACT ); ?>" target="_blank" rel="noopener noreferrer">
                    <?php echo esc_html__( 'Otvori centar za podršku', 'connect-by-code' ); ?>
                </a>
            </div>

        </div>
    </div>


    <?php include CBC_PATH . 'templates/partial-suppliers-filter.php'; ?>


    <?php include CBC_PATH . 'templates/partial-suppliers-table.php'; ?>

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>

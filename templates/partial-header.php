<?php
/**
 * Shared admin header: logo, title, subtitle, actions.
 *
 * Varijable koje se postavljaju prije include-a:
 * @var string $cbc_head_title       Naslov stranice (obavezno)
 * @var string $cbc_head_subtitle    Podnaslov (opcionalno)
 * @var string $cbc_head_new_url     URL za "Novi dobavljač" gumb (opcionalno)
 * @var string $cbc_head_extra       Dodatni HTML u akcijama (opcionalno)
 * @var string $cbc_head_brand_logo  Logo desno umjesto Pomoć (opcionalno)
 * @var string $cbc_head_brand_alt   Alt tekst za brand logo (opcionalno)
 */

use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Support\Links;

defined( 'ABSPATH' ) || exit;

$cbc_head_title      = isset( $cbc_head_title )      ? (string) $cbc_head_title      : '';
$cbc_head_subtitle   = isset( $cbc_head_subtitle )   ? (string) $cbc_head_subtitle   : '';
$cbc_head_new_url    = isset( $cbc_head_new_url )    ? (string) $cbc_head_new_url    : '';
$cbc_head_extra      = isset( $cbc_head_extra )      ? (string) $cbc_head_extra      : '';
$cbc_head_brand_logo = isset( $cbc_head_brand_logo ) ? (string) $cbc_head_brand_logo : '';
$cbc_head_brand_alt  = isset( $cbc_head_brand_alt )  ? (string) $cbc_head_brand_alt  : $cbc_head_title;
?>
<header class="cdc-head">
    <a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code' ) ); ?>" class="cdc-head__logo">
        <img src="<?php echo esc_url( CBC_URL . 'assets/img/connect-logo.svg' ); ?>" alt="Connect by CODE.">
    </a>
    <div class="cdc-head__titles">
        <h1>
            <?php echo esc_html( $cbc_head_title ); ?>
        </h1>
        <?php if ( '' !== $cbc_head_subtitle ) : ?>
        <p><?php echo esc_html( $cbc_head_subtitle ); ?></p>
        <?php endif; ?>
    </div>
    <div class="cdc-head__actions">
        <?php if ( '' !== $cbc_head_brand_logo ) : ?>
        <img src="<?php echo esc_url( $cbc_head_brand_logo ); ?>" alt="<?php echo esc_attr( $cbc_head_brand_alt ); ?>"
            class="cdc-head__brand">
        <?php else : ?>
        <a class="cdc-btn cdc-btn--ghost" href="<?php echo esc_url( Links::CONTACT ); ?>" target="_blank" rel="noopener noreferrer">
            <span class="dashicons dashicons-editor-help"></span>
            Pomoć
        </a>
        <?php endif; ?>
        <?php if ( '' !== $cbc_head_extra ) : ?>
        <?php echo $cbc_head_extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
        <?php endif; ?>
        <?php if ( '' !== $cbc_head_new_url && Slots::free() ) : ?>
        <a class="cdc-btn cdc-btn--primary" href="<?php echo esc_url( $cbc_head_new_url ); ?>">
            <span class="dashicons dashicons-plus-alt2"></span>
            Novi dobavljač
        </a>
        <?php elseif ( '' !== $cbc_head_new_url ) : ?>
        <span class="cdc-head__full" tabindex="0" data-tooltip="<?php echo esc_attr__( 'Plan je popunjen. Za novog dobavljača pauziraj ili obriši jednog od postojećih, ili prijeđi na veći plan.', 'connect-by-code' ); ?>">
            <span class="cdc-btn cdc-btn--primary is-disabled" aria-disabled="true">
                <span class="dashicons dashicons-plus-alt2"></span>
                Novi dobavljač
            </span>
        </span>
        <?php endif; ?>
    </div>
</header>
<?php include CBC_PATH . 'templates/partial-slots.php'; ?>
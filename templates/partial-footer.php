<?php
/**
 * Shared plugin footer: docs and support.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<footer class="cdc-foot">
    <p>
        <span class="cdc-foot__icon">
            <img src="<?php echo esc_url( CBC_URL . 'assets/img/support.svg' ); ?>" alt="">
        </span>
        Trebate pomoć? Pogledajte dokumentaciju ili kontaktirajte podršku.
    </p>
    <div class="cdc-foot__actions">
        <button type="button" class="cdc-btn cdc-btn--ghost">
            <span class="dashicons dashicons-media-document"></span>
            Pogledaj dokumentaciju
        </button>
        <button type="button" class="cdc-btn cdc-btn--link">
            Kontaktiraj podršku
        </button>
    </div>
</footer>

<footer class="under-footer">
    <p>Copyright © 2026 Connect by CODE. • Verzija <?php echo CBC_VERSION; ?></p>
    <p>Hvala što koristite Connect by CODE. ❤️</p>

</footer>
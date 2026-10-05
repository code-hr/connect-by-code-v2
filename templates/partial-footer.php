<?php
/**
 * Shared plugin footer: docs and support.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Support\Links;

defined( 'ABSPATH' ) || exit;
?>
<footer class="cdc-foot">
    <p>
        <span class="cdc-foot__icon">
            <img src="<?php echo esc_url( CBC_URL . 'assets/img/support.svg' ); ?>" alt="">
        </span>
        Pogledajte vodič ili kontaktirajte podršku.
    </p>
    <div class="cdc-foot__actions">
        <a class="cdc-btn cdc-btn--ghost" href="<?php echo esc_url( Links::GUIDE ); ?>" target="_blank" rel="noopener noreferrer">
            <span class="dashicons dashicons-media-document"></span>
            Pogledaj vodič
        </a>
        <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( Links::CONTACT ); ?>" target="_blank" rel="noopener noreferrer">
            Kontaktiraj podršku
        </a>
    </div>
</footer>

<footer class="under-footer">
    <p>Copyright © 2026 Connect by CODE. • Verzija <?php echo CBC_VERSION; ?></p>
    <p>Hvala što koristite Connect by CODE. ❤️</p>

</footer>
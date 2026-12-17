<?php
/**
 * Wizard — Korak 2: Povezivanje.
 *
 * One credential block per ready supplier. Only the block of the step 1 choice is shown.
 * On the supplier page this is the Povezivanje tab, with that supplier only.
 *
 * @var list<array<string, mixed>> $cbc_suppliers
 * @var bool                       $cbc_tabs
 * @var string                     $cbc_supplier_tab
 * @var array<string, string>      $cbc_form Saved fields on the supplier page.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Credential_Renderer;
use ConnectByCode\Suppliers\Custom;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel step-2<?php echo 'connection' === $cbc_supplier_tab ? ' is-active' : ''; ?>" data-step="2" data-tab="connection">
    <div class="cdc-wizard-main">

        <div class="cdc-wizard-busy" id="cbc-wizard-busy" hidden>
            <div class="cdc-wizard-busy__card">
                <span class="cdc-wizard-busy__spinner" aria-hidden="true"></span>
                <p class="cdc-wizard-busy__status" id="cbc-wizard-busy-status" aria-live="polite">Šaljem podatke na server…</p>
                <div class="cdc-wizard-busy__progress">
                    <div class="cdc-overview__bar" aria-hidden="true">
                        <span class="cdc-overview__bar-fill" id="cbc-wizard-busy-fill" style="width:0%"></span>
                    </div>
                    <span class="cdc-wizard-busy__pct" id="cbc-wizard-busy-pct">0%</span>
                </div>
            </div>
        </div>

        <div class="cdc-notice cdc-notice--warning" id="cbc-connection-wait" role="status" style="display:none;">
            <span class="cdc-notice__icon dashicons dashicons-clock"></span>
            <p data-cbc-error-text></p>
            <details class="cdc-notice__detail" data-cbc-detail hidden>
                <summary><?php esc_html_e( 'Tehnički podaci', 'connect-by-code' ); ?></summary>
                <code data-cbc-detail-text></code>
                <button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm" data-cbc-detail-copy data-cbc-copied="<?php esc_attr_e( 'Kopirano', 'connect-by-code' ); ?>"><?php esc_html_e( 'Kopiraj', 'connect-by-code' ); ?></button>
            </details>
        </div>

        <div class="cdc-notice cdc-notice--error" id="cbc-connection-error" role="alert" style="display:none;">
            <span class="cdc-notice__icon dashicons dashicons-warning"></span>
            <p data-cbc-error-text></p>
            <details class="cdc-notice__detail" data-cbc-detail hidden>
                <summary><?php esc_html_e( 'Tehnički podaci', 'connect-by-code' ); ?></summary>
                <code data-cbc-detail-text></code>
                <button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm" data-cbc-detail-copy data-cbc-copied="<?php esc_attr_e( 'Kopirano', 'connect-by-code' ); ?>"><?php esc_html_e( 'Kopiraj', 'connect-by-code' ); ?></button>
            </details>
            <button type="button" class="cdc-notice__close" aria-label="Zatvori">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>

        <div class="cdc-notice cdc-notice--success" id="cbc-connection-success" role="status" style="display:none;">
            <span class="cdc-notice__icon dashicons dashicons-yes"></span>
            <p data-cbc-success-text></p>
            <button type="button" class="cdc-notice__close" aria-label="Zatvori">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>

        <div class="cdc-wizard-connect-head">
            <div>
                <h2>Podaci za povezivanje</h2>
                <?php if ( $cbc_tabs ) : ?>
                <p>Novi pristupni podaci zamjenjuju spremljene. Server odmah provjerava vezu, a odabir kategorija,
                    polja i marže ostaju kakvi jesu.</p>
                <?php else : ?>
                <p>Unesi pristupne podatke koje si dobio od dobavljača. Ako nisi siguran koje podatke
                    koristiti, javi se svom prodajnom predstavniku.</p>
                <?php endif; ?>
            </div>
            <?php foreach ( $cbc_suppliers as $cbc_supplier ) : ?>
                <?php if ( $cbc_supplier['ready'] && '' !== $cbc_supplier['logo'] ) : ?>
                <img src="<?php echo esc_url( Sources::logo_url( (string) $cbc_supplier['logo'] ) ); ?>"
                    alt="<?php echo esc_attr( $cbc_supplier['label'] ); ?>" class="cdc-wizard-connect-logo"
                    data-supplier-logo="<?php echo esc_attr( $cbc_supplier['id'] ); ?>" hidden>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>

        <?php foreach ( $cbc_suppliers as $cbc_supplier ) : ?>
            <?php if ( $cbc_supplier['ready'] ) : ?>
				<?php
				$cbc_is_custom  = Custom::is( (string) $cbc_supplier['id'] );
				$cbc_field_slug = $cbc_is_custom ? 'custom' : (string) $cbc_supplier['id'];
				$cbc_render     = $cbc_supplier;
				$cbc_values     = ! empty( $cbc_tabs ) && isset( $cbc_form ) && is_array( $cbc_form ) ? $cbc_form : array();

				if ( $cbc_is_custom ) {
					$cbc_render          = Custom::describe( 'custom' );
					$cbc_render['label'] = (string) $cbc_supplier['label'];
					$cbc_values          = Custom::form_values( (string) $cbc_supplier['id'], $cbc_values );
				}
				?>
            <div class="cdc-wizard-form cdc-wizard-creds" data-supplier-fields="<?php echo esc_attr( $cbc_field_slug ); ?>"
                data-supplier-label="<?php echo esc_attr( (string) $cbc_supplier['label'] ); ?>" hidden>
                <?php Credential_Renderer::render( $cbc_render, $cbc_values ); ?>
            </div>
            <?php endif; ?>
        <?php endforeach; ?>

        <?php if ( empty( $cbc_tabs ) ) : ?>
        <div class="cdc-wizard-form cdc-wizard-creds" data-supplier-fields="custom" data-supplier-label="Prilagođeno povezivanje" hidden>
            <?php Credential_Renderer::render( Custom::describe( 'custom' ), array() ); ?>
        </div>
        <?php endif; ?>
        <?php
		$cbc_show_keys = empty( $cbc_tabs );

		if ( ! $cbc_show_keys ) {
			foreach ( $cbc_suppliers as $cbc_keys_supplier ) {
				if ( \ConnectByCode\Suppliers\Custom::is( (string) $cbc_keys_supplier['id'] ) ) {
					$cbc_show_keys = true;
				}
			}
		}
		?>
        <?php if ( ! empty( $cbc_tabs ) && $cbc_show_keys ) : ?>
        <button type="button" class="cdc-btn cdc-btn--ghost" id="cbc-custom-keys-open" hidden>
            <?php echo esc_html__( 'Ključevi kataloga', 'connect-by-code' ); ?>
        </button>
        <?php endif; ?>
        <?php if ( $cbc_show_keys ) : ?>
        <dialog class="cdc-confirm cdc-confirm--keys" id="cbc-custom-keys" aria-labelledby="cbc-custom-keys-title">
            <div class="cdc-confirm-box">
                <button type="button" class="cdc-confirm-close" data-custom-keys-close aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
                    <span class="dashicons dashicons-no-alt"></span>
                </button>
                <div class="cdc-confirm-head">
                    <span class="cdc-confirm-icon dashicons dashicons-tag" aria-hidden="true"></span>
                    <h1 id="cbc-custom-keys-title" class="cdc-confirm-title"><?php echo esc_html__( 'Ključevi kataloga', 'connect-by-code' ); ?></h1>
                </div>
                <p class="cdc-confirm-text" id="cbc-custom-keys-count"></p>
                <div class="cdc-custom-keys__fields" id="cbc-custom-keys-fields"></div>
                <div class="cdc-confirm-actions">
                    <button type="button" class="cdc-btn cdc-btn--ghost" id="cbc-custom-keys-preview" hidden><?php echo esc_html__( 'Pogledaj katalog', 'connect-by-code' ); ?></button>
                    <button type="button" class="cdc-btn cdc-btn--ghost" data-custom-keys-close><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
                    <button type="button" class="cdc-btn cdc-btn--primary" data-wizard="custom-keys" disabled><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?></button>
                </div>
            </div>
        </dialog>
        <?php endif; ?>

        <?php
        if ( $cbc_tabs ) :
            $cbc_tab_action = 'connect';
            include CBC_PATH . 'templates/wizard/partial-tab-footer.php';
        else :
            ?>
        <div class="cdc-wizard-footer">
            <div class="cdc-wizard-footer__step" data-footer-step="2">
                <button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
                    <span class="dashicons dashicons-arrow-left-alt"></span>
                    Nazad
                </button>
                <button type="button" class="cdc-btn cdc-btn--primary" data-wizard="connect">
                    <span class="dashicons dashicons-admin-links"></span>
                    Poveži
                </button>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <aside class="cdc-wizard-sidebar">
        <div class="cdc-help-box is-safe">
            <div class="cdc-help-box__head">
                <span class="dashicons dashicons-shield"></span>
                <strong>Sigurna veza</strong>
            </div>
            <p>Pristupni podaci ostaju u ovoj trgovini. Čuvaju se šifrirani
                i služe samo za preuzimanje kataloga, cijena i zaliha od tvog dobavljača.</p>
        </div>

        <div class="cdc-help-box">
            <div class="cdc-help-box__head">
                <span class="dashicons dashicons-media-document"></span>
                <strong>Upute</strong>
            </div>
            <?php foreach ( $cbc_suppliers as $cbc_supplier ) : ?>
                <?php if ( $cbc_supplier['ready'] ) : ?>
                <ol class="cdc-help-box__list" data-supplier-help="<?php echo esc_attr( $cbc_supplier['id'] ); ?>" hidden>
                    <?php if ( $cbc_tabs ) : ?>
                        <?php foreach ( array_slice( $cbc_supplier['steps'], 0, -1 ) as $cbc_step ) : ?>
                        <li><?php echo esc_html( $cbc_step ); ?></li>
                        <?php endforeach; ?>
                    <li>Kad je veza u redu, server s novim podacima osvježava katalog, cijene i zalihe.</li>
                    <?php elseif ( array() !== $cbc_supplier['steps'] ) : ?>
                        <?php foreach ( $cbc_supplier['steps'] as $cbc_step ) : ?>
                        <li><?php echo esc_html( $cbc_step ); ?></li>
                        <?php endforeach; ?>
                    <?php else : ?>
                    <li>Upiši pristupne podatke koje ti je dao dobavljač.</li>
                    <li>Klikni „Poveži”. Server odmah provjerava vezu s dobavljačem.</li>
                    <li>Kad je veza uspostavljena, slijedi odabir kategorija.</li>
                    <?php endif; ?>
                </ol>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ( empty( $cbc_tabs ) ) : ?>
                <ol class="cdc-help-box__list" data-supplier-help="custom" hidden>
                    <?php foreach ( Custom::describe( 'custom' )['steps'] as $cbc_step ) : ?>
                    <li><?php echo esc_html( $cbc_step ); ?></li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </div>
    </aside>
</div>
<?php if ( ! empty( $cbc_show_keys ) ) : ?>
<dialog class="cdc-confirm cdc-confirm--preview" id="cbc-catalog-preview" aria-labelledby="cbc-catalog-preview-title">
    <div class="cdc-confirm-box">
        <button type="button" class="cdc-confirm-close" data-catalog-preview-close aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
            <span class="dashicons dashicons-no-alt"></span>
        </button>
        <div class="cdc-confirm-head">
            <span class="cdc-confirm-icon dashicons dashicons-media-spreadsheet" aria-hidden="true"></span>
            <h1 id="cbc-catalog-preview-title" class="cdc-confirm-title"><?php echo esc_html__( 'Pregled kataloga', 'connect-by-code' ); ?></h1>
        </div>
        <p class="cdc-confirm-text"><?php echo esc_html__( 'Jedan artikl iz kataloga, sa svim ključevima.', 'connect-by-code' ); ?></p>
        <div class="cdc-catalog-preview__scroll">
            <table>
                <thead>
                    <tr>
                        <th scope="col"><?php echo esc_html__( 'Ključ', 'connect-by-code' ); ?></th>
                        <th scope="col"><?php echo esc_html__( 'Vrijednost', 'connect-by-code' ); ?></th>
                    </tr>
                </thead>
                <tbody id="cbc-catalog-preview-rows"></tbody>
            </table>
        </div>
        <div class="cdc-confirm-actions">
            <button type="button" class="cdc-btn cdc-btn--primary" data-catalog-preview-close><?php echo esc_html__( 'Zatvori', 'connect-by-code' ); ?></button>
        </div>
    </div>
</dialog>
<dialog class="cdc-confirm cdc-confirm--preview" id="cbc-variation-map" aria-labelledby="cbc-variation-map-title">
    <div class="cdc-confirm-box">
        <button type="button" class="cdc-confirm-close" data-variation-cancel aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
            <span class="dashicons dashicons-no-alt"></span>
        </button>
        <div class="cdc-confirm-head">
            <span class="cdc-confirm-icon dashicons dashicons-networking" aria-hidden="true"></span>
            <h1 id="cbc-variation-map-title" class="cdc-confirm-title"><?php echo esc_html__( 'Izvedbe', 'connect-by-code' ); ?></h1>
        </div>
        <p class="cdc-confirm-text" id="cbc-variation-map-text"></p>
        <div class="cdc-catalog-preview__scroll">
            <table>
                <thead>
                    <tr>
                        <th scope="col"><?php echo esc_html__( 'Ključ', 'connect-by-code' ); ?></th>
                        <th scope="col"><?php echo esc_html__( 'Primjer', 'connect-by-code' ); ?></th>
                        <th scope="col"><?php echo esc_html__( 'Uloga', 'connect-by-code' ); ?></th>
                    </tr>
                </thead>
                <tbody id="cbc-variation-map-rows"></tbody>
            </table>
        </div>
        <div class="cdc-variation-fallback">
            <span><?php echo esc_html__( 'Šifra roditelja kad artikl nema SKU', 'connect-by-code' ); ?></span>
            <div class="cdc-dropdown is-empty" id="cbc-variation-fallback" data-variation-fallback data-value="">
                <button type="button" class="cdc-dropdown__trigger is-empty" aria-haspopup="listbox" aria-expanded="false">
                    <span class="cdc-dropdown__trigger-text"><?php echo esc_html__( '— Ne preuzimaj —', 'connect-by-code' ); ?></span>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
                </button>
                <ul class="cdc-dropdown__menu" role="listbox"></ul>
            </div>
        </div>
        <p class="cdc-confirm-text" id="cbc-variation-map-error" hidden></p>
        <div class="cdc-confirm-actions">
            <button type="button" class="cdc-btn cdc-btn--ghost" data-variation-cancel><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
            <button type="button" class="cdc-btn cdc-btn--primary" data-variation-save><?php echo esc_html__( 'Spremi', 'connect-by-code' ); ?></button>
        </div>
    </div>
</dialog>
<?php endif; ?>

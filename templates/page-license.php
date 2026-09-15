<?php
/**
 * Licenca — hardkodirana stranica (aktivna licenca view).
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Upravljanje licencom';
$cbc_head_subtitle = 'Aktiviraj svoju CODE Connect licencu za automatske sinkronizacije i podršku.';
$cbc_head_new_url  = '';
?>
<div class="wrap cdc-license">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<hr class="wp-header-end">

	<div class="cdc-license__row">
		<section class="cdc-license__card">
			<h2>Informacije o licenci</h2>
			<ul class="cdc-license__facts">
				<li>
					<span class="dashicons dashicons-yes-alt"></span>
					<span>Status</span>
					<strong class="cdc-license__badge">Aktivna</strong>
				</li>
				<li class="cdc-license__fact-key">
					<span class="dashicons dashicons-admin-network"></span>
					<span>Ključ</span>
					<div class="cdc-license__key">
						<input class="cdc-license__key-reveal screen-reader-text" type="checkbox" id="cdc-license-key-reveal">
						<input class="cdc-license__key-input cdc-license__key-input--masked" type="text"
							value="CC-XXXX-XXXX-XXXX" readonly autocomplete="off" spellcheck="false"
							tabindex="-1" aria-hidden="true" aria-label="Licencni ključ">
						<input class="cdc-license__key-input cdc-license__key-input--full" type="text"
							value="CC-1234-5678-ABCD" readonly autocomplete="off" spellcheck="false"
							aria-label="Licencni ključ">
						<label class="cdc-license__key-toggle" for="cdc-license-key-reveal">
							<span class="dashicons dashicons-hidden" aria-hidden="true"></span>
							<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
						</label>
					</div>
				</li>
				<li>
					<span class="dashicons dashicons-tag"></span>
					<span>Tip licence</span>
					<strong>
						Pro
						<span class="cdc-license__popular">Most popular</span>
					</strong>
				</li>
				<li>
					<span class="dashicons dashicons-calendar-alt"></span>
					<span>Ističe</span>
					<strong>1. siječnja 2026.</strong>
				</li>
				<li>
					<span class="dashicons dashicons-admin-site-alt3"></span>
					<span>Web stranica</span>
					<strong>myshop.hr</strong>
				</li>
				<li>
					<span class="dashicons dashicons-clock"></span>
					<span>Aktivirano</span>
					<strong>1. siječnja 2025.</strong>
				</li>
			</ul>
			<ul class="cdc-license__usage">
				<li>
					<span>Webshopovi</span>
					<strong>1 / 1</strong>
				</li>
				<li>
					<span>SKU</span>
					<strong>12.483 / bez limita</strong>
				</li>
				<li>
					<span>Dobavljači</span>
					<strong>3 / 5</strong>
				</li>
			</ul>
			<div class="cdc-license__card-actions">
				<a class="cdc-btn cdc-btn--ghost" href="#">
					<span class="dashicons dashicons-update"></span>
					Promijeni licencu
				</a>
				<button class="cdc-btn cdc-btn--link" type="button">
					Ukloni licencu
				</button>
			</div>
		</section>

		<section class="cdc-license__card">
			<h2>Vaša licenca uključuje</h2>
			<ul class="cdc-license__includes">
				<li>
					<span class="cdc-license__check dashicons dashicons-yes"></span>
					Sinkronizacija kataloga, cijena i zaliha
				</li>
				<li>
					<span class="cdc-license__check dashicons dashicons-yes"></span>
					Mapiranje polja i kategorija
				</li>
				<li>
					<span class="cdc-license__check dashicons dashicons-yes"></span>
					Automatske periodičke sinkronizacije
				</li>
				<li>
					<span class="cdc-license__check dashicons dashicons-yes"></span>
					Pristup svim konektorima
				</li>
				<li>
					<span class="cdc-license__check dashicons dashicons-yes"></span>
					Prioritetna podrška
				</li>
			</ul>
			<button type="button" class="cdc-btn cdc-btn--primary cdc-btn--block">
				<span class="dashicons dashicons-admin-network"></span>
				Upravljaj licencom
			</button>
		</section>
	</div>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>

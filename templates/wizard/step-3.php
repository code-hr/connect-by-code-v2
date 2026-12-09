<?php
/**
 * Step 3: field mapping of every source (partials/field-map.php), filled in from the template or,
 * for an own source, from detection. Every field can be changed; the preview reads the kept sample.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wizard__panel wizard__panel--aside" data-step="3" data-wizard-panel>
	<div class="wizard__main">
		<div class="wizard__box">
			<div class="intro intro--tag">
				<div>
					<h2><?php echo esc_html__( 'Mapiranje polja', 'connect-by-code' ); ?></h2>
					<p><?php echo esc_html__( 'Za svako polje trgovine odaberi polje iz feeda. Obavezno: šifra u svakom izvoru, te naziv, nabavna cijena i zaliha ili dostupnost.', 'connect-by-code' ); ?></p>
				</div>
			</div>

			<div class="alert" role="status" data-wizard-template-note hidden>
				<span class="alert__icon" aria-hidden="true"></span>
				<p><?php echo esc_html__( 'Polja su povezana prema predlošku. Provjeri ih u pregledu i promijeni ono što ne odgovara.', 'connect-by-code' ); ?></p>
			</div>

			<?php include CBC_PATH . 'templates/partials/field-map.php'; ?>

			<h3><?php echo esc_html__( 'Pregled s ovim mapiranjem', 'connect-by-code' ); ?></h3>
			<div data-wizard-preview></div>
		</div>

		<div class="wizard__footer">
			<button type="button" class="btn btn--ghost btn--back" data-wizard="back"><?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
			<div class="wizard__actions">
				<button type="button" class="btn btn--primary btn--next" data-wizard="next"><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?></button>
				<button type="button" class="btn btn--ghost btn--update" data-wizard="preview"><?php echo esc_html__( 'Osvježi pregled', 'connect-by-code' ); ?></button>
			</div>
		</div>
	</div>

	<aside class="wizard__aside">
		<div class="tip">
			<h3><?php echo esc_html__( 'Prijedlog mapiranja', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Plugin samo predlaže: predložak ili nazivi i primjeri vrijednosti. "Prema predlošku" znači pravilo s pretvorbom (npr. sufiks šifre ili adresa slika); zadrži ga ili odaberi drugo polje.', 'connect-by-code' ); ?></p>
		</div>
		<div class="tip tip--yes">
			<h3><?php echo esc_html__( 'Pretvorbe', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Kategorija: znak koji razdvaja razine (npr. "Računala > Laptopi"). Zaliha: broj komada, ili vrijednosti koje znače na zalihi, odvojene zarezom; * zamjenjuje bilo koji tekst. MPC: s PDV-om ili bez.', 'connect-by-code' ); ?></p>
		</div>
	</aside>
</section>

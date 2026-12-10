<?php
/**
 * Step 3: field mapping of every source (partials/field-map.php), filled in from the template or,
 * for an own source, from detection. Every key can be changed.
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
					<p><?php echo esc_html__( 'Za svaki ključ iz feeda odaberi kako se uvozi. Obavezno: šifra u glavnom izvoru, te naziv, nabavna cijena i zaliha u barem jednom izvoru.', 'connect-by-code' ); ?></p>
				</div>
			</div>

			<div class="alert" role="status" data-wizard-template-note hidden>
				<span class="alert__icon" aria-hidden="true"></span>
				<p><?php echo esc_html__( 'Polja su povezana prema predlošku.', 'connect-by-code' ); ?></p>
			</div>

			<?php include CBC_PATH . 'templates/partials/field-map.php'; ?>
		</div>

		<div class="wizard__footer">
			<button type="button" class="btn btn--ghost btn--back" data-wizard="back"><?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
			<div class="wizard__actions">
				<button type="button" class="btn btn--primary btn--next" data-wizard="next"><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?></button>
			</div>
		</div>
	</div>

	<aside class="wizard__aside">
		<div class="tip">
			<h3><?php echo esc_html__( 'Prijedlog mapiranja', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Plugin samo predlaže: predložak ili nazivi i primjeri vrijednosti. Svaka opcija ide na jedan ključ, osim Slike i Svojstva. Izbor s oznakom "prema predlošku" je pravilo s pretvorbom (npr. sufiks šifre ili adresa slika); zadrži ga ili odaberi drugo. Ostali izvori spajaju se s glavnim po ključu koji je šifra proizvoda.', 'connect-by-code' ); ?></p>
		</div>
		<div class="tip tip--yes">
			<h3><?php echo esc_html__( 'Pretvorbe', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Pojavljuju se ispod izbora. Kategorija: znak koji razdvaja razine (npr. "Računala > Laptopi"). Zaliha: broj komada, ili vrijednosti koje znače na zalihi, odvojene zarezom; * zamjenjuje bilo koji tekst. Preporučena cijena: s PDV-om ili bez.', 'connect-by-code' ); ?></p>
		</div>
	</aside>
</section>

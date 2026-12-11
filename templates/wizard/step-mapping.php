<?php
/**
 * Step mapping: field mapping of every source (partials/field-map.php), filled in from the template or,
 * for an own source, from detection. Every key can be changed.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wizard__panel wizard__panel--aside" data-step="mapping" data-wizard-panel>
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
				<p><?php echo esc_html__( 'Početni prijedlog dolazi iz predloška. Svaki izbor možeš promijeniti.', 'connect-by-code' ); ?></p>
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
			<p><?php echo esc_html__( 'Plugin samo predlaže: iz predloška, ili po nazivima i primjerima vrijednosti. Za svaki ključ odabereš u koje se polje proizvoda uvozi. Svako polje puni se iz jednog ključa cijelog dobavljača; više ključeva primaju samo galerija, oznake i svojstva. Isti ključ možeš uvesti u više polja.', 'connect-by-code' ); ?></p>
		</div>
		<div class="tip tip--yes">
			<h3><?php echo esc_html__( 'Više izvora', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Svaki dodatni izvor povezuje se s glavnim preko identifikatora proizvoda: ključa čije su vrijednosti šifre proizvoda glavnog izvora. Kategorije se postavljaju u sljedećem koraku.', 'connect-by-code' ); ?></p>
		</div>
	</aside>
</section>

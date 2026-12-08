<?php
/**
 * Step 3: field mapping of an own source. The suggestion comes from detection; a template skips it.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wizard__panel wizard__panel--aside" data-step="3" data-wizard-panel>
	<div class="wizard__main">
		<div class="wizard__box">
			<div class="wizard__intro">
				<div>
					<h2><?php echo esc_html__( 'Mapiranje polja', 'connect-by-code' ); ?></h2>
					<p><?php echo esc_html__( 'Za svako polje iz feeda odaberi što puni u trgovini. Prijedlog je složen prema nazivima polja. Obavezno: šifra, naziv, nabavna cijena i zaliha ili dostupnost.', 'connect-by-code' ); ?></p>
				</div>
			</div>

			<table class="table wizard__mapping">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Polje u feedu', 'connect-by-code' ); ?></th>
						<th class="wizard__values"><?php echo esc_html__( 'Primjeri vrijednosti', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Popunjeno', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Puni u trgovini', 'connect-by-code' ); ?></th>
					</tr>
				</thead>
				<tbody data-wizard-fields></tbody>
			</table>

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
		<div class="wizard__tip wizard__tip--lightbulb">
			<h3><?php echo esc_html__( 'Prijedlog mapiranja', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Polja su povezana prema nazivima i primjerima vrijednosti. Provjeri prijedlog u pregledu ispod tablice i promijeni ono što ne odgovara.', 'connect-by-code' ); ?></p>
		</div>
		<div class="wizard__tip wizard__tip--yes">
			<h3><?php echo esc_html__( 'Obavezna polja', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Šifra, naziv i nabavna cijena, te zaliha u komadima ili dostupnost (da/ne). Ostala polja su neobavezna; slike i opisi stižu s uvozom sadržaja.', 'connect-by-code' ); ?></p>
		</div>
	</aside>
</section>

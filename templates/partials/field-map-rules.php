<?php
/**
 * The rules of one mapping (Record_Rules), opened with the gear of its row (field-map.js clones this
 * template under the row, fills it from the row's data-fieldmap-records and reads it back): Filtriranje
 * (all or any of the conditions: key, operator, value), Grupiranje (keys, and what a record without
 * a value of one does), Sortiranje (key, text / number / product of two keys, direction), Odabir
 * zapisa (all, first, last, first N; first or first N of each group only with grouping), Uklanjanje
 * duplikata (lists only) and Pregledaj rezultat (the example product only, read only). Only what the
 * choices need is shown; a hidden field is disabled.
 *
 * @var array<string, string> $cbc_rule_keys The source's keys: path => name.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Record_Rules;

defined( 'ABSPATH' ) || exit;

$cbc_ops = array(
	__( 'Tekst', 'connect-by-code' )    => array(
		'eq'           => __( 'jednako', 'connect-by-code' ),
		'ne'           => __( 'nije jednako', 'connect-by-code' ),
		'contains'     => __( 'sadrži', 'connect-by-code' ),
		'not_contains' => __( 'ne sadrži', 'connect-by-code' ),
		'starts'       => __( 'počinje s', 'connect-by-code' ),
		'ends'         => __( 'završava s', 'connect-by-code' ),
	),
	__( 'Broj', 'connect-by-code' )     => array(
		'gt'     => __( 'veće od', 'connect-by-code' ),
		'gte'    => __( 'veće ili jednako', 'connect-by-code' ),
		'lt'     => __( 'manje od', 'connect-by-code' ),
		'lte'    => __( 'manje ili jednako', 'connect-by-code' ),
		'num_eq' => __( 'jednako (broj)', 'connect-by-code' ),
		'num_ne' => __( 'nije jednako (broj)', 'connect-by-code' ),
	),
	__( 'Popis i prazno', 'connect-by-code' ) => array(
		'in'        => __( 'jedna od vrijednosti', 'connect-by-code' ),
		'not_in'    => __( 'nijedna od vrijednosti', 'connect-by-code' ),
		'empty'     => __( 'prazno ili nema ključa', 'connect-by-code' ),
		'not_empty' => __( 'nije prazno', 'connect-by-code' ),
	),
);

// A menu of the source's keys (the plugin's dropdown, with a search over 10 keys).
$cbc_key_menu = static function ( string $attr, string $label ) use ( $cbc_rule_keys ): void {
	?>
	<select <?php echo esc_attr( $attr ); ?> aria-label="<?php echo esc_attr( $label ); ?>" disabled>
		<?php foreach ( $cbc_rule_keys as $cbc_path => $cbc_name ) : ?>
		<option value="<?php echo esc_attr( (string) $cbc_path ); ?>"><?php echo esc_html( $cbc_name ); ?></option>
		<?php endforeach; ?>
	</select>
	<?php
};
?>
<tr data-fieldmap-panel data-fieldmap-template hidden>
	<td colspan="3">
		<div class="fieldmap__panel">
			<p class="fieldmap__meta"><?php echo esc_html__( 'Pravila obrade biraju koje zapise proizvoda koristi samo ovo mapiranje (npr. kad proizvod ima više redaka). Ostala mapiranja, identifikator i povezivanje izvora i dalje čitaju sve zapise. Bez pravila vrijedi uobičajeni uvoz.', 'connect-by-code' ); ?></p>

			<fieldset class="fieldmap__part">
				<legend><?php echo esc_html__( 'Filtriranje', 'connect-by-code' ); ?></legend>
				<label class="fieldmap__pick">
					<span><?php echo esc_html__( 'Zapis se koristi kad vrijedi', 'connect-by-code' ); ?></span>
					<select data-rules-match disabled>
						<option value="all"><?php echo esc_html__( 'svaki uvjet (I)', 'connect-by-code' ); ?></option>
						<option value="any"><?php echo esc_html__( 'barem jedan uvjet (ILI)', 'connect-by-code' ); ?></option>
					</select>
				</label>
				<table class="table fieldmap__rules fieldmap__rules--filter">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Ključ', 'connect-by-code' ); ?></th>
							<th><?php echo esc_html__( 'Operator', 'connect-by-code' ); ?></th>
							<th><?php echo esc_html__( 'Vrijednost', 'connect-by-code' ); ?></th>
							<th><?php echo esc_html__( 'Radnja', 'connect-by-code' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr data-rules-when data-fieldmap-template hidden>
							<td><?php $cbc_key_menu( 'data-rules-key', __( 'Ključ', 'connect-by-code' ) ); ?></td>
							<td>
								<select data-rules-op aria-label="<?php echo esc_attr__( 'Operator', 'connect-by-code' ); ?>" disabled>
									<?php foreach ( $cbc_ops as $cbc_group => $cbc_list ) : ?>
									<optgroup label="<?php echo esc_attr( $cbc_group ); ?>">
										<?php foreach ( $cbc_list as $cbc_op => $cbc_label ) : ?>
										<option value="<?php echo esc_attr( $cbc_op ); ?>"><?php echo esc_html( $cbc_label ); ?></option>
										<?php endforeach; ?>
									</optgroup>
									<?php endforeach; ?>
								</select>
							</td>
							<td><input type="text" data-rules-value aria-label="<?php echo esc_attr__( 'Vrijednost', 'connect-by-code' ); ?>" data-rules-hint-list="<?php echo esc_attr__( 'vrijednosti odvojene zarezom', 'connect-by-code' ); ?>" disabled></td>
							<td><button type="button" class="btn btn--ghost btn--icon btn--trash" aria-label="<?php echo esc_attr__( 'Ukloni uvjet', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Ukloni uvjet', 'connect-by-code' ); ?>" data-rules-remove></button></td>
						</tr>
					</tbody>
				</table>
				<p class="fieldmap__add"><button type="button" class="btn btn--ghost btn--plus" data-rules-add="when"><?php echo esc_html__( 'Dodaj uvjet', 'connect-by-code' ); ?></button></p>
			</fieldset>

			<fieldset class="fieldmap__part">
				<legend><?php echo esc_html__( 'Grupiranje', 'connect-by-code' ); ?></legend>
				<label class="toggle"><input type="checkbox" data-rules-group disabled><span></span><?php echo esc_html__( 'Grupiraj zapise proizvoda po ključevima', 'connect-by-code' ); ?></label>
				<div class="fieldmap__part-body" data-rules-group-box hidden>
					<table class="table fieldmap__rules">
						<thead>
							<tr>
								<th><?php echo esc_html__( 'Ključ grupiranja', 'connect-by-code' ); ?></th>
								<th><?php echo esc_html__( 'Radnja', 'connect-by-code' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<tr data-rules-by data-fieldmap-template hidden>
								<td><?php $cbc_key_menu( 'data-rules-key', __( 'Ključ grupiranja', 'connect-by-code' ) ); ?></td>
								<td><button type="button" class="btn btn--ghost btn--icon btn--trash" aria-label="<?php echo esc_attr__( 'Ukloni ključ', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Ukloni ključ', 'connect-by-code' ); ?>" data-rules-remove></button></td>
							</tr>
						</tbody>
					</table>
					<p class="fieldmap__add"><button type="button" class="btn btn--ghost btn--plus" data-rules-add="by"><?php echo esc_html__( 'Dodaj ključ', 'connect-by-code' ); ?></button></p>
					<label class="fieldmap__pick">
						<span><?php echo esc_html__( 'Zapis bez vrijednosti ključa', 'connect-by-code' ); ?></span>
						<select data-rules-empty disabled>
							<option value="keep"><?php echo esc_html__( 'zadrži kao zasebnu grupu', 'connect-by-code' ); ?></option>
							<option value="skip"><?php echo esc_html__( 'preskoči', 'connect-by-code' ); ?></option>
						</select>
					</label>
				</div>
			</fieldset>

			<fieldset class="fieldmap__part">
				<legend><?php echo esc_html__( 'Sortiranje', 'connect-by-code' ); ?></legend>
				<table class="table fieldmap__rules fieldmap__rules--sort">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Ključ', 'connect-by-code' ); ?></th>
							<th><?php echo esc_html__( 'Vrsta', 'connect-by-code' ); ?></th>
							<th><?php echo esc_html__( 'Puta ključ', 'connect-by-code' ); ?></th>
							<th><?php echo esc_html__( 'Smjer', 'connect-by-code' ); ?></th>
							<th><?php echo esc_html__( 'Radnja', 'connect-by-code' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr data-rules-sort data-fieldmap-template hidden>
							<td><?php $cbc_key_menu( 'data-rules-key', __( 'Ključ', 'connect-by-code' ) ); ?></td>
							<td>
								<select data-rules-type aria-label="<?php echo esc_attr__( 'Vrsta', 'connect-by-code' ); ?>" disabled>
									<option value="text"><?php echo esc_html__( 'tekst', 'connect-by-code' ); ?></option>
									<option value="number"><?php echo esc_html__( 'broj', 'connect-by-code' ); ?></option>
									<option value="product"><?php echo esc_html__( 'umnožak dvaju ključeva', 'connect-by-code' ); ?></option>
								</select>
							</td>
							<td data-rules-by-cell><?php $cbc_key_menu( 'data-rules-times', __( 'Puta ključ', 'connect-by-code' ) ); ?></td>
							<td>
								<select data-rules-dir aria-label="<?php echo esc_attr__( 'Smjer', 'connect-by-code' ); ?>" disabled>
									<option value="asc"><?php echo esc_html__( 'uzlazno', 'connect-by-code' ); ?></option>
									<option value="desc"><?php echo esc_html__( 'silazno', 'connect-by-code' ); ?></option>
								</select>
							</td>
							<td><button type="button" class="btn btn--ghost btn--icon btn--trash" aria-label="<?php echo esc_attr__( 'Ukloni kriterij', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Ukloni kriterij', 'connect-by-code' ); ?>" data-rules-remove></button></td>
						</tr>
					</tbody>
				</table>
				<p class="fieldmap__add"><button type="button" class="btn btn--ghost btn--plus" data-rules-add="sort"><?php echo esc_html__( 'Dodaj kriterij', 'connect-by-code' ); ?></button></p>
				<p class="fieldmap__meta"><?php echo esc_html__( 'Neispravni, prazni i nedostajući brojevi uvijek su na kraju. Kod jednakih vrijednosti redoslijed je uvijek isti, neovisno o redoslijedu zapisa u datoteci.', 'connect-by-code' ); ?></p>
			</fieldset>

			<fieldset class="fieldmap__part">
				<legend><?php echo esc_html__( 'Odabir zapisa', 'connect-by-code' ); ?></legend>
				<div class="fieldmap__line">
					<select data-rules-mode aria-label="<?php echo esc_attr__( 'Odabir zapisa', 'connect-by-code' ); ?>" disabled>
						<option value="all"><?php echo esc_html__( 'svi zapisi', 'connect-by-code' ); ?></option>
						<option value="first"><?php echo esc_html__( 'prvi zapis nakon sortiranja', 'connect-by-code' ); ?></option>
						<option value="last"><?php echo esc_html__( 'posljednji zapis nakon sortiranja', 'connect-by-code' ); ?></option>
						<option value="first_n"><?php echo esc_html__( 'prvih N zapisa', 'connect-by-code' ); ?></option>
						<option value="group_first" data-rules-grouped><?php echo esc_html__( 'prvi zapis iz svake grupe', 'connect-by-code' ); ?></option>
						<option value="group_first_n" data-rules-grouped><?php echo esc_html__( 'prvih N zapisa iz svake grupe', 'connect-by-code' ); ?></option>
					</select>
					<label class="fieldmap__pick" data-rules-n-box hidden>
						<span>N</span>
						<input type="number" min="1" max="<?php echo (int) Record_Rules::MAX_N; ?>" step="1" value="1" data-rules-n disabled>
					</label>
				</div>
			</fieldset>

			<fieldset class="fieldmap__part" data-rules-unique-box hidden>
				<legend><?php echo esc_html__( 'Uklanjanje duplikata', 'connect-by-code' ); ?></legend>
				<label class="toggle"><input type="checkbox" data-rules-unique checked disabled><span></span><?php echo esc_html__( 'Ukloni identične vrijednosti (redoslijed ostaje)', 'connect-by-code' ); ?></label>
			</fieldset>

			<div class="fieldmap__preview">
				<button type="button" class="btn btn--ghost btn--search" data-rules-preview><?php echo esc_html__( 'Pregledaj rezultat', 'connect-by-code' ); ?></button>
				<div data-rules-result aria-live="polite" hidden></div>
			</div>
		</div>
	</td>
</tr>

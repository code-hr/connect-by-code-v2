<?php
/**
 * "Postavke kategorija": one modal for the wizard's step Kategorije and the tab Kategorije i marže
 * (Field_Map::category_html(), category-settings.js). The source the categories come from and its
 * levels (keys from the highest level, or one key with the whole path and its separator), optionally
 * a source of the hierarchy (a tree that gives the full paths) and one of the display names (a tree
 * whose names are the categories' names, e.g. a translation). Their links and trees are the link
 * component (partials/source-link.php, the plugin's dropdowns), each source a row of its own
 * under "Stablo i veze izvora", closed unless something is missing. Header and actions stay in view
 * while the body scrolls. "Pregledaj hijerarhiju" shows the resulting hierarchy from the sample's local files. Odustani changes
 * nothing; "Primijeni postavke" is checked by the server before anything changes.
 *
 * @var array $cbc_catset {
 *     @type array[] $cats   Per source: id, name and Field_Map::category() (keys, levels, split, rule).
 *     @type array[] $links  The link component's data (Field_Map::link_view()) of every source but the main one.
 *     @type bool    $sample The sample can be read (the preview).
 * }
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_catset_names = array_column( $cbc_catset['cats'], 'name', 'id' );
$cbc_catset_refs  = array(
	'tree'  => array( __( 'Izvor hijerarhije', 'connect-by-code' ), __( 'Neobavezno: gradi stablo i pune putanje.', 'connect-by-code' ) ),
	'names' => array( __( 'Izvor prikaznih naziva', 'connect-by-code' ), __( 'Neobavezno: npr. prijevod naziva.', 'connect-by-code' ) ),
);
$cbc_catset_text = array(
	/* translators: %d: level of a category, from 1 */
	'level'       => __( 'Razina %d', 'connect-by-code' ),
	'none'        => __( '— nijedan —', 'connect-by-code' ),
	/* translators: %s: what the template's rule does */
	'rule'        => __( 'Prema predlošku: %s', 'connect-by-code' ),
	'noCategory'  => __( 'Kategorije se sada ne uvoze iz ovog izvora.', 'connect-by-code' ),
	'needLevel'   => __( 'Odaberi barem jedan ključ kategorije za odabrani izvor.', 'connect-by-code' ),
	'removeLevel' => __( 'Ukloni razinu', 'connect-by-code' ),
	'tree'        => __( 'Hijerarhija', 'connect-by-code' ),
	'names'       => __( 'Prikazni nazivi', 'connect-by-code' ),
	/* translators: %d: number of categories */
	'total'       => __( 'Ukupno kategorija: %d.', 'connect-by-code' ),
	/* translators: %d: number of categories not shown */
	'more'        => __( '… i još %d', 'connect-by-code' ),
	'empty'       => __( 'S ovim postavkama uzorak nema kategorija.', 'connect-by-code' ),
	/* translators: %d: number of categories with settings of their own */
	'unmatched'   => __( 'Postavke %d kategorija (kategorija trgovine, marža, isključenje) nemaju odgovarajuću kategoriju u novoj strukturi. Ne brišu se i ponovno vrijede ako se ista kategorija vrati.', 'connect-by-code' ),
);
?>
<dialog class="confirm catset" aria-labelledby="cbc-catset-title" data-catset data-catset-cats="<?php echo esc_attr( (string) wp_json_encode( $cbc_catset['cats'] ) ); ?>" data-catset-text="<?php echo esc_attr( (string) wp_json_encode( $cbc_catset_text ) ); ?>">
	<div class="confirm__box">
		<div class="catset__head">
			<h2 id="cbc-catset-title"><?php echo esc_html__( 'Postavke kategorija', 'connect-by-code' ); ?></h2>
			<p class="catset__meta"><?php echo esc_html__( 'Kategorije se uvoze iz jednog izvora. Spremljene marže i odabiri ostaju.', 'connect-by-code' ); ?></p>
			<button type="button" class="confirm__close" aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>" data-catset-cancel></button>
		</div>

		<div class="catset__body">
			<div class="catset__field">
				<h5><?php echo esc_html__( 'Izvor kategorija', 'connect-by-code' ); ?></h5>
				<select aria-label="<?php echo esc_attr__( 'Izvor kategorija', 'connect-by-code' ); ?>" data-catset-source data-cbc-dropdown>
					<?php foreach ( $cbc_catset['cats'] as $cbc_cat ) : ?>
					<option value="<?php echo esc_attr( $cbc_cat['id'] ); ?>"><?php echo esc_html( $cbc_cat['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>

			<div class="catset__field">
				<h5><?php echo esc_html__( 'Razine', 'connect-by-code' ); ?></h5>
				<p class="catset__meta"><?php echo esc_html__( 'Od najviše prema najnižoj, ili jedan ključ s cijelom putanjom.', 'connect-by-code' ); ?></p>
				<p class="catset__meta catset__rule" data-catset-rule hidden></p>
				<div class="catset__levels" data-catset-levels></div>
				<div class="catset__more">
					<button type="button" class="btn btn--ghost btn--plus" data-catset-level-add><?php echo esc_html__( 'Dodaj razinu', 'connect-by-code' ); ?></button>
					<label data-catset-split-box><span><?php echo esc_html__( 'Razdvajač razina', 'connect-by-code' ); ?></span><input type="text" placeholder="<?php echo esc_attr__( 'npr. > ili /', 'connect-by-code' ); ?>" data-catset-split></label>
				</div>
			</div>

			<?php if ( $cbc_catset['links'] ) : ?>
			<div class="catset__refs">
				<?php foreach ( $cbc_catset_refs as $cbc_ref => [ $cbc_ref_title, $cbc_ref_text ] ) : ?>
				<div class="catset__field">
					<h5><?php echo esc_html( $cbc_ref_title ); ?></h5>
					<select aria-label="<?php echo esc_attr( $cbc_ref_title ); ?>" data-catset-ref="<?php echo esc_attr( $cbc_ref ); ?>" data-cbc-dropdown>
						<option value=""><?php echo esc_html__( 'Bez zasebnog izvora', 'connect-by-code' ); ?></option>
					<?php foreach ( $cbc_catset['links'] as $cbc_link ) : ?>
						<option value="<?php echo esc_attr( $cbc_link['id'] ); ?>"><?php echo esc_html( $cbc_catset_names[ $cbc_link['id'] ] ); ?></option>
					<?php endforeach; ?>
					</select>
					<p class="catset__meta"><?php echo esc_html( $cbc_ref_text ); ?></p>
				</div>
				<?php endforeach; ?>
			</div>

			<details class="catset__advanced" data-catset-advanced hidden>
				<summary>
					<strong><?php echo esc_html__( 'Stablo i veze izvora', 'connect-by-code' ); ?></strong>
				</summary>
				<?php foreach ( $cbc_catset['links'] as $cbc_link ) : ?>
				<details class="catset__link" data-catset-link="<?php echo esc_attr( $cbc_link['id'] ); ?>" hidden>
					<summary>
						<strong><?php echo esc_html( $cbc_catset_names[ $cbc_link['id'] ] ); ?></strong>
						<span class="catset__meta" data-catset-link-role></span>
					</summary>
					<div class="catset__link-body">
						<?php
						$cbc_link['attr']     = '';
						$cbc_link['dropdown'] = true;
						include __DIR__ . '/source-link.php';
						?>
					</div>
				</details>
				<?php endforeach; ?>
			</details>
			<?php endif; ?>

			<div class="catset__preview" data-catset-preview>
				<button type="button" class="btn btn--ghost" data-catset-preview-run<?php disabled( ! $cbc_catset['sample'] ); ?>><?php echo esc_html__( 'Pregledaj hijerarhiju', 'connect-by-code' ); ?></button>
				<p class="catset__meta" data-catset-preview-note><?php echo esc_html( $cbc_catset['sample'] ? '' : __( 'Pregled treba uzorak dobavljača: osvježi ga na tabu Mapiranje.', 'connect-by-code' ) ); ?></p>
				<ul class="catset__paths" data-catset-paths hidden></ul>
			</div>
			<div data-catset-error></div>
		</div>

		<div class="confirm__actions">
			<button type="button" class="btn btn--ghost" data-catset-cancel><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
			<button type="button" class="btn btn--primary" data-catset-apply><?php echo esc_html__( 'Primijeni postavke', 'connect-by-code' ); ?></button>
		</div>
	</div>
</dialog>

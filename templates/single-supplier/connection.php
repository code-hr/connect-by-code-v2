<?php
/**
 * Tab Povezivanje (rule 2n): the supplier (an own supplier's logo, partials/logo.php), then its
 * connection in units a shop understands (Connection::units(): a template's catalog, its prices and
 * stock, its groups with the files the profile has of them, optional ones too; own sources by their
 * connection; units sharing access data as one "Pristupni podaci" with each part's status), each with
 * its real status and "Uredi": a dialog with the unit's access data in the wizard's fields (partials/var-field.php),
 * an optional group's toggle, a connection's files. A secret is never printed; an empty field keeps
 * the stored value; a dialog saves only its own fields. "Dodaj izvor" (partials/sources.php; an own
 * supplier's in view, a template's under Napredne postavke) tests a source in the sample and saves it.
 * "Napredne postavke" (closed, the look of the tab Mapiranje): per source its name, how often it may be fetched (never more often than the template
 * allows), format, record path and decimal separator, its link and fault; Uredi (the source form),
 * Postavi kao glavni and Ukloni (their own small form, with a confirmation).
 *
 * @var Profile  $cbc_profile
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Connection;
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Logo;
use ConnectByCode\Admin\Source_Edit;
use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Import\Faults;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

[ $cbc_sample_token, $cbc_sample ] = Supplier_Page::sample_draft( $cbc_profile->id );

$cbc_main       = Profile::main( $cbc_profile->sources );
$cbc_data       = Profiles::all()[ $cbc_profile->id ];
$cbc_values     = Profiles::values( $cbc_profile->id );
$cbc_transports = Source_Edit::transports();
$cbc_units      = Connection::units( $cbc_profile );
$cbc_formats    = array(
	''     => __( 'Prepoznaj sam', 'connect-by-code' ),
	'xml'  => 'XML',
	'csv'  => __( 'CSV ili TXT', 'connect-by-code' ),
	'json' => 'JSON',
);
$cbc_decimals   = array(
	'auto'  => __( 'Prepoznaj sam', 'connect-by-code' ),
	'comma' => __( 'Zarez (1.234,56)', 'connect-by-code' ),
	'dot'   => __( 'Točka (1,234.56)', 'connect-by-code' ),
);
// The source form of one source (sources.js opens it on any [data-source-edit]).
$cbc_edit = static function ( string $id, string $class = 'btn btn--ghost btn--icon btn--edit' ) use ( $cbc_data, $cbc_values ): void {
	?>
	<button type="button" class="<?php echo esc_attr( $class ); ?>" aria-label="<?php echo esc_attr__( 'Uredi izvor', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Uredi izvor', 'connect-by-code' ); ?>" data-source-edit="<?php echo esc_attr( $id ); ?>" data-source-data="<?php echo esc_attr( (string) wp_json_encode( Source_Edit::form( $cbc_data, $cbc_values, $id ) ) ); ?>"></button>
	<?php
};
// Access fields on the wizard's grid (partials/var-field.php): a secret never shown, a certificate's state.
$cbc_fields = static function ( string $unit, array $vars ) use ( $cbc_profile ): void {
	echo '<div class="connect"><div class="connect__grid unit__grid">';
	foreach ( $vars as $cbc_var ) {
		$cbc_var_form   = 'unit-' . $unit;
		$cbc_var_name   = $cbc_var['name'];
		$cbc_var_def    = $cbc_var;
		$cbc_var_stored = array(
			'value' => $cbc_var['value'],
			'set'   => $cbc_var['set'],
			'cert'  => 'certificate' === $cbc_var['type'] && $cbc_var['set'] ? Supplier_Page::certificate( $cbc_profile, $cbc_var['name'] ) : null,
		);
		include CBC_PATH . 'templates/partials/var-field.php';
	}
	echo '</div></div>';
};
?>
<div class="supplier__split">
	<div class="supplier__main">
		<div class="intro">
			<div>
				<h2><?php echo esc_html__( 'Povezivanje', 'connect-by-code' ); ?></h2>
				<p><?php echo esc_html__( 'Podaci koje dobavljač daje i pristupni podaci za njihov dohvat.', 'connect-by-code' ); ?></p>
			</div>
		</div>

		<div class="connect supplier__identity">
			<div class="connect__identity">
				<?php
				if ( Logo::own( $cbc_profile->id ) ) {
					$cbc_logo_supplier = $cbc_profile->id;
					$cbc_logo_name     = $cbc_profile->name;
					include CBC_PATH . 'templates/partials/logo.php';
				} else {
					echo '<span class="connect__mark">' . Supplier_List::mark( $cbc_profile->id, $cbc_profile->name ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Supplier_List::mark().
				}
				?>
				<div class="connect__who">
					<strong><?php echo esc_html( $cbc_profile->name ); ?></strong>
					<span><?php echo esc_html( Logo::own( $cbc_profile->id ) ? __( 'Vlastiti dobavljač', 'connect-by-code' ) : __( 'Gotov predložak', 'connect-by-code' ) ); ?></span>
				</div>
			</div>
		</div>

		<ul class="units">
			<?php foreach ( $cbc_units as $cbc_unit ) : ?>
			<li class="units__item is-<?php echo esc_attr( $cbc_unit['state'] ); ?>">
				<span class="units__icon" aria-hidden="true"></span>
				<strong><?php echo esc_html( $cbc_unit['name'] ); ?></strong>
				<?php if ( $cbc_unit['parts'] ) : ?>
				<ul class="units__parts">
					<?php foreach ( $cbc_unit['parts'] as $cbc_part ) : ?>
					<li class="is-<?php echo esc_attr( $cbc_part['state'] ); ?>"><span><?php echo esc_html( $cbc_part['name'] ); ?></span> <?php echo esc_html( $cbc_part['status'] ); ?></li>
					<?php endforeach; ?>
				</ul>
				<?php else : ?>
				<span class="units__text"><?php echo esc_html( $cbc_unit['text'] ); ?></span>
				<span class="units__status"><?php echo esc_html( $cbc_unit['status'] ); ?></span>
				<?php endif; ?>
				<button type="button" class="btn btn--ghost <?php echo 'off' === $cbc_unit['state'] ? 'btn--plus' : 'btn--edit'; ?>" aria-haspopup="dialog" data-unit-open="<?php echo esc_attr( $cbc_unit['key'] ); ?>"><?php echo esc_html( 'off' === $cbc_unit['state'] ? __( 'Uključi', 'connect-by-code' ) : __( 'Uredi', 'connect-by-code' ) ); ?></button>
			</li>
			<?php endforeach; ?>
		</ul>

		<?php
		foreach ( $cbc_units as $cbc_unit ) :
			$cbc_add    = $cbc_unit['add'];
			$cbc_all    = array_merge( array_merge( array(), ...array_column( $cbc_unit['sections'], 'vars' ) ), $cbc_add ? $cbc_add['vars'] : array() );
			$cbc_upload = in_array( 'certificate', array_column( $cbc_all, 'type' ), true );
			?>
		<dialog class="confirm unit" aria-labelledby="cbc-unit-<?php echo esc_attr( $cbc_unit['key'] ); ?>" data-unit="<?php echo esc_attr( $cbc_unit['key'] ); ?>">
			<form class="confirm__box" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" autocomplete="off"<?php echo $cbc_upload ? ' enctype="multipart/form-data"' : ''; ?>>
				<?php $cbc_hidden( 'connection' ); ?>
				<div class="unit__head">
					<h2 id="cbc-unit-<?php echo esc_attr( $cbc_unit['key'] ); ?>"><?php echo esc_html( $cbc_unit['name'] ); ?></h2>
					<?php if ( '' !== $cbc_unit['text'] ) : ?>
					<p class="unit__meta"><?php echo esc_html( $cbc_unit['text'] ); ?></p>
					<?php endif; ?>
					<button type="button" class="confirm__close" aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>" data-unit-close></button>
				</div>

				<div class="unit__body">
					<div data-cbc-save-error hidden></div>

					<?php foreach ( $cbc_unit['sections'] as $cbc_section ) : ?>
					<div class="unit__section">
						<?php if ( '' !== $cbc_section['title'] ) : ?>
						<h5><?php echo esc_html( $cbc_section['title'] ); ?></h5>
						<?php endif; ?>
						<?php
						if ( $cbc_section['vars'] ) {
							$cbc_fields( $cbc_unit['key'], $cbc_section['vars'] );
						} elseif ( ! $cbc_section['files'] ) {
							echo '<p class="unit__meta">' . esc_html__( 'Ovaj izvor ne treba pristupne podatke. Adresu i ostalo mijenjaš u izvoru.', 'connect-by-code' ) . '</p>';
						}
						?>
						<?php if ( $cbc_section['files'] || ( ! $cbc_section['vars'] && 1 === count( $cbc_section['ids'] ) ) ) : ?>
						<div class="unit__files">
							<?php if ( $cbc_section['files'] ) : ?>
							<h6><?php echo esc_html__( 'Datoteke', 'connect-by-code' ); ?></h6>
							<?php endif; ?>
							<ul>
								<?php foreach ( $cbc_section['files'] ? $cbc_section['files'] : array( array( 'id' => $cbc_section['ids'][0], 'label' => $cbc_unit['name'] ) ) as $cbc_file ) : ?>
								<li>
									<span><?php echo esc_html( $cbc_file['label'] ); ?></span>
									<?php $cbc_edit( $cbc_file['id'] ); ?>
								</li>
								<?php endforeach; ?>
							</ul>
						</div>
						<?php endif; ?>
					</div>
					<?php endforeach; ?>

					<?php if ( $cbc_add ) : ?>
					<div class="unit__section">
						<?php if ( $cbc_add['fixed'] ) : ?>
						<input type="hidden" name="groups[<?php echo esc_attr( $cbc_add['group'] ); ?>]" value="1">
						<?php else : ?>
						<input type="hidden" name="groups[<?php echo esc_attr( $cbc_add['group'] ); ?>]" value="0">
						<label class="toggle unit__toggle">
							<input type="checkbox" name="groups[<?php echo esc_attr( $cbc_add['group'] ); ?>]" value="1" data-unit-toggle<?php checked( $cbc_add['on'] ); ?>>
							<span></span>
							<strong><?php echo esc_html( $cbc_add['toggle'] ); ?></strong>
						</label>
						<?php endif; ?>
						<?php /* translators: %s: sources, comma-separated */ ?>
						<p class="unit__meta"><?php echo esc_html( sprintf( __( 'Izvori: %s', 'connect-by-code' ), implode( ', ', $cbc_add['names'] ) ) ); ?></p>
						<?php if ( $cbc_add['vars'] ) : ?>
						<fieldset class="connect" data-unit-fields<?php echo $cbc_add['on'] ? '' : ' hidden disabled'; ?>>
							<?php $cbc_fields( $cbc_unit['key'], $cbc_add['vars'] ); ?>
						</fieldset>
						<?php endif; ?>
					</div>
					<?php endif; ?>

					<?php if ( $cbc_all ) : ?>
					<p class="unit__note"><?php echo esc_html__( 'Spremljeno šifrirano. Prazno polje zadržava spremljenu vrijednost.', 'connect-by-code' ); ?></p>
					<?php endif; ?>
				</div>

				<div class="confirm__actions">
					<button type="button" class="btn btn--ghost" data-unit-close><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
					<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi', 'connect-by-code' ); ?></button>
				</div>
			</form>
		</dialog>
		<?php endforeach; ?>

		<?php
		// "Dodaj izvor": an own supplier's in view, a template's under Napredne postavke (open while its sample is tested).
		$cbc_own_supplier = null === Supplier_Page::template( $cbc_profile->id );
		$cbc_add_sources  = static function () use ( $cbc_profile, $cbc_sample, $cbc_sample_token ): void {
			$cbc_source_form   = 'cbc-source';
			$cbc_source_field  = 'source';
			$cbc_sources_for   = $cbc_profile->id;
			$cbc_sources_list  = $cbc_sample ? Source_Edit::list_html( $cbc_sample ) : '';
			$cbc_sources_token = $cbc_sample ? $cbc_sample_token : '';
			include CBC_PATH . 'templates/partials/sources.php';
		};

		if ( $cbc_own_supplier ) {
			$cbc_add_sources();
		}
		?>

		<div class="fieldmap supplier__advanced">
			<details class="fieldmap__advanced"<?php echo ! $cbc_own_supplier && $cbc_sample ? ' open' : ''; ?>>
				<summary>
					<strong><?php echo esc_html__( 'Napredne postavke', 'connect-by-code' ); ?></strong>
					<span class="fieldmap__meta"><?php echo esc_html__( 'Tehnički izvori, formati i učestalost dohvata', 'connect-by-code' ); ?></span>
					<?php /* translators: %s: number of sources */ ?>
					<span class="fieldmap__meta fieldmap__total"><?php echo esc_html( sprintf( _n( '%s izvor', '%s izvora', count( $cbc_profile->sources ), 'connect-by-code' ), number_format_i18n( count( $cbc_profile->sources ) ) ) ); ?></span>
				</summary>
				<form class="supplier__sources-form" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" autocomplete="off">
				<?php
				$cbc_hidden( 'connection' );
				foreach ( $cbc_profile->sources as $cbc_source ) :
					$cbc_name  = 'sources[' . $cbc_source['id'] . ']';
					$cbc_id    = 'cbc-src-' . $cbc_source['id'];
					$cbc_host  = (string) ( wp_parse_url( $cbc_profile->expand( (string) ( $cbc_source['url'] ?? '' ) ), PHP_URL_HOST ) ?: '' );
					$cbc_fault = Faults::short( $cbc_profile, $cbc_source['id'] );
					?>
				<details class="fieldmap__source">
					<summary class="fieldmap__head">
						<h3><?php echo esc_html( Progress::label( $cbc_source ) ); ?></h3>
						<span class="fieldmap__meta"><?php echo esc_html( implode( ' · ', array_filter( array( $cbc_source['id'] === $cbc_main ? __( 'Glavni izvor', 'connect-by-code' ) : __( 'Dodatni izvor', 'connect-by-code' ), $cbc_transports[ $cbc_source['transport'] ] ?? $cbc_source['transport'], $cbc_host, '' !== $cbc_source['format'] ? strtoupper( $cbc_source['format'] ) : '' ) ) ) ); ?></span>
					</summary>
					<div class="fieldmap__source-body">
						<?php if ( '' !== $cbc_fault ) : ?>
						<p class="fieldmap__meta supplier__fault"><?php echo esc_html( $cbc_fault ); ?></p>
						<?php endif; ?>
						<?php
						if ( $cbc_source['link'] ) :
							$cbc_parent = $cbc_profile->source_by_id( $cbc_source['link']['source'] );
							?>
						<p class="fieldmap__meta">
							<?php
							/* translators: 1: other source, 2: how the keys meet ("BrojArtikla = Sifra", "Puna putanja = A › B"); change it on the tab Mapiranje */
							echo esc_html( sprintf( __( 'Povezan s izvorom %1$s: %2$s. Vezu mijenjaš na tabu Mapiranje.', 'connect-by-code' ), Progress::label( (array) $cbc_parent ), Field_Map::link_text( $cbc_source ) ) );
							?>
						</p>
						<?php endif; ?>
						<div class="supplier__source-grid">
							<div class="supplier__field">
								<label for="<?php echo esc_attr( $cbc_id . '-name' ); ?>"><?php echo esc_html__( 'Naziv', 'connect-by-code' ); ?></label>
								<input id="<?php echo esc_attr( $cbc_id . '-name' ); ?>" type="text" name="<?php echo esc_attr( $cbc_name . '[name]' ); ?>" value="<?php echo esc_attr( $cbc_source['name'] ); ?>" placeholder="<?php echo esc_attr( Progress::label( array( 'name' => '' ) + $cbc_source ) ); ?>">
							</div>
							<div class="supplier__field">
								<label><?php echo esc_html__( 'Najčešće', 'connect-by-code' ); ?></label>
								<select name="<?php echo esc_attr( $cbc_name . '[min_interval]' ); ?>" data-cbc-dropdown aria-label="<?php echo esc_attr__( 'Najčešće', 'connect-by-code' ); ?>">
									<?php foreach ( Supplier_Page::limits( $cbc_profile->id, $cbc_source ) as $cbc_every ) : ?>
									<option value="<?php echo (int) $cbc_every; ?>"<?php selected( (int) $cbc_source['min_interval'], $cbc_every ); ?>>
										<?php
										/* translators: %s: interval, e.g. 1 h */
										echo esc_html( $cbc_every ? sprintf( __( 'svakih %s', 'connect-by-code' ), Format::duration( $cbc_every ) ) : __( 'bez ograničenja', 'connect-by-code' ) );
										?>
									</option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="supplier__field">
								<label><?php echo esc_html__( 'Format', 'connect-by-code' ); ?></label>
								<select name="<?php echo esc_attr( $cbc_name . '[format]' ); ?>" data-cbc-dropdown aria-label="<?php echo esc_attr__( 'Format', 'connect-by-code' ); ?>">
									<?php foreach ( $cbc_formats as $cbc_value => $cbc_label ) : ?>
									<option value="<?php echo esc_attr( $cbc_value ); ?>"<?php selected( $cbc_source['format'], $cbc_value ); ?>><?php echo esc_html( $cbc_label ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="supplier__field">
								<label for="<?php echo esc_attr( $cbc_id . '-record' ); ?>"><?php echo esc_html__( 'Putanja do zapisa', 'connect-by-code' ); ?></label>
								<input id="<?php echo esc_attr( $cbc_id . '-record' ); ?>" type="text" name="<?php echo esc_attr( $cbc_name . '[record]' ); ?>" value="<?php echo esc_attr( $cbc_source['record'] ); ?>" placeholder="<?php echo esc_attr__( 'prepoznaj sam', 'connect-by-code' ); ?>" spellcheck="false">
							</div>
							<div class="supplier__field">
								<label><?php echo esc_html__( 'Decimalni separator', 'connect-by-code' ); ?></label>
								<select name="<?php echo esc_attr( $cbc_name . '[decimal]' ); ?>" data-cbc-dropdown aria-label="<?php echo esc_attr__( 'Decimalni separator', 'connect-by-code' ); ?>">
									<?php foreach ( $cbc_decimals as $cbc_value => $cbc_label ) : ?>
									<option value="<?php echo esc_attr( $cbc_value ); ?>"<?php selected( $cbc_source['decimal'], $cbc_value ); ?>><?php echo esc_html( $cbc_label ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>
						<div class="supplier__source-actions">
							<?php $cbc_edit( $cbc_source['id'], 'btn btn--ghost btn--edit' ); ?>
							<?php if ( $cbc_source['id'] !== $cbc_main ) : ?>
							<button type="submit" class="btn btn--ghost btn--main" form="cbc-source-change" name="main" value="<?php echo esc_attr( $cbc_source['id'] ); ?>"
								data-cbc-confirm-title="<?php echo esc_attr__( 'Postavi kao glavni izvor', 'connect-by-code' ); ?>"
								data-cbc-confirm="<?php echo esc_attr__( 'Glavni izvor određuje proizvode; ostali se spajaju s njim po svojim ključevima. Moguće samo dok dobavljač nema uvezenih proizvoda. Sljedeći ciklus ponovno čita sve izvore.', 'connect-by-code' ); ?>"
								data-cbc-confirm-ok="<?php echo esc_attr__( 'Postavi', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Postavi kao glavni', 'connect-by-code' ); ?></button>
							<button type="submit" class="btn btn--ghost btn--trash" form="cbc-source-change" name="remove" value="<?php echo esc_attr( $cbc_source['id'] ); ?>"
								data-cbc-confirm-title="<?php echo esc_attr__( 'Ukloni izvor', 'connect-by-code' ); ?>"
								data-cbc-confirm="<?php echo esc_attr( Source_Edit::mapped_text( $cbc_source ) ); ?>"
								data-cbc-confirm-ok="<?php echo esc_attr__( 'Ukloni', 'connect-by-code' ); ?>" data-cbc-confirm-danger><?php echo esc_html__( 'Ukloni', 'connect-by-code' ); ?></button>
							<?php endif; ?>
						</div>
					</div>
				</details>
				<?php endforeach; ?>
				<div class="fieldmap__actions">
					<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi', 'connect-by-code' ); ?></button>
				</div>
				</form>
				<?php
				if ( ! $cbc_own_supplier ) {
					$cbc_add_sources();
				}
				?>
			</details>
		</div>
	</div>
	<form id="cbc-source-change" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" hidden>
		<?php $cbc_hidden( 'connection' ); ?>
	</form>

	<aside class="supplier__aside">
		<div class="tip tip--safe tip--shield">
			<h3><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Ostaju u tvojoj trgovini, spremljeni šifrirano, i služe samo za dohvat podataka dobavljača. Ne prikazuju se ponovno ni u logovima.', 'connect-by-code' ); ?></p>
		</div>
		<div class="tip tip--clock">
			<h3><?php echo esc_html__( 'Status', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Prikazuje stvarno stanje: zadnji uspješan dohvat ili razlog greške. Učestalost, format i putanju mijenjaš u naprednim postavkama.', 'connect-by-code' ); ?></p>
		</div>
	</aside>
</div>

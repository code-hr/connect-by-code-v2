<?php
/**
 * Tab Povezivanje: sources and access data. A secret is never printed; an empty field keeps the
 * stored value. Per source: its name, format, record path, decimal separator and how often it may be
 * fetched (never more often than the template allows); Uredi (the source form, also for a
 * template's source), Postavi kao glavni and Ukloni (their own small form, with a confirmation).
 * "Dodaj izvor" and a changed source are tested in the supplier's sample and saved one by one
 * (partials/sources.php).
 *
 * @var Profile  $cbc_profile
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Source_Edit;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Support\Format;

[ $cbc_sample_token, $cbc_sample ] = Supplier_Page::sample_draft( $cbc_profile->id );

defined( 'ABSPATH' ) || exit;

$cbc_main       = Profile::main( $cbc_profile->sources );
$cbc_data       = Profiles::all()[ $cbc_profile->id ];
$cbc_values     = Profiles::values( $cbc_profile->id );
$cbc_transports = Source_Edit::transports();
$cbc_upload     = in_array( 'certificate', array_column( $cbc_profile->vars, 'type' ), true );
$cbc_formats    = array(
	''     => __( 'Prepoznaj sam', 'connect-by-code' ),
	'xml'  => 'XML',
	'csv'  => 'CSV',
	'json' => 'JSON',
);
$cbc_decimals   = array(
	'auto'  => __( 'Prepoznaj sam', 'connect-by-code' ),
	'comma' => __( 'Zarez (1.234,56)', 'connect-by-code' ),
	'dot'   => __( 'Točka (1,234.56)', 'connect-by-code' ),
);
?>
<div class="supplier__split">
	<form class="supplier__main" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" autocomplete="off"<?php echo $cbc_upload ? ' enctype="multipart/form-data"' : ''; ?>>
		<?php $cbc_hidden( 'connection' ); ?>
		<div class="intro">
			<div>
				<h2><?php echo esc_html__( 'Povezivanje', 'connect-by-code' ); ?></h2>
				<p><?php echo esc_html__( 'Izvori ovog dobavljača i pristupni podaci za njihov dohvat.', 'connect-by-code' ); ?></p>
			</div>
		</div>

		<div class="table__scroll">
			<table class="table">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Izvor', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Uloga', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Prijenos', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Poslužitelj', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Format', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Putanja do zapisa', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Decimalni separator', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Najčešće', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Radnje', 'connect-by-code' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $cbc_profile->sources as $cbc_source ) :
						$cbc_name = 'sources[' . $cbc_source['id'] . ']';
						?>
					<tr data-supplier-source="<?php echo esc_attr( $cbc_source['id'] ); ?>">
						<td>
							<input type="text" name="<?php echo esc_attr( $cbc_name . '[name]' ); ?>" value="<?php echo esc_attr( $cbc_source['name'] ); ?>" placeholder="<?php echo esc_attr( Progress::label( array( 'name' => '' ) + $cbc_source ) ); ?>" aria-label="<?php echo esc_attr__( 'Naziv izvora', 'connect-by-code' ); ?>">
							<code><?php echo esc_html( $cbc_source['id'] ); ?></code>
						</td>
						<td><?php echo esc_html( $cbc_source['id'] === $cbc_main ? __( 'Glavni', 'connect-by-code' ) : __( 'Dodatni', 'connect-by-code' ) ); ?></td>
						<td><?php echo esc_html( $cbc_transports[ $cbc_source['transport'] ] ?? $cbc_source['transport'] ); ?></td>
						<td><?php echo esc_html( (string) ( wp_parse_url( $cbc_profile->expand( (string) ( $cbc_source['url'] ?? '' ) ), PHP_URL_HOST ) ?: '—' ) ); ?></td>
						<td>
							<select name="<?php echo esc_attr( $cbc_name . '[format]' ); ?>" data-cbc-dropdown aria-label="<?php echo esc_attr__( 'Format', 'connect-by-code' ); ?>">
								<?php foreach ( $cbc_formats as $cbc_value => $cbc_label ) : ?>
								<option value="<?php echo esc_attr( $cbc_value ); ?>"<?php selected( $cbc_source['format'], $cbc_value ); ?>><?php echo esc_html( $cbc_label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
						<td><input type="text" name="<?php echo esc_attr( $cbc_name . '[record]' ); ?>" value="<?php echo esc_attr( $cbc_source['record'] ); ?>" placeholder="<?php echo esc_attr__( 'prepoznaj sam', 'connect-by-code' ); ?>" spellcheck="false" aria-label="<?php echo esc_attr__( 'Putanja do zapisa', 'connect-by-code' ); ?>"></td>
						<td>
							<select name="<?php echo esc_attr( $cbc_name . '[decimal]' ); ?>" data-cbc-dropdown aria-label="<?php echo esc_attr__( 'Decimalni separator', 'connect-by-code' ); ?>">
								<?php foreach ( $cbc_decimals as $cbc_value => $cbc_label ) : ?>
								<option value="<?php echo esc_attr( $cbc_value ); ?>"<?php selected( $cbc_source['decimal'], $cbc_value ); ?>><?php echo esc_html( $cbc_label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
						<td>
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
						</td>
						<td>
							<div class="table__actions">
							<button type="button" class="btn btn--ghost btn--icon btn--edit" aria-label="<?php echo esc_attr__( 'Uredi izvor', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Uredi izvor', 'connect-by-code' ); ?>" data-source-edit="<?php echo esc_attr( $cbc_source['id'] ); ?>" data-source-data="<?php echo esc_attr( (string) wp_json_encode( Source_Edit::form( $cbc_data, $cbc_values, $cbc_source['id'] ) ) ); ?>"></button>
							<?php if ( $cbc_source['id'] !== $cbc_main ) : ?>
							<button type="submit" class="btn btn--ghost btn--icon btn--main" form="cbc-source-change" name="main" value="<?php echo esc_attr( $cbc_source['id'] ); ?>" aria-label="<?php echo esc_attr__( 'Postavi kao glavni izvor', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Postavi kao glavni izvor', 'connect-by-code' ); ?>"
								data-cbc-confirm-title="<?php echo esc_attr__( 'Postavi kao glavni izvor', 'connect-by-code' ); ?>"
								data-cbc-confirm="<?php echo esc_attr__( 'Glavni izvor određuje proizvode; ostali se spajaju s njim po svojim ključevima. Moguće samo dok dobavljač nema uvezenih proizvoda. Sljedeći ciklus ponovno čita sve izvore.', 'connect-by-code' ); ?>"
								data-cbc-confirm-ok="<?php echo esc_attr__( 'Postavi', 'connect-by-code' ); ?>"></button>
							<button type="submit" class="btn btn--ghost btn--icon btn--trash" form="cbc-source-change" name="remove" value="<?php echo esc_attr( $cbc_source['id'] ); ?>" aria-label="<?php echo esc_attr__( 'Ukloni izvor', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Ukloni izvor', 'connect-by-code' ); ?>"
								data-cbc-confirm-title="<?php echo esc_attr__( 'Ukloni izvor', 'connect-by-code' ); ?>"
								data-cbc-confirm="<?php echo esc_attr( Source_Edit::mapped_text( $cbc_source ) ); ?>"
								data-cbc-confirm-ok="<?php echo esc_attr__( 'Ukloni', 'connect-by-code' ); ?>" data-cbc-confirm-danger></button>
							<?php endif; ?>
							</div>
						</td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<?php
		$cbc_source_form   = 'cbc-source';
		$cbc_source_field  = 'source';
		$cbc_sources_for   = $cbc_profile->id;
		$cbc_sources_list  = $cbc_sample ? Source_Edit::list_html( $cbc_sample ) : '';
		$cbc_sources_token = $cbc_sample ? $cbc_sample_token : '';
		include CBC_PATH . 'templates/partials/sources.php';
		?>

		<h3 class="supplier__subtitle"><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?></h3>
		<div class="supplier__fields">
			<?php foreach ( Supplier_Page::variables( $cbc_profile ) as $cbc_var ) : ?>
				<?php $cbc_id = 'cbc-var-' . $cbc_var['name']; ?>
			<div class="supplier__field">
				<label for="<?php echo esc_attr( $cbc_id ); ?>"><?php echo esc_html( $cbc_var['label'] ); ?></label>
				<?php if ( 'certificate' === $cbc_var['type'] ) : ?>
				<input id="<?php echo esc_attr( $cbc_id ); ?>" name="cbc_cert[<?php echo esc_attr( $cbc_var['name'] ); ?>][]" type="file" accept=".p12,.pfx,.pem,.crt,.key" multiple>
				<?php elseif ( $cbc_var['secret'] ) : ?>
				<div class="supplier__secret">
					<input id="<?php echo esc_attr( $cbc_id ); ?>" name="values[<?php echo esc_attr( $cbc_var['name'] ); ?>]" type="password" value="" autocomplete="new-password" spellcheck="false"
						placeholder="<?php echo esc_attr( $cbc_var['set'] ? __( 'Upiši samo ako mijenjaš', 'connect-by-code' ) : __( 'Nije upisano', 'connect-by-code' ) ); ?>">
					<button type="button" aria-label="<?php echo esc_attr__( 'Prikaži ili sakrij upisano', 'connect-by-code' ); ?>" aria-pressed="false" data-supplier-reveal></button>
				</div>
				<?php else : ?>
				<input id="<?php echo esc_attr( $cbc_id ); ?>" name="values[<?php echo esc_attr( $cbc_var['name'] ); ?>]" type="text" value="<?php echo esc_attr( $cbc_var['value'] ); ?>" spellcheck="false"<?php echo '' !== $cbc_var['default'] ? ' placeholder="' . esc_attr( $cbc_var['default'] ) . '"' : ''; ?>>
					<?php if ( '' !== $cbc_var['default'] ) : ?>
				<p class="supplier__stored"><?php echo esc_html__( 'Prazno polje znači zadanu adresu iz predloška.', 'connect-by-code' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( 'certificate' === $cbc_var['type'] ) : ?>
				<p class="supplier__stored"><?php echo esc_html( ( $cbc_var['set'] ? Supplier_Page::certificate( $cbc_profile, $cbc_var['name'] ) . ' ' : '' ) . __( '.p12 ili PEM datoteke (ca.pem, client.pem, key.pem): odaberi sve odjednom.', 'connect-by-code' ) ); ?></p>
				<?php elseif ( $cbc_var['secret'] && $cbc_var['set'] ) : ?>
				<p class="supplier__stored"><?php echo esc_html__( 'Spremljeno šifrirano. Prazno polje zadržava spremljenu vrijednost.', 'connect-by-code' ); ?></p>
				<?php endif; ?>
				<?php if ( '' !== $cbc_var['hint'] ) : ?>
				<p class="supplier__stored"><?php echo esc_html( $cbc_var['hint'] ); ?></p>
				<?php endif; ?>
			</div>
			<?php endforeach; ?>
			<?php if ( ! $cbc_profile->vars ) : ?>
			<p class="supplier__note"><?php echo esc_html__( 'Ovaj izvor ne treba pristupne podatke.', 'connect-by-code' ); ?></p>
			<?php endif; ?>
		</div>

		<div class="supplier__foot">
			<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi', 'connect-by-code' ); ?></button>
		</div>
	</form>
	<form id="cbc-source-change" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" hidden>
		<?php $cbc_hidden( 'connection' ); ?>
	</form>

	<aside class="supplier__aside">
		<div class="tip tip--safe tip--shield">
			<h3><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Ostaju u tvojoj trgovini, spremljeni šifrirano, i služe samo za dohvat feeda dobavljača. Ne prikazuju se ponovno ni u logovima.', 'connect-by-code' ); ?></p>
		</div>
		<div class="tip tip--clock">
			<h3><?php echo esc_html__( 'Najčešće', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Koliko često se izvor smije dohvatiti. Može se produljiti, ali ne ispod onoga što dobavljač dopušta; raspored ne nudi kraće intervale.', 'connect-by-code' ); ?></p>
		</div>
		<div class="tip tip--search">
			<h3><?php echo esc_html__( 'Format i putanja', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Prazno znači da plugin sam prepoznaje. Promjena formata, putanje ili separatora znači da sljedeći ciklus ponovno dohvaća cijeli feed i piše sadržaj proizvoda; provjeri i Mapiranje.', 'connect-by-code' ); ?></p>
		</div>
	</aside>
</div>

<?php
/**
 * Tab Povezivanje: sources and access data. A secret is never printed; an empty field keeps the
 * stored value. Per source: format, record path, decimal separator and how often it may be fetched
 * (never more often than the template allows).
 *
 * @var Profile  $cbc_profile
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

$cbc_roles = array(
	'catalog'     => __( 'Katalog', 'connect-by-code' ),
	'price_stock' => __( 'Cijene i zalihe', 'connect-by-code' ),
);
$cbc_transports = array(
	'http' => 'HTTP',
	'ftp'  => 'FTP',
	'sftp' => 'SFTP',
	'cert' => __( 'HTTPS + certifikat', 'connect-by-code' ),
	'file' => __( 'Datoteka', 'connect-by-code' ),
);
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
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $cbc_profile->sources as $cbc_source ) :
					$cbc_name = 'sources[' . $cbc_source['id'] . ']';
					?>
				<tr data-supplier-source="<?php echo esc_attr( $cbc_source['id'] ); ?>">
					<td><code><?php echo esc_html( $cbc_source['id'] ); ?></code></td>
					<td><?php echo esc_html( $cbc_roles[ $cbc_source['role'] ] ?? $cbc_source['role'] ); ?></td>
					<td><?php echo esc_html( $cbc_transports[ $cbc_source['transport'] ] ?? $cbc_source['transport'] ); ?></td>
					<td><?php echo esc_html( (string) ( wp_parse_url( $cbc_profile->expand( (string) ( $cbc_source['url'] ?? '' ) ), PHP_URL_HOST ) ?: '—' ) ); ?></td>
					<td>
						<select name="<?php echo esc_attr( $cbc_name . '[format]' ); ?>" aria-label="<?php echo esc_attr__( 'Format', 'connect-by-code' ); ?>">
							<?php foreach ( $cbc_formats as $cbc_value => $cbc_label ) : ?>
							<option value="<?php echo esc_attr( $cbc_value ); ?>"<?php selected( $cbc_source['format'], $cbc_value ); ?>><?php echo esc_html( $cbc_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
					<td><input type="text" name="<?php echo esc_attr( $cbc_name . '[record]' ); ?>" value="<?php echo esc_attr( $cbc_source['record'] ); ?>" placeholder="<?php echo esc_attr__( 'prepoznaj sam', 'connect-by-code' ); ?>" spellcheck="false" aria-label="<?php echo esc_attr__( 'Putanja do zapisa', 'connect-by-code' ); ?>"></td>
					<td>
						<select name="<?php echo esc_attr( $cbc_name . '[decimal]' ); ?>" aria-label="<?php echo esc_attr__( 'Decimalni separator', 'connect-by-code' ); ?>">
							<?php foreach ( $cbc_decimals as $cbc_value => $cbc_label ) : ?>
							<option value="<?php echo esc_attr( $cbc_value ); ?>"<?php selected( $cbc_source['decimal'], $cbc_value ); ?>><?php echo esc_html( $cbc_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
					<td>
						<select name="<?php echo esc_attr( $cbc_name . '[min_interval]' ); ?>" aria-label="<?php echo esc_attr__( 'Najčešće', 'connect-by-code' ); ?>">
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
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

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

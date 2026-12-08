<?php
/**
 * Tab Povezivanje: izvori i pristupni podaci. Tajne se nikad ne ispisuju; prazno polje zadržava
 * spremljenu vrijednost.
 *
 * @var Profile  $cbc_profile
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

$cbc_roles = array(
	'catalog'     => __( 'Katalog', 'connect-by-code' ),
	'price_stock' => __( 'Cijene i zalihe', 'connect-by-code' ),
);
// Only the host is printed; the full address may carry a token.
$cbc_fill = array();

foreach ( Profiles::values( $cbc_profile->id ) as $cbc_name => $cbc_value ) {
	$cbc_fill[ '{' . $cbc_name . '}' ] = $cbc_value;
}
?>
<div class="cdc-connection">
	<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" class="cdc-connection__main" autocomplete="off">
		<?php $cbc_hidden( 'connection' ); ?>
		<div class="cdc-tab-head">
			<span class="dashicons dashicons-admin-links cdc-tab-head__icon" aria-hidden="true"></span>
			<div>
				<h2><?php echo esc_html__( 'Povezivanje', 'connect-by-code' ); ?></h2>
				<p><?php echo esc_html__( 'Izvori ovog dobavljača i pristupni podaci za njihov dohvat.', 'connect-by-code' ); ?></p>
			</div>
		</div>

		<div class="cdc-table">
			<table class="cdc-data-table">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Izvor', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Uloga', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Prijenos i format', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Poslužitelj', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Najčešće', 'connect-by-code' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $cbc_profile->sources as $cbc_source ) : ?>
					<tr>
						<td><code><?php echo esc_html( $cbc_source['id'] ); ?></code></td>
						<td><?php echo esc_html( $cbc_roles[ $cbc_source['role'] ] ?? $cbc_source['role'] ); ?></td>
						<td><?php echo esc_html( strtoupper( $cbc_source['transport'] . ' · ' . ( $cbc_source['format'] ? $cbc_source['format'] : 'auto' ) ) ); ?></td>
						<td><?php echo esc_html( (string) ( wp_parse_url( strtr( (string) ( $cbc_source['url'] ?? '' ), $cbc_fill ), PHP_URL_HOST ) ?: '—' ) ); ?></td>
						<td><?php echo esc_html( ! empty( $cbc_source['min_interval'] ) ? Format::duration( (int) $cbc_source['min_interval'] ) : '—' ); ?></td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<h3 class="cdc-wizard-section-title"><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?></h3>
		<div class="cdc-connection__form">
			<?php foreach ( Supplier_Page::variables( $cbc_profile ) as $cbc_var ) : ?>
				<?php $cbc_id = 'cbc-var-' . $cbc_var['name']; ?>
			<div class="cdc-form-row full-width">
				<label class="cdc-form-label" for="<?php echo esc_attr( $cbc_id ); ?>"><?php echo esc_html( $cbc_var['label'] ); ?></label>
				<?php if ( $cbc_var['secret'] ) : ?>
				<div class="cdc-form-input-wrap">
					<input class="cdc-form-input" id="<?php echo esc_attr( $cbc_id ); ?>" name="values[<?php echo esc_attr( $cbc_var['name'] ); ?>]" type="password" value="" autocomplete="new-password" spellcheck="false"
						placeholder="<?php echo esc_attr( $cbc_var['set'] ? __( 'Upiši samo ako mijenjaš', 'connect-by-code' ) : __( 'Nije upisano', 'connect-by-code' ) ); ?>">
					<button type="button" class="cdc-form-input-toggle" data-cbc-reveal aria-label="<?php echo esc_attr__( 'Prikaži ili sakrij upisano', 'connect-by-code' ); ?>">
						<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
					</button>
				</div>
				<?php else : ?>
				<input class="cdc-form-input" id="<?php echo esc_attr( $cbc_id ); ?>" name="values[<?php echo esc_attr( $cbc_var['name'] ); ?>]" type="text" value="<?php echo esc_attr( $cbc_var['value'] ); ?>" spellcheck="false">
				<?php endif; ?>
				<?php if ( $cbc_var['secret'] && $cbc_var['set'] ) : ?>
				<p class="cdc-form-hint is-stored"><span class="dashicons dashicons-lock" aria-hidden="true"></span> <?php echo esc_html__( 'Spremljeno šifrirano. Prazno polje zadržava spremljenu vrijednost.', 'connect-by-code' ); ?></p>
				<?php endif; ?>
			</div>
			<?php endforeach; ?>
			<?php if ( ! $cbc_profile->vars ) : ?>
			<p class="cdc-form-hint full-width"><?php echo esc_html__( 'Ovaj izvor ne treba pristupne podatke.', 'connect-by-code' ); ?></p>
			<?php endif; ?>
		</div>

		<div class="cdc-wizard-footer"><div class="cdc-wizard-footer__step is-active"><div class="cdc-wizard-footer__actions">
			<button type="submit" class="cdc-btn cdc-btn--primary"<?php disabled( ! $cbc_profile->vars ); ?>><span class="dashicons dashicons-saved"></span> <?php echo esc_html__( 'Spremi', 'connect-by-code' ); ?></button>
		</div></div></div>
	</form>

	<aside class="cdc-connection__aside">
		<div class="cdc-help-box is-safe">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-shield"></span>
				<strong><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?></strong>
			</div>
			<p><?php echo esc_html__( 'Ostaju u tvojoj trgovini, spremljeni šifrirano, i služe samo za dohvat feeda dobavljača. Ne prikazuju se ponovno ni u logovima.', 'connect-by-code' ); ?></p>
		</div>
		<div class="cdc-help-box">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-clock"></span>
				<strong><?php echo esc_html__( 'Najčešće', 'connect-by-code' ); ?></strong>
			</div>
			<p><?php echo esc_html__( 'Koliko često dobavljač dopušta dohvat izvora. Raspored ne nudi kraće intervale.', 'connect-by-code' ); ?></p>
		</div>
	</aside>
</div>

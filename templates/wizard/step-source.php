<?php
/**
 * Step source: the source. First "Gotov predložak" or "Vlastiti izvor", then only that choice. A custom
 * source is the supplier's name and the source form (partials/source-form.php); more sources are
 * added in step 2.
 * A template's card opens its block "Pristupni podaci": the supplier, the template's vars (short label,
 * what exactly to enter under it; a secret is never shown) and where they stay.
 * Templates already added are listed in one row below.
 *
 * @var array<string, array> $cbc_templates
 * @var string               $cbc_list_url
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Source\Ftp;

defined( 'ABSPATH' ) || exit;

$cbc_added_ids = Profiles::all();
$cbc_open      = array_diff_key( $cbc_templates, $cbc_added_ids );
$cbc_added     = array_intersect_key( $cbc_templates, $cbc_added_ids );
$cbc_sftp      = Ftp::sftp_supported();
$cbc_mark      = static function ( string $id, string $name ): string {
	$logo = Supplier_List::logo( $id );

	if ( '' !== $logo ) {
		return '<img src="' . esc_url( $logo ) . '" alt="">';
	}

	$words    = preg_split( '/\s+/', trim( $name ) ) ?: array( $name );
	$initials = count( $words ) > 1 ? mb_substr( $words[0], 0, 1 ) . mb_substr( $words[1], 0, 1 ) : mb_substr( $name, 0, mb_strlen( $name ) <= 3 ? 3 : 2 );

	return '<span class="wizard__monogram" aria-hidden="true">' . esc_html( mb_strtoupper( $initials ) ) . '</span>';
};
$cbc_row       = static function ( string $form, string $name, string $label, bool $secret, bool $required, string $hint = '', string $type = '', string $placeholder = '' ): void {
	$id = 'cbc-' . $form . '-' . $name;
	?>
	<div class="wizard__field">
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?><?php echo $required ? ' <span>*</span>' : ''; ?></label>
		<?php if ( 'certificate' === $type ) : ?>
		<input id="<?php echo esc_attr( $id ); ?>" name="values[<?php echo esc_attr( $name ); ?>]" type="file" accept=".p12,.pfx,.pem,.crt,.key" multiple data-wizard-cert<?php echo $required ? ' required' : ''; ?>>
		<?php else : ?>
		<input id="<?php echo esc_attr( $id ); ?>" name="values[<?php echo esc_attr( $name ); ?>]" type="<?php echo $secret ? 'password' : 'text'; ?>" autocomplete="off" spellcheck="false"<?php echo '' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : ''; ?><?php echo $required ? ' required' : ''; ?>>
		<?php endif; ?>
		<?php if ( 'certificate' === $type ) : ?>
		<p><?php echo esc_html__( '.p12 ili PEM datoteke (ca.pem, client.pem, key.pem): odaberi sve odjednom. Sprema se šifrirano, izvan javne mape weba kad hosting to dopušta.', 'connect-by-code' ); ?></p>
		<?php elseif ( '' !== $hint ) : ?>
		<p><?php echo esc_html( $hint ); ?></p>
		<?php endif; ?>
	</div>
	<?php
};
// Where the access data stay: in each template's block, and under a custom source's form (data-wizard-note).
$cbc_note = static function ( bool $custom = false ): void {
	?>
		<p class="wizard__note"<?php echo $custom ? ' data-wizard-note hidden' : ''; ?>>
			<span><strong><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?>:</strong>
			<?php echo esc_html__( 'Ostaju u tvojoj trgovini, spremljeni šifrirano, i služe samo za dohvat feeda dobavljača. Ne prikazuju se ponovno ni u logovima.', 'connect-by-code' ); ?></span>
		</p>
	<?php
};
?>
<section class="wizard__panel is-active" data-step="source" data-wizard-panel>
	<div class="wizard__box">
		<div class="wizard__head">
			<h2><?php echo esc_html__( 'Odaberi izvor', 'connect-by-code' ); ?></h2>
			<p><?php echo esc_html__( 'Gotov predložak već zna strukturu feeda; vlastiti izvor povezuješ u sljedećim koracima.', 'connect-by-code' ); ?></p>
		</div>

		<div class="wizard__modes">
			<label class="wizard__choice<?php echo $cbc_open ? '' : ' is-disabled'; ?>">
				<input type="radio" name="cbc_source_mode" value="template" <?php disabled( ! $cbc_open ); ?>>
				<span class="wizard__choice-body">
					<span class="wizard__choice-logo wizard__choice-logo--templates" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Gotov predložak', 'connect-by-code' ); ?></strong>
					<span class="wizard__choice-text">
						<?php
						echo esc_html(
							$cbc_open
								? sprintf( /* translators: %d: number of templates that can still be added */ _n( '%d predložak spreman za dodavanje; struktura feeda je već poznata.', '%d predloška spremna za dodavanje; struktura feeda je već poznata.', count( $cbc_open ), 'connect-by-code' ), count( $cbc_open ) )
								: __( 'Svi gotovi predlošci su već dodani.', 'connect-by-code' )
						);
						?>
					</span>
				</span>
			</label>
			<label class="wizard__choice">
				<input type="radio" name="cbc_source_mode" value="custom">
				<span class="wizard__choice-body">
					<span class="wizard__choice-logo wizard__choice-logo--custom" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Vlastiti izvor', 'connect-by-code' ); ?></strong>
					<span class="wizard__choice-text"><?php echo esc_html__( 'Katalog u XML, CSV ili JSON obliku: preko URL-a, FTP-a ili SFTP-a, ili HTTPS-a s klijentskim certifikatom.', 'connect-by-code' ); ?></span>
					<span class="wizard__formats">
						<span class="wizard__tag">XML</span>
						<span class="wizard__tag">CSV</span>
						<span class="wizard__tag">JSON</span>
						<span class="wizard__tag">HTTPS</span>
						<span class="wizard__tag">FTP</span>
						<?php if ( $cbc_sftp ) : ?>
						<span class="wizard__tag">SFTP</span>
						<?php else : ?>
						<span class="wizard__tag" title="<?php echo esc_attr( Ftp::no_sftp() ); ?>"><s>SFTP</s></span>
						<?php endif; ?>
						<span class="wizard__tag"><?php echo esc_html__( 'Certifikat', 'connect-by-code' ); ?></span>
					</span>
				</span>
			</label>
		</div>

		<div class="wizard__templates" data-wizard-mode="template" hidden>
			<h3><?php echo esc_html__( 'Gotovi predlošci', 'connect-by-code' ); ?></h3>
			<div class="wizard__template-list">
				<?php foreach ( $cbc_open as $cbc_id => $cbc_tpl ) : ?>
					<?php
					$cbc_sources = (array) ( $cbc_tpl['sources'] ?? array() );
					$cbc_formats = implode( ' / ', array_unique( array_map( static fn( $s ) => strtoupper( (string) ( $s['format'] ?? '' ) ), $cbc_sources ) ) );
					$cbc_needs   = count( array_filter( (array) ( $cbc_tpl['vars'] ?? array() ), static fn( $v ) => empty( $v['default'] ) ) );
					$cbc_cert    = in_array( 'cert', array_column( $cbc_sources, 'transport' ), true );
					?>
				<label class="wizard__choice">
					<input type="radio" name="template" value="<?php echo esc_attr( $cbc_id ); ?>">
					<span class="wizard__choice-body">
						<span class="wizard__choice-logo"><?php echo $cbc_mark( $cbc_id, (string) $cbc_tpl['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_mark. ?></span>
						<strong><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></strong>
						<span class="wizard__choice-text"><?php echo esc_html( sprintf( /* translators: 1: feed formats, 2: number of sources */ _n( '%1$s, %2$d izvor', '%1$s, %2$d izvora', count( $cbc_sources ), 'connect-by-code' ), $cbc_formats, count( $cbc_sources ) ) ); ?></span>
						<span class="wizard__choice-text"><?php echo esc_html( $cbc_cert ? __( 'Treba: klijentski certifikat (.p12 ili PEM) i PIN ili zaporku', 'connect-by-code' ) : ( 1 === $cbc_needs ? __( 'Treba: adresu feeda s pristupnim podacima', 'connect-by-code' ) : sprintf( /* translators: %d: number of feed addresses to enter */ _n( 'Treba: %d adresu s pristupnim podacima', 'Treba: %d adrese s pristupnim podacima', $cbc_needs, 'connect-by-code' ), $cbc_needs ) ) ); ?></span>
					</span>
				</label>
				<?php endforeach; ?>
			</div>
		</div>

		<input type="radio" name="template" value="custom" hidden>

		<?php foreach ( $cbc_open as $cbc_id => $cbc_tpl ) : ?>
		<fieldset class="wizard__fields wizard__creds" data-wizard-form="<?php echo esc_attr( $cbc_id ); ?>" hidden disabled>
			<div class="wizard__creds-head">
				<span class="wizard__creds-supplier"><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></span>
				<h3><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?></h3>
				<?php /* translators: %s: supplier name */ ?>
				<p><?php echo esc_html( sprintf( __( 'Upiši podatke koje ti je dao %s. Služe samo za dohvat njegovih feedova; sve ostalo predložak već zna.', 'connect-by-code' ), (string) $cbc_tpl['name'] ) ); ?></p>
			</div>
			<?php
			$cbc_vars = (array) ( $cbc_tpl['vars'] ?? array() );

			foreach ( array_filter( $cbc_vars, static fn( $v ) => empty( $v['default'] ) ) as $cbc_var => $cbc_def ) {
				$cbc_row( $cbc_id, (string) $cbc_var, (string) ( $cbc_def['label'] ?? $cbc_var ), ! empty( $cbc_def['secret'] ), empty( $cbc_def['optional'] ), (string) ( $cbc_def['hint'] ?? '' ), (string) ( $cbc_def['type'] ?? '' ) );
			}

			$cbc_preset = array_filter( $cbc_vars, static fn( $v ) => ! empty( $v['default'] ) );
			?>
			<?php if ( $cbc_preset ) : ?>
			<details class="wizard__advanced">
				<summary><?php echo esc_html__( 'Napredno', 'connect-by-code' ); ?></summary>
				<?php
				foreach ( $cbc_preset as $cbc_var => $cbc_def ) {
					/* translators: %s: the template's default value */
					$cbc_row( $cbc_id, (string) $cbc_var, (string) ( $cbc_def['label'] ?? $cbc_var ), false, false, sprintf( __( 'Mijenja se samo ako dobavljač promijeni poslužitelj. Prazno polje znači zadano: %s', 'connect-by-code' ), (string) $cbc_def['default'] ), '', (string) $cbc_def['default'] );
				}
				?>
			</details>
			<?php endif; ?>
			<?php $cbc_note(); ?>
		</fieldset>
		<?php endforeach; ?>

		<fieldset class="wizard__fields" data-wizard-form="custom" hidden disabled>
			<?php
			$cbc_row( 'custom', 'name', __( 'Naziv dobavljača', 'connect-by-code' ), false, true );

			$cbc_source_form  = 'cbc-custom';
			$cbc_source_field = 'values';
			$cbc_source_named = false;
			$cbc_source_block = 'wizard';
			include CBC_PATH . 'templates/partials/source-form.php';
			?>
		</fieldset>

		<?php $cbc_note( true ); ?>

		<?php if ( $cbc_added ) : ?>
		<div class="wizard__others">
			<span class="wizard__others-group">
				<strong><?php echo esc_html__( 'Već dodano:', 'connect-by-code' ); ?></strong>
				<?php foreach ( $cbc_added as $cbc_id => $cbc_tpl ) : ?>
				<span class="wizard__others-item" data-wizard-other><?php echo $cbc_mark( $cbc_id, (string) $cbc_tpl['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_mark. ?><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></span>
				<?php endforeach; ?>
			</span>
		</div>
		<?php endif; ?>

		<div class="wizard__footer">
			<a href="<?php echo esc_url( $cbc_list_url ); ?>" class="btn btn--ghost"><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></a>
			<span class="wizard__hint" data-wizard-hint><?php echo esc_html__( 'Odaberi predložak ili vlastiti izvor.', 'connect-by-code' ); ?></span>
			<button type="button" class="btn btn--primary btn--next" data-wizard="start" disabled><?php echo esc_html__( 'Testiraj izvor', 'connect-by-code' ); ?></button>
		</div>
	</div>
</section>

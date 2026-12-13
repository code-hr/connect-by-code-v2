<?php
/**
 * Step source: the source. First "Gotov predložak" or "Vlastiti izvor", then only that choice.
 * A template's card opens its block "Pristupni podaci": only the template's vars a shop enters
 * (a secret is never shown), two in a row; addresses and certificates take the whole row, the
 * template's preset values are under "Napredne postavke".
 * A custom source is "Podaci o dobavljaču" (logo, name, how it connects) and the source form
 * (partials/source-form.php); more sources are added in step 2. Templates already added are
 * listed in one row below.
 *
 * @var array<string, array> $cbc_templates
 * @var string               $cbc_list_url
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Profile\Profiles;

defined( 'ABSPATH' ) || exit;

$cbc_added_ids = Profiles::all();
$cbc_open      = array_diff_key( $cbc_templates, $cbc_added_ids );
$cbc_added     = array_intersect_key( $cbc_templates, $cbc_added_ids );
$cbc_row       = static function ( string $form, string $name, array $def, bool $preset = false ): void {
	$id     = 'cbc-' . $form . '-' . $name;
	$type   = (string) ( $def['type'] ?? '' );
	$wide   = 'certificate' === $type || str_ends_with( $name, 'url' );
	$need   = ! $preset && empty( $def['optional'] );
	$hint   = $preset
		/* translators: %s: the template's default value */
		? sprintf( __( 'Mijenja se samo ako dobavljač promijeni poslužitelj. Prazno polje znači zadano: %s', 'connect-by-code' ), (string) $def['default'] )
		: (string) ( $def['hint'] ?? '' );
	?>
	<div class="connect__field<?php echo $wide ? ' connect__field--wide' : ''; ?>">
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( (string) ( $def['label'] ?? $name ) ); ?><?php echo $need ? ' <span>*</span>' : ''; ?></label>
		<?php if ( 'certificate' === $type ) : ?>
		<input id="<?php echo esc_attr( $id ); ?>" name="values[<?php echo esc_attr( $name ); ?>]" type="file" accept=".p12,.pfx,.pem,.crt,.key" multiple data-wizard-cert<?php echo $need ? ' required' : ''; ?>>
		<p><?php echo esc_html__( '.p12 ili PEM datoteke (ca.pem, client.pem, key.pem): odaberi sve odjednom.', 'connect-by-code' ); ?></p>
		<?php else : ?>
		<input id="<?php echo esc_attr( $id ); ?>" name="values[<?php echo esc_attr( $name ); ?>]" type="<?php echo ! $preset && ! empty( $def['secret'] ) ? 'password' : 'text'; ?>" autocomplete="off" spellcheck="false"<?php echo $preset ? ' placeholder="' . esc_attr( (string) $def['default'] ) . '"' : ''; ?><?php echo $need ? ' required' : ''; ?>>
			<?php if ( '' !== $hint ) : ?>
		<p><?php echo esc_html( $hint ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php
};
// Where the access data stay: in each template's block, and under a custom source's form (data-wizard-note).
$cbc_note = static function ( bool $custom = false ): void {
	?>
		<p class="wizard__note"<?php echo $custom ? ' data-wizard-note hidden' : ''; ?>>
			<span><?php echo esc_html__( 'Pristupni podaci ostaju u tvojoj trgovini, spremljeni šifrirano, i služe samo za dohvat feeda. Ne prikazuju se ponovno ni u logovima.', 'connect-by-code' ); ?></span>
		</p>
	<?php
};
?>
<section class="wizard__panel is-active" data-step="source" data-wizard-panel>
	<div class="wizard__box">
		<div class="wizard__head">
			<h2><?php echo esc_html__( 'Odaberi izvor', 'connect-by-code' ); ?></h2>
		</div>

		<div class="wizard__modes">
			<label class="wizard__choice wizard__choice--mode<?php echo $cbc_open ? '' : ' is-disabled'; ?>">
				<input type="radio" name="cbc_source_mode" value="template" <?php disabled( ! $cbc_open ); ?>>
				<span class="wizard__choice-body">
					<span class="wizard__choice-logo wizard__choice-logo--templates" aria-hidden="true"></span>
					<span class="wizard__choice-copy">
						<strong><?php echo esc_html__( 'Gotov predložak', 'connect-by-code' ); ?></strong>
						<span class="wizard__choice-text"><?php echo esc_html( $cbc_open ? __( 'Poznati dobavljač: upisuješ samo pristupne podatke.', 'connect-by-code' ) : __( 'Svi gotovi predlošci su već dodani.', 'connect-by-code' ) ); ?></span>
					</span>
				</span>
			</label>
			<label class="wizard__choice wizard__choice--mode">
				<input type="radio" name="cbc_source_mode" value="custom">
				<span class="wizard__choice-body">
					<span class="wizard__choice-logo wizard__choice-logo--custom" aria-hidden="true"></span>
					<span class="wizard__choice-copy">
						<strong><?php echo esc_html__( 'Vlastiti izvor', 'connect-by-code' ); ?></strong>
						<span class="wizard__choice-text"><?php echo esc_html__( 'Bilo koji dobavljač: URL, FTP, SFTP ili HTTPS s certifikatom.', 'connect-by-code' ); ?></span>
					</span>
				</span>
			</label>
		</div>

		<div class="wizard__templates" data-wizard-mode="template" hidden>
			<div class="wizard__template-list">
				<?php foreach ( $cbc_open as $cbc_id => $cbc_tpl ) : ?>
					<?php
					$cbc_sources = (array) ( $cbc_tpl['sources'] ?? array() );
					$cbc_formats = implode( ' / ', array_unique( array_map( static fn( $s ) => strtoupper( (string) ( $s['format'] ?? '' ) ), $cbc_sources ) ) );
					?>
				<label class="wizard__choice">
					<input type="radio" name="template" value="<?php echo esc_attr( $cbc_id ); ?>">
					<span class="wizard__choice-body">
						<span class="wizard__choice-logo"><?php echo Supplier_List::mark( $cbc_id, (string) $cbc_tpl['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Supplier_List::mark(). ?></span>
						<strong><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></strong>
						<span class="wizard__choice-text"><?php echo esc_html( sprintf( /* translators: 1: feed formats, 2: number of sources */ _n( '%1$s · %2$d izvor', '%1$s · %2$d izvora', count( $cbc_sources ), 'connect-by-code' ), $cbc_formats, count( $cbc_sources ) ) ); ?></span>
					</span>
				</label>
				<?php endforeach; ?>
			</div>
		</div>

		<input type="radio" name="template" value="custom" hidden>

		<?php foreach ( $cbc_open as $cbc_id => $cbc_tpl ) : ?>
			<?php
			$cbc_vars   = (array) ( $cbc_tpl['vars'] ?? array() );
			$cbc_preset = array_filter( $cbc_vars, static fn( $v ) => ! empty( $v['default'] ) );
			?>
		<fieldset class="connect wizard__fields wizard__creds" data-wizard-form="<?php echo esc_attr( $cbc_id ); ?>" hidden disabled>
			<div class="wizard__creds-head">
				<span class="wizard__creds-logo"><?php echo Supplier_List::mark( $cbc_id, (string) $cbc_tpl['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Supplier_List::mark(). ?></span>
				<div>
					<h3><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?></h3>
					<?php /* translators: %s: supplier name */ ?>
					<p><?php echo esc_html( sprintf( __( 'Upiši podatke koje ti je dao %s; sve ostalo predložak već zna.', 'connect-by-code' ), (string) $cbc_tpl['name'] ) ); ?></p>
				</div>
			</div>
			<div class="connect__grid">
				<?php
				foreach ( array_diff_key( $cbc_vars, $cbc_preset ) as $cbc_var => $cbc_def ) {
					$cbc_row( $cbc_id, (string) $cbc_var, (array) $cbc_def );
				}
				?>
			</div>
			<?php if ( $cbc_preset ) : ?>
			<details class="connect__advanced">
				<summary><?php echo esc_html__( 'Napredne postavke', 'connect-by-code' ); ?></summary>
				<div class="connect__grid">
					<?php
					foreach ( $cbc_preset as $cbc_var => $cbc_def ) {
						$cbc_row( $cbc_id, (string) $cbc_var, (array) $cbc_def, true );
					}
					?>
				</div>
			</details>
			<?php endif; ?>
			<?php $cbc_note(); ?>
		</fieldset>
		<?php endforeach; ?>

		<fieldset class="connect wizard__fields" data-wizard-form="custom" hidden disabled>
			<div class="connect__group">
				<h3 class="connect__title"><?php echo esc_html__( 'Podaci o dobavljaču', 'connect-by-code' ); ?></h3>
				<div class="connect__identity">
					<?php
					$cbc_logo_supplier = '';
					$cbc_logo_name     = '';
					include CBC_PATH . 'templates/partials/logo.php';
					?>
					<div class="connect__field">
						<label for="cbc-custom-name"><?php echo esc_html__( 'Naziv dobavljača', 'connect-by-code' ); ?> <span>*</span></label>
						<input id="cbc-custom-name" name="values[name]" type="text" autocomplete="off" spellcheck="false" required>
					</div>
				</div>
			</div>
			<?php
			$cbc_source_form  = 'cbc-custom';
			$cbc_source_field = 'values';
			$cbc_source_named = false;
			$cbc_source_level = 'h3';
			include CBC_PATH . 'templates/partials/source-form.php';
			?>
		</fieldset>

		<?php $cbc_note( true ); ?>

		<?php if ( $cbc_added ) : ?>
		<div class="wizard__others">
			<strong><?php echo esc_html__( 'Već dodano:', 'connect-by-code' ); ?></strong>
			<?php foreach ( $cbc_added as $cbc_id => $cbc_tpl ) : ?>
			<span class="wizard__others-item" data-wizard-other><?php echo Supplier_List::mark( $cbc_id, (string) $cbc_tpl['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Supplier_List::mark(). ?><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></span>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>

		<div class="wizard__footer">
			<a href="<?php echo esc_url( $cbc_list_url ); ?>" class="btn btn--ghost"><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></a>
			<span class="wizard__hint" data-wizard-hint><?php echo esc_html__( 'Odaberi predložak ili vlastiti izvor.', 'connect-by-code' ); ?></span>
			<button type="button" class="btn btn--primary btn--next" data-wizard="start" disabled><?php echo esc_html__( 'Testiraj izvor', 'connect-by-code' ); ?></button>
		</div>
	</div>
</section>

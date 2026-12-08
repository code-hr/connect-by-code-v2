<?php
/**
 * Korak 1: izvor. Najprije izbor "Gotov predložak" ili "Vlastiti feed (URL)", zatim samo odabrana
 * varijanta. Dodani i još nepodržani predlošci su sažeti u jedan redak ispod.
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
$cbc_soon      = array(
	'also' => array( 'ALSO', __( 'Treba SFTP za slike i opise', 'connect-by-code' ) ),
	'msan' => array( 'MSAN', __( 'Treba klijentski certifikat', 'connect-by-code' ) ),
);
$cbc_mark      = static function ( string $id, string $name ): string {
	$logo = Supplier_List::logo( $id );

	if ( '' !== $logo ) {
		return '<img src="' . esc_url( $logo ) . '" alt="">';
	}

	$words    = preg_split( '/\s+/', trim( $name ) ) ?: array( $name );
	$initials = count( $words ) > 1 ? mb_substr( $words[0], 0, 1 ) . mb_substr( $words[1], 0, 1 ) : mb_substr( $name, 0, mb_strlen( $name ) <= 3 ? 3 : 2 );

	return '<span class="cdc-monogram" aria-hidden="true">' . esc_html( mb_strtoupper( $initials ) ) . '</span>';
};
$cbc_row       = static function ( string $form, string $name, string $label, bool $secret, bool $required, string $hint = '' ): void {
	$id = 'cbc-' . $form . '-' . $name;
	?>
	<div class="cdc-form-row full-width">
		<label class="cdc-form-label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?><?php echo $required ? ' <span class="cdc-required">*</span>' : ''; ?></label>
		<input class="cdc-form-input" id="<?php echo esc_attr( $id ); ?>" name="values[<?php echo esc_attr( $name ); ?>]" type="<?php echo $secret ? 'password' : 'text'; ?>" autocomplete="off" spellcheck="false"<?php echo $required ? ' required' : ''; ?>>
		<?php if ( '' !== $hint ) : ?>
		<p class="cdc-form-hint"><?php echo esc_html( $hint ); ?></p>
		<?php endif; ?>
	</div>
	<?php
};
?>
<div class="cdc-wizard-panel step-1 is-active" data-step="1">
	<div class="cdc-wizard-main">
		<div class="cdc-wizard-panel__head">
			<div>
				<h2><?php echo esc_html__( 'Odaberi izvor', 'connect-by-code' ); ?></h2>
				<p><?php echo esc_html__( 'Gotov predložak već zna strukturu feeda; vlastiti izvor povezuješ u sljedećim koracima.', 'connect-by-code' ); ?></p>
			</div>
		</div>

		<div class="cdc-supplier-grid cdc-choice-group cdc-source-mode">
			<label class="cdc-supplier-card<?php echo $cbc_open ? '' : ' is-disabled'; ?>">
				<input type="radio" name="cbc_source_mode" value="template" <?php disabled( ! $cbc_open ); ?>>
				<div class="cdc-supplier-card__inner">
					<div class="cdc-supplier-card__logo"><span class="dashicons dashicons-screenoptions"></span></div>
					<strong class="cdc-supplier-card__name"><?php echo esc_html__( 'Gotov predložak', 'connect-by-code' ); ?></strong>
					<span class="cdc-supplier-card__type">
						<?php
						echo esc_html(
							$cbc_open
								? sprintf( /* translators: %d: number of templates that can still be added */ _n( '%d predložak spreman za dodavanje; struktura feeda je već poznata.', '%d predloška spremna za dodavanje; struktura feeda je već poznata.', count( $cbc_open ), 'connect-by-code' ), count( $cbc_open ) )
								: __( 'Svi gotovi predlošci su već dodani.', 'connect-by-code' )
						);
						?>
					</span>
				</div>
			</label>
			<label class="cdc-supplier-card">
				<input type="radio" name="cbc_source_mode" value="custom">
				<div class="cdc-supplier-card__inner">
					<div class="cdc-supplier-card__logo"><span class="dashicons dashicons-admin-settings"></span></div>
					<strong class="cdc-supplier-card__name"><?php echo esc_html__( 'Vlastiti feed (URL)', 'connect-by-code' ); ?></strong>
					<span class="cdc-supplier-card__type"><?php echo esc_html__( 'Adresa kataloga u XML, CSV ili JSON obliku, preko HTTPS-a.', 'connect-by-code' ); ?></span>
					<div class="cdc-custom-connect-label__formats">
						<span class="cdc-format-tag">XML</span>
						<span class="cdc-format-tag">CSV</span>
						<span class="cdc-format-tag">JSON</span>
						<span class="cdc-format-tag">HTTPS</span>
						<span class="cdc-format-tag" title="<?php echo esc_attr__( 'Uskoro', 'connect-by-code' ); ?>"><s>FTP / SFTP</s></span>
						<span class="cdc-format-tag" title="<?php echo esc_attr__( 'Uskoro', 'connect-by-code' ); ?>"><s><?php echo esc_html__( 'Certifikat', 'connect-by-code' ); ?></s></span>
					</div>
				</div>
			</label>
		</div>

		<div data-cbc-panel="template" hidden>
			<h3 class="cdc-wizard-section-title"><?php echo esc_html__( 'Gotovi predlošci', 'connect-by-code' ); ?></h3>
			<div class="cdc-supplier-grid cdc-template-grid">
				<?php foreach ( $cbc_open as $cbc_id => $cbc_tpl ) : ?>
					<?php
					$cbc_sources = (array) ( $cbc_tpl['sources'] ?? array() );
					$cbc_formats = implode( ' / ', array_unique( array_map( static fn( $s ) => strtoupper( (string) ( $s['format'] ?? '' ) ), $cbc_sources ) ) );
					$cbc_needs   = count( (array) ( $cbc_tpl['vars'] ?? array() ) );
					?>
				<label class="cdc-supplier-card">
					<input type="radio" name="template" value="<?php echo esc_attr( $cbc_id ); ?>">
					<div class="cdc-supplier-card__inner">
						<div class="cdc-supplier-card__logo"><?php echo $cbc_mark( $cbc_id, (string) $cbc_tpl['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_mark. ?></div>
						<strong class="cdc-supplier-card__name"><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></strong>
						<span class="cdc-supplier-card__type"><?php echo esc_html( sprintf( /* translators: 1: feed formats, 2: number of sources */ _n( '%1$s, %2$d izvor', '%1$s, %2$d izvora', count( $cbc_sources ), 'connect-by-code' ), $cbc_formats, count( $cbc_sources ) ) ); ?></span>
						<span class="cdc-supplier-card__type"><?php echo esc_html( 1 === $cbc_needs ? __( 'Treba: adresu feeda s pristupnim podacima', 'connect-by-code' ) : sprintf( /* translators: %d: number of feed addresses to enter */ _n( 'Treba: %d adresu s pristupnim podacima', 'Treba: %d adrese s pristupnim podacima', $cbc_needs, 'connect-by-code' ), $cbc_needs ) ); ?></span>
					</div>
				</label>
				<?php endforeach; ?>
			</div>
		</div>

		<div data-cbc-panel="custom" hidden>
			<input type="radio" name="template" value="custom" hidden>
		</div>

		<?php foreach ( $cbc_open as $cbc_id => $cbc_tpl ) : ?>
		<fieldset class="cdc-wizard-form cdc-wizard-creds" data-form="<?php echo esc_attr( $cbc_id ); ?>" hidden disabled>
			<?php
			foreach ( (array) ( $cbc_tpl['vars'] ?? array() ) as $cbc_var => $cbc_def ) {
				$cbc_row( $cbc_id, (string) $cbc_var, (string) ( $cbc_def['label'] ?? $cbc_var ), ! empty( $cbc_def['secret'] ), true );
			}
			?>
		</fieldset>
		<?php endforeach; ?>

		<fieldset class="cdc-wizard-form cdc-wizard-creds" data-form="custom" hidden disabled>
			<?php
			$cbc_row( 'custom', 'name', __( 'Naziv dobavljača', 'connect-by-code' ), false, true );
			$cbc_row( 'custom', 'url', __( 'Adresa feeda (URL)', 'connect-by-code' ), true, true, __( 'Ako je token ili lozinka u adresi, upiši cijelu adresu. Sprema se šifrirano i ne prikazuje se ponovno.', 'connect-by-code' ) );
			?>
			<div class="cdc-form-row full-width">
				<label class="cdc-form-label" for="cbc-custom-format"><?php echo esc_html__( 'Format', 'connect-by-code' ); ?></label>
				<select class="cdc-form-select cdc-form-input" id="cbc-custom-format" name="values[format]">
					<option value=""><?php echo esc_html__( 'Prepoznaj automatski', 'connect-by-code' ); ?></option>
					<option value="xml">XML</option>
					<option value="csv">CSV</option>
					<option value="json">JSON</option>
				</select>
			</div>
			<?php
			$cbc_row( 'custom', 'user', __( 'Korisničko ime (Basic auth, neobavezno)', 'connect-by-code' ), false, false );
			$cbc_row( 'custom', 'pass', __( 'Lozinka (Basic auth, neobavezno)', 'connect-by-code' ), true, false );
			?>
		</fieldset>

		<p class="cdc-source-note" data-cbc-note hidden>
			<span class="dashicons dashicons-lock"></span>
			<span><strong><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?>:</strong>
			<?php echo esc_html__( 'Ostaju u tvojoj trgovini, spremljeni šifrirano, i služe samo za dohvat feeda dobavljača. Ne prikazuju se ponovno ni u logovima.', 'connect-by-code' ); ?></span>
		</p>

		<?php if ( $cbc_added || $cbc_soon ) : ?>
		<div class="cdc-source-others">
			<?php if ( $cbc_added ) : ?>
			<span class="cdc-source-others__group">
				<strong><?php echo esc_html__( 'Već dodano:', 'connect-by-code' ); ?></strong>
				<?php foreach ( $cbc_added as $cbc_id => $cbc_tpl ) : ?>
				<span class="cdc-source-others__item"><?php echo $cbc_mark( $cbc_id, (string) $cbc_tpl['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_mark. ?><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></span>
				<?php endforeach; ?>
			</span>
			<?php endif; ?>
			<span class="cdc-source-others__group">
				<strong><?php echo esc_html__( 'Uskoro:', 'connect-by-code' ); ?></strong>
				<?php foreach ( $cbc_soon as $cbc_id => $cbc_info ) : ?>
				<span class="cdc-source-others__item"><?php echo $cbc_mark( $cbc_id, $cbc_info[0] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_mark. ?><?php echo esc_html( $cbc_info[0] . ' (' . mb_strtolower( mb_substr( $cbc_info[1], 0, 1 ) ) . mb_substr( $cbc_info[1], 1 ) . ')' ); ?></span>
				<?php endforeach; ?>
			</span>
		</div>
		<?php endif; ?>

		<div class="cdc-wizard-footer">
			<div class="cdc-wizard-footer__step is-active">
				<a href="<?php echo esc_url( $cbc_list_url ); ?>" class="cdc-btn cdc-btn--ghost"><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></a>
				<span class="cdc-form-hint" id="cbc-start-hint"><?php echo esc_html__( 'Odaberi predložak ili vlastiti izvor.', 'connect-by-code' ); ?></span>
				<button type="button" class="cdc-btn cdc-btn--primary" data-wizard="start" disabled>
					<?php echo esc_html__( 'Testiraj izvor', 'connect-by-code' ); ?>
					<span class="dashicons dashicons-arrow-right-alt"></span>
				</button>
			</div>
		</div>
	</div>

</div>

<?php
/**
 * Korak 1: izvor. Gotov predložak iz profiles/ ili vlastiti URL (XML, CSV, JSON).
 *
 * @var array<string, array> $cbc_templates
 * @var string               $cbc_list_url
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Profile\Profiles;

defined( 'ABSPATH' ) || exit;

$cbc_added = Profiles::all();
$cbc_soon  = array(
	'also' => array( 'ALSO', __( 'Treba SFTP za slike i opise', 'connect-by-code' ) ),
	'msan' => array( 'MSAN', __( 'Treba klijentski certifikat', 'connect-by-code' ) ),
);
$cbc_row   = static function ( string $form, string $name, string $label, bool $secret, bool $required, string $hint = '' ): void {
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

		<h3 class="cdc-wizard-section-title"><?php echo esc_html__( 'Gotovi predlošci', 'connect-by-code' ); ?></h3>
		<div class="cdc-supplier-grid">
			<?php foreach ( $cbc_templates as $cbc_id => $cbc_tpl ) : ?>
				<?php $cbc_is_added = isset( $cbc_added[ $cbc_id ] ); ?>
			<label class="cdc-supplier-card<?php echo $cbc_is_added ? ' is-added' : ''; ?>">
				<input type="radio" name="template" value="<?php echo esc_attr( $cbc_id ); ?>" <?php disabled( $cbc_is_added ); ?>>
				<div class="cdc-supplier-card__inner">
					<div class="cdc-supplier-card__logo">
						<?php if ( '' !== Supplier_List::logo( $cbc_id ) ) : ?>
						<img src="<?php echo esc_url( Supplier_List::logo( $cbc_id ) ); ?>" alt="">
						<?php endif; ?>
					</div>
					<strong class="cdc-supplier-card__name"><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></strong>
					<span class="cdc-supplier-card__type"><?php echo esc_html( $cbc_is_added ? __( 'Već je dodan', 'connect-by-code' ) : __( 'Gotov predložak', 'connect-by-code' ) ); ?></span>
				</div>
			</label>
			<?php endforeach; ?>
			<?php foreach ( $cbc_soon as $cbc_id => $cbc_info ) : ?>
			<label class="cdc-supplier-card is-disabled" title="<?php echo esc_attr( $cbc_info[1] ); ?>">
				<input type="radio" disabled>
				<div class="cdc-supplier-card__inner">
					<div class="cdc-supplier-card__logo"><img src="<?php echo esc_url( Supplier_List::logo( $cbc_id ) ); ?>" alt=""></div>
					<strong class="cdc-supplier-card__name"><?php echo esc_html( $cbc_info[0] ); ?></strong>
					<span class="cdc-supplier-card__type"><span class="cdc-soon-badge"><?php echo esc_html__( 'Uskoro', 'connect-by-code' ); ?></span> <?php echo esc_html( $cbc_info[1] ); ?></span>
				</div>
			</label>
			<?php endforeach; ?>
		</div>

		<div class="cdc-custom-connect">
			<h3 class="cdc-wizard-section-title"><?php echo esc_html__( 'Vlastiti izvor', 'connect-by-code' ); ?></h3>
			<label class="cdc-custom-connect-label">
				<input type="radio" name="template" value="custom">
				<div class="cdc-custom-connect-label__inner">
					<div class="cdc-custom-connect__icon dashicons dashicons-admin-settings"></div>
					<div class="cdc-custom-connect-label__content">
						<strong><?php echo esc_html__( 'Feed na URL-u', 'connect-by-code' ); ?></strong>
						<p><?php echo esc_html__( 'Adresa kataloga u XML, CSV ili JSON obliku, preko HTTPS-a.', 'connect-by-code' ); ?></p>
					</div>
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

		<?php foreach ( $cbc_templates as $cbc_id => $cbc_tpl ) : ?>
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

		<div class="cdc-help-box is-safe">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-shield"></span>
				<strong><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?></strong>
			</div>
			<p><?php echo esc_html__( 'Ostaju u tvojoj trgovini, spremljeni šifrirano, i služe samo za dohvat feeda dobavljača. Ne prikazuju se ponovno ni u logovima.', 'connect-by-code' ); ?></p>
		</div>
		<div class="cdc-wizard-footer">
			<div class="cdc-wizard-footer__step is-active">
				<a href="<?php echo esc_url( $cbc_list_url ); ?>" class="cdc-btn cdc-btn--ghost"><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></a>
				<button type="button" class="cdc-btn cdc-btn--primary" data-wizard="start">
					<?php echo esc_html__( 'Testiraj izvor', 'connect-by-code' ); ?>
					<span class="dashicons dashicons-arrow-right-alt"></span>
				</button>
			</div>
		</div>
	</div>

</div>

<?php
/**
 * Turns the credential fields the server describes into wizard markup.
 *
 * Reuses the .cdc-form-* classes so the fields match the rest of the wizard.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

defined( 'ABSPATH' ) || exit;

class Credential_Renderer {

	/**
	 * @param array<string, mixed>  $supplier One entry from Suppliers::all().
	 * @param array<string, string> $values   Saved fields for the supplier page. Empty in the wizard.
	 */
	public static function render( array $supplier, array $values = array(), array $saved = array() ): void {
		$groups = self::groups( (string) $supplier['id'] );
		$sole   = self::sole( $supplier['fields'] );

		if ( null === $groups ) {
			foreach ( $supplier['fields'] as $field ) {
				self::field( (string) $supplier['id'], $field, $values, $sole, $saved );
			}

			return;
		}

		$by_name = array();

		foreach ( $supplier['fields'] as $field ) {
			$by_name[ (string) $field['name'] ] = $field;
		}

		echo '<div class="cdc-sources cdc-sources--template"><div class="cdc-sources__list">';

		foreach ( $groups as $group ) {
			$stack = ! empty( $group['stack'] );

			echo '<section class="cdc-source' . ( $stack ? ' cdc-source--stack' : '' ) . '">';
			echo '<div class="cdc-source__head"><strong>' . esc_html( $group['title'] ) . '</strong>';

			if ( ! empty( $group['optional'] ) ) {
				echo '<div class="cdc-source__tools"><span class="cdc-badge cdc-badge--text">' . esc_html__( 'Neobavezno', 'connect-by-code' ) . '</span></div>';
			}

			echo '</div><div class="cdc-source__body">';

			if ( '' !== $group['text'] ) {
				echo '<p class="cdc-template-card__text">' . esc_html( $group['text'] ) . '</p>';
			}

			foreach ( $group['fields'] as $name ) {
				if ( isset( $by_name[ $name ] ) ) {
					self::field( (string) $supplier['id'], $by_name[ $name ], $values, $sole, $saved );
					unset( $by_name[ $name ] );
				}
			}

			echo '</div></section>';
		}

		echo '</div></div>';

		foreach ( $by_name as $field ) {
			if ( 'note' === $field['type'] ) {
				continue;
			}

			self::field( (string) $supplier['id'], $field, $values, $sole, $saved );
		}
	}

	/**
	 * Visual groups for a quick template. Field names stay the ones the server already expects.
	 *
	 * @return list<array{title: string, text: string, fields: list<string>, optional?: bool, stack?: bool}>|null
	 */
	private static function groups( string $id ): ?array {
		$groups = array(
			'also'      => array(
				array(
					'title'  => 'XML katalog',
					'text'   => '',
					'fields' => array( 'access', 'link', 'customer', 'password' ),
				),
				array(
					'title'    => 'SFTP',
					'text'     => 'Točna zaliha, hrvatski nazivi kategorija, galerija i opis. Poslužitelj je već u predlošku.',
					'fields'   => array( 'sftp_user', 'sftp_password' ),
					'optional' => true,
				),
				array(
					'title'    => 'Tehnički listovi',
					'text'     => 'SCI broj otvara specifikacije s ALSO tehničkih listova.',
					'fields'   => array( 'sci' ),
					'optional' => true,
					'stack'    => true,
				),
			),
			'asbis'     => array(
				array(
					'title'  => 'XML katalog',
					'text'   => 'Ista prijava pokriva katalog i cjenik.',
					'fields' => array( 'access', 'link', 'username', 'password' ),
				),
			),
			'microline' => array(
				array(
					'title'  => 'XML katalog',
					'text'   => 'Ista prijava pokriva katalog, cijene, fotografije i specifikacije.',
					'fields' => array( 'access', 'link', 'customer_key', 'password' ),
				),
			),
			'msan'      => array(
				array(
					'title'  => 'Certifikat',
					'text'   => 'Isti certifikat pokriva katalog, cijene, barkodove i specifikacije.',
					'fields' => array( 'cert_mode', 'p12', 'client_file', 'key_file', 'ca_file', 'passphrase' ),
					'stack'  => true,
				),
			),
		);

		return $groups[ $id ] ?? null;
	}

	/**
	 * A mode with a single visible input spans the row. Two inputs, such as code and password, stay side by side.
	 *
	 * @param list<array<string, mixed>> $fields
	 * @return array<string, true> Field names.
	 */
	private static function sole( array $fields ): array {
		$modes  = array();
		$inputs = array();

		foreach ( $fields as $field ) {
			if ( 'choice' === $field['type'] ) {
				foreach ( array_keys( $field['options'] ) as $key ) {
					$modes[ (string) $key ] = true;
				}
			}

			if ( ! in_array( $field['type'], array( 'choice', 'note' ), true ) ) {
				$inputs[] = $field;
			}
		}

		if ( array() === $modes ) {
			$modes[''] = true;
		}

		$sole = array();

		foreach ( array_keys( $modes ) as $mode ) {
			$visible = array();

			foreach ( $inputs as $field ) {
				$when = array_map( 'trim', explode( ',', (string) $field['show_when'] ) );

				if ( '' === (string) $field['show_when'] || in_array( $mode, $when, true ) ) {
					$visible[] = (string) $field['name'];
				}
			}

			if ( 1 === count( $visible ) ) {
				$sole[ $visible[0] ] = true;
			}
		}

		return $sole;
	}

	/**
	 * @param array<string, mixed>  $field
	 * @param array<string, string> $values
	 * @param array<string, true>   $sole
	 */
	private static function field( string $slug, array $field, array $values, array $sole, array $saved = array() ): void {
		$name = $field['name'];
		$type = $field['type'];

		if ( 'note' === $type ) {
			self::note( $field );
			return;
		}

		$input_id = 'cbc_' . $slug . '_' . $name;
		$input_nm = 'credentials[' . $slug . '][' . $name . ']';
		$stored   = (string) ( $values[ 'file_' . $name ] ?? '' );
		$required = $field['required'] && ( 'file' !== $type || '' === $stored );
		$value    = (string) ( $values[ $name ] ?? '' );
		$classes  = array( 'cdc-form-row' );

		if ( ! empty( $field['wide'] ) || isset( $sole[ $name ] ) || in_array( $type, array( 'url', 'choice' ), true ) || ( in_array( $slug, array( 'also', 'asbis' ), true ) && 'link' === $name ) ) {
			$classes[] = 'full-width';
		}

		if ( 'also' === $slug && in_array( $name, array( 'sftp_user', 'sftp_password', 'sci' ), true ) ) {
			$classes[] = 'is-third';
		}

		if ( in_array( $name, array( 'label', 'logo' ), true ) ) {
			$classes[] = 'cdc-form-row--identity';
		}

		if ( in_array( $name, array( 'extra_code', 'sheets_path' ), true ) ) {
			$classes[] = 'cdc-form-row--unused';
		}

		if ( in_array( $name, array( 'url', 'offers_url', 'catalog_path', 'offers_path' ), true ) ) {
			$classes[] = 'cdc-source-driven';
		}

		printf(
			'<div class="%s"%s>',
			esc_attr( implode( ' ', $classes ) ),
			'' !== $field['show_when'] ? ' data-show-when="' . esc_attr( $field['show_when'] ) . '"' : ''
		);

		if ( 'choice' !== $type ) {
			printf(
				'<label class="cdc-form-label" for="%s">%s%s</label>',
				esc_attr( $input_id ),
				esc_html( $field['label'] ),
				$required ? ' <span class="cdc-required">*</span>' : ''
			);
		}

		switch ( $type ) {
			case 'password':
				self::password( $input_id, $input_nm, $required, $name, $value, ! empty( $saved[ $name ] ) );
				break;

			case 'file':
				self::file( $input_id, $input_nm, $field['accept'], $required, $stored, 'logo' === $name ? (string) ( $values['logo_preview'] ?? '' ) : '' );
				break;

			case 'choice':
				self::choice( $slug, $field, '' !== $value ? $value : (string) $field['default'] );
				break;

			default:
				self::text( $input_id, $input_nm, $type, '' !== $value ? $value : (string) $field['default'], $required );
				break;
		}

		if ( '' !== $field['description'] ) {
			printf( '<p class="cdc-form-hint">%s</p>', esc_html( $field['description'] ) );
		}

		if ( 'file' === $type && '' !== $stored ) {
			$kept = 'logo' === $name
				? __( 'Ako ne odabereš novu sliku, ostaje spremljeni logo.', 'connect-by-code' )
				: __( 'Ako ne odabereš novu datoteku, ostaje spremljeni certifikat.', 'connect-by-code' );

			echo '<p class="cdc-form-hint is-stored">' . esc_html( $kept ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private static function note( array $field ): void {
		printf(
			'<div class="cdc-form-row full-width cdc-form-note"><strong>%s</strong>%s</div>',
			esc_html( $field['label'] ),
			'' !== $field['description'] ? '<p class="cdc-form-hint">' . esc_html( $field['description'] ) . '</p>' : ''
		);
	}

	private static function text( string $id, string $name, string $type, string $value, bool $required ): void {
		printf(
			'<input type="%s" id="%s" name="%s" class="cdc-form-input" value="%s"%s>',
			esc_attr( $type ),
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( $value ),
			$required ? ' data-cbc-required="1"' : ''
		);
	}

	private static function password( string $id, string $name, bool $required, string $field, string $value, bool $saved ): void {
		$kept = $saved || '' !== $value;
		?>
		<div class="cdc-form-input-wrap">
			<input type="password" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>"
				class="cdc-form-input" value="" autocomplete="<?php echo $kept ? 'off' : 'new-password'; ?>"<?php echo $required ? ' data-cbc-required="1"' : ''; ?><?php echo $kept ? ' data-secret-saved="1" data-secret-field="' . esc_attr( $field ) . '"' : ''; ?>>
			<button type="button" class="cdc-form-input-toggle" aria-label="<?php esc_attr_e( 'Prikaži/sakrij lozinku', 'connect-by-code' ); ?>">
				<span class="dashicons dashicons-visibility"></span>
			</button>
		</div>
		<?php
	}

	private static function file( string $id, string $name, string $accept, bool $required, string $stored, string $preview = '' ): void {
		$empty = __( 'Nije odabrana datoteka', 'connect-by-code' );
		$label = '' !== $stored ? $stored : $empty;
		?>
		<div class="cdc-form-file<?php echo '' !== $stored ? ' has-file' : ''; ?>">
			<?php if ( '' !== $preview ) : ?>
			<img class="cdc-form-file__preview" src="<?php echo esc_url( $preview ); ?>" alt="">
			<?php endif; ?>
			<input type="file" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>"
				class="cdc-form-file-input"<?php echo '' !== $accept ? ' accept="' . esc_attr( $accept ) . '"' : ''; ?><?php echo $required ? ' data-cbc-required="1"' : ''; ?>>
			<label class="cdc-form-file__btn" for="<?php echo esc_attr( $id ); ?>">
				<span class="dashicons dashicons-upload" aria-hidden="true"></span>
				<?php esc_html_e( 'Odaberi datoteku', 'connect-by-code' ); ?>
			</label>
			<span class="cdc-form-file__name" data-empty="<?php echo esc_attr( $empty ); ?>"<?php echo '' !== $stored ? ' data-stored="' . esc_attr( $stored ) . '"' : ''; ?>><?php echo esc_html( $label ); ?></span>
			<button type="button" class="cdc-form-file-remove" hidden
				aria-label="<?php esc_attr_e( 'Ukloni odabranu datoteku', 'connect-by-code' ); ?>">
				<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
			</button>
		</div>
		<?php
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private static function choice( string $slug, array $field, string $selected ): void {
		$name  = $field['name'];
		$group = 'cbc_' . $slug . '_' . $name;

		printf(
			'<span class="cdc-form-label">%s</span><div class="cdc-choice-group cdc-supplier-grid" data-toggle-group="%s">',
			esc_html( $field['label'] ),
			esc_attr( $name )
		);

		foreach ( $field['options'] as $key => $option ) {
			$key     = (string) $key;
			$checked = $key === $selected;
			$icon    = '' !== $option['icon'] ? $option['icon'] : 'dashicons-admin-network';
			?>
			<label class="cdc-choice cdc-supplier-card<?php echo $checked ? ' is-selected' : ''; ?>">
				<input type="radio" name="credentials[<?php echo esc_attr( $slug ); ?>][<?php echo esc_attr( $name ); ?>]"
					value="<?php echo esc_attr( $key ); ?>" <?php checked( $checked ); ?>
					data-toggle-value="<?php echo esc_attr( $key ); ?>"
					id="<?php echo esc_attr( $group . '_' . $key ); ?>">
				<div class="cdc-supplier-card__inner">
					<div class="cdc-supplier-card__logo">
						<span class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
					</div>
					<strong class="cdc-supplier-card__name"><?php echo esc_html( $option['label'] ); ?></strong>
					<?php if ( '' !== $option['type'] ) : ?>
						<span class="cdc-supplier-card__type"><?php echo esc_html( $option['type'] ); ?></span>
					<?php endif; ?>
					<?php if ( $option['features'] ) : ?>
						<ul class="cdc-supplier-card__features">
							<?php foreach ( $option['features'] as $feature ) : ?>
								<li>
									<span class="dashicons <?php echo esc_attr( $feature['icon'] ); ?>"></span>
									<?php echo esc_html( $feature['text'] ); ?>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>
			</label>
			<?php
		}

		echo '</div>';
	}
}

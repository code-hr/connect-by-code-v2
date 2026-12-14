<?php
/**
 * How another source than the main one is joined (one component for the mapping and the source
 * list): "Poveži s izvorom" (the main source's sku, the plain join, or another source of the
 * supplier), "Ključ ovog izvora" (its identifier) and, for another source, "Ključ povezanog izvora"
 * (only the chosen source's menu shows). The result of the chosen keys comes from the probe's
 * counts (data-link-pairs: Probe::linking()), so a choice reads nothing again; admin.js link().
 *
 * Only with another source chosen: "Izvor je stablo" opens the hierarchy's keys (record id, parent
 * id, name), its root, whether the root is left out of the path and whether the names are the
 * categories' display names (a translation); a tree is found by a record id or by its full path
 * ("Puna putanja (stablo)" as this source's key), which the linked source gives by one key whose
 * values are the levels or several keys in order (a composite key: data-link-parts). "Pregledaj vezu"
 * shows the paths and the match from the downloads (Probe::link_preview()) before saving.
 *
 * @var array $cbc_link {
 *     @type array<int, array{name: string, path: string}> $own     This source's keys by index.
 *     @type int|null                                     $key     The identifier's index.
 *     @type string                                       $attr    Attribute the identifier's menu also carries for its screen.
 *     @type array<string, array{label: string, keys: array}> $parents Other sources, keys as $own.
 *     @type string                                       $source  The linked source ('' : the main sku).
 *     @type string                                       $id      This source's id (the preview's).
 *     @type string|string[]                              $to      Its key's path, or keys in order (composite).
 *     @type array                                        $tree    Profile tree, or none.
 *     @type bool                                         $path    The identifier is the tree's full path.
 *     @type array[]                                      $pairs   key, source, to, text.
 *     @type bool                                         $dropdown The menus are the plugin's dropdown here (data-cbc-dropdown).
 * }
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_link_dd   = empty( $cbc_link['dropdown'] ) ? '' : ' data-cbc-dropdown';
$cbc_link_tree = (array) ( $cbc_link['tree'] ?? array() );
$cbc_link_full = ! empty( $cbc_link['path'] );
$cbc_link_to   = $cbc_link['to'] ?? '';
$cbc_link_keys = static function ( array $keys, string $chosen, string $attr ) use ( $cbc_link_dd ): void {
	?>
	<select <?php echo $attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes. ?><?php echo $cbc_link_dd; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute. ?>>
		<option value=""><?php echo esc_html__( '— odaberi —', 'connect-by-code' ); ?></option>
		<?php foreach ( $keys as $cbc_k ) : ?>
		<option value="<?php echo esc_attr( $cbc_k['path'] ); ?>" data-link-path="<?php echo esc_attr( $cbc_k['path'] ); ?>"<?php selected( $chosen, $cbc_k['path'] ); ?>><?php echo esc_html( $cbc_k['name'] ); ?></option>
		<?php endforeach; ?>
	</select>
	<?php
};
?>
<div class="link" data-link data-link-id="<?php echo esc_attr( (string) ( $cbc_link['id'] ?? '' ) ); ?>" data-link-pairs="<?php echo esc_attr( (string) wp_json_encode( $cbc_link['pairs'] ) ); ?>" data-link-none="<?php echo esc_attr__( 'Ovi ključevi nemaju nijednu zajedničku vrijednost u analiziranim datotekama.', 'connect-by-code' ); ?>">
	<label class="link__field">
		<span><?php echo esc_html__( 'Poveži s izvorom', 'connect-by-code' ); ?></span>
		<select data-link-source<?php echo $cbc_link_dd; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute. ?>>
			<option value=""><?php echo esc_html__( 'Šifra proizvoda glavnog izvora', 'connect-by-code' ); ?></option>
			<?php foreach ( $cbc_link['parents'] as $cbc_link_id => $cbc_link_parent ) : ?>
			<option value="<?php echo esc_attr( $cbc_link_id ); ?>"<?php selected( $cbc_link['source'], $cbc_link_id ); ?>><?php echo esc_html( $cbc_link_parent['label'] ); ?></option>
			<?php endforeach; ?>
		</select>
	</label>
	<label class="link__field">
		<span><?php echo esc_html__( 'Ključ ovog izvora', 'connect-by-code' ); ?></span>
		<select data-link-key <?php echo esc_attr( $cbc_link['attr'] ); ?><?php echo $cbc_link_dd; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute. ?>>
			<option value=""><?php echo esc_html__( '— odaberi —', 'connect-by-code' ); ?></option>
			<?php foreach ( $cbc_link['own'] as $cbc_link_i => $cbc_link_key ) : ?>
			<option value="<?php echo (int) $cbc_link_i; ?>" data-link-path="<?php echo esc_attr( $cbc_link_key['path'] ); ?>" data-fieldmap-path="<?php echo esc_attr( $cbc_link_key['path'] ); ?>"<?php selected( ! $cbc_link_full && $cbc_link['key'] === $cbc_link_i ); ?>><?php echo esc_html( $cbc_link_key['name'] ); ?></option>
			<?php endforeach; ?>
			<option value="<?php echo esc_attr( ConnectByCode\Profile\Profile::PATH ); ?>" data-link-path="<?php echo esc_attr( ConnectByCode\Profile\Profile::PATH ); ?>" data-fieldmap-path="<?php echo esc_attr( ConnectByCode\Profile\Profile::PATH ); ?>" data-link-full<?php selected( $cbc_link_full ); ?><?php disabled( ! $cbc_link_tree ); ?>><?php echo esc_html__( 'Puna putanja (stablo)', 'connect-by-code' ); ?></option>
		</select>
	</label>
	<?php foreach ( $cbc_link['parents'] as $cbc_link_id => $cbc_link_parent ) : ?>
	<label class="link__field" data-link-to-box="<?php echo esc_attr( $cbc_link_id ); ?>"<?php echo $cbc_link['source'] === $cbc_link_id ? '' : ' hidden'; ?>>
		<span><?php echo esc_html__( 'Ključ povezanog izvora', 'connect-by-code' ); ?></span>
		<?php $cbc_link_keys( $cbc_link_parent['keys'], $cbc_link['source'] === $cbc_link_id && is_string( $cbc_link_to ) ? $cbc_link_to : '', 'data-link-to="' . esc_attr( $cbc_link_id ) . '"' ); ?>
	</label>
	<?php endforeach; ?>
	<?php foreach ( $cbc_link['parents'] as $cbc_link_id => $cbc_link_parent ) : ?>
	<div class="link__parts" data-link-parts="<?php echo esc_attr( $cbc_link_id ); ?>" hidden>
		<span><?php echo esc_html__( 'Ključevi povezanog izvora koji čine putanju (redom, od najviše razine)', 'connect-by-code' ); ?></span>
		<ol data-link-part-list>
			<?php foreach ( $cbc_link['source'] === $cbc_link_id && $cbc_link_full ? (array) $cbc_link_to : array( '' ) as $cbc_link_part ) : ?>
			<li data-link-part>
				<?php $cbc_link_keys( $cbc_link_parent['keys'], (string) $cbc_link_part, 'aria-label="' . esc_attr__( 'Ključ razine', 'connect-by-code' ) . '" data-link-part-key' ); ?>
				<button type="button" class="btn btn--ghost btn--icon btn--trash" aria-label="<?php echo esc_attr__( 'Ukloni ključ', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Ukloni ključ', 'connect-by-code' ); ?>" data-link-part-remove></button>
			</li>
			<?php endforeach; ?>
		</ol>
		<button type="button" class="btn btn--ghost btn--plus" data-link-part-add><?php echo esc_html__( 'Dodaj ključ razine', 'connect-by-code' ); ?></button>
	</div>
	<?php endforeach; ?>
	<p class="link__result" data-link-result hidden></p>
	<div class="link__more" data-link-more<?php echo '' === $cbc_link['source'] ? ' hidden' : ''; ?>>
		<label class="toggle">
			<input type="checkbox" data-link-tree-on<?php checked( (bool) $cbc_link_tree ); ?>>
			<span></span>
			<?php echo esc_html__( 'Izvor je stablo (hijerarhija, npr. kategorije)', 'connect-by-code' ); ?>
		</label>
		<div class="link__tree" data-link-tree<?php echo $cbc_link_tree ? '' : ' hidden'; ?>>
			<?php
			foreach (
				array(
					'id'     => __( 'Identifikator zapisa', 'connect-by-code' ),
					'parent' => __( 'Identifikator roditelja', 'connect-by-code' ),
					'name'   => __( 'Naziv', 'connect-by-code' ),
				) as $cbc_link_part => $cbc_link_label
			) :
				?>
			<label class="link__field">
				<span><?php echo esc_html( $cbc_link_label ); ?></span>
				<?php $cbc_link_keys( array_values( $cbc_link['own'] ), (string) ( $cbc_link_tree[ $cbc_link_part ] ?? '' ), 'data-link-tree-key="' . esc_attr( $cbc_link_part ) . '"' ); ?>
			</label>
			<?php endforeach; ?>
			<label class="link__field">
				<span><?php echo esc_html__( 'Najviša razina', 'connect-by-code' ); ?></span>
				<select data-link-tree-root<?php echo $cbc_link_dd; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute. ?>>
					<option value="empty"<?php selected( 'self' !== ( $cbc_link_tree['root'] ?? '' ) ); ?>><?php echo esc_html__( 'Zapis bez roditelja', 'connect-by-code' ); ?></option>
					<option value="self"<?php selected( 'self' === ( $cbc_link_tree['root'] ?? '' ) ); ?>><?php echo esc_html__( 'Zapis kojem je roditelj on sam', 'connect-by-code' ); ?></option>
				</select>
			</label>
			<label class="toggle">
				<input type="checkbox" data-link-tree-drop<?php checked( ! empty( $cbc_link_tree['drop'] ) ); ?>>
				<span></span>
				<?php echo esc_html__( 'Izostavi najvišu razinu iz putanje', 'connect-by-code' ); ?>
			</label>
			<label class="toggle">
				<input type="checkbox" data-link-tree-label<?php checked( ! empty( $cbc_link_tree['label'] ) ); ?>>
				<span></span>
				<?php echo esc_html__( 'Nazivi su prikazni nazivi kategorija (npr. prijevod)', 'connect-by-code' ); ?>
			</label>
		</div>
		<div class="link__preview" data-link-preview-box<?php echo $cbc_link_tree || $cbc_link_full ? '' : ' hidden'; ?>>
			<button type="button" class="btn btn--ghost" data-link-preview-run><?php echo esc_html__( 'Pregledaj vezu', 'connect-by-code' ); ?></button>
			<div data-link-preview hidden></div>
		</div>
	</div>
</div>

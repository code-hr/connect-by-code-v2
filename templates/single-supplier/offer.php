<?php
/**
 * Tab Ponuda: whose cost and stock go on a product that several suppliers offer (the same SKU).
 * The priority rule needs a license plan with offers. Below, the supplier's selling price (Pricing):
 * its currency and exchange rates, the pricing rules and the price of one of its real products,
 * step by step, from its staged rows (nothing is fetched or written).
 *
 * @var Profile  $cbc_profile
 * @var Rules    $cbc_rules
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Pricing;
use ConnectByCode\Import\Rules;
use ConnectByCode\License\License;
use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

$cbc_offers     = Offers::licensed( License::allows_offers() );
$cbc_stored     = (string) $cbc_rules->data['winner_rule'];
$cbc_rule       = ( ! $cbc_offers && 'priority' === $cbc_stored ) ? 'price' : $cbc_stored;
$cbc_pricing    = $cbc_rules->pricing();
$cbc_shop_cur   = Rules::shop_currency();
$cbc_currencies = Pricing::currencies( $cbc_profile->id, $cbc_profile->currency, $cbc_rules );
$cbc_example    = Pricing::example( $cbc_profile->id, $cbc_rules );
$cbc_money      = static fn( ?float $v, string $currency = '' ): string => null === $v ? '—' : number_format_i18n( $v, 2 ) . ' ' . ( '' === $currency ? $cbc_shop_cur : $currency );
$cbc_levels     = array(
	'sku'            => __( 'marža artikla', 'connect-by-code' ),
	'brand_category' => __( 'marža brenda u kategoriji', 'connect-by-code' ),
	'brand'          => __( 'marža brenda', 'connect-by-code' ),
	'category'       => __( 'marža kategorije', 'connect-by-code' ),
	'default'        => __( 'zadana marža', 'connect-by-code' ),
);
?>
<form class="panel panel--randomize" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
	<?php $cbc_hidden( 'offer' ); ?>
	<div class="panel__head">
		<div>
			<strong><?php echo esc_html__( 'Zajednički proizvodi', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Isti SKU (šifra proizvoda) kod više dobavljača je jedan proizvod; različiti SKU-ovi su uvijek zasebni proizvodi, i s istim EAN-om. Pravilo bira čija nabavna cijena i zaliha idu na njega; ponuda bez zalihe pobjeđuje samo kad zalihe nema nitko.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<div class="panel__body">
		<fieldset class="pick">
			<label class="pick__option">
				<input type="radio" name="winner_rule" value="price" <?php checked( $cbc_rule, 'price' ); ?>>
				<span><strong><?php echo esc_html__( 'Najniža nabavna cijena', 'connect-by-code' ); ?></strong>
				<small><?php echo esc_html__( 'Od ponuda na zalihi pobjeđuje najjeftinija; kod iste cijene viši prioritet.', 'connect-by-code' ); ?></small></span>
			</label>
			<label class="pick__option">
				<input type="radio" name="winner_rule" value="dearest" <?php checked( $cbc_rule, 'dearest' ); ?>>
				<span><strong><?php echo esc_html__( 'Najviša nabavna cijena', 'connect-by-code' ); ?></strong>
				<small><?php echo esc_html__( 'Od ponuda na zalihi pobjeđuje najskuplja; kod iste cijene viši prioritet.', 'connect-by-code' ); ?></small></span>
			</label>
			<label class="pick__option">
				<input type="radio" name="winner_rule" value="most_stock" <?php checked( $cbc_rule, 'most_stock' ); ?>>
				<span><strong><?php echo esc_html__( 'Najveća zaliha', 'connect-by-code' ); ?></strong>
				<small><?php echo esc_html__( 'Od ponuda na zalihi pobjeđuje najveća brojčana količina. Status bez količine ne dobiva izmišljen broj.', 'connect-by-code' ); ?></small></span>
			</label>
			<label class="pick__option<?php echo $cbc_offers ? '' : ' is-disabled'; ?>">
				<input type="radio" name="winner_rule" value="priority" <?php checked( $cbc_rule, 'priority' ); ?> <?php disabled( ! $cbc_offers ); ?>>
				<span><strong><?php echo esc_html__( 'Prioritet dobavljača', 'connect-by-code' ); ?></strong>
				<small><?php echo esc_html( $cbc_offers ? __( 'Od ponuda na zalihi pobjeđuje dobavljač s višim prioritetom, pa niža cijena.', 'connect-by-code' ) : __( 'Dostupno u višem paketu licence.', 'connect-by-code' ) ); ?></small></span>
			</label>
		</fieldset>
		<div class="panel__row">
			<label for="cbc-priority"><?php echo esc_html__( 'Prioritet ovog dobavljača (−100 do 100)', 'connect-by-code' ); ?></label>
			<input type="number" id="cbc-priority" name="priority" min="-100" max="100" step="1" value="<?php echo esc_attr( (string) (int) $cbc_rules->data['priority'] ); ?>" <?php disabled( ! $cbc_offers ); ?>>
		</div>
	</div>
	<div class="supplier__foot">
		<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi', 'connect-by-code' ); ?></button>
	</div>
</form>

<form class="panel panel--money supplier__pricing" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-cbc-dirty>
	<?php $cbc_hidden( 'offer' ); ?>
	<div class="panel__head">
		<div>
			<strong><?php echo esc_html__( 'Prodajna cijena', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Kako iz nabavne cijene ovog dobavljača nastaje cijena u trgovini. Marže su na kartici Kategorije i marže; ovdje su valuta, zaštita zarade, preporučena cijena i zaokruživanje. Promjena vrijedi od sljedećeg ciklusa cijena.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<div class="panel__body">
		<div class="panel__row">
			<label for="cbc-price-currency"><?php echo esc_html__( 'Valuta cijena dobavljača', 'connect-by-code' ); ?></label>
			<?php /* translators: %s: the shop's currency */ ?>
			<input type="text" id="cbc-price-currency" name="currency" maxlength="3" placeholder="<?php echo esc_attr( sprintf( __( 'Valuta trgovine (%s)', 'connect-by-code' ), $cbc_shop_cur ) ); ?>" value="<?php echo esc_attr( $cbc_profile->currency ); ?>">
			<p><?php echo esc_html__( 'Troslovna oznaka (EUR, USD). Prazno: cijene su u valuti trgovine. Valuta po zapisu može se mapirati i kao polje „Valuta cijena”.', 'connect-by-code' ); ?></p>
		</div>
		<?php foreach ( $cbc_currencies as $cbc_code ) : ?>
		<div class="panel__row">
			<?php /* translators: 1: supplier currency, 2: shop currency */ ?>
			<label for="cbc-price-rate-<?php echo esc_attr( $cbc_code ); ?>"><?php echo esc_html( sprintf( __( 'Tečaj: 1 %1$s = ? %2$s', 'connect-by-code' ), $cbc_code, $cbc_shop_cur ) ); ?></label>
			<input type="text" inputmode="decimal" id="cbc-price-rate-<?php echo esc_attr( $cbc_code ); ?>" name="rates[<?php echo esc_attr( $cbc_code ); ?>]" value="<?php echo esc_attr( null === $cbc_rules->rate( $cbc_code ) ? '' : rtrim( rtrim( number_format( (float) $cbc_rules->rate( $cbc_code ), 6, ',', '' ), '0' ), ',' ) ); ?>">
			<p><?php echo esc_html__( 'Upisuješ ga sam; plugin ga nikad ne pogađa ni ne dohvaća. Bez tečaja cijene u toj valuti se ne upisuju.', 'connect-by-code' ); ?></p>
		</div>
		<?php endforeach; ?>
		<?php include CBC_PATH . 'templates/partials/price-rules.php'; ?>
		<h4 class="supplier__example-title"><?php echo esc_html__( 'Primjer izračuna', 'connect-by-code' ); ?></h4>
		<?php if ( ! $cbc_example ) : ?>
		<p class="supplier__note"><?php echo esc_html__( 'Primjer se prikazuje kad dobavljač ima preuzete proizvode s nabavnom cijenom i maržom.', 'connect-by-code' ); ?></p>
		<?php else : ?>
		<p class="supplier__note">
			<?php
			/* translators: 1: product name, 2: SKU */
			echo esc_html( sprintf( __( 'Spremljena pravila na stvarnom proizvodu iz zadnjeg preuzimanja: %1$s (SKU %2$s).', 'connect-by-code' ), '' !== $cbc_example['name'] ? $cbc_example['name'] : '—', $cbc_example['sku'] ) );
			?>
		</p>
		<table class="table supplier__counts supplier__example">
			<tbody>
				<?php
				$cbc_steps = array(
					array( __( 'Nabavna cijena dobavljača (bez PDV-a)', 'connect-by-code' ), $cbc_money( $cbc_example['source'], $cbc_example['currency'] ) ),
				);

				if ( $cbc_example['currency'] !== $cbc_shop_cur ) {
					/* translators: 1: rate, 2: supplier currency, 3: shop currency */
					$cbc_steps[] = array( sprintf( __( 'Tečaj (1 %2$s = %1$s %3$s)', 'connect-by-code' ), number_format_i18n( (float) $cbc_example['rate'], 6 ), $cbc_example['currency'], $cbc_shop_cur ), $cbc_money( $cbc_example['cost'] ) );
				}

				/* translators: 1: margin in percent, 2: where it comes from */
				$cbc_steps[] = array( sprintf( __( 'Marža %1$s %% (%2$s)', 'connect-by-code' ), number_format_i18n( (float) $cbc_example['margin'] * 100, 2 ), $cbc_levels[ $cbc_example['level'] ] ?? $cbc_example['level'] ), $cbc_money( $cbc_example['net'] ) );

				if ( null !== $cbc_example['minimum'] ) {
					$cbc_steps[] = array( $cbc_example['raised'] ? __( 'Minimalna zarada: cijena podignuta na nabavnu + zaradu', 'connect-by-code' ) : __( 'Minimalna zarada: zadovoljena', 'connect-by-code' ), $cbc_money( $cbc_example['minimum'] ) );
				}

				if ( 'off' !== $cbc_pricing['msrp'] ) {
					$cbc_steps[] = array( null === $cbc_example['msrp'] ? __( 'Preporučena cijena: dobavljač je ne daje za ovaj proizvod', 'connect-by-code' ) : ( $cbc_example['capped'] ? __( 'Preporučena cijena (bez PDV-a): cijena spuštena na nju', 'connect-by-code' ) : __( 'Preporučena cijena (bez PDV-a)', 'connect-by-code' ) ), $cbc_money( $cbc_example['msrp'] ) );
				}

				if ( null !== $cbc_example['vat'] ) {
					/* translators: %s: rate in percent */
					$cbc_steps[] = array( sprintf( 'manual' === $cbc_example['tax'] ? __( 'Uvećanje cijene %s %% (porezi WooCommercea isključeni; nije PDV na narudžbi)', 'connect-by-code' ) : __( 'Porez %s %% (porezna klasa proizvoda; trgovina upisuje cijene s porezom)', 'connect-by-code' ), number_format_i18n( (float) $cbc_example['vat'], 2 ) ), '' );
				}

				if ( null !== $cbc_pricing['round'] ) {
					$cbc_steps[] = array( $cbc_example['rounded'] ? __( 'Zaokruživanje', 'connect-by-code' ) : __( 'Zaokruživanje: cijena je već zaokružena', 'connect-by-code' ), $cbc_money( $cbc_example['gross'] ) );
				}

				$cbc_steps[] = array( __( 'Redovna cijena u trgovini', 'connect-by-code' ), $cbc_money( $cbc_example['regular'] ) );

				if ( null !== $cbc_example['sale'] ) {
					$cbc_steps[] = array( __( 'Akcijska cijena u trgovini', 'connect-by-code' ), $cbc_money( $cbc_example['sale'] ) );
				}

				/* translators: %s: profit in percent of the cost */
				$cbc_steps[] = array( sprintf( __( 'Zarada bez PDV-a (%s %% nabavne)', 'connect-by-code' ), number_format_i18n( $cbc_example['cost'] > 0 ? $cbc_example['profit'] / $cbc_example['cost'] * 100 : 0, 2 ) ), $cbc_money( $cbc_example['profit'] ) );

				foreach ( $cbc_steps as [ $cbc_label, $cbc_value ] ) :
					?>
				<tr>
					<th scope="row"><?php echo esc_html( $cbc_label ); ?></th>
					<td><?php echo esc_html( $cbc_value ); ?></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php endif; ?>
	</div>
	<div class="supplier__foot">
		<p class="supplier__note" data-cbc-dirty-note hidden><?php echo esc_html__( 'Imaš nespremljene promjene.', 'connect-by-code' ); ?></p>
		<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi', 'connect-by-code' ); ?></button>
	</div>
</form>

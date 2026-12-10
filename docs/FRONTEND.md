# Frontend: predlošci, SCSS i JS kuke

Pravila za admin ekrane plugina. Vrijede za svaki novi ili prepravljeni ekran.

## Struktura datoteka

```
templates/
  suppliers.php  logs.php  wizard.php (+ wizard/step-1…5.php)  license.php
  single-supplier.php (+ single-supplier/summary, connection, mapping, schedule, categories, offer, settings.php)
  partials/        header.php footer.php alert.php progress.php category-tree.php field-map.php field-map-sources.php sources.php source-list.php source-form.php …   samo dijelovi koje koristi više ekrana
assets/scss/
  admin.scss       entry, samo @use
  _variables.scss  boje, razmaci, ikone ($icon-*, $glyph-*), breakpointi
  _mixins.scss     glyph, mask, badge, shell, section…, tooltip, check, corner-radio, select
  _page.scss       WP okvir (#wpwrap, #wpcontent, #wpfooter) samo na našim stranicama
  _root.scss       korijen .cbc: reset, polja, poveznice, @keyframes cbc-spin
  components/      _btn _header _footer _alert _progress _dropdown _search _confirm _pick _hint _table
                   _stats _panel _tip _intro _toggle _suffix _cattree _fieldmap _sample
  _suppliers.scss  _logs.scss  _wizard.scss  _license.scss …   jedan blok = jedna datoteka
  _supplier.scss   ljuska i tabovi stranice dobavljača; svaki tab u supplier/_summary, _connection, _mapping, _categories, _settings
assets/css/admin.css   izlaz; ne uređuje se ručno
```

Build: `npx sass assets/scss/admin.scss assets/css/admin.css` (bez novih ovisnosti).

JS se provjerava skriptom `tests/manual/js.sh`: stvarni HTML iz PHP-a u jsdomu (razvojna ovisnost izvan plugina, `~/.cache/cbc-jsdom`, instalira se sama pri prvom pokretanju), lažni AJAX s odgovorima iz PHP-a; nova kuka ili ponašanje u JS-u dobiva provjeru tamo.

## Korijen i izolacija

- Svaka stranica je `<div class="wrap cbc" data-cbc-root>`. `wrap` ostaje jer WordPress po njemu smješta admin obavijesti, a `<hr class="wp-header-end">` ostaje ispod zaglavlja.
- Sav SCSS je unutar `:where(.cbc) { … }`. `:where()` ne dodaje specifičnost, pa komponenta ostaje slaba, a blok stranice jak.
- Nijedan naš stil ne smije djelovati izvan `.cbc`. Iznimka je `_page.scss`: WP okvir se mijenja samo na našim stranicama (po body klasama), na WordPressovim breakpointima 783 i 961.
- Ne koristimo nazive koje stilizira WP ili WooCommerce: `notice`, `button`, `card`, `widefat`, `hidden`, `description`, `title`, `spinner`, `error`, `updated`, `woocommerce-*`, `wc-*`, `select2-*`. Naši nazivi su `alert`, `btn`, `table`… Klasu `help` zamijenio je `hint` jer je stari CSS koristi globalno.

## HTML

- Ljuska ekrana: `.blok > .container > .blok__inner`. Blok ima kratko ime (`suppliers`, `logs`, `wizard`, `supplier`, `license`). Lanac je flex stupac koji raste (mixin `shell`), pa footer ostaje na dnu kratke stranice. `.container` se resetira jer ga drugi plugin može globalno stilizirati.
- Samo BEM: `blok__element`, `blok--modifikator`, `blok__element--modifikator`. Stanja su `is-active`, `is-open`, `is-selected`, `is-done`, `is-running`, `is-error`… Nema paralelnih pseudo-blokova (`cdc-*`, `info-section` i slično).
- Element koji je jedini svoje vrste u roditelju i nema svoj izgled ostaje bez klase: `h1`, `h2`, `p`, `span`, `strong`, `img`, `button`, `input`, `li`. Klasa se dodaje kad isti tag u istom roditelju treba drugačiji izgled.
- Nema praznih omotača: svaki `div` ili nosi izgled ili grupira elemente za raspored.
- Komponenta i element bloka smiju biti na istom elementu (mix): `<table class="table suppliers__table">`, `<div class="dropdown logs__supplier">`.
- Standardna sekcija:
  ```html
  <section class="X__section">
    <div class="X__section-head">
      <h2 class="X__section-title">…</h2>
      <div class="X__section-actions">…</div>
    </div>
    <div class="X__section-body">…</div>
  </section>
  ```
  Sekcija je kartica: pozadina, rub, radijus, padding, stupac s razmakom 16 px. Naslov je h2, 20 px, bez margine. Akcije su desno i prelamaju se. Tijelo ima `min-width: 0`. Stilovi dolaze iz mixina `section`, `section-head`, `section-title`, `section-actions` i `section-body`. Prazan head ili actions se ne ispisuje.
- Svi UI tekstovi idu kroz `__()` / `esc_html__()` s text domainom `connect-by-code`.

## Ikone

- Nema `<span class="dashicons …">` ni inline SVG-a u predlošku. Ikona je `::before` ili `::after` na elementu koji je nosi, a boja je uvijek `currentColor`, pa prati tekst u svakom stanju.
- Dashicons glif: `@include glyph($glyph-plus, 16px)`. Kodovi glifova su u `_variables.scss`.
- SVG kao maska: `@include mask($icon-search, 18px)`. Datoteke su u `assets/img/` ili su data-URI u `_variables.scss` (lupa, strelica, kvačica).
- Ikona na gumbu je modifikator: `btn--plus`, `btn--edit`, `btn--update`, `btn--calendar`… (`btn--next` crta strelicu iza teksta). `btn--block` je gumb pune širine.
- Okrugla ikona (glif u krugu): `@include badge($glyph, 20px, 35px)`. Komponente biraju glif modifikatorom: `stats__card--money`, `panel--clock`, `tip--shield`, `intro--category`, `supplier__tab--schedule`…
- Reset `box-sizing: border-box` ne vrijedi za `::before`/`::after`: veličina ikone u krugu s rubom je veličina sadržaja (34 px + rub = 36 px). Iznimka su `stats` (44 px s rubom) i oznaka u dnu kartice (18 px), koje same postavljaju `box-sizing: border-box`.

## Komponente kartica

- `stats` — brojke u karticama (Pregled dobavljača, Licenca). `stats__foot--ok/--error/--info` dodaju oznaku ispred teksta.
- `panel` — bijela kartica (Pregled, Raspored, Ponuda, Postavke, Kategorije; čarobnjak korak 2 i 4) s glavom (`panel__head`: ikona, `strong`, `p`) i tijelom (`panel__body`); postavka je `panel__row` (oznaka lijevo, polje desno, napomena `p` ispod polja). Stil oznake dobiva samo `label[for]`, pa prekidač (`toggle`) u retku ostaje svoj; `span` u oznaci je oznaka obaveznog polja (crvena *).
- `tip` — pomoć uz formu (`h3` + `p`), `tip--safe` zelena. `intro` — glava forme s velikom ikonom i crtom ispod.
- `toggle` (prekidač), `suffix` (polje s jedinicom, npr. %), `pick` (izbor karticama; `is-disabled` za opciju izvan paketa).
- `cattree` — stablo kategorija dobavljača (`templates/partials/category-tree.php` + `category-tree.js`), isto u čarobnjaku (korak 4) i na kartici Kategorije i marže. Redak `cattree__row` uvučen je varijablom `--cattree-depth`; stanja: `is-open` (otvoren roditelj), `is-off` (nije za uvoz, blijedo), `is-inherited` na `dropdown__trigger` (kategorija naslijeđena od nadređene, blijedo). Jedan zajednički izbornik `cattree__picker` (`dropdown__menu`) JS premješta u otvoreni redak.
- `sources` — izvori dobavljača (`templates/partials/sources.php` + `sources.js`), isto u čarobnjaku (korak 2) i na kartici Povezivanje. Popis je `table` (`partials/source-list.php`, iscrtava ga server; čarobnjak ga dobiva iz polla kao HTML `list`): naziv, uloga (`sample__tag` Glavni/Dodatni), prijenos, format, broj zapisa ili greška, spajanje s glavnim (rečenica, na kartici i izbornik ključa) i radnje (`btn btn--link`). Ispod su `btn btn--ghost` "Dodaj izvor", `sources__status` (prazan se ne vidi) i obrazac `fieldset.sources__form` (`h3`, polja `sources__field`, gumbi u `sources__actions`). Isti obrazac (`partials/source-form.php`) je i vlastiti izvor u koraku 1, tamo s klasama `wizard__field`.
- `fieldmap` — mapiranje ključeva (`templates/partials/field-map.php` + `field-map.js`), u čarobnjaku korak 3 i na tabu Mapiranje, i za predloške. Tablice iscrtava server (`field-map-sources.php` iz `Field_Map::view()`; čarobnjak ih dobiva iz polla kao HTML), JS ih usklađuje i čita. Po izvoru `fieldmap__source` (`h3` s oznakom formata `fieldmap__tag` i brojem zapisa `fieldmap__count`; glavni izvor ima oznaku "glavni"). Sporedni izvor iznad tablice ima `fieldmap__join`: linija `fieldmap__joined` ("Spojeno s glavnim izvorom preko ključa X" i `btn btn--link` "Promijeni"), `alert alert--warning` kad ključ nije pronađen i `label.fieldmap__pick` s izbornikom ključeva. Iznad tablice s više od 15 ključeva je `search`. `table fieldmap__table` izgleda kao tablica kategorija (kompaktni retci, sredina po visini) i ima tri stupca: ključ (`th`), primjer (`fieldmap__example` > `span.fieldmap__value`: dugačak se reže i cijeli je u `data-tooltip`, fokusabilan) i "Uvozi kao" (`fieldmap__choice`: izbornik i zupčanik `button.fieldmap__gear`, ispod `p.fieldmap__dropped` uz spremljeno mapiranje). Zupčanik postoji samo uz izbor koji ima postavke; `is-active` kad je neka postavljena (različita od zadane), `is-open` dok su otvorene. Postavke su u sljedećem retku `tr.fieldmap__extra` (`td colspan="3"` > `fieldmap__settings`, mreža polja): razdvajač kategorije, razdvajač više oznaka (samo uz "Oznaka proizvoda"), razdvajač više vrijednosti (uz globalne atribute i dodatne taksonomije trgovine), taksonomije brenda (`div.fieldmap__taxonomies` uz Brend: `label.toggle` s `data-fieldmap-taxonomy` za WooCommerce brendove, uključene po zadanom, i za svaku taksonomiju trgovine; uključeni se šalju kao jedna postavka `taxonomies`, nazivi odvojeni zarezom, sve isključeno je `,`, zadano se ne sprema; spremljena taksonomija koje više nema ostaje uključena s napomenom; taksonomija mapirana zasebno ima onemogućen prekidač, a uključen prekidač onemogućuje tu opciju u svim izvorima; spremljeni sukob prikazuje `data-fieldmap-brand-clash` iznad tablica; taksonomija koju licenca ne uključuje ima `data-fieldmap-locked`: isključena je onemogućena s "· viši paket licence", spremljena uključena ostaje uključena, da se može isključiti, s napomenom da se ne upisuje), "Na zalihi kad je", razine u količine predloška, PDV preporučene cijene, PDV i stopa nabavne cijene, jedinica težine ili mjere, zamjenski ključ (izbornik ključeva izvora), pretvorba vrijednosti, oblik vrijednosti, početak adrese, "Nema na zalihi kad je", razine u količine, vrijednosti bez podatka o zalihi. Zatvaranje ništa ne briše; neispravno pravilo otvara svoj redak i dobiva `aria-invalid="true"`. Povezani ključevi su na vrhu.

## SCSS

- Na vrhu svake datoteke: `@use "variables" as *;` (i `mixins` kad treba).
- Gniježđenje zrcali HTML stablo do dna: `.suppliers { .container { .suppliers__inner { .suppliers__table { tbody { tr { td { … } } } } } } }`.
- Pune klase, nikad `&__` ni `&--`. `&` samo za stanja i pseudo: `&:hover`, `&.is-open`, `&::before`, `&[hidden]`. Modifikator bloka piše se kao zasebno pravilo (`.btn--ghost { … }`) uz osnovno.
- Redoslijed u pravilu: osnovna svojstva → stanja → media upiti (uzlazno) → djeca.
- Mobile first, samo `min-width` na `$tablet` (768), `$laptop` (1024) i `$desktop` (1200), ugniježđeno u selektor. Nema `max-width`.
- Nema grupiranih selektora između ekrana ili blokova. Grupiranje stanja istog elementa (`&:hover, &:focus`) je u redu.
- Boje i razmaci iz `_variables.scss`; nova boja ide tamo ako se ponavlja.

## JS kuke

- JS se veže samo na `data-*` atribute, nikad na stilske klase. Klase smije samo mijenjati (stanja `is-*`, modifikatori).
- Izbornik iz `<select>`: `cbcAdmin.select( select )` (`admin.js`) omata nativni select u `div.dropdown.dropdown--select[data-cbc-select]` s `dropdown__trigger` i `dropdown__menu` (`ul[role="listbox"]`, skupine iz `optgroup` kao `li.dropdown__group`, `aria-disabled` iz onemogućenih opcija, `is-active` za tipkovnicu, `search` kad je više od 10 opcija). Select ostaje u formi skriven i nosi vrijednost i `change`; promjena vrijednosti iz koda bez `change` javlja se događajem `cbc-paint` na selectu. Mapiranje ga primjenjuje na sve svoje selecte.
- Zajedničke kuke (`admin.js`): `data-cbc-dropdown`, `data-cbc-dropdown-trigger`, `data-cbc-dropdown-label` (opcije su `[role="option"]` s `data-value`, emitira `cbc-select`), `data-cbc-alert-close`, `data-cbc-dialog-close`, `data-cbc-autosubmit`, `data-cbc-progress*` (traka napretka iz `partials/progress.php`: popis i stranica dobavljača s id-om dobavljača, proba u čarobnjaku s praznim id-om; crta je `cbcAdmin.progress( el, p )`; `cbcAdmin.el( tag, attrs, children )` gradi element za JS ekrana, a `is-busy` na traci znači "Pokrećem…" bez postotka), `data-cbc-run`, `tr[data-href]`, `data-cbc-root` (u njega `confirm.js` dodaje dijalog), `data-cbc-reload` (stranica se osvježi kad ručni uvoz završi). Potvrda prije radnje: `data-cbc-confirm` (tekst), `data-cbc-confirm-title`, `data-cbc-confirm-ok`, `data-cbc-confirm-danger`; iz JS-a `cbcConfirm.open()`.
- Kuke ekrana imaju prefiks ekrana: `data-supplier-tools`, `data-supplier-table`, `data-supplier-check`, `data-log-supplier`… Stranica dobavljača: `data-supplier-tab` (aktivni ima `aria-current="page"`), `data-supplier-reveal` (oko uz tajno polje, stanje u `aria-pressed`), `data-supplier-categories`, `data-supplier-json` (kategorije i marže), `data-supplier-excluded` (ključevi kategorija izvan uvoza; šalje se samo kad ga JS popuni), `data-supplier-default`. Povezivanje: `tr[data-supplier-source]` (polja `sources[id][name|format|record|decimal|min_interval]`; "Najčešće" nudi samo vrijednosti ne kraće od predloška). Mapiranje: `data-supplier-mapping` (forma; `data-supplier` id dobavljača, `data-token` uzorak), `data-supplier-mapping-json` (mapiranje iz `map.read()`), `data-supplier-mapping-sample` (token uzorka iz kojeg su polja), `data-supplier-mapping-text` (JSON tekstova), `data-supplier-sample` ("Osvježi uzorak"), `data-supplier-sample-status`, `data-supplier-mapping-error`; gumb `name="reset"` je "Vrati na predložak" (s potvrdom). Klase: `supplier__mapping` (okvir), `supplier__sample` (traka uzorka). Stablo kategorija: `data-cattree` (korijen), `data-cattree-data` (JSON: kategorije trgovine, čvorovi, tekstovi), `data-cattree-search`, `data-cattree-empty`, `data-cattree-all`, `data-cattree-body`, `data-cattree-count`, `data-cattree-picker`, `data-cattree-find`, `data-cattree-options`, a u retku `tr[data-key]` s `data-cattree-check`, `data-cattree-toggle`, `data-cattree-term`, `data-cattree-margin`; `window.cbcCategoryTree( root, { margin, unmapped } )` vraća `load`, `read`, `refresh`. Obrazac izvora (korak 1 vlastitog izvora, "Dodaj izvor" i "Uredi"): `data-source-field="…"` (ključ polja koje se šalje), `data-source-transport` (vrsta: http, ftp, sftp, cert), `data-source-show="…"` (polje vidljivo i poslano samo za navedene vrste), `data-source-cert` (datoteka certifikata; JS je šalje kao base64); `window.cbcSourceForm` (`fields`, `values`, `validUrl`, `read`, `transport`). Izvori: `data-sources` (korijen; `data-supplier` na kartici, `data-token` uzorak čija proba još traje), `data-sources-text` (JSON tekstova), `data-sources-list`, `data-sources-status`, `data-sources-error`, `data-source-add`, `data-source-form`, `data-source-title`, `data-source-test`, `data-source-cancel`, `data-source-shared` (u obrascu: s kojim izvorima uređivani dijeli pristupne podatke; prazan je skriven), u retku `tr[data-source-row]` (id izvora) s `data-source-data` (JSON za "Uredi", bez tajni), `data-source-name` (naziv, čarobnjak), `data-source-join` (stanje spajanja: ok, small, ambiguous, few, none), `data-source-key` (ručni ključ spajanja, kartica) i `data-source-action` (`edit`, `main`, `drop`, `commit`); na kartici "Uredi" spremljenog izvora (i izvora predloška) je `data-source-edit` u tablici izvora, a "Postavi kao glavni" i "Ukloni" su gumbi forme `#cbc-source-change` (`name="main"`/`"remove"`, s potvrdom); `window.cbcSources( root, { token, changed } )` vraća `load( html )` i `error( text )`. Mapiranje: `data-fieldmap-join-note` je rečenica zašto se ključ spajanja traži ručno. Mapiranje ključeva: `data-fieldmap` (korijen), `data-fieldmap-data` (JSON: ciljevi i polje koje pune, ciljevi za više ključeva, obavezna polja, dijelovi rečenice što fali), `data-fieldmap-source` (id izvora; glavni ima `data-fieldmap-main`), `tr[data-fieldmap-key]` (indeks ključa) s `data-fieldmap-path` (putanja ključa koja se šalje uz indeks; `th` prikazuje naziv bez vodećeg "@", "(atribut)" samo uz element istog imena; jedinica `X/@uom` nema svoj redak nego je u primjeru retka `X`), `data-fieldmap-as` ("Uvozi kao": prazno = ne uvozi, cilj iz registra `Profile::targets()` preko `Field_Map::choices()`, po skupinama u `optgroup`; ciljevi trgovine (`Targets`) imaju stabilan id `attr:<id atributa>`, `tax:<taksonomija>`, `acf:<ključ polja>`, `meta:<meta ključ>` i skupine Atributi, Dodatne taksonomije, ACF i Prilagođena polja samo kad postoje; spremljeni cilj kojeg trgovina više nema ostaje odabran kao `keep:<id>` s napomenom da se ne upisuje, ili `keep:<polje>` = prema predlošku; izbor zauzet u drugom retku je `disabled`; cilj koji licenca ne uključuje prikazuje se u svojoj skupini s nastavkom "· viši paket licence", `disabled` i `data-fieldmap-locked`, koji JS nikad ne otključava), `data-fieldmap-setting` (izbori uz koje je postavka vidljiva, odvojeni razmakom, npr. `cat1 cat2 cat3`; posebno `msrp` i `keep:stock`; preporučena cijena se više ne nudi, postojeća je `keep:msrp` s napomenom da ne utječe na prodajnu cijenu), `data-fieldmap-if="vat"` (stopa samo kad nabavna uključuje PDV), `data-fieldmap-opt` (naziv postavke iz `Field_Map::OPTS`: `split`, `stock`, `out`, `levels`, `unknown`, `vat`, `rate`, `unit`, `fallback`, `map`, `template`, `prefix`, `taxonomies`; šalje se postavka izbora, otvorena ili ne), `data-fieldmap-default` (zadana vrijednost postavke za oznaku zupčanika), `data-fieldmap-gear` (zupčanik, `aria-expanded`, `aria-controls`), `data-fieldmap-extra` (redak postavki ključa, odmah iza njegova retka), `data-fieldmap-vat` (PDV preporučene cijene, po izvoru), `data-fieldmap-dropped`, `data-fieldmap-search`, `data-fieldmap-join`, `data-fieldmap-joined`, `data-fieldmap-join-name`, `data-fieldmap-join-change`, `data-fieldmap-join-ask`, `data-fieldmap-join-pick`, `data-fieldmap-join-select` (indeks ključa, `keep` = prema predlošku, prazno = nije odabran); `window.cbcFieldMap( root, { join } )` vraća `load( html )` i `read()` (po ključu `key`, `as` i vidljive postavke; baca jednu rečenicu što fali); `join( key )` traži ključeve spajanja kad se promijeni šifra glavnog izvora (`cbc_wizard_join`). Čarobnjak, korak 2: `data-wizard-result` dobiva broj zapisa po izvoru (`sample__count`, `sample__tag`) i tablicu prvih proizvoda (`wizard.js` `scans()`, bez proizvoda `sample__empty`); korak 3: `data-wizard-template-note` (napomena da su polja povezana prema predlošku). Predložak: varijable sa zadanom vrijednošću (`default` u JSON-u) su u `details.wizard__advanced` ("Napredno", zatvoreno), nisu obavezne, zadana je u `placeholder`. Licenca: ključ se otkriva skrivenim checkboxom `#cbc-license-key-reveal` i njegovim `label` (samo CSS, `:has(:checked)`).
- Testovi (`tests/manual/korak-*.sh`) traže markup po `data-*` atributima, ne po klasama.

## Provjera bez snimki zaslona

- `bash tests/manual/layout/layout.sh capture <ime> [ekran…]`, zatim `… compare <prije> <poslije>`. Skripta mjeri tekstove, kontrole, obojene okvire, ikone, okvir i preklapanja na 1440, 1280, 900 i 390 px, s tolerancijom 0,5 px. Rezultat je JSON, bez slika.
- Prije zamjene ekrana snimi stanje, nakon zamjene usporedi. Svako odstupanje se objašnjava u izvještaju koraka.
- Uz to ide popis klikova za ručnu provjeru; snimke zaslona radi korisnik.

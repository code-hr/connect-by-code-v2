# Connect by CODE. — pravila rada i plan prepisivanja

Ovaj file čita Claude Code na početku svake sesije. Drži ga kratkim i ažurnim.

## Cilj

WooCommerce plugin koji povezuje webshop s dobavljačima (XML/CSV/JSON preko URL-a, FTP, HTTPS s p12/pem certifikatom, SOAP), uvozi njihove proizvode i automatski ih ažurira. Plugin se prodaje trgovinama; licenca se kupuje na connect.code.hr i vrijedi za jednu domenu.

## Odluke (ne mijenjaju se bez dogovora)

1. **Sva logika radi lokalno na hostingu webshopa.** Svaki webshop je potpuno neovisan o ostalima.
2. **Hub je postojeća marketinška WordPress stranica na connect.code.hr** (domena ostaje), koju kasnije proširujemo hub pluginom. Služi samo za licencu (`License`) i ažuriranje plugina (`Updater`); ZIP plugina se pakira i objavljuje preko nje. Hub nikad ne dohvaća feedove, ne čuva pristupne podatke dobavljača, ne zove trgovinu i ne servira slike. Naplata: Stripe, računi: Parra.
2a. **Licenca je trajno vezana uz domenu upisanu pri kupnji.** Nema deactivate; domenu mijenja samo admin (unbind). Potpis je Ed25519; plugin ima ugrađen javni ključ i provjerava svakih 12 h; dev ključ/localhost samo kad `wp_get_environment_type() !== 'production'`.
2b. **Lokalni razvoj:** `CBC_HUB_URL` u `wp-config.php` shopa pokazivat će na lokalnu kopiju te postojeće stranice (http://localhost:10044/, mapa `website` u workspaceu; postavlja se u koraku 1b; HTTP dopušten samo za .local/localhost).
2c. **Generički konektor.** Plugin se spaja na bilo kojeg dobavljača putem URL-a (XML/CSV/JSON), FTP/SFTP, HTTPS s certifikatom ili SOAP-a. Nikad se ne piše kod za jednog dobavljača. Asbis, Also, Microline i MSAN su samo gotovi profili (predlošci) za brzo povezivanje.
2d. **Plugin samo predlaže, korisnik odlučuje.** Predložak, automatska detekcija i prijedlog mapiranja samo predpopunjavaju; korisnik sve vidi i može promijeniti sam, i za gotove predloške i za ručno postavljanje: mapiranje polja, kategorije, marže, izvore, raspored i opcije. Ništa iz predloška nije zaključano i nijedan korak čarobnjaka se ne preskače tako da korisnik ne vidi što je postavljeno.
2e. **Pozadinski zadaci samo klasično: WP-Cron + Action Scheduler.** Trgovine imaju dovoljno posjeta; nema pravog crona, zdravstvenog statusa, uputa za cron, vanjskog pinga ni stranice koja tjera posao. Ostaje ono što treba za ispravan rad: zaključavanje po dobavljaču, adaptivne serije, backoff, upozorenja o greškama i log.
2f. **Dohvat i obrada su neovisni.** Razlikuju se: lokalno spremljene izvorne datoteke, normalizirani staging, konfiguracija dobavljača i podaci u WooCommerceu. Plugin čuva posljednju valjanu (potpunu, bez greške stageanu) verziju svakog izvora, jednu po izvoru (`Recent`); neuspješan ili sumnjiv dohvat je ne prebrisuje, a uzorak čarobnjaka odrezan na limitu nije katalog. Ograničenje učestalosti (`min_interval`) vrijedi samo za mrežne pozive: promjena mapiranja (hash mapiranja po izvoru, `Fetcher::stale()`) ponovno normalizira izvor iz lokalne kopije odmah, bez čekanja dohvata i bez obzira na isti feed (304); marže, kategorije, pravila zaliha, postavke i pravilo pobjednika primjenjuju se iz staginga bez parsiranja. Lokalna obrada čuva stvarno vrijeme posljednjeg dohvata; datoteka koju da operater (`wp cbc fetch --file`) nije dohvat i ne mijenja ni to vrijeme ni ograničenje poziva. Bez lokalne kopije poruka kaže zašto se čeka dohvat. Vrijedi za sve dobavljače, protokole i formate.
3. **Stara logika se briše i piše ispočetka**, kratko i jasno. Stari kod ostaje samo na git grani `legacy` kao referenca (npr. za marže i pravila pobjednika). Ne kopiraj ga slijepo.
4. **Brzina:** cijene i zalihe pišu se bulk SQL-om u serijama; `WC_Product::save()` samo za nove proizvode i promjene sadržaja. Obrađuju se samo promijenjeni redovi (hash).
5. **Kod je što kraći, jasniji i funkcionalan:** bez mrtvog koda, dupliciranja, nepotrebnih apstrakcija i funkcija koje nitko ne koristi. Veličina nije cilj; svaka linija mora imati razlog.

## Što ostaje (ne diraj bez razloga)

- `assets/` (SCSS, CSS, slike, logotipi) i `templates/` kao izgled; ponašanje se ponovno spaja ekran po ekran.
- `includes/License/class-license.php`, `includes/Update/class-updater.php`, `includes/class-autoloader.php`, `includes/Support/class-crypto.php`, uninstall kostur.

## Arhitektura

```
Profil dobavljača (JSON) → Izvor → Čitač → Normalizacija → Staging → Diff → Pisanje u Woo
```

- **Profil** je podatak, ne kod: izvori (više URL-ova), putanja do zapisa, mapiranje polja, ključ spajanja. Wizard samo piše taj JSON. Poznati dobavljači (Asbis, Also, Microline, MSAN) su samo gotovi predlošci profila.
- **Mapiranje je namjerno jednostavno, jedan mehanizam za predloške i vlastite dobavljače:** po izvoru tablica Ključ u feedu | Primjer vrijednosti | Uvozi kao; dodatni izvor ima samo "Identifikator proizvoda" (ključ spajanja, nije mapiranje šifre). Polje jedne vrijednosti puni se iz jednog ključa cijelog dobavljača (strogo, i za predloške; isti ključ smije u više polja, popisi na više ključeva). Nema naprednih postavki, pravila "prema predlošku" ni skrivenog mapiranja; predložak samo predpopunjava tablicu. Spremljeno pravilo koje tablica ne gradi navodi se u upozorenju, a spremanje ostavlja ono što tablica pokazuje. Normalizacija u JSON-u (npr. `#kit`, `url_base` izvora za relativne slike) ostaje dok je odabran isti ključ. Jedina iznimka je **zaliha**: uz Količinu blok s načinom (brojčana količina / samo status), vrijednostima iz uzorka i pravilima (operator, vrijednost, WooCommerce status); nepoznata vrijednost nikad nije dostupna; detalji u `docs/SUPPLIERS.md` (Zaliha).
- **Detekcija strukture:** čitač nad uzorkom sam pronalazi zapise (ponavljajući XML element / JSON ključ / CSV stupce uz detekciju separatora i kodiranja), izlistava polja s primjerima vrijednosti i predlaže mapiranje na normalizirana polja po nazivima (price, cijena, EAN, kolicina...). Korisnik ne piše XPath, samo povezuje polja.
- **Izvor** (transport): `Http`, `Ftp`, `Cert`, `Soap`. Isto sučelje: dohvati u privremenu datoteku.
- **Profil ima više izvora s ulogom** (katalog, cijena/zaliha), spajaju se po ključu; svaki izvor ima `min_interval` (npr. MSAN 1x/10 min). Detalji i stvarni primjeri: `docs/SUPPLIERS.md`. **Nikad ne commitati pristupne podatke dobavljača, tokene, PIN ni .p12.**
- **Čitač** (format): `Xml` (streaming, `XMLReader`, nikad simplexml), `Csv`, `Json`. Daje zapise jedan po jedan.
- **Normalizacija:** `sku, ean, name, description, brand, category_path, cost, stock, in_stock, images[], attributes[]`.
- **Staging** `cbc_feed` s hashom retka; diff daje samo promijenjeno.
- **Više dobavljača:** isti EAN (ili SKU) = jedan Woo proizvod; pobjednik po pravilu (najniža cijena uz zalihu / prioritet).
- **Raspored:** Action Scheduler, jitter po shopu, zaključavanje po dobavljaču, adaptivna veličina serije (vremenski i memorijski budžet). Cijene/zalihe često, sadržaj rijetko, slike zasebno i u pozadini.
- **Slike:** zaseban red, bez ponovnog preuzimanja već uvezenih. Javne URL-ove slika koristi izravno; za zaštićene izvore (npr. MSAN: certifikat/FTP) preuzmi kroz isti `Source` u medijsku biblioteku.

### Tablice (samo tri)

- `cbc_feed` — staging (supplier, sku, hash, normalizirani podaci, run)
- `cbc_links` — veza supplier+sku → product_id (+ cost, stock, ean, winner, owner, hidden, last)
- `cbc_log` — događaji po dobavljaču

Nema migracije iz stare `cbc_products` (nema aktivnih shopova na staroj verziji). Uninstall briše i stare tablice ako postoje.

## Redoslijed rada (jedan korak = nešto što se može pokrenuti i provjeriti)

0. GOTOVO. Grana `legacy`; stara logika uklonjena; plugin se diže prazan (kostur + licenca + izgled).
1. GOTOVO. Baza: tri tablice, migracije s verzijom sheme (`cbc_schema_version`).
1b. Licenca v2: Ed25519 provjera potpisa (v2 poruka s `limits`), provjera svakih 12 h, bez deaktivacije, dev iznimke samo izvan produkcije. Radi se zajedno s hub pluginom na postojećoj stranici.
2. Profil + `Http` izvor + generički čitači `Xml` (XMLReader), `Csv`, `Json` s detekcijom strukture + normalizacija + staging; testira se WP-CLI naredbom (`wp cbc fetch <supplier>`), bez sučelja. Testni uzorci u `tests/fixtures/` (ne commitati ako sadrže interne cijene); potrebni raznoliki formati, ne samo četiri dobavljača.
3. Diff + pisanje: prvo brzi put za cijene i zalihe, zatim kreiranje i ažuriranje proizvoda.
4. Kategorije i marže (po kategoriji; brend i artikl prema planu licence).
5. Više dobavljača: pobjednik po EAN-u/SKU-u.
6. Raspored, zaključavanje, logovi, upozorenja.
7. GOTOVO. Sučelje po ekranima: popis dobavljača → wizard (kraći) → stranica dobavljača → logovi.
   Wizard: (1) izvor: vrsta i podaci, ili odabir gotovog predloška; (2) test i uzorak: broj zapisa i prva 3 proizvoda; (3) mapiranje polja s automatskim prijedlogom (minimum: šifra, naziv, nabavna cijena, zaliha); (4) kategorije dobavljača → kategorije shopa + marža po kategoriji; (5) sažetak i prvi uvoz. Predložak preskače korake 3 i 4 gdje je moguće.
8. Izvori: SFTP/FTP, certifikat (p12/pem). SOAP samo ako neki stvarni dobavljač nema HTTP varijantu (Microline i MSAN je imaju).
   Nepotvrđeno nakon integracijskog testa 8.7.6 (nije izvršeno, ne smatra se uspješnim):
   - stvarne zakazane sinkronizacije: MSAN offer i content, MICROLINE content (potvrđen je samo MICROLINE offer 11.12.2026. 20:06 UTC);
   - FTP/SFTP sa stvarnim poslužiteljem (pokriveno samo izoliranim testovima);
   - MSAN kod dostupnosti 4: bez pravila i bez pojave u feedu, obrađuje se kao nepoznato (nije dostupno); značenje potvrditi s dobavljačem.
8b. Čišćenje nepotrebnog prije koraka 9: pronađi mrtvi kod, dupliciranje, nekorištene metode, preopćenite apstrakcije i suvišne provjere te ih ukloni ili pojednostavi bez promjene ponašanja (testovi ostaju zeleni). Postojeće stavke vrijede samo ako stvarno čiste kod:
   - (a) poruka na popisu dobavljača uz ciklus ponuda ("Kreirano / cijena/zaliha / sadržaj") ne broji promjenu pobjednika: prikaži je ili preformuliraj poruku;
   - (b) Normalizer: pojednostavi ili razdvoji samo ako se time uklanja dupliciranje ili nejasnoća;
   - (c) Certs: provjeri ima li suvišnih grana ili provjera;
   - License se ne dira, prepisuje je korak 1b.
8c. MSAN EAN preko SOAP-a (`GetProductsBarcodes`): dodatni izvor u profilu MSAN, spaja se po `ProductCode` i dodaje samo EAN; samo ako PHP SOAP postoji. Radi se nakon prvog pravog MSAN testa; do tada nema koda za to. Potvrđeno u 8.7.6: katalog i cjenik nemaju barkod, pa MSAN nema zajedničkih proizvoda s drugim dobavljačima dok ovo ne postoji.
8.7.5. Globalne postavke i životni ciklus proizvoda: stranica Postavke (Proizvodi, Cijene, Sinkronizacija, Općenito, Napredno); pravila proizvoda globalna ili prilagođena po dobavljaču (tab Postavke dobavljača), jedan resolver `Settings::for()`; početne vrijednosti novih dobavljača (marža, pravilo pobjednika, raspored) kopiraju se jednom u čarobnjaku. Jedan mehanizam `Lifecycle` za nema zalihe, nestao iz kataloga, isključena kategorija, pauza i uklanjanje (nedostupan, skica, smeće, zadrži; skica i smeće samo za proizvode koje je stvorio plugin; ništa trajno; vraćanje uz zapis prijašnjeg stanja, ručni status ostaje). Pravilo vrijedi tek kad nijedan aktivni dobavljač ne nudi proizvod (pravilo vlasnika); neuspješan dohvat ništa ne mijenja. Proizvodi dobavljača bez veze: više od `Lifecycle::limit()` čeka pregled i „Primijeni” (`Sweep`). Proizvodi trgovine s istom šifrom/EAN-om: Ne mijenjaj / cijena i zaliha / potpuno, povezivanje tek uz potvrdu po dobavljaču. Nema minimalne zarade, zaokruživanja ni e-pošte (ne postoje u pluginu).
8.8. Funkcionalna jednakost vlastitih dobavljača i gotovih predložaka. Od 8.7.3 predlošci koriste samo jednostavno mapiranje (osim navedenog); otvoreno prije stvarnog uvoza:
   - MSAN: značenje razina zalihe 0–4 potvrditi s dobavljačem (predložak: samo status bez pravila; pravila postavlja korisnik);
   - MSAN: zamjenski opis kad `MarketingDescription` nedostaje; MUK: dugi opis ponegdje prazan (tekst samo u kratkom opisu);
   - MICROLINE: slika male rezolucije kad nema visoke (korak 9); zaliha −1 i negativne riješene pravilom `< 0` (8.7.4);
   - ASBIS i MUK: preporučena cijena (uklonjena iz predložaka);
   - vlastiti dobavljači ne mogu postaviti: osnovu relativnih URL-ova, pretvorbu vrijednosti (osim zalihe: od 8.7.4 način i pravila za sve dobavljače), PDV u nabavnoj, jedinicu bez zasebnog ključa, razdvajač oznaka, druge taksonomije brenda.
9. Slike, zatim čvrstoća i testovi. Pravila (mapiranje je pripremljeno: "Slika proizvoda" `image`, "Galerija proizvoda" `gallery`; stari `images` = prva slika + galerija, čuva se):
   - odvojeno mapirane slika i galerija koriste se kako su mapirane; samo slika daje samo istaknutu sliku; samo popis daje prvu ispravnu kao istaknutu, ostale u galeriju;
   - istaknuta se ne ponavlja u galeriji (po URL-u; ASBIS `Image` je drugi URL, moguće ista slika: provjeriti, po potrebi hash sadržaja);
   - slike iz dodatnog izvora spajaju se postojećim pravilima spajanja; redoslijed galerije stabilan;
   - prazni ili neispravni podaci nikad ne brišu postojeće slike.
   - MICROLINE: 308 proizvoda u uzorku nema sliku visoke rezolucije; tehnički podaci izvora o slikama se ne uklanjaju.
   - pravilo novih proizvoda „Preskoči proizvode bez fotografije” (Postavke → Proizvodi) dodaje se tek ovdje, uz pravila slika.

## Pravila koda

- PHP 8.0+, WordPress Coding Standards, namespace `ConnectByCode`, prefiks `cbc_`, autoloader već postoji.
- Sigurnost: nonce + `current_user_can` na svakoj akciji (pristup pluginu: vlastita ovlast `Admin::CAPABILITY` na ulogama odabranim u Postavke → Općenito, `Access`; licenca, pristup i brisanje podataka samo `Admin::ADMIN`; pozadinski zadaci i WP-CLI ne provjeravaju ovlasti), sanitizacija ulaza, escaping izlaza, `$wpdb->prepare`. Pristupni podaci dobavljača samo šifrirani (`Crypto`), certifikati izvan javnog web direktorija. Provjera SSRF kod korisničkih URL-ova.
- Velike datoteke nikad cijele u memoriju. Svaka dugotrajna radnja je Action Scheduler zadatak s kursorom.
- Zaštita: ako broj proizvoda u feedu naglo padne (npr. više od 50%), uvoz staje s upozorenjem i ne briše katalog.
- UI tekstovi na hrvatskom i kroz `__()` s text domainom `connect-by-code`. Kod, komentari i nazivi na engleskom.
- **WooCommerce i WordPress standardi:** oslanjaj se na službenu dokumentaciju WooCommercea i javne API-je: CRUD objekte (`WC_Product` i srodni), WordPress API za taksonomije i pojmove (`get_taxonomy`, `wp_set_object_terms`…), službene nazive i prijevode (`__( '…', 'woocommerce' )`, oznake taksonomija). Interne klase WooCommercea samo uz jasan razlog; ne izmišljaj vlastite zamjene za ono što WooCommerce već ima. Izvorni kod WooCommercea (i drugih pluginova) nikad se ne mijenja. Nema REST/HTTP poziva prema vlastitom shopu kad postoji PHP API. Ovo nije poziv na općeniti audit: primjenjuje se na kod koji se piše ili mijenja.
- Ograničenja po planu licence (`License::suppliers_limit()`, `allows_*`) ostaju i primjenjuju se u novoj logici.
- Ne dodavati funkcije koje nisu na popisu koraka. Ne dodavati ovisnosti bez dogovora.
- Frontend (predlošci, SCSS, JS kuke): `docs/FRONTEND.md`.

## Testiranje

LocalWP site `webshop-for-connect-by-code-v2` s WooCommerceom. WP-CLI kroz Local "Site shell". Za svaki korak navesti kako ga pokrenuti i što očekivati. Ne označavati korak gotovim dok se ne pokrene bez PHP upozorenja u `debug.log`.

- **Automatski testovi** (`tests/run.php`): u shop pišu samo vlastite podatke (SKU s prefiksom `CBC-TEST`, EAN iz GS1 raspona 200–299 s ispravnom kontrolnom znamenkom, dobavljači `test-*`); fixturi se samo čitaju u staging. Moraju proći u praznom shopu, sa samo Microlineom i s Microline + MUK + ASBIS, i na kraju ostaviti proizvode i veze pravih dobavljača nepromijenjene.
- **Ručna provjera** svakog koraka je skripta `tests/manual/korak-N.sh`: jedna naredba iz Site shell-a, bez interakcije; svaka provjera ispisuje OK ili FAIL s očekivanim i dobivenim brojem; izlazni kod 0 samo ako je sve OK. Bez `--reset` shop ostaje kakav je bio (privremene izmjene vraća sama). Opcionalni `--reset` vraća shop na polazno stanje koraka i radi cijelu provjeru ispočetka. Čišćenje samo kroz skriptu ili `wp eval`, nikad `wp db query`. U izvještaju koraka priložiti ispis jednog pokretanja.
- **Bez snimki zaslona** (ni Playwright ni skripte za snimke): korisnik sam slika ekrane. Za sučelje se uz automatske testove daje popis klikova za ručnu provjeru i revizija klasa koje se koriste a nemaju stilova.

## Git tijek

- Svaki korak ima granu `faza/pN-naziv` iz svježeg main-a.
- Commit na kraju koraka, nakon što korisnik potvrdi provjeru; poruka na hrvatskom, "Korak N: ...". Push grane odmah nakon commita.
- Kad korisnik kaže da je korak prošao: merge grane u main (`--no-ff`), push main-a i nova grana za sljedeći korak, bez traženja dopuštenja za svaku od tih operacija.
- Mapa `website` je repozitorij čiji push ide preko GitHub Actiona izravno na produkciju connect.code.hr: ne diraj ga (izmjene, commitovi, pushovi) bez izričite potvrde. Svi git poslovi su u mapi plugina.
- Nikad: force push, brisanje ili izmjena grane `legacy`, `git reset --hard` na pushanim granama, commit pristupnih podataka dobavljača, tokena, PIN-a, .p12 ili sadržaja `tests/fixtures`.
- Ako nešto odstupa od očekivanog (konflikt, padajući test, različit hash): stani i javi.

## Format rada

Radi korak po korak. Na kraju svakog koraka: što je napravljeno (2–3 rečenice), kako provjeriti, što je sljedeće. Kratko, bez prepričavanja koda.

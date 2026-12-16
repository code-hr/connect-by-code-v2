# R18 — produkcijske upute (pilot, connect.code.hr, hub.code.hr, V1 korisnici)

Stanje 16. 12. 2026.: **ništa nije objavljeno.** Sve je lokalno i necommitano: plugin 2.1.0, tema connect.code.hr, kopija starog Huba. Svaki korak niže izvršava vlasnik, redom. `docs/` nije u ZIP-u plugina.

Oznake: **[STOP]** znači da ne nastavljaš ako rezultat nije kako je opisano, nego šalješ ispis. Svaka faza ima redom: preduvjete, korake, očekivani rezultat, provjeru i povratak.

Putanje koje se ponavljaju:
```sh
PLUGIN="/Users/Robert/Local Sites/webshop-for-connect-by-code-v2/app/public/wp-content/plugins/connect-by-code"
SITE="/Users/Robert/Local Sites/connect-by-code"
T=app/public/wp-content/themes/connect-by-code
HUB="/Users/Robert/Local Sites/connect-hub"
R="/Users/Robert/Local Sites/cbc-release"
```

---

## 0. Što je provjereno i važna pravila

### 0.1 Ključevi okidača: koliko dugo trgovina vjeruje ključu

- Trgovina prihvaća samo potpisani skup ključeva (`wake_keys`) iz odgovora connect.code.hr. Skup dolazi uz:
  - aktivaciju licence;
  - provjeru licence (svakih 12 h);
  - odgovor na prijavu roka okidaču (kad se rok pomakne ili prođe, nakon buđenja, a inače najmanje svaka 3 h).
- **Bez nove potpisane konfiguracije** trgovina vjeruje zadnjem prihvaćenom skupu **najviše 48 h od trenutka kad ga je stranica izdala** (`Keys::TTL`). Nakon toga ne vjeruje nijednom ključu: buđenje odgovara `503 off`, prijave se ne šalju, a sinkronizacija radi po lokalnom rasporedu.
- Unutar tih 48 h pojedini ključ vrijedi samo do svog roka (`naf`). Ključ u povlačenju ima rok 24 h od rotacije.
- Stariji skup se nikad ne prihvaća:
  - niži serijski broj, ili isti serijski broj s ranijim vremenom izdavanja;
  - skup stariji od ±1 dan, za drugi host ili s neispravnim potpisom.
  - Ponovno slanje snimljenog starog odgovora zato ne vraća opozvani ključ.

| | Redovna rotacija | Hitni opoziv |
|---|---|---|
| Radnja na stranici | 1. „Dodaj ključ” `w2` (stanje „sljedeći”, objavljen, ne potpisuje). 2. Čekaj da doseg `w2` bude oko 95 % aktivnih instalacija. 3. „Potpisuj” `w2`. | „Opozovi” kompromitirani ključ (upisati njegov `kid`). Po potrebi „Isključi buđenje”. |
| Stari ključ | Prelazi u „povlači se” i vrijedi još 24 h, pa buđenja potpisana neposredno prije prebacivanja i dalje rade. Zatim istječe sam. | Odmah izlazi iz skupa i dolazi na popis opozvanih. Oznaka se nikad ne može ponovno koristiti. |
| Potpisivanje | Bez prekida (`w2` odmah potpisuje). | Ako je opozvani ključ potpisivao, okidač odmah prestaje buditi (nema potpisnika) dok se ne doda i ne potpiše novi ključ. Trgovine za to vrijeme rade lokalno. |
| Kad trgovina prestaje vjerovati starom ključu | Najkasnije 24 h nakon „Potpisuj” (rok ključa), čak i bez novog skupa. | Kad primi novi skup: uz sljedeću prijavu (obično ≤ 3 h) ili provjeru licence (≤ 12 h). **Najkasnije 48 h** od izdavanja zadnjeg skupa koji je primila, ako ne može doći do stranice. |
| Trgovine koje još nemaju `w2` | Vrijedi samo kod preranog „Potpisuj”: odbiju buđenje `403`. Okidač ih odgodi do 6 h, a one rade lokalno. Zato se „Potpisuj” radi tek uz doseg oko 95 %. | Isto: rade lokalno. |
| Hitno i sigurno za sve | — | „Isključi buđenje” daje prazan potpisani skup. Svaka trgovina ga prihvaća istim putem i prelazi na `503 off`. |

- **Što napadač može s ukradenim ključem okidača:** treba mu i ID instalacije, domena i hash tajne svake trgovine, a to je samo u tablici okidača na stranici. Čak i tada može samo ranije pokrenuti posao koji je već dospio u grupi `connect-by-code`, najviše jednom u 20 s. Ne može zadati naredbu, promijeniti postavke ni zaobići ograničenja poziva dobavljačima (`Calls`).
- Ključ licence stranice (`CBC_LICENSE_PRIVATE_KEY`) je zasebna tajna. Njegova kompromitacija je incident licencnog sustava i nije dio ovog postupka.

### 0.2 Migracija i povratak: nikad istodobni pozivi dobavljačima

- **V1 → 2.1.0:**
  1. 2.1.0 prvo pauzira veze trgovine na Hubu i zatim ponovno izvozi.
  2. Zatim čeka 960 s nakon pauze. Ako Hub javlja `busy` za bilo koju vezu (radnik Huba još radi na njoj, migracija 030), čeka dalje.
  3. Do kraja prijenosa svaki lokalni poziv dobavljaču čeka (`Calls::claim()` → `V1_Hub::wait()`), a uvoz u WooCommerce stoji (`Sync_Hold`).
  4. Hub pauziranu vezu odbija i pri preuzimanju i pri izvođenju posla.
- **2.1.0 → V1 („Vrati na V1”), potvrđeno u kodu (`V1_Hub::undo()`, `busy()`):**
  1. Stanje odmah prelazi u `undoing`: sinkronizacija i svi lokalni pozivi staju.
  2. Hub se nastavlja tek kad nijedna akcija grupe `connect-by-code` nije u izvođenju i kad je zadnji lokalni poziv dobavljaču stariji od 960 s.
  3. Nastavljaju se samo veze koje je prijenos pauzirao. Ono što je trgovina sama pauzirala ostaje pauzirano.
  4. Test: `korak-r16.sh` `undo-wait` i `undo`, 121/121.
- **Uvjet za tebe:** ZIP V1 učitavaš tek kad Postavke → Prijenos pokažu „vraćeno na V1” (`rolled_back`). Raniji V1 ne bi pokrenuo nastavak Huba. Ako se to ipak dogodi, ništa ne mijenjaj i javi mi: Hub tada ostaje pauziran, što je sigurno, ali V1 ne sinkronizira.

### 0.3 V1 korisnici rade normalno nakon izmjena B i C (i bez 2.1.0)

- **connect.code.hr:**
  - dok nema ključeva okidača, odgovor licence je isti kao prije;
  - s ključevima dobiva samo polje `wake_keys`, uz vlastiti potpis; v1 i v2 poruke i potpisi su nepromijenjeni (`korak-r18-trigger.sh`);
  - stari Hub čita samo imenovana polja (`Hub\License::check()`), a V1 0.5.24 licencu provjerava preko Huba;
  - V2 2.0.x čita samo imenovana polja;
  - kanali ažuriranja se ne mijenjaju;
  - licencne regresije: `korak-1b.sh` 92/92, `korak-1b-admin.sh` 87/87.
- **hub.code.hr:**
  - migracija 030 dodaje jedan prazan stupac i izvodi se prije prebacivanja izdanja;
  - Worker samo bilježi na kojoj vezi radi;
  - izvoz odgovara samo uz `'export' => true` i prije `export_until`, a inače vraća 404;
  - poslovi V1 trgovina se ne mijenjaju;
  - restart radnika pri deployu ponavlja prekinuti posao.

### 0.4 Završni pregled (16. 12.)

| Stavka | Rezultat |
|---|---|
| Verzije | Plugin 2.1.0 (zaglavlje i `CBC_VERSION`), shema `cbc_db_version` 23, PHP ≥ 8.0, WP ≥ 6.5, WooCommerce obavezan. Vendor: phpseclib 3.0.59, constant_time 3.1.5, defuse 2.4.0. Okidač: buđenje `PROTOCOL` 1 (`cbc-wake-v1`), skup ključeva `cbc-wake-keys-v1`. Stranica: `cbc_license_v2_db` 2. Hub: migracija `030_worker_connection.sql`. |
| Automatska nadogradnja | Plugin nudi nadogradnju samo kroz kanal 2 (`channel=2`, samo ≥ 2.0.0). V1 trgovine pitaju bez kanala i uvijek dobivaju V1 ZIP. Lokalna stranica: kanal 1 = 0.5.24, kanal 2 = 2.0.1. **Dok 2.1.0 nije u `uploads/cbc-license/v2/` i dok `CBC_PLUGIN_CHANNEL` nije `'2'`, nitko ne dobiva ponudu za 2.1.0** (ni WordPress automatsko ažuriranje). Pazi na `.githooks/pre-push`: push grane `main` plugina sam piše ZIP u lokalni `uploads/cbc-license/v2/` stranice (faza F). |
| Sadržaj ZIP-a (simulacija `export-ignore` na radnoj kopiji) | **566 datoteka**: `includes` 119, `vendor` 367, `assets` 45, `templates` 33, glavna datoteka, `uninstall.php` (ranije navedenih 735 brojalo je i 170 obrisanih V2 datoteka koje su još u Gitu: brisanja moraju ući u commit F2, inače bi ZIP iz commita nosio stari V2 kod). Svaka klasa, predložak i datoteka koje kod koristi postoje u tom skupu (statička provjera); dva nedostajuća importa su u izvornom phpseclibu na putevima koje plugin ne koristi. Bez `tests`, `docs`, `central`, `bin`, `profiles`, `.githooks`, `.claude`, CLAUDE/MASTER/STATUS/README. Jedini `.pem` je javni CA lanac MSAN-a (bez privatnog ključa). Nove datoteke (`includes/Hub`, `Wake`, `Migration`…) još nisu u Gitu: commit F2 ide točno po popisu `$R/commit-lists/plugin-2.1.0.txt` (530 putanja: 327 novih, 33 izmijenjene, 170 obrisanih). Bez tajni: nema privatnih ključeva, `.p12`, PIN-ova ni stvarnih pristupnih podataka (u testovima su samo izmišljeni); `tests/fixtures/` je ignoriran. |
| Licencni API i stare verzije | Vidi 0.3. Izdvojena `cbc_license_refusal()` ne mijenja ponašanje (`korak-1b*`). |
| Povratak nakon deploya | Stranica: `git revert` + push. Stari kod nadogradnju baze vraća na 1, a `dbDelta` ne briše novi stupac ni tablicu; tablica `cbc_wake_sites` ostaje neaktivna. Hub: prebacivanje `current` na prethodno izdanje (čuva se 5); stupac `connection_id` stari kod ignorira. Plugin: B/C/F → G… po fazama niže. |
| Stranica, odvajanje R18 od marketinga | Radna kopija teme ima i neobjavljeni marketing (S4) u istim datotekama. R18 je izdvojen u `$R/site-r18-wake.patch` (SHA-256 `4676de4f67d50c0e59b4d21158605e3d865fa07e7f89ca5f58aa38343641c45c`, 11 datoteka, uključuje nove `inc/wake*`): čisto se primjenjuje na HEAD f72dc73 (`git apply --check --index` na svježem klonu). **Testirana je upravo ta verzija** (klon HEAD + zakrpa, lokalna stranica privremeno na toj temi, zatim vraćena i provjerena iz baze): `korak-1b-v1.sh` 22/22 (V1 i stari Hub), `korak-1b.sh` 92/92 (aktivacija, provjera, paketi, kanali ažuriranja), `korak-1b-admin.sh` 87/87 (pretplate, prava, admin ploča, monitoring instalacija), `korak-r18-trigger.sh` 81/81 (potpis skupa ključeva, rotacija, opoziv, prekidač, okidač = `central/src`). PHP 8.0 lint i definirane `cbc_*` funkcije. Stara `site-marketing-hunks.patch` više se ne primjenjuje (funkcije su se pomaknule): koristi samo novu zakrpu. |
| Zaštita pilota (`korak-r18-pilot.sh`, izolirani WP, kopije MICROLINE) | 21/21: uz `cbc_v2_hold` nijedan proizvod stvoren, izmijenjen ni uklonjen prije, za vrijeme i nakon ponovnog povezivanja (i uz zadano „Trajno obriši” bez odabranih kategorija); povezivanje, katalog (596 kategorija), polja, postavke te kategorije s mapiranjem se spremaju; nakon otpuštanja iste veze, ID-evi i statusi, bez duplikata; proizvod trgovine s istim EAN-om i drugim SKU-om nije spojen. Ponovno povezivanje poštuje interval dobavljača zapamćen od prvog povezivanja. |
| Ispravak R12 testa | Pad „u sljedećem prolazu nedostupne ne zauzimaju okidač” (1 od 2 puna prolaza) nije greška okidača. U izolaciji se ne ponavlja (4/4: sljedeći prolaz ne zauzme ništa, a probuđena trgovina dobiva sljedeće buđenje tek za ~900 s). U punom slijedu sljedeći prolaz preuzme redak iz ranijih koraka, a ne budi ga (`claimed 1, woken 0, failed 0`). Provjera sada mjeri točno ono što tvrdi: nedostupni retci netaknuti, bez novog neuspjeha, a probuđena trgovina nije probuđena ponovno (`last_wake` isti; pooštreno u odnosu na prijašnje). Dio trgovine 81/81 (završno 16. 12. ponovno 81/81): bez dvostrukog buđenja, bez zaostalih testnih redaka na stranici (`cbc_wake_sites` 0, testne licence 0), bez zaostalih PHP procesa i sandboxa (`sandbox-status.sh`). |

### 0.5 Distribucija: nitko ne dobiva 2.1.0 bez tvog odobrenja

- Ponudu nadogradnje daje samo connect.code.hr iz `uploads/cbc-license/` u commitu stranice: kanal 2 (`channel=2`, V2 2.0.x) = `v2/connect-by-code.zip` (2.0.1), bez kanala (V1) = 0.5.24. Lokalno provjereno 16. 12.: `?channel=2&version=2.0.1` → 2.0.1, bez kanala → 0.5.24.
- `CBC_PLUGIN_CHANNEL` (nije postavljen) mijenja samo preuzimanje kupaca, ne ponudu nadogradnje.
- ZIP za pilot i V1 korisnike nastaje samo u `$R/dist/` (`CBC_ZIP_DEST`, F3) i instalira se ručno (H2, J4). U kanal 2 ide tek u K3, uz zaseban commit stranice.
- Jedini automatski put: `.githooks/pre-push` kad je aktivna grana plugina `main` piše ZIP u lokalni `uploads/cbc-license/v2/` stranice (odluka 16. 12.: lokalni ZIP 2.1.0 za ručnu instalaciju na pilotu). Na produkciju stiže tek s commitom i pushom stranice, pa se ta datoteka u repozitoriju stranice **ne commita** do K3. Prije svakog commita stranice provjeri `git status` za `uploads/cbc-license/v2/connect-by-code.zip` i vrati je (`git restore`) ako nije za objavu.
- Popisi za commit: `$R/commit-lists/plugin-2.1.0-main.txt` (530), `hub.txt` (7), `site-r18.txt` (11). Naredbe F2, C i B provjerene na privremenom indeksu: popis = staged, ništa izvan popisa, ZIP iz stabla = 566 očekivanih datoteka (i bez `--worktree-attributes`).

---

## A. Backup produkcijskih sustava

**Lokacija:** SSH na connect.code.hr, hub.code.hr i shop.code.hr; zatim tvoje računalo.

**Preduvjeti:** termin bez prometa i bez prijenosa u tijeku.

**Koraci:**
1. connect.code.hr (SSH):
   ```sh
   wp db export ~/backup/connect-$(date +%Y%m%d-%H%M).sql
   tar czf ~/backup/connect-files-$(date +%Y%m%d-%H%M).tgz wp-content/themes/connect-by-code wp-content/uploads/cbc-license wp-config.php
   ```
   Uz to pokreni backup hostinga ako ga ima.
2. hub.code.hr (SSH):
   ```sh
   readlink /srv/connect-hub/current                         # zapiši: trenutno izdanje (za povratak C)
   mysqldump --single-transaction cbc_hub | gzip > /root/backup/cbc_hub-$(date +%Y%m%d-%H%M).sql.gz
   cp -a /srv/connect-hub/shared/config.php /root/backup/config-$(date +%Y%m%d).php
   ```
3. shop.code.hr: backup hostinga (baza i cijeli `wp-content`) ili `wp db export` + `tar` mape `wp-content`.
4. Sve kopije prenesi izvan poslužitelja, na svoje računalo.

**Očekivano:** svaka datoteka ima razumnu veličinu (nije 0 B).

**Provjera:** `gunzip -t *.gz`; `tar tzf … | head`; `head -c 300 *.sql` (počinje dumpom). Za shop: kopija se može otvoriti, a idealno vratiti na staging.

**Povratak:** nema (faza ništa ne mijenja).

**Stani i potvrdi:** popis kopija s veličinama. B tek nakon potvrde.

---

## B. Nadogradnja connect.code.hr

**Lokacija:** lokalni repozitorij stranice (`$SITE`), zatim GitHub Actions deploy, provjera SSH-om na connect.code.hr.

**Preduvjeti:**
- A;
- lokalni repozitorij stranice na `main`, jednak `origin/main` (`git -C "$SITE" status -sb` ne smije pokazivati `ahead`/`behind`);
- tvoje odobrenje deploya;
- na hostingu SSH i WP-CLI (`wp --info`) za D/E. Bez WP-CLI-ja okidač ne može raditi, ali B je i dalje siguran.

**Koraci (lokalno):**
```sh
cd "$SITE"
git diff --cached --quiet || echo "STOP: nešto je već staged"
shasum -a 256 "$R/site-r18-wake.patch"        # 4676de4f…41c45c  [STOP inače]
git apply --cached "$R/site-r18-wake.patch"   # samo index; radna kopija (marketing S4) ostaje
git diff --cached --name-only | sort | diff - "$R/commit-lists/site-r18.txt" && echo "popis točan"
for f in Store Guard Signer Transport Trigger; do cmp "$T/inc/wake/$f.php" "$PLUGIN/central/src/$f.php" || echo "STOP $f"; done
git diff --cached --name-only
# točno 11: inc/license.php, inc/license-rights.php, inc/admin-panel.php, functions.php,
#           inc/wake-keys.php, inc/wake.php, inc/wake/{Store,Guard,Signer,Transport,Trigger}.php  [STOP inače]
git diff --cached -- $T/functions.php | grep '^[+-][^+-]'   # samo 2 retka require_once wake  [STOP inače]
git commit -m "Stranica: ključevi i centralni okidač za V2 2.1.0 (R18)"
git push origin main                            # GitHub Actions: FTP deploy teme
```
Marketing (S4) ostaje necommitan u radnoj kopiji.

**Očekivano:**
- prvi zahtjev nadograđuje bazu na `cbc_license_v2_db` = 2 (stupac `wake_serial`, tablica `cbc_wake_sites`);
- dok nema ključeva, odgovori licence su isti kao prije.

**Provjera (SSH na connect.code.hr):**
```sh
wp option get cbc_license_v2_db                                  # 2
wp db query "SHOW TABLES LIKE '%cbc_wake_sites'"                  # jedan redak
wp option get cbc_wake_keys                                       # greška „does not exist” = bez ključeva (ispravno)
curl -s https://connect.code.hr/wp-json/cbc/v1/plugin | head -c 200; echo                       # 0.5.24
curl -s "https://connect.code.hr/wp-json/cbc/v1/plugin?channel=2&version=2.0.1" | head -c 200; echo  # 2.0.1, nikako 2.1.0
```
Zatim:
- admin ploča → Postavke: kartica „Ključevi okidača” bez ključeva; Instalacije: stupac „Okidač”;
- `debug.log` stranice bez novih grešaka;
- najkasnije za 12 h: jedna V1 trgovina i dalje ima aktivnu licencu (Hub `sites.license_checked_at` raste, V1 bez upozorenja).

**Stani i potvrdi:** pošalji ispis provjere. C ne ovisi o B, ali ga radi tek nakon potvrde B.

**Povratak:**
```sh
cd "$SITE" && git revert --no-edit <sha R18 commita> && git push origin main
```
- Prije toga ukloni cron iz E ako je postavljen.
- Nove datoteke `inc/wake*` mogu ostati na poslužitelju, ali se ne učitavaju.
- Stari kod opciju vraća na 1, a stupac i tablica ostaju neaktivni.
- Bazu iz A vraćaš samo ako nešto drugo ne radi.

---

## C. Nadogradnja starog hub.code.hr

**Lokacija:** lokalni repozitorij Huba (`$HUB`), `bin/deploy.sh` (SSH na hub.code.hr), provjera SSH-om.

**Preduvjeti:**
- A (dump i zapisano izdanje);
- nijedna trgovina u prijenosu;
- tvoje odobrenje.

**Koraci (lokalno):**
```sh
cd "$HUB"
git status --short     # očekivano: M config.example.php, M src/Api/Export.php, M src/Worker.php, M tests/hub-export.*,
                       #            ?? bin/migration-archive.php, ?? migrations/030_worker_connection.sql  [STOP ako ima config.php ili storage]
git diff --cached --quiet || echo "STOP: nešto je već staged"
git add -A --pathspec-from-file="$R/commit-lists/hub.txt"
git diff --cached --name-only | sort | diff - "$R/commit-lists/hub.txt" && echo "popis točan"   # 7 datoteka  [STOP inače]
git status --porcelain                                                                         # prazno  [STOP inače]
git commit -m "Izvoz za prijenos na 2.1.0: busy po vezi, export_until, arhiva po trgovini"
bin/deploy.sh          # migracije prije prebacivanja; na kraju ispisuje /v1/health
```

**Očekivano:** „Release … is live.” i JSON zdravlja.

**Provjera (SSH na hub.code.hr):**
```sh
mysql cbc_hub -e "SELECT name FROM migrations WHERE name='030_worker_connection.sql'; SHOW COLUMNS FROM workers LIKE 'connection_id'"
systemctl status connect-hub-workers.target --no-pager | head -5        # active
grep -n "'export" /srv/connect-hub/shared/config.php                    # 'export' => false (ili nema retka)
curl -s -o /dev/null -w '%{http_code}\n' https://hub.code.hr/v1/site/export   # 404 (izvoz isključen)
```
Zatim u roku od 1 h: poslovi V1 trgovina se izvode (log Huba bez novih grešaka, V1 trgovina bez upozorenja o sinkronizaciji).

**Ključ arhive (jednom, na tvom računalu, ne na Hubu):**
```sh
php "$HUB/bin/migration-archive.php" keygen ~/cbc-archive.key   # ispisuje „Public key: …” — zapiši; tajni ključ čuvaj offline
```

**Povratak:**
```sh
ln -sfn /srv/connect-hub/releases/<zapisano izdanje> /srv/connect-hub/current.tmp && mv -T /srv/connect-hub/current.tmp /srv/connect-hub/current
systemctl reload php8.5-fpm && systemctl restart connect-hub-workers.target
```
Stupac `connection_id` ostaje; stari kod ga ignorira.

**Stani i potvrdi:** ispis provjere i jedan sat poslova V1 trgovina bez grešaka. Zatim D/E (mogu i kasnije) ili F.

---

## D. Ključevi centralnog okidača

**Lokacija:** SSH na connect.code.hr (izrada ključa, `wp-config.php`) i admin ploča stranice. Tajni ključ nastaje na poslužitelju i nikad ga ne napušta.

**Preduvjeti:**
- B uspješan (kartica „Ključevi okidača”: 0 ključeva, `CBC_WAKE_KEY_FILE` nije postavljen);
- SSH i WP-CLI na connect.code.hr, kao korisnik pod kojim će raditi cron iz E.

D i E nisu potrebni za rad trgovina: bez njih sve radi po lokalnom rasporedu.

**Pravila za tajni ključ:**
- Nastaje izravno u datoteci; nijedna naredba ga ne ispisuje i ne prima kao argument (ništa u povijesti ljuske ni popisu procesa).
- Datoteka je izvan web korijena, vlasnik je korisnik crona, prava 0400. Tema odbija datoteku unutar `ABSPATH`, poveznicu, tuđu datoteku i bilo koja prava za grupu ili ostale (tada „nitko se ne budi”).
- Nikad u Gitu (izvan repozitorija i izvan deploya), administraciji, e-pošti ni chatu. Bez kopije: izgubljen ključ se ne vraća nego zamjenjuje (rotacija, 0.1).

**Koraci (SSH na connect.code.hr):**
1. Mjesto i provjera da je izvan web korijena:
   ```sh
   cd /putanja/do/web/korijena            # mapa s wp-config.php
   wp eval 'echo ABSPATH, "\n";'          # ~/private ne smije biti unutar te mape
   umask 077 && mkdir -p ~/private && chmod 700 ~/private
   ```
2. Par ključeva. Ispisuje se samo javni ključ:
   ```sh
   php -r '$f = getenv("HOME") . "/private/cbc-wake-w1.key"; $k = sodium_crypto_sign_keypair(); $h = @fopen($f, "x"); if (!$h) { fwrite(STDERR, "STOP: datoteka postoji ili se ne može stvoriti\n"); exit(1); } fwrite($h, base64_encode(sodium_crypto_sign_secretkey($k)) . "\n"); fclose($h); chmod($f, 0400); echo base64_encode(sodium_crypto_sign_publickey($k)), "\n";'
   ```
   Ispis je jedan redak od 44 znaka: **javni** ključ. Ako `php` nema sodium (`Call to undefined function sodium_…`), ista naredba ide kroz WordPressov sodium_compat: `wp eval '…'` s istim kodom između navodnika. Zbog `"x"` se postojeća datoteka nikad ne prepisuje.
3. Provjera bez ispisa tajnog ključa:
   ```sh
   ls -l ~/private/cbc-wake-w1.key        # -r-------- 1 <korisnik> … (0400, vlasnik korisnik crona)
   php -r 'echo base64_encode(sodium_crypto_sign_publickey_from_secretkey(base64_decode(trim(file_get_contents(getenv("HOME") . "/private/cbc-wake-w1.key")), true))), "\n";'
   ```
   Drugi ispis mora biti isti javni ključ kao u koraku 2.
4. `wp-config.php` (nije u Gitu ni u deployu teme):
   ```sh
   wp config set CBC_WAKE_KEY_FILE "$HOME/private/cbc-wake-w1.key" --type=constant
   wp eval 'var_dump( null !== cbc_wake_keys_secret() );'   # bool(true); ništa drugo se ne ispisuje
   ```
5. Admin ploča → Postavke → Ključevi okidača:
   1. „Dodaj ključ”: oznaka `w1`, polje „Javni ključ (base64)” = redak iz koraka 2 (stanje „Spreman”, verzija popisa 1);
   2. „Potpisuj” `w1` (verzija popisa 2).

   Od verzije 1 licencni odgovori nose i `wake_keys`. V1 trgovine i stari Hub čitaju samo svoja polja, pa za njih nema promjene.

**Očekivano:** kartica: „tajni ključ okidača (CBC_WAKE_KEY_FILE): postavljen · potpisuje w1”. Ako kartica kaže „neispravan”, a `wp eval` iz koraka 4 `bool(true)`, PHP web stranice radi pod drugim korisnikom od vlasnika datoteke. Kartica je tada samo prikaz, a cron iz E radi.

**Provjera:** `wp cbc wake tick --once` ispisuje `{"claimed":0,…,"key":"w1",…}`. Ako ispiše `"key":"none"`, vrijedi **[STOP]**: provjeri prava (0400/0600), vlasnika i putanju izvan `ABSPATH`.

**Povratak:**
- „Isključi buđenje” (sve trgovine na `503 off`, lokalni raspored), ili
- „Opozovi” `w1`, `wp config delete CBC_WAKE_KEY_FILE` i obriši datoteku (`chmod 600` pa `rm`).

Licence i sinkronizacija se ne mijenjaju.

**Stani i potvrdi:** ispis `wp cbc wake tick --once` i tekst kartice (oboje bez tajnog ključa). E tek nakon potvrde.

---

## E. Sistemski cron i Cloudflare

**Lokacija:** Cloudflare i crontab korisnika na connect.code.hr.

**Preduvjeti:** D.

**Cloudflare, zona connect.code.hr:**
- U Workeru `connect-country-block` i WAF pravilima dodaj iznimku za `POST /wp-json/cbc/v1/wake/beat`, istu kao za `/wp-json/cbc/v1/license/*`. Bez nje trgovine s hostingom koji Cloudflare svrstava u SAD dobivaju prazan 404 (incident 14. 12.).
- Na tu putanju ne smiju djelovati izazovi (Bot Fight Mode, Managed Challenge, Under Attack) ni ograničenje učestalosti strože od jednog zahtjeva u minuti po trgovini: pozivatelj je PHP trgovine, ne preglednik.
- Provjera s američke adrese (VPS ili Cloudflare Trace):
  ```sh
  curl -s -X POST https://connect.code.hr/wp-json/cbc/v1/wake/beat -H 'Content-Type: application/json' -d '{}'
  ```
  Odgovor mora biti JSON greška WordPressa (`{"ok":false,…}` ili `rest_…`), a ne prazan 404 ni HTML izazova.

**Cloudflare, zone trgovina (npr. shop.code.hr):** okidač šalje `POST /wp-json/cbc/v1/wake` (User-Agent `ConnectByCode-Trigger/1`) s IP adrese poslužitelja connect.code.hr. Ako je trgovina iza Cloudflarea s blokadom zemalja, izazovima za botove ili WAF-om za REST, dodaj pravilo „Skip” za tu putanju i IP poslužitelja connect.code.hr. Bez toga buđenje te trgovine ne uspijeva, a ona radi po lokalnom rasporedu.

**Cron (korisnik iz D, crontab na connect.code.hr):**
1. Apsolutne putanje (cron nema PATH ljuske): `command -v php wp`.
2. `mkdir -p ~/logs`, zatim `crontab -e`:
   ```
   * * * * * cd /putanja/do/web/korijena && /apsolutna/putanja/wp cbc wake tick >> $HOME/logs/cbc-wake.log 2>&1
   ```
   Ako `wp` ne nađe pravi PHP, ispred njega dodaj `/apsolutna/putanja/php`.
- Jedno pokretanje traje do 50 s, uz prolaze svakih 10 s; `GET_LOCK` sprječava preklapanje.
- Hosting mora dopuštati odlazni HTTPS (443) prema trgovinama.
- Log sadrži samo brojeve prolaza i oznaku ključa (`"key":"w1"`), nikad tajni ključ.

**Očekivano:** svake minute pet ili šest JSON redaka u logu s `"key":"w1"`. Bez trgovina s 2.1.0 `claimed` je 0.

**Provjera:**
- `tail -5 ~/logs/cbc-wake.log`;
- najveći `ms` po prolazu ispod 1000;
- nema PHP grešaka;
- veličinu loga prati (logrotate hostinga ili ručno).

**Povratak:** ukloni cron redak. Trgovine nastavljaju po lokalnom rasporedu. Iznimke u Cloudflareu možeš ostaviti.

**Stani i potvrdi:** odgovor iz SAD-a i zadnjih 5 redaka loga.

---

## F. Distribucijski ZIP 2.1.0 (bez objave)

**Lokacija:** lokalni repozitorij plugina (`$PLUGIN`, grana `faza/p21-v1-baza`); ZIP u `$R/dist/`, nikad na stranici.

**Preduvjeti:**
- tvoje odobrenje commita plugina;
- grana `faza/p21-v1-baza`.

**Koraci:**
1. Lokalni ZIP **nikad** ne stavljaj u `uploads/cbc-license/v2/` stranice prije odobrenja objave.
   - Push `main` plugina sam piše ZIP u lokalni `uploads/cbc-license/v2/` stranice (0.5); tu datoteku u repozitoriju stranice ne commitaj do K3.
   - Ako se ipak dogodi: `git -C "$SITE" restore app/public/wp-content/uploads/cbc-license/v2/connect-by-code.zip` i provjeri da je opet 2.0.1.
2. Commit:
   ```sh
   cd "$PLUGIN"
   git diff --cached --quiet || echo "STOP: nešto je već staged"
   git add -A --pathspec-from-file="$R/commit-lists/plugin-2.1.0-main.txt"
   git diff --cached --name-only | sort | diff - "$R/commit-lists/plugin-2.1.0-main.txt" && echo "popis točan"   # [STOP inače]
   git status --porcelain                                       # prazno  [STOP inače]
   git diff --cached --name-status | cut -c1 | sort | uniq -c   # 327 A, 170 D, 33 M
   git diff --cached --name-only | grep -iE '\.p12$|\.pfx$|\.key$|\.sql|fixtures/|wp-config' && echo STOP
   git diff --cached --name-only | grep -iE '\.pem$'        # samo includes/Hub/Suppliers/msan-ca.pem
   git commit -m "V2 2.1.0: V1 sučelje, lokalni Hub, R00–R18"
   ```
   Push grane (ne `main`) je po želji: hook na drugim granama ne radi ništa.
3. ZIP izvan stranice:
   ```sh
   mkdir -p "$R/dist"
   CBC_ZIP_DEST="$R/dist/connect-by-code-2.1.0.zip" bin/package-zip.sh HEAD
   Z="$R/dist/connect-by-code-2.1.0.zip"
   unzip -p "$Z" connect-by-code/connect-by-code.php | grep "Version:"                    # 2.1.0
   git archive --worktree-attributes --format=zip --prefix=connect-by-code/ HEAD | cmp - "$Z" && echo "ZIP = commit"
   unzip -l "$Z" | grep -E 'connect-by-code/(tests|docs|bin|central|profiles|\.githooks)/|CLAUDE|MASTER-PLAN|IMPLEMENTATION-STATUS|\.claude' && echo STOP
   unzip -Z1 "$Z" | grep -v '/$' | wc -l                                                   # 566
   shasum -a 256 "$Z"                                                                       # zapiši
   ```

**Očekivano:** ZIP 2.1.0, jednak commitu, 566 datoteka, bez razvojnih datoteka.

**Provjera nedostupnosti automatske nadogradnje:**
```sh
curl -s "https://connect.code.hr/wp-json/cbc/v1/plugin?channel=2&version=2.0.1" | head -c 200   # i dalje 2.0.1
```
Na stranici, u Instalacijama, provjeri koje instalacije imaju 2.0.x: one bi tek nakon objave u kanalu 2 dobile 2.1.0.

**Povratak:** ništa nije objavljeno; obriši ZIP iz `$R/dist`. Commit na grani se može ostaviti ili poništiti `git reset --soft HEAD~1` (samo dok grana nije pushana).

**Stani i potvrdi:** SHA-256 ZIP-a, broj datoteka i ispis kanala 2. G tek nakon potvrde.

---

## G. Pregled pilota shop.code.hr, samo čitanje

**Lokacija:** SSH na hosting shop.code.hr, mapa WordPressa (`wp-config.php`).

**Preduvjeti:** A (svježa kopija shopa). G ništa ne mijenja.

**G1. Naredbe** (ispisuju samo nazive, brojeve i verzije; ključ licence, pristupni podaci, PIN i certifikati se ne ispisuju):
```sh
P=$(wp db prefix)
wp plugin list --fields=name,status,version | grep -i connect
wp eval 'echo PHP_VERSION," | mem ",ini_get("memory_limit")," | ",extension_loaded("sodium")?"sodium":"bez sodiuma"," | ",$GLOBALS["wpdb"]->db_server_info(),"\n";'
wp option list --search='cbc_*' --fields=option_name --format=csv | sort | tr '\n' ' '; echo
wp db query "SHOW TABLES LIKE '${P}cbc\_%'"
wp db query "SELECT supplier, COUNT(*) redaka, SUM(product_id>0) u_trgovini FROM ${P}cbc_products GROUP BY supplier"
wp db query "SELECT supplier, COUNT(*) kategorija FROM ${P}cbc_terms GROUP BY supplier"
wp db query "SELECT COUNT(*) fotografija FROM ${P}postmeta WHERE meta_key='_cbc_source_url'"
wp db query "SELECT post_status, COUNT(*) FROM ${P}posts WHERE post_type='product' GROUP BY post_status"
wp eval 'echo get_option("cbc_hub_site") ? "licenca: zapis postoji\n" : "licenca: nema\n";'
wp eval '$s=get_option("cbc_settings"); echo is_array($s) ? (isset($s["ean_rule"]) ? "cbc_settings: V1\n" : "cbc_settings: V2 ili drugo\n") : "cbc_settings: nema\n";'
wp eval 'foreach (array("cbc_v2_hold","cbc_schema_version","cbc_v2_kept") as $o) echo $o," = ",var_export(get_option($o),true) === "false" ? "nema" : "postoji","\n"; echo "cbc_settings_v1 = ", is_array(get_option("cbc_settings_v1")) ? "postoji" : "nema", "\n";'
wp eval 'foreach ((array) get_option("cbc_sources") as $id => $s) echo $id, " | ", $s["label"] ?? "", " | proizvoda ", $s["products"] ?? "", "\n";'
```

**Očekivano i grana:**

| Stanje | Grana |
|---|---|
| `connect-by-code` aktivan, verzija 0.5.x (V1) | Pilot je obična V1 trgovina: ide postupkom J umjesto H–I. |
| Plugin nije instaliran ili nije aktivan; postoje `cbc_products` i `cbc_sources` | **G-a (očekivano):** V1 podaci sačuvani. Veze proizvoda ostaju, a dobavljači se ponovno povezuju pod istom oznakom. |
| Nema `cbc_*` tablica ni opcija (V2 je obrisan uz „obriši podatke”) | **G-b:** čista instalacija. Proizvodi, fotografije i narudžbe u WooCommerceu ostaju, a povezuju se pravilom „Proizvodi trgovine s istim SKU-om” (H4). |
| Bilo što drugo (npr. `cbc_sources` bez `cbc_products`) | **[STOP]** |

**Provjera:** ispis spremi; to su brojke za usporedbu u H3 i I.

**Povratak:** nije potreban.

**Stani i potvrdi:** pošalji mi ispis G1. H počinje tek kad potvrdim granu.

---

## H. Instalacija i konfiguracija 2.1.0 na pilotu

**Lokacija:** shop.code.hr (SSH s WP-CLI-jem i WordPress admin).

**Preduvjeti:**
- G potvrđen (G-a ili G-b);
- F (ZIP i SHA-256), B (licenca s `signature_v2`), C (za arhivu postavki u I1);
- termin bez prometa.

**H1. Zaštita prije aktivacije (SSH):**
```sh
wp option update cbc_v2_hold 1 --autoload=no
wp option get cbc_v2_hold          # 1
```
- Do I6 ništa se ne upisuje u WooCommerce: nema stvaranja, izmjene ni uklanjanja proizvoda, cijena ni fotografija. Povezivanje, katalog, kategorije, mapiranje i postavke rade (`korak-r18-pilot.sh` 21/21).
- Bez ovoga bi prvi prolaz nakon upisa pristupnih podataka, prije ponovnog odabira kategorija, mogao povezane proizvode tretirati kao izvan odabira.
- 2.1.0 bez V1 tokena (stanje prijenosa `none`) ovu oznaku nikad ne skida sam; skida je samo I6.

**H2. Instalacija (WordPress admin):**
1. Provjeri SHA-256 ZIP-a iz F na svom računalu.
2. Dodaci → Dodaj novi → Učitaj dodatak → ZIP iz F. Ako mapa plugina postoji: „Zamijeni trenutnu s učitanom”.
3. Aktiviraj.

Nikad „Izbriši” plugin kroz Dodatke: uninstall uz uključeno „obriši podatke” briše tablice i postavke.

**H3. Provjera (SSH):**
```sh
wp plugin get connect-by-code --field=version                 # 2.1.0
wp option get cbc_db_version                                  # 23
wp option get cbc_v2_hold                                     # 1
wp db query "SELECT supplier, COUNT(*), SUM(product_id>0) FROM ${P}cbc_products GROUP BY supplier"   # G-a: isto kao G1
wp db query "SELECT post_status, COUNT(*) FROM ${P}posts WHERE post_type='product' GROUP BY post_status"   # isto kao G1
tail -50 wp-content/debug.log | grep -i "connect-by-code"     # prazno
```
- Licenca (stranica Licenca): aktivna, Business, dobavljači neograničeno. Ako je nema (G-b), aktiviraj isti ključ; domena je već vezana.
- Postavke → Prijenos: „nema podataka za prijenos”.

**H4. Postavke → Proizvodi** (prije bilo kojeg dobavljača), preporuka za pilot:

| Postavka | Vrijednost |
|---|---|
| Proizvod izvan odabranih kategorija | „Zadrži, bez ažuriranja” dok I ne potvrdi kategorije. Zadano je „Trajno obriši”. |
| Nestao iz kataloga / nema zalihe / pauza | „Ostavi kako je” ili „Postavi kao skicu”, nikad „Premjesti u smeće” na pilotu. |
| Proizvodi trgovine s istim SKU-om | G-a: „Ostavi ih” (V1 veze već postoje). G-b: „Poveži cijenu i zalihu” ili „Poveži i vodi kao uvezene”. Te dvije opcije povezuju i po EAN-u kad SKU ne postoji (pravilo V1); „Ostavi ih” ne povezuje ništa. Duplikat se ne stvara ni u jednoj opciji. |
| Stvaranje novih proizvoda | prema tvojoj odluci |

**Očekivano:** 2.1.0 aktivan, licenca aktivna, veze i statusi proizvoda isti kao u G1; nijedan proizvod, cijena ni fotografija nisu promijenjeni.

**Povratak:**
1. Dodaci → Deaktiviraj (ne „Izbriši”). Ništa se više ne izvodi, a podaci ostaju.
2. Potpuni povrat je samo kopija iz A, koja gubi narudžbe nastale nakon nje.

**Stani i potvrdi:** pošalji ispis H3. I počinje tek nakon potvrde.

---

## I. Kontrolirano povezivanje stvarnih dobavljača (pilot)

**Lokacija:** WordPress admin shop.code.hr; za I1 hub.code.hr i tvoje računalo.

**Preduvjeti:**
- H (oznaka `cbc_v2_hold` = 1);
- tvoje odobrenje stvarnih zahtjeva dobavljačima: ovo su prvi stvarni pozivi 2.1.0 s pilota;
- ALSO sFTP tek uz potvrdu otiska od ALSO-a, SCI uz odobrenje; MUK samo preko HTTPS-a ili FTPS-a.

**I1. Postavke kakve su bile na Hubu (kategorije, mapiranje, raspored):**
```sh
# hub.code.hr, izlazna mapa izvan /srv/connect-hub
mkdir -m 700 /root/cbc-archive
php /srv/connect-hub/current/bin/migration-archive.php seal '<javni ključ iz C>' /root/cbc-archive shop.code.hr
# preuzmi mapu na svoje računalo, zatim lokalno:
php "$HUB/bin/migration-archive.php" open ~/cbc-archive.key shop.code.hr-<vrijeme>.cbcmig | less
```
- Arhiva sadrži i pristupne podatke: otvaraj je samo lokalno, ne spremaj nešifrirani izlaz, a nakon I obriši izlaz.
- Bez Huba: popis uvezenih kategorija je u `cbc_terms` (G1).

**I2. Jedan dobavljač po jedan (MICROLINE, zatim ASBIS, MSAN, ALSO, MUK):**
1. G-a: Dobavljači → dobavljač → kartica **Povezivanje** → pristupni podaci → Spremi. MSAN: `.p12` i PIN kroz obrazac.
   - Oznaka ostaje ista (npr. `microline`), pa se postojeće veze proizvoda ponovno koriste.
   - MUK: prvo ista kartica. Ako je ne prihvati, dodaj novog i **ne briši stari**: brisanje pokreće pravilo uklanjanja njegovih proizvoda.
   - G-b: Dodaj dobavljača (čarobnjak).
2. Čekaj status „Povezano” i preuzet katalog (zaglavlje ili kartica napretka). Prvo preuzimanje poštuje interval dobavljača.
3. **Kategorije i polja zajedno** (spremaju se zajedno, kao u V1): isti odabir kao u I1, uz preporuke iz R15:
   - ASBIS `Images/Image` → slika i galerija;
   - MSAN dostupnost → zaliha;
   - stara „Slike” ostaje dok je ne promijeniš.
4. Marže (V1 `cbc_margins` su lokalne i ostaju): provjeri. Cijene i raspored: kao u I1.

**Stani i potvrdi nakon prvog dobavljača** (MICROLINE): status „Povezano”, katalog preuzet, kategorije i polja spremljeni, `wp db query "SELECT supplier, COUNT(*), SUM(product_id>0) FROM ${P}cbc_products GROUP BY supplier"` isto kao G1. Ostali dobavljači tek nakon potvrde.

**I3. Prije otpuštanja:** svaki dobavljač „Povezano”, kategorije i polja spremljeni, H4 postavke provjerene.

**I4. Mirni termin; zapiši stanje za usporedbu:**
```sh
wp db query "SELECT supplier, COUNT(*), SUM(product_id>0) FROM ${P}cbc_products GROUP BY supplier"
wp db query "SELECT COUNT(*) FROM ${P}posts WHERE post_type='attachment'"
```

**I5. Uzorak:** zapiši 5 proizvoda po dobavljaču (ID, cijena, zaliha, kategorija, glavna fotografija).

**Stani i potvrdi prije I6.**

**I6. Otpuštanje:**
```sh
wp option delete cbc_v2_hold cbc_v2_hold_prior
```

**Očekivano:**
- kreće uvoz promjena po dobavljaču;
- postojeći proizvodi zadržavaju ID i status; nijedan SKU se ne pojavljuje dvaput;
- proizvod s istim EAN-om i drugim SKU-om se ne spaja (uz „Ostavi ih”);
- cijene s maržom i zalihe dolaze od dobavljača;
- fotografije se ne dupliciraju (isti URL ili isti SHA-256 daje isti privitak); broj privitaka raste samo za stvarno nove fotografije.

**Provjera (nakon prvog prolaza):**
- Uzorak iz I5: isti ID, ispravna cijena (nabavna → marža → PDV → zaokruživanje), zaliha i kategorija.
- `cbc_products` po dobavljaču: broj veza „u trgovini” isti ili veći (novi), nikad bez objašnjenja manji.
- Logovi bez grešaka. `debug.log` bez upozorenja plugina.
- **Narudžba:** testna narudžba proizvoda s vođenom zalihom smanjuje zalihu. Sljedeći prolaz cijena je ne vraća dok se količina dobavljača ne promijeni (`_cbc_stock_applied`). Zatim otkaži narudžbu.
- Tek nakon potvrde vrati „Proizvod izvan odabranih kategorija” na željenu vrijednost.

**Povratak:**
- `wp option update cbc_v2_hold 1 --autoload=no` odmah zaustavlja svaki upis u WooCommerce.
- Deaktivacija plugina zaustavlja i pozive dobavljačima.
- Promjene prvog prolaza (cijene, zalihe, kategorije) ne vraćaju se automatski: potpuni povrat je samo kopija iz A.

**Stani i potvrdi:** pošalji brojke nakon prvog prolaza. Zatim I7.

**I7. Praćenje automatskih sinkronizacija (najmanje 72 h):**

| Što | Gdje | Očekivano |
|---|---|---|
| Stanje i zadnja sinkronizacija | Connect by CODE. → Pregled i zaglavlje | „Dovršeno” između prolaza, bez trajnog upozorenja |
| Greške | Logovi | bez ponavljanih grešaka; 429/503 dobavljača samo uz poštivanje intervala |
| Raspored | Sinkronizacija | katalog 12 h / 24 h / 7 d, cijene i zalihe 1 / 2 / 6 h, kako je postavljeno |
| Kašnjenje | `wp option get cbc_schedule_late` | manje od intervala cijena |
| Pozivi dobavljačima | `wp db query "SELECT supplier, method, FROM_UNIXTIME(attempt_at), FROM_UNIXTIME(allowed_at), failures, status FROM ${P}cbc_hub_calls ORDER BY attempt_at DESC LIMIT 20"` | razmak ≥ ograničenja dobavljača |
| Zakazane radnje | WooCommerce → Status → Zakazane radnje, grupa `connect-by-code` | bez gomilanja „Neuspjelo” i „Zakašnjelo” |
| Okidač (ako D/E) | connect.code.hr → Instalacije, red shop.code.hr | „Aktivna”, zadnja prijava < 3 h, ključevi = trenutni serijski broj; buđenja rijetka |
| Bez posjeta | noću (bez prometa) | sinkronizacija i dalje u rasporedu (okidač ili cron hostinga) |
| PHP i baza | `debug.log`, G1 ispis `db_server_info` | bez grešaka. Ako je MariaDB: prvi uvoz bez grešaka, brave i `UTC_TIMESTAMP` vremena ispravni (MariaDB lokalno nije provjeren) |

**Stani i potvrdi:** nakon 72 h; tek tada J.

---

## J. Migracija postojećih V1 korisnika (jedna trgovina po jedna)

**Lokacija:** WordPress admin i SSH trgovine; `shared/config.php` na hub.code.hr.

**Preduvjeti:**
- B i C u produkciji (bez C nema `busy`, pa ostaje samo čekanje od 960 s);
- I (praćenje I7) uspješan na pilotu;
- ZIP iz F;
- korisnik obaviješten (ti osobno);
- backup trgovine (A3);
- termin bez prometa;
- V1 na 0.5.24.

**Koraci:**
1. Trgovina: zapiši brojke kao u G1 (veze po dobavljaču, proizvodi, privitci).
2. V1 → 0.5.24 kroz Nadogradnje, ako već nije.
3. Hub, `shared/config.php`: `'export' => true`, `'export_until' => <sada + 6 h, npr. $(date -d '+6 hours' +%s)>`.
4. Trgovina: Dodaci → Učitaj ZIP 2.1.0 → „Zamijeni trenutnu s učitanom”. Plugin ostaje aktivan, a V1 se nikad ne briše kroz Dodatke.
5. Postavke → Prijenos sa starog poslužitelja: stanje ide u pozadini, bez otvorenog prozora:

   „čeka” → „pauziranje” → „uvezeno” → „dovršeno”

   Traje najmanje oko 16 min (zaštitni prozor), dulje dok Hub javlja da radi.

**Očekivano:**
- svi dobavljači preneseni (pristupni podaci, mapiranje, kategorije, raspored, pauze);
- veze proizvoda, ID-evi, marže, postavke i licenca isti;
- do „dovršeno” narudžbe rade, a zaliha se smanjuje normalno;
- pri završetku zadnja V1 količina postaje polazna (`_cbc_stock_applied`), pa prvi prolaz ne prepisuje lokalne prodaje.

**Provjera:**
- brojke iz koraka 1 jednake;
- svaki dobavljač „Povezano”;
- kategorije i polja kao prije;
- prva automatska sinkronizacija po prenesenom rasporedu (praćenje kao I7, 24 h);
- Hub: veze trgovine pauzirane, bez novih poslova za tu trgovinu.

**Završetak:** kad nijedna trgovina nije u prijenosu, na Hubu `'export' => false`.

**Povratak (30 dana od „dovršeno”, samo administrator):**
1. Postavke → Prijenos → „Vrati na V1” → potvrdi.
2. Čekaj stanje „vraćeno na V1”. 2.1.0 čeka svoje poslove i pozive, pa nastavlja Hub (0.2).
3. Tek tada: Dodaci → Učitaj ZIP V1 0.5.24 → „Zamijeni trenutnu s učitanom”. V1 radi s istim tokenom.

**Stani i potvrdi:** nakon svake trgovine (brojke prije/poslije i 24 h praćenja), prije sljedeće.

Prije „dovršeno” isti gumb poništava prijenos. Nakon 30 dana nema automatskog povratka: V1 token je obrisan, a ostaje samo kopija baze (gubi narudžbe nakon kopije). Promjene koje je 2.1.0 upisao u WooCommerce ostaju dok ih V1 ne promijeni.

---

## K. Konačno gašenje starog Huba

**Lokacija:** hub.code.hr (SSH), connect.code.hr (`wp-config.php`, commit `uploads/cbc-license/v2/`), nginx i DNS.

**Preduvjeti, svi:**
1. Svaka trgovina s Huba je „dovršeno” u 2.1.0 ili si potvrdio da je ugašena.
2. Prošlo je 30 dana od zadnjeg „dovršeno” (povratak više nije moguć).
3. Hub `sites.seen_at` nema nijednu trgovinu u 14 dana. Na stranici nema licenci viđenih u 14 dana bez izvještaja V2.
4. Pilot i barem jedna V1 trgovina rade 2.1.0 bez problema (I7).

**Koraci:**
1. Arhiva svih preostalih trgovina:
   ```sh
   php /srv/connect-hub/current/bin/migration-archive.php seal '<javni ključ>' /root/cbc-archive-final
   ```
   Uz datoteke `<host>-<vrijeme>.cbcmig` nastaje `manifest-<vrijeme>.json` s popisom i SHA-256. Kopiraj mapu na svoje računalo i otvori jednu datoteku za provjeru (`open`).
2. Završni dump baze Huba (kao A2), izvan poslužitelja.
3. Odobrenje objave (zasebna odluka):
   - ZIP iz F u `uploads/cbc-license/v2/` stranice, uz commit i push;
   - `CBC_PLUGIN_CHANNEL` = `'2'` u `wp-config.php` stranice, uz marketing S4.
   - Tek tada korisnici dobivaju 2.1.0 kao nadogradnju i preuzimanje.
   **Stani i potvrdi** prije objave (zasebna odluka) i ponovno prije koraka 4.
4. Na connect.code.hr `CBC_HUB_URL` = `''` u `wp-config.php`.
5. Hub:
   ```sh
   systemctl stop connect-hub-workers.target && systemctl disable connect-hub-workers.target
   ```
   Zatim nginx za `hub.code.hr` prebaci na stranicu „ugašeno” (503).
6. Nakon još 30 dana bez prijava: gašenje poslužitelja i DNS-a.

**Očekivano:** nijedna trgovina ne ovisi o Hubu; licence i ažuriranja rade samo sa stranice.

**Provjera:**
- Instalacije na stranici: sve aktivne instalacije su 2.1.0 i bez upozorenja;
- nema prijava za Hub u logu stranice.

**Povratak:** do koraka 6:
```sh
systemctl enable --now connect-hub-workers.target
```
uz vraćanje nginx konfiguracije. Nakon 6 vraćaš samo iz arhive i dumpa.

---

## Kontrolni popis ručnih provjera (vlasnik)

- [ ] A: kopije svih triju sustava provjerene i izvan poslužitelja.
- [ ] B: `cbc_license_v2_db` 2, kanali 0.5.24 / 2.0.1, kartica ključeva i stupac „Okidač” u adminu, V1 trgovina i dalje aktivna.
- [ ] C: migracija 030, radnici aktivni, izvoz 404, V1 poslovi teku; ključ arhive spremljen offline.
- [ ] D: potpisnik `w1`, tajni ključ samo u 0400 datoteci izvan weba; tajni ključ se nigdje ne prikazuje.
- [ ] E: Cloudflare iznimka za `/wake/beat` (provjera iz SAD-a), cron log svake minute, bez grešaka.
- [ ] F: ZIP = commit, 566 datoteka, bez razvojnih datoteka; kanal 2 i dalje 2.0.1.
- [ ] G: G1 ispis poslan i grana potvrđena.
- [ ] H: `cbc_v2_hold` = 1 prije aktivacije; 2.1.0, shema 23, licenca, veze iste; H4 postavke.
- [ ] I: dobavljači povezani pod istom oznakom, jedan po jedan; kategorije i polja kao na Hubu; otpuštanje; uzorak, fotografije bez duplikata, testna narudžba i zaliha.
- [ ] I7: 72 h automatskih sinkronizacija, i noću; okidač u Instalacijama; MariaDB ako je na hostingu.
- [ ] J: prva V1 trgovina: brojke prije/poslije, „dovršeno”, prva sinkronizacija; „Vrati na V1” vidi samo administrator.
- [ ] Sučelje: vizualna usporedba s V1 0.5.24 (svi ekrani), „Vrati na V1” i „Ponovno pokreni prijenos”.
- [ ] Pravno: rečenica o prijavi okidaču u politici privatnosti.
- [ ] K: svi uvjeti ispunjeni prije gašenja; objava 2.1.0 i `CBC_PLUGIN_CHANNEL` samo uz tvoje odobrenje.

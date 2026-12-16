# Plan: ključevi okidača kroz licencni sustav (R12 + R13/R14)

Status: **lokalno implementirano** (16. 12. 2026., necommitano; `tests/manual/korak-r18-trigger.sh` 81/81). Stranica: `inc/wake-keys.php`, `inc/wake.php`, `inc/wake/*` (kopija `central/src`); plugin: `Wake\Keys`, `License` (`wake_keys`), `Beat` (`keys`). Dio „Stanje danas” niže opisuje kod prije implementacije. Produkcija: `docs/R18-produkcija.md`.

## 1. Stanje danas (kod)

- Plugin: `Wake::KEYS` (prazno) i `Wake::REVOKED` (prazno) su konstante izdanja; `Wake::keys()` = `KEYS` + izvan produkcije `CBC_WAKE_PUBLIC_KEY` (`dev`) − `REVOKED`. `Wake::enabled()` je false bez ključa → `503 off`, a `Beat::maybe()` ništa ne šalje.
- `Wake::check()`: poznat `kid` → Ed25519 nad `Wake::text()` (`cbc-wake-v1|kid|purpose|install|host|ref|ts|exp|nonce|challenge`) → vrijeme ≤ 300 s → svrha → `install`/`host`/`ref` → nonce.
- Okidač: `central/src/Signer.php` potpisuje s jednim `kid`; `central/src/bootstrap.php` čita `CBC_WAKE_KID` i `CBC_WAKE_SECRET` (base64 tajni ključ) iz okoline. `Trigger::send` na `403 denied` odgađa trgovinu za `LEASE` (6 h).
- Licenca: `License::ask()` čita samo imenovana polja; `License::verified()` gradi tekst `License::text()` (`v2|key|host|plan|rights|lifetime|expires|issued`) i provjerava `signature_v2` javnim ključem `License::PUBLIC_KEY` (izvan produkcije `CBC_LICENSE_PUBLIC_KEY`). Stranica: `cbc_license_api()` u `themes/connect-by-code/inc/license.php` potpisuje `cbc_license_message()` (v1) i `cbc_license_message_v2()` (v2) kroz `cbc_license_sign()` (`CBC_LICENSE_PRIVATE_KEY`).
- **Zašto ključevi samo u izdanju blokiraju opoziv:** opoziv `kid` traži novo izdanje plugina, a trgovine se ne nadograđuju same ni istodobno. Dok trgovina ne nadogradi, prihvaća kompromitirani ključ (uz poznat `install` i `ref`). Rotacija isto čeka da (gotovo) sve trgovine imaju izdanje s novim ključem.
- **Činjenica:** 2.1.0 još nije objavljen (na terenu su V1 0.5.24 i V2 2.0.x, koji nemaju `Wake`). Zato 2.1.0 može od prvog izdanja koristiti potpisani skup ključeva bez `Wake::KEYS`, pa ne postoji „stari 2.1.0” s ugrađenim produkcijskim ključem.

## 2. Dizajn

**Korijen povjerenja je postojeći licencni ključ** (`License::PUBLIC_KEY`, potvrđen 14. 12. 2026.). Stranica uz licencni odgovor vraća **zaseban potpisani blok** `wake_keys`; `signature_v2` i v1 ostaju doslovno isti.

```
"wake_keys": { "v": 1, "serial": 7, "issued_at": <isti kao licenca>,
  "keys": [ { "kid": "w1", "pk": "<base64 32 B>", "nbf": 1765000000, "naf": 0 } ],
  "revoked": [ "w0" ], "sig": "<Ed25519, licencni privatni ključ>" }
```

Potpisani tekst (fiksni redoslijed, ključevi sortirani po `kid`):

```
cbc-wake-keys-v1
<host>                 (cbc_license_host(), isto kao u v2)
<issued_at>
<serial>               (raste sa svakom promjenom skupa)
kid:pk:nbf:naf;kid:pk:nbf:naf
<revoked: kid,kid>
```

Pravila u trgovini:
- Blok se prihvaća samo ako: potpis vrijedi licencnim javnim ključem; `host` = `License::site_host()`; `|now − issued_at| ≤ License::FRESH` (1 dan); `serial` ≥ spremljenog (isti `serial` samo s novijim `issued_at`). Stariji skup (rollback) se odbija.
- Vrijedeći `kid` = u `keys`, nije u `revoked` ni u `Wake::REVOKED` (zaštita izdanja ostaje), `nbf ≤ now`, `naf = 0` ili `now < naf`.
- **Rok skupa (TTL):** skup vrijedi `Keys::TTL` (prijedlog 48 h) od `issued_at`. Provjera licence je svakih 12 h, a prijava (beat) najmanje svaka 3 h, pa se skup redovno obnavlja.
- **Fail closed samo za buđenje:** nema skupa, istekao je, drugi host ili neispravan potpis → `Wake::keys()` prazno → `503 off`, `Beat` ne šalje. Licenca se ne mijenja: blok se obrađuje **nakon** spremanja licence, u zasebnoj opciji, u `try/catch`. Greška bloka nikad ne vraća `offline`, ne mijenja `verified_at` i ne briše ključ.
- **Nedostupna stranica:** licenca vrijedi do `License::OFFLINE` (7 dana), a buđenje se gasi nakon TTL-a (48 h). Lokalni raspored, posjeti i cron rade dalje (R11).
- **Rotacija s preklapanjem:** novi `kid` ulazi u skup prije upotrebe. Okidač prelazi na njega tek nakon `TTL + 24 h` i kad izvještaji pokažu `serial` kod ≥ 95 % aktivnih trgovina. Stari `kid` dobiva `naf` = prelazak + 24 h, zatim ide u `revoked`.
- **Hitni opoziv:** `kid` u `revoked`, `serial`++.
  - Trgovine koje stranica dosegne: najkasnije pri sljedećoj prijavi (≤ 3 h, odgovor `beat` nosi isti blok) ili provjeri licence (≤ 12 h).
  - Trgovine koje stranicu ne dosegnu: najkasnije istek TTL-a (≤ 48 h od zadnjeg skupa).
  - Prazan `keys` je prekidač za gašenje buđenja svih trgovina.
- **Granica štete:** ključ okidača sam po sebi ne budi nijednu trgovinu. Token traži i `install` i `ref` (hash tajne instalacije) iz tablice `wake_sites`. Za iskorištavanje treba i ključ i baza okidača; tada je učinak samo pokretanje dospjelih poslova, najviše jednom u 20 s.

## 3. Izmjene

### Stranica (repozitorij `connect-by-code-site`, deploy na produkciju; samo uz izričitu potvrdu vlasnika)

- **Novo `inc/wake-keys.php`** (uključeno kao `license-rights.php`):
  - opcija `cbc_wake_keys` (autoload ne): `serial`, `keys[]` (`kid`, `pk`, `nbf`, `naf`, `state`: `next` | `signing` | `retiring`), `revoked[]`;
  - funkcije `cbc_wake_keys_get()`, `cbc_wake_keys_message( $host, $issued, $set )`, `cbc_wake_keys_block( $host, $issued ): ?array` (potpis kroz `cbc_license_sign()`; bez skupa ili greška potpisa → `null`).
- **`cbc_license_api()`:** nakon `signature_v2` dodati `'wake_keys' => cbc_wake_keys_block( $host, $issued )`, samo kad nije `null`. Greška bloka **nikad** ne vraća `503 sign` (licenca prolazi bez bloka). `cbc_license_message()` i `cbc_license_message_v2()` se ne mijenjaju.
- **Administracija `inc/admin-panel.php`:** odjeljak `postavke`, kartica „Ključevi okidača” (samo `cbc_admin_allowed()`, nonce).
  - Radnje: dodaj javni ključ (`kid`, base64, `nbf`), označi „potpisuje”, povuci (`naf`), opozovi (potvrda upisom `kid`). Svaka radnja povećava `serial` i bilježi se u `cbc_admin_log_add()`.
  - Tajni ključ se nikad ne unosi u administraciju.
- **Izvještaj:** `cbc_license_store_report()` (`inc/license-rights.php`) danas odbacuje `wake`. Dodati stupac `wake_serial` u `cbc_license_installs_table()` (`cbc_license_db` 7 → 8) i prikazati ga u odjeljku Instalacije, radi praćenja rotacije.
- **Tajni ključ okidača:**
  - par se izrađuje izvan poslužitelja (`sodium_crypto_sign_keypair`);
  - tajni dio ide u datoteku **izvan web roota** (npr. `~/cbc-wake/<kid>.key`, 0400, vlasnik korisnik crona);
  - put je u `CBC_WAKE_KEY_FILE`; nikad u bazi, gitu ni `wp-config.php`;
  - treba ga samo CLI `tick.php`; REST prijava (`beat`) koristi samo licencne ključeve (HMAC).

### Plugin

- **`License`:**
  - izdvojiti provjeru potpisa iz `verified()` u `License::signed( string $text, string $sig ): bool` (isti javni ključ);
  - `ask()` vraća i sirovi `$body['wake_keys']`;
  - `connect()` i `check()` nakon `store()` zovu `Keys::take( $raw )`;
  - `clean()` ga ne sprema u `cbc_hub_site`;
  - kod `DROP` i `disconnect()`: `delete_option( Keys::OPTION )`.
- **Novo `includes/Wake/class-keys.php`:**
  - `Keys::OPTION = 'cbc_wake_keys'` (`host`, `serial`, `issued_at`, `keys`, `revoked`);
  - `Keys::take( mixed ): bool` (parsiranje: `kid` `[a-z0-9_-]{1,16}`, `pk` 32 B, najviše 8 ključeva; potpis, host, svježina, `serial`);
  - `Keys::current( int $now ): array<kid, pk>` (TTL, `nbf`/`naf`, `revoked`).
- **`Wake::keys()`:** `Keys::current()` − `REVOKED`. Izvan produkcije uz to `CBC_WAKE_PUBLIC_KEY` (`dev`). `Wake::KEYS` se uklanja. Redoslijed u `Wake::check()` ostaje (format → `kid` u skupu → potpis → vrijeme → svrha → instalacija → nonce).
- **`Beat::send()`:** ako odgovor `ok` nosi `wake_keys`, zove `Keys::take()`. Tijelo prijave se **ne mijenja**: `Trigger::beat()` traži točan popis polja (`array_keys( $body ) !== $fields`), pa bi novo polje dalo `400 format`.
  - `Beat::summary()` (izvještaj licence) dodaje `keys` => `serial`.
- **Deinstalacija:** `class-uninstall.php` već briše opcije po prefiksu; provjeriti da obuhvaća `cbc_wake_keys`.

### `central/`

- **`bootstrap.php`:** tajni ključ iz `CBC_WAKE_KEY_FILE` (provjera vlasnika i dozvola 0400/0600), `CBC_WAKE_SECRET` samo u testu. Novi callable `$keys` (na stranici `cbc_wake_keys_get()`).
- **`Trigger::tick()`:** potpisuje samo ako je vlastiti `kid` u skupu sa `state=signing`, nije opozvan i unutar je `nbf`/`naf`; inače nema buđenja (zapis „key”).
- **`Trigger::beat()`:** odgovor `200` nosi `wake_keys` za `host` (isti `cbc_wake_keys_block()`).
- **`Signer`:** bez promjene protokola (`cbc-wake-v1`).

## 4. Verzioniranje i kompatibilnost (provjereno u kodu)

- **Dodano polje JSON-a je sigurno:**
  - 2.0.1 (`git HEAD`, `verified()` r. 621) i radna 2.1.0 grade tekst samo iz `plan`, `rights`, `lifetime`, `expires_at`, `issued_at`, ključa i hosta. Nepoznato `wake_keys` se ne čita;
  - Hub (`connect-hub/src/License.php` `check()`) čita imenovana polja; V1 plugin ne zove licencni API (ide kroz Hub);
  - stari `Beat::send()` čita samo `ok` i `rotate`.
- **Izmjena v2 poruke bi pokvarila sve V2 trgovine:**
  - dodavanje retka u `cbc_license_message_v2()`, ili novog prava u `cbc_license_rights_text()`, daje drugi tekst od `License::text()` 2.0.x/2.1.0 → `verified()` false → `ask()` vraća `offline`;
  - nakon 7 dana (`OFFLINE`) licenca prelazi u „Licenca nije potvrđena” i sinkronizacija staje.
  - Zato: zaseban potpis, vlastiti prefiks `cbc-wake-keys-v1`, poruke `v1`/`v2` netaknute. Prefiks razdvaja domene potpisa (tekst ne može biti valjan v2 ni v1 tekst).
- **Buduće verzije:** `wake_keys.v` > 1 ili nepoznat prefiks plugin zanemaruje (zadržava spremljeni skup do TTL-a).

## 5. Lokalni test i objava

Sve bez produkcije i bez mreže izvan 127.0.0.1. Procesi idu kroz `tests/lib/sandbox.sh` / `wp-sandbox.sh`, nikad stvarna trgovina.

Okruženja:
- **(A) Bez izmjene stranice:** licencni stub (`php -S 127.0.0.1`, razvojni licencni par) u izoliranom WP-u, `CBC_LICENSE_URL` na stub, `CBC_WAKE_PUBLIC_KEY` **nije** definiran (testira se samo put skupa).
- **(B) Uz potvrdu vlasnika:** grana u lokalnoj kopiji stranice (http://localhost:10044, `CBC_LICENSE_PRIVATE_KEY` razvojni), bez commita na `main` i bez pusha.

Skripta `tests/manual/korak-r12-keys.sh`, provjere:
1. Odgovor s `wake_keys`: 2.0.1 iz ZIP-a i 2.1.0 imaju istu licencu (plan, prava, `verified_at`); v1 potpis i Hub `License::check()` nepromijenjeni (kopija Huba).
2. Bez bloka, s neispravnim potpisom, krivim hostom ili starim `issued_at`: licenca aktivna, `/wake` 503 `off`, `Beat` ne šalje.
3. Valjan skup: token `w1` 202; nepoznat `kid` 403; `nbf` u budućnosti i istekao `naf` 403.
4. Rollback: niži `serial` odbijen, spremljeni ostaje.
5. Opoziv: `w1` u `revoked` → nakon `License::refresh( true )` 403; isto kroz odgovor `beat` bez provjere licence.
6. `Wake::REVOKED` nadjačava potpisani skup.
7. TTL: sat +49 h bez stranice → 503 `off`, licenca aktivna do 7 dana; povratak stranice → 202.
8. Rotacija: `w1` + `w2` istodobno, prelazak okidača, `w1` `naf`, zatim opoziv; trgovina bez novog skupa 403 i ostaje na lokalnom rasporedu.
9. Prazan `keys` (prekidač) → sve trgovine `off`, prijave staju.
10. Klon na drugoj domeni: skup drugog hosta se ne koristi.
11. `DROP` i `disconnect()` brišu `cbc_wake_keys`; deinstalacija ih briše.
12. `central`: odbija potpisivanje s `kid` koji nije `signing` ili je opozvan; tajni ključ s dozvolama šire od 0600 se odbija.
13. Stranica (B): `wake_serial` u izvještaju; greška potpisa bloka ne daje `503 sign`; administracija samo admin, uz nonce.
14. Regresija: `korak-r12.sh`, `korak-r13a.sh`, `korak-1b-v1.sh`, `korak-1b.sh`, `korak-1b-admin.sh` (B).

**Objava (svaki korak uz odobrenje vlasnika):**
1. Odluke iz točke 6.
2. Stranica: kod i prazna `cbc_wake_keys` → API ne šalje blok, ponašanje identično današnjem. Kopija baze stranice prije deploya (`cbc_license_db` 8).
3. Plugin 2.1.0 s `Keys` (bez `Wake::KEYS`). Buđenje je posvuda `off`.
4. Produkcijski par `w1` izvan poslužitelja; tajni dio u `CBC_WAKE_KEY_FILE`; javni u administraciji (`next`).
5. Provjera opoziva na produkciji s testnom licencom i javnom testnom trgovinom (HTTPS): dodaj, opozovi, prazni skup.
6. Uključenje okidača (`signing`, cron `tick.php`): zasebna odluka (R12), nije dio ovog plana.

## 6. Otvoreno za vlasnika

- **TTL skupa (48 h).** Kraći znači brži opoziv za nedostupne trgovine, ali češće isključivanje buđenja kad stranica ne odgovara.
- **Rotacija:** preklapanje (TTL + 24 h) i prag prelaska (95 % `wake_serial`).
- **Prava pristupa ključu:** licencni privatni ključ sada potpisuje i skup okidača. Njegova kompromitacija je ionako potpuna, ali svaki novi potpisani tip povećava važnost tog ključa. Alternativa je zaseban ključ za skup, ugrađen u plugin, što vraća problem izdanja.
- **Mjesto tajne okidača:** isti korisnik hostinga za PHP-FPM i cron može čitati datoteku izvan web roota. Prava izolacija traži drugog korisnika ili poslužitelj.
- **Pravni tekstovi:** izmjena licencnog API-ja ne mijenja podatke koji se šalju (samo `wake_serial` u izvještaju). Pravnu potvrdu traži jedino ta stavka.
- **Ovisnost buđenja o stranici:** stranica nedostupna dulje od TTL-a gasi buđenje. Sinkronizacija radi lokalno, ali trgovine bez crona tada stoje (kao danas bez okidača).

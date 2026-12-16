# Centralni okidač (R12)

Status: **lokalno implementirano i testirano** (15. 12. 2026., necommitano). U produkciji ništa nije uključeno: plugin bez produkcijskog ključa okidača odgovara „off” i ne šalje prijave. Zamjenjuje prijedlog iz P4 (signal samo uz 12-satnu provjeru licence nije dovoljan, plan 14.1). **Dopuna 16. 12. 2026.:** ključevi okidača više nisu konstanta izdanja: potpisani skup iz licencnog API-ja (rotacija, opoziv, prekidač, zaštita od vraćanja starijeg skupa), okidač radi na connect.code.hr (`wp cbc wake tick`); `docs/plan-okidac-licenca.md`, `docs/R18-produkcija.md`.

## Uloga

Okidač samo budi trgovinu kad njezin dospjeli posao nije krenuo sam. Trgovina sve radi sama: zahtjeve dobavljačima, kataloge i cjenike, normalizaciju, upis u WooCommerce, cijene i zalihe, fotografije.

Okidač nikad ne preuzima katalog, ne obrađuje proizvode i ne vidi pristupne podatke dobavljača. Nije red obrade i ne odlučuje što trgovina radi.

Kad okidač ne radi, trgovina radi kao prije (posjete, cron hostinga, Action Scheduler). Licencna pravila se ne mijenjaju. Potpuno mirna trgovina bez crona tada objektivno ne radi.

## Tijek (due-aware)

1. **Prijava (beat), trgovina → okidač.** Šalje se `POST /wp-json/cbc/v1/wake/beat`, potpisano HMAC-SHA256 ključem licence (ključ ne napušta trgovinu; `Wake\Beat`).
   - Šalje se kad se pomakne rok (≥ 60 s), kad prijavljeni rok prođe, nakon svakog buđenja (uvijek, i kad je rok isti) i najmanje svaka 3 h.
   - Ne šalje se pri svakoj provjeri.
   - Sadržaj: ID instalacije, domena, putanja, vrsta REST rute, verzija plugina, hash tajne instalacije, sljedeći rok, kašnjenje, zadnja aktivnost, zadnje uspješno osvježavanje, zadnje buđenje i broj izvršenih poslova, kratka greška (`license` / `catalog`).
2. **Sljedeći rok** je prva čekajuća akcija grupe `connect-by-code` osim 15-minutnog `cbc_sync` (`Wake::next()`). Prazno znači da nema posla.
3. **Okidač određuje vrijeme buđenja:** rok + prag + stabilni pomak instalacije (0–29 s). Prag:
   - 5 min dok je trgovina nepoznata;
   - 60 s za trgovinu kojoj je trebalo buđenje;
   - 10 min za trgovinu čiji su poslovi tri puta zaredom krenuli sami (cron hostinga radi).

   Prijava koja stigne na vrijeme pomiče vrijeme buđenja, pa trgovina s ispravnim cronom praktički nije budena. Bez posla ili bez prijave 6 h (zakup) trgovina se jednom ipak probudi (rezerva).
4. **Buđenje, okidač → trgovina.** Šalje se `POST /wp-json/cbc/v1/wake` (ili `/?rest_route=/cbc/v1/wake` bez lijepih poveznica) s potpisanim tokenom.
   - Trgovina odmah odgovara `202` i zatvara vezu (`Content-Length`, `fastcgi_finish_request` / `litespeed_finish_request`).
   - Tek nakon odgovora radi:
     - provjeru licence, ako je dospjela;
     - `Schedule::run()`;
     - dospjele akcije svoje grupe kroz Action Scheduler (vlastiti claim samo za grupu, Action Schedulerovo izvršavanje, praćenje fatalnih grešaka i logovi), unutar Action Schedulerovog vremenskog ograničenja i memorijske zaštite (`Turn`);
     - nakon toga prijavu s rezultatom.
   - Prihvaćeno nije isto što i izvršeno: `202` okidaču znači samo „prihvaćeno” (`last_wake`, provjera za 15 min); izvršeno (`ran`, `active_at`, `success_at`) dolazi samo prijavom trgovine.
   - **Nedovršeni posao:** dok ostane dospjelih akcija grupe (dugi uvoz, red fotografija, ponovni pokušaj), prijava nakon buđenja javlja rok u prošlosti, pa okidač dolazi ponovno nakon praga, sve dok ništa ne ostane. Prijava koja stigne dok okidač još drži redak (brz odvod) vrijedi umjesto provjere za 15 min.
5. **Prolaz okidača.** `bin/tick.php` pokreće sistemski cron svake minute; unutar minute radi prolaz svakih 10 s (petlja od 50 s, brava `cbc_wake_tick`). **Petlja je obavezna:** samo jedan prolaz u minuti (50 redaka) za 1000 trgovina nije dovoljan (potrebno do ~90 buđenja u minuti, p95 početka 295 s). Hosting koji prekida duge procese mora pokretati `tick.php --once` svakih 10 s ili povećati `BATCH`.
   - Indeksirani upit uzima samo dospjele retke (`wake_at`), najviše 50 po prolazu, uz zakup retka (`claim`, 120 s).
   - Šalje paralelno (najviše 20), uz spajanje 3 s i ukupno 5 s, i čita najviše 2 KB odgovora.

## Sigurnost

- **Token:** `cbc-wake-v1 | kid | purpose | install | host | ref | ts | exp | nonce | challenge`, potpisan Ed25519 **zasebnim ključem okidača**. Licencni ključ se nikad ne koristi za buđenje.
- **Trgovina prihvaća token samo ako vrijedi sve od navedenog:**
  - poznat `kid` koji nije opozvan;
  - ispravan potpis;
  - svrha je `wake` ili `verify`;
  - vlastiti ID instalacije, vlastita licencna domena i hash vlastite tajne;
  - vijek tokena je najviše 300 s, uz isto dopušteno odstupanje sata;
  - nonce je jednokratan (atomski upis);
  - prošlo je najmanje 20 s od zadnjeg prihvaćenog buđenja (atomski).
- **Odgovori na odbijanje:** svako odbijanje daje isti `403 denied`; ponovljeni token `409`; prečesto `429` uz `Retry-After`. Bez ključa okidača ili licence odgovor je `503 off`, bez rada.
- **Ruta ne radi ništa drugo:** ne prima naredbu, hook, URL ni pristupne podatke i ne zaobilazi regulator dobavljača (`Calls`) ni raspored. Nepoznata polja se zanemaruju.
- **Rotacija ključa okidača (redovna):**
  1. izraditi novi par (`kid` npr. `w2`) izvan poslužitelja; tajni ključ samo u `wp-config.php` connect.code.hr;
  2. izdanje plugina s oba javna ključa u `Wake::KEYS` (`w1`, `w2`); okidač i dalje potpisuje s `w1`;
  3. kad tehnički izvještaji pokažu da (gotovo) sve aktivne trgovine imaju novo izdanje, okidač prelazi na `CBC_WAKE_KID=w2`; trgovine sa starim izdanjem odgovaraju 403 `denied` i ostaju na lokalnom rasporedu (posjeti, cron), ništa se ne kvari;
  4. sljedeće izdanje uklanja `w1` iz `KEYS` i dodaje ga u `Wake::REVOKED`; stari tajni ključ se uništava.
- **Opoziv (kompromitiran tajni ključ):** odmah ugasiti okidač (cron `tick.php`) i ukloniti tajni ključ s poslužitelja; tko ima ključ, može samo potaknuti dospjele poslove Connecta, i to najviše jednom u 20 s po trgovini (ne može pokrenuti drugo, mijenjati podatke ni zaobići regulator dobavljača). Zatim hitno izdanje plugina s `kid` u `REVOKED` i novim ključem (koraci 1–3 bez čekanja). Trgovine bez nadogradnje do tada prihvaćaju samo token koji nosi i njihovu tajnu instalacije (`ref`), koju okidač ne odaje.
- **Opoziv bez izdanja plugina (prijedlog, nije uvedeno):** licencni odgovor je već potpisan produkcijskim licencnim ključem i stiže svakih 12 h. Uz njega stranica može vratiti zaseban potpis istim ključem nad `cbc-wake-keys-v1\nhost\nissued_at\nkid1,kid2` (dopušteni ključevi okidača); plugin bi ga provjerio i prihvaćao samo navedene `kid` (prazno = buđenje isključeno). Poruka `v2` i V1 ostaju nepromijenjeni. Traži izmjenu licencnog API-ja na connect.code.hr (odluka vlasnika); do tada opoziv = gašenje okidača + izdanje. Nedostupnost okidača ili licencnog poslužitelja nikad ne blokira lokalnu sinkronizaciju (vrijedi tolerancija licence od 7 dana).
- **Monitoring:** administracija connect.code.hr čita `wake_sites`: verzija plugina, dostupnost (`ok_at`, `last_code`, `fails`, `state`), rok i kašnjenje, zadnja aktivnost i uspješno osvježavanje, broj izvršenih poslova, vrsta greške. Ništa drugo ne stiže.
- **Po instalaciji:** tajnu rotira trgovina (`Wake::rotate()`, ili okidač odgovorom `rotate`); stara tajna odmah prestaje vrijediti.
- **Klon:** kopija baze na drugoj domeni dobiva novi ID i tajnu. Okidač je ne prihvaća, jer domena nije licencna.
- **Potvrda domene:** prije prvog buđenja i pri promjeni adrese okidač šalje `verify` s izazovom, a trgovina odgovara HMAC-om ključa licence. Nova instalacija iste domene zamjenjuje staru tek nakon dokaza.
- **Okidač zove samo potvrđene licencne domene** (samo `site_host`, nikad razvojnu), samo HTTPS na port 443 i samo fiksnu rutu. Vrijedi i sljedeće (`Central\Guard`):
  - DNS se razrješava jednom i veza se veže na tu adresu (`CURLOPT_RESOLVE`), pa DNS rebinding ne prolazi;
  - odbijaju se sve privatne, rezervirane, loopback, link-local, CGNAT, metadata, mapirane i multicast adrese (IPv4 i IPv6), IP literali i lokalni nazivi;
  - preusmjeravanja se ne slijede, proxy se ne koristi.
- **Testna iznimka** (`127.0.0.1` iz testne mape) postoji samo kad je test izričito zada.

## Podaci na okidaču

Tablica `wake_sites` (`central/schema.sql`) ima jedan redak po instalaciji: ID, licenca, domena, putanja, verzija, rok i vrijeme buđenja, zadnja prijava, aktivnost i uspjeh, kašnjenje, kratka greška, brojač neuspjeha, zadnji kod i zakup.

Ne čuvaju se proizvodi, narudžbe, kupci, adrese dobavljača ni tajne. Rok čuvanja je kao za tehnički izvještaj: dok licenca vrijedi i najdulje 90 dana nakon toga.

## Nedostupnost

- **Okidač nedostupan:** prijava ne uspije brzo (3 s). Sljedeći pokušaj je za 5 min i udvostručuje se do 1 h. Lokalni raspored, cron i licenca rade dalje.
  - Nakon povratka okidač budi zakašnjele redom, najviše 50 po prolazu (300 u minuti).
  - Trgovina pokreće samo trenutno dospjelo (R11), bez nadoknade.
- **Trgovina nedostupna:** greška, istek, preusmjeravanje ili HTML umjesto JSON-a daju odgodu od 5 min, koja se udvostručuje do 6 h, uz stabilni pomak. Ostale trgovine nisu pogođene.
  - Nakon 3 dana bez odgovora redak čeka novu prijavu (`unreachable`).

## Koordinacija

Potvrđenog zajedničkog limita dobavljača nema, pa nema centralnih dozvola (admission control) ni globalnog reda. Svi potvrđeni limiti (intervali poziva, Retry-After) vrijede po pristupnim podacima trgovine i provodi ih lokalni regulator (`Hub\Calls`, R03); okidač ih ne može zaobići, jer budi samo Action Scheduler. Kad dobavljač potvrdi zajednički limit (npr. po IP-u ili ukupno), okidač ga može provoditi dozvolama po dobavljaču, uz popis dobavljača u prijavi; bez potvrde se ne uvodi.

**Oporavak bez lavine:**
- dobavljač: neuspjeli poslovi imaju tri pokušaja (30 s, 60 s), zatim sljedeći termin veze (stabilna faza); trgovine budi okidač s pomakom po instalaciji;
- hosting: propušteni termini spajaju se u jedan posao po vezi;
- okidač: nakon povratka najviše 50 buđenja po prolazu (300 u minuti), najstarija prva; trgovine u međuvremenu rade lokalno.
Preostala koncentracija dolazi od cronova hostinga na okruglim minutama (svi poslovi te trgovine krenu kad cron krene); to plugin ne bira.

## Izmjereno (simulacija, nije kapacitet dobavljača)

- **Model:** 1000 trgovina, 7459 veza, 3 h simuliranog vremena (vrijednosti po danu su preračunate).
- **Udio trgovina:** 50 % bez crona, 35 % s cronom svakih 5 min, 15 % svakih 15 min.
- **Buđenja:** 97 216 dnevno, najviše 92 u minuti i 22 u 10 s (200 trgovina: 21 800; 500: 49 320).
- **Prijave:** 155 544 dnevno.
- **Početak poslova trgovina bez crona:** poznata trgovina p95 93 s (200: 91 s, 500: 93 s), cilj ≤ 120 s; ukupno p50 78 s, p95 243 s, p99 327 s, jer simulacija počinje sa svim trgovinama nepoznatima (prvo buđenje nakon praga 5 min). Trgovine s ispravnim cronom kreću na svoj cron (p95 293 s) i namjerno se ne budi.
- **Opterećenje okidača:** prosječno 13,3 SQL upita po prolazu (najviše 24), najviše 6 ms po prolazu; 2 SQL upita po prijavi; +13 MB memorije simulacije.
- **Oporavak (1000):** kvar najčešćeg dobavljača 15 min: nakon povratka najviše 55 početaka u 10 s (inače 27); povratak 300 trgovina nakon 2 h: 87 u 10 s; okidač nedostupan 30 min: 50 buđenja po prolazu.

Procjena prometa je oko 6 KB po pozivu uz novi TLS, dakle oko 1,5 GB dnevno za 1000 trgovina. To je procjena, nije mjerenje.

Glavna koncentracija zahtjeva prema dobavljačima ne dolazi od okidača, nego od cronova hostinga na okruglim minutama: najčešći dobavljač ima najviše 27 početaka posla u 10 s. Detalji su u `CONNECT-V2-IMPLEMENTATION-STATUS.md` (R12).

## Prije produkcije (ne raditi bez odluke vlasnika)

- **connect.code.hr (tema):**
  - tablica `wake_sites`;
  - REST ruta `POST /wp-json/cbc/v1/wake/beat` (`Central\Trigger::beat()`), uz traženje aktivne licence po `site_host`;
  - sistemski cron svake minute (`bin/tick.php` s petljom od 10 s, ili `--once` svakih 10 s);
  - zasebni Ed25519 par okidača u `wp-config.php` (`CBC_WAKE_KID`, `CBC_WAKE_SECRET`), nikad licencni ključ;
  - brisanje redaka s licencom (90 dana);
  - po želji pohrana polja `wake` iz tehničkog izvještaja.
- **Uvjeti i politika privatnosti:** rečenica o buđenju i prijavi roka.
- **Cloudflare (connect.code.hr):** iznimka za `POST /wp-json/cbc/v1/wake/beat` kao za licencni API (geoblokada SAD-a), bez predmemorije. Odlazni pozivi nisu pogođeni.
  - Na strani trgovca je za WAF ili Cloudflare potrebna iznimka za `POST /wp-json/cbc/v1/wake`; to je uputa, ne promjena koju radimo.
- **Licencni API:** bez promjene (prijava koristi HMAC ključa, `signature_v2` ostaje).
- **Hosting connect.code.hr:** sistemski cron, PHP s `curl` i `sodium`, odlazni HTTPS, DNS.
- **Plugin:** produkcijski javni ključ okidača u `Wake::KEYS` (izdanje nakon izrade para); funkcionalna provjera na javnoj testnoj trgovini preko HTTPS-a (lokalno je provjeren samo HTTP na 127.0.0.1).
- **V1:** bez promjene. V1 trgovine ne znaju za protokol, V1 API-ji se ne mijenjaju.

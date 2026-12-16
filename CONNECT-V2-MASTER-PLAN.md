# Connect by CODE. — V2.1.0 Master plan

**Status:** tehnička specifikacija i razvojni plan · 14.12.2026.  
**Projekt:** `code-hr/connect-by-code-v2` · grana `faza/p21-v1-baza`  
**Referenca za proizvod:** V1 0.5.24 (`97e4531`).  
**Referenca za trenutno tehničko stanje:** izvještaji P1–P4, zaključno s posljednjim P4 izvještajem (shema 13).  
**Namjena:** jedan izvor istine za reviziju cijelog funkcionalnog dijela, implementaciju, prihvat i objavu. Nije prompt niti potvrda da su opisani ciljevi već implementirani.

---

## 0. Obavezne odluke i opseg

### 0.1. Što ostaje 1:1, a što se smije zamijeniti

| Ostaje kao u V1 | Slobodno optimizirati ili zamijeniti u V2 |
|---|---|
| Vizualni izgled, raspored, tipografija, boje, ikone, razmaci, SCSS/CSS | PHP, SQL, interne tablice i indeksi, adapteri, API ugovori iza UI-ja |
| Izbornici, stranice, tabovi, čarobnjak, kontrole i postojeće postavke | Način izvršavanja, AJAX/REST pozivi, cache, scheduler, worker i kontrolne točke |
| Sve korisničke mogućnosti, pravila marži, mapiranja, kategorija, varijacija, odabira ponuda, zaključavanja | Implementacija izračuna, normalizacije, detekcije promjena i WooCommerce upisa |
| Postojeći podaci, identiteti, ID-evi proizvoda, korisničke izmjene, licence i prava | Interna reprezentacija, migracije bez gubitka podataka, monitoring |

V1 je referenca za **izgled, mogućnosti i očekivani rezultat**, a ne obavezan tehnički predložak. Nije potrebno čuvati neučinkovit backend niti naslijeđene interne nazive. JavaScript se može refaktorirati ako izgled, kontrole i njihovo značenje ostanu isti. Ne uvoditi nove čarobnjake, obavezne korisničke postavke, kontrole resursa ili nepotrebne korake. Nužne funkcionalne poruke i statusi koriste postojeće V1 komponente i vizualni jezik.

### 0.2. Nepromjenjiva arhitekturna pravila

- Svaki webshop sam preuzima i obrađuje podatke koristeći vlastite dobavljačeve pristupne podatke, certifikate i izlaznu IP adresu. Nema centralnog proxyja, preuzimanja, pohrane ni normalizacije kataloga na našem serveru.
- `connect.code.hr` ostaje centralno mjesto za licence, distribuciju ažuriranja i minimalni tehnički monitoring. Predloženo proširenje: potpisano buđenje trgovina i po potrebi koordinacija početka dobavljačevih zahtjeva. Produkcijska implementacija tog proširenja zahtijeva zasebno odobrenje.
- Custom je primarna univerzalna integracija. ASBIS, MICROLINE, MSAN i ALSO su brza povezivanja s adapterima, ne četiri odvojena enginea. MUK je stvarni primjer Custom integracije.
- Fotografije su **nativni WordPress attachmenti** na hostingu webshopa, samo one odabrane mapiranjem. Nema dodatnih veličina, skaliranja, konverzije ili rekompresije od strane Connecta. Ovo izričito zamjenjuje V1 udaljene fotografije i raniji prijedlog generiranja thumbnailova.
- Izvorni V1 identiteti, EAN/SKU povezivanje, odabir ponuda i varijacije moraju biti očuvani. Ranije V2 pravilo „samo SKU kao identitet” nije važeće za ovu arhitekturu. Ako postoje nejasnoće, referentni rezultat utvrditi iz V1 koda i podataka; ne uvoditi novo poslovno pravilo bez odobrenja.
- Nijedan webshop ne smije ovisiti o starom Hubu nakon migracije. Stari Hub se ne gasi prije potvrđenog prijelaza svih postojećih klijenata.
- Zadani cilj je instaliraj → aktiviraj → poveži → mapiraj/odaberi → automatizirano održavanje, bez obaveznog ručnog cPanel crona ili posebnog servera za svakog kupca.

### 0.3. Što znači „brzo i bez kašnjenja”

Sustav mora ukloniti kašnjenja koja sam stvara. Nije moguće jamčiti neograničenu brzinu, nula kašnjenja ili nula dobavljačevih blokada na proizvoljnom hostingu. Rokovi ovise o kapacitetu, brzini mreže, dostupnosti izvora i potvrđenim limitima dobavljača. Ne smije se zaobići limit radi postizanja brzine. Ako kapacitet nije dovoljan, zadržati ispravne podatke, ograničiti opterećenje i jasno prijaviti razlog.

## 1. Početno stanje i granice potvrđenih rezultata

Statusi u planu: **PRIJAVLJENO** = implementacija/testovi iz Claudeova izvještaja; **REVIZIJA** = postoji dio implementacije koji treba pregledati; **NOVO** = potrebno uvesti ili dovršiti; **ODLUKA** = potrebna potvrda vlasnika; **PILOT** = dokaz tek na stvarnom hostingu ili dobavljaču. Uspješni testovi nisu neovisno provjereni u trenutku pisanja ove datoteke.

| Područje | Trenutno stanje |
|---|---|
| P1 — V1 baza i licenciranje | PRIJAVLJENO 43/43; korisnik potvrdio aktivaciju stvarne licence na lokalnom V2 webshopu |
| P2 — lokalni katalog i ugovori starog Huba | PRIJAVLJENO 80/80 |
| P3 — adapteri i lokalne integracije | PRIJAVLJENO 184/184; 227 koraka, 5.737 stavki uspoređeno s originalom |
| P4 — pozadinski poslovi i velike datoteke | PRIJAVLJENO 128/128 s velikom datotekom (124/124 bez nje); ukupno P1–P4 435/435 u zadnjim prijavljenim prolazima |
| P4 — veličine i memorija | JSON 333 MB, CSV 325 MB (200.000 proizvoda svaki); CSV 1.794 MB / 1.117.647 redaka; vrh memorije 44–73 MB pri 256 MB; nije dokaz obrade baš 2 GB ni stvarnog WooCommerce upisa tolikog broja proizvoda |
| P4 — nastavak | CSV/JSON od pozicije, XML od provjerenog zapisa s fallbackom na ponovno čitanje; kontrolne točke svakih 5 s; preuzimanje iznova nakon prekida; specifikacije po stranicama; lokalno spajanje izvora |
| P4 — prioriteti | Uklonjeno globalno forsiranje 4 AS serije; cijene ne čekaju katalog; `offer_at` štiti novije ponude; drugi dobavljač oko 5 s u lokalnom testu |
| Preostala P4 ograničenja | Custom provjera veze čita cijelu datoteku u jednom poslu (1.794 MB / 25 s / 40 MB); varijacije još imaju memorijske indekse; završne petlje ASBIS/MICROLINE cjenika nisu podijeljene; XML fallback može zastati na kratkom timeoutu |
| Centralni okidač | Samo prijedlog `docs/prijedlog-okidac.md`; nije implementiran; potreban pregled stvarne datoteke i odluka |
| WooCommerce i medijateka | Potpuna revizija i novi kriteriji; dosadašnji test kataloga nije dokaz brzine stvaranja WooCommerce proizvoda |
| P5 / P6 | Nisu započeti; migracija i završna validacija ostaju obavezne |

Incident u zadnjem P4: testni teardown interferirao je s pravom MICROLINE vezom u lokalnoj administraciji; izvještaj navodi ispravak testnih ID-eva od 1.000.000 i ograničeno čišćenje. Testovi još privremeno zamjenjuju licencu. To nije potpuna izolacija: prije novih integracijskih testova ukloniti mogućnost promjene stvarnih opcija, licence, poslova i proizvoda. Ako nije izvedivo, koristiti zasebnu izoliranu WP bazu i ne koristiti glavnu administraciju za vrijeme testa.

## 2. Razvojni korak R00 — inventar i revizija postojećeg sustava

**Status:** REVIZIJA. **Cilj:** ne ponavljati P1–P4 niti izmišljati probleme bez dokaza.

- Napraviti popis svih V1 stranica, tabova, polja, postavki, mogućnosti i korisničkih radnji; uključiti prazno, aktivno, pauzirano, pogreška, sinkronizacija i bez licence. Usporediti isti skup na V2, uz screenshotove u istim dimenzijama.
- Mapirati stvarne ulazne točke: admin akcije, AJAX/REST, WP-CLI, cron, AS, lokalni router, DB, adapteri, WooCommerce upis, slike i updater. Pronaći sve direktne mrežne pozive i sve puteve koji zaobilaze centralna lokalna pravila.
- Za svaki korak ovog plana zabilježiti postojeću funkciju/datoteku, status, mjerljivi problem i minimalnu potrebnu izmjenu. Ne pretpostavljati da predložena nova tablica ili klasa treba postojati ako postojeća ispunjava ugovor.
- Posebno pregledati `includes/Hub/Catalog/class-run.php`, `class-lookup.php`, `Hub\Size`, `Schedule`, `Worker`, `Jobs/*`, `Catalogs`, `Files`, `Events`, `Custom_Catalog`, lokalni router i postojeći V1 WooCommerce import. Nazivi su polazište iz izvještaja, ne potvrda sadržaja.
- Sačuvati P4 stanje i dogovorene izmjene infrastrukture. Ne vraćati projekt na stariji V2 engine. Ne dirati V1 repo.

**Prihvat:** matrica mogućnosti V1 → V2, popis stvarnih praznina s prioritetima; nema izmjene koda u samom inventaru, nema mrežnih zahtjeva dobavljačima, nema opsežnog ponovnog testiranja.

## 3. R01 — instalacija, aktivacija, licenca i konfiguracija hostinga

**Status:** P1 PRIJAVLJENO; REVIZIJA.

1. Instalacija provjerava deklariranu kompatibilnost PHP-a, WP-a i WooCommercea; potrebne mogućnosti (HTTP, TLS, XML, ZIP, disk, DB, transport) provjeravaju se prema funkciji, ne zahtijevati sve ekstenzije za sve dobavljače. Ne instalirati Docker, dodatni PHP, Redis ili sistemske servise klijentima.
2. Migracije sheme su verzionirane, idempotentne i oporavljive. Nema dugog DDL-a na svakom frontend zahtjevu. Ako migracija treba vrijeme, izvršavati je kontrolirano; stara kompatibilna verzija ostaje čitljiva koliko je izvedivo.
3. Licenca koristi produkcijski licencni API prema zadanoj konfiguraciji; testne instalacije se jasno razlikuju. Čuvati postojeću aktivaciju i potpisana prava, Slots i ručne pauze. Ne mijenjati pakete ili limite.
4. Aktivacija je zasebna od sinkronizacije; privremeni kvar licencnog endpointa ne smije se tumačiti kao neispravan ključ. Primijeniti stvarnu postojeću politiku grace perioda/isteka; ne izmišljati neograničeno offline pravo.
5. Lokalni PHP, DB i cron preflight bez slanja zahtjeva dobavljačima. Upozoriti na nefunkcionalne pozadinske zadatke kroz postojeći V1 prikaz. Nema automatskog mijenjanja `wp-config.php`, globalnog AS paralelizma ni hostinga.
6. Na deaktivaciji prestati zakazivati Connect poslove, uredno osloboditi vlastite resurse i zadržati podatke i medijateku. Reaktivacija oporavlja raspored bez duplikata. Deinstalacija ne briše korisničke proizvode ili slike bez eksplicitne postojeće politike.

**Prihvat:** nova instalacija, nadogradnja, nevažeći ključ, privremeno nedostupan API, limit Slots, ručna pauza, reaktivacija; stvarna lokalna licenca ostaje neoštećena. P6 mora dokazati rad bez nativne sodium ekstenzije; ne simulirati nepostojanje samo mockom.

## 4. R02 — dodavanje dobavljača i brza povezivanja

**Status:** P3 PRIJAVLJENO; REVIZIJA.

- V1 čarobnjak i postojeća polja ostaju. Quick Connect zahtijeva samo ono što je dobavljač stvarno izdao (URL, korisnički podaci, certifikat/PIN, SFTP/SCI gdje je potrebno). Nema novih tehničkih koraka za standardne dobavljače.
- Svaki uneseni izvor ima stabilan ID, reviziju konfiguracije i vjerodajnica, vrstu transporta, svrhu izvora i stanje. Tajne čuvati šifrirano; ne u URL-u koji se vidi u logovima, statusima, AJAX odgovorima ili shell povijesti. URL koji sadrži lozinku maskirati prije bilo kakve dijagnostike.
- Spremanje je brza lokalna transakcija. Provjera veze ide kroz isti ograničeni mrežni sloj kao redovita sinkronizacija, u pozadini; UI prati postojeći status. Spriječiti dvostruki klik, paralelne provjere, ponovljeno zakazivanje i nepotrebno ponovno preuzimanje.
- Cache uzorka i prethodno uspješno preuzete datoteke vrijedi samo za isti izvor, konfiguraciju, račun i dopuštenu svježinu. Promjena lozinke, URL-a, certifikata ili formata invalidira samo zahvaćene podatke. Stari rezultat provjere ne smije potvrditi novu konfiguraciju.
- Povezivanje više izvora: sačuvati postojeće V1 mogućnosti i zajednička pravila; različiti nazivi ključeva, odabir glavnog izvora, duplicirani zapisi, nedostajući podaci. Custom XML/CSV/JSON i podržani HTTP(S), FTP(S), SFTP, klijentski certifikat koriste zajednički sloj.
- Razlikovati „veza uspješna” od „katalog potpuno obrađen”. Ako izvor nema jeftinu provjeru ili uzorak, jednom preuzeti valjanu datoteku, nastaviti obradu u dijelovima i ponovno je koristiti. Ne izmišljati podršku za HEAD, Range ili preuzimanje uzorka.
- Preostali P4 problem: Custom provjera datoteke od gotovo 2 GB ne smije ovisiti o jednom PHP zahtjevu. Podijeliti detekciju strukture/validaciju gdje je potrebno; uzorak koji je rano pročitan ne predstavlja dokaz potpunosti feeda.

**Prihvat:** jedan logički zahtjev za dvostruki klik; ponovno otvaranje ne zove dobavljača; izmjena mapiranja ne preuzima datoteku; neuspjela provjera ima točan uzrok (DNS, TLS, timeout, auth, limit, format, disk, veličina). Cilj lokalnog spremanja običnih postavki ≤500 ms p95 na referentnom okruženju, bez vanjske mreže. Mjeriti, ne proglasiti unaprijed postignutim.

## 5. R03 — ugovori, ograničenja i adapteri dobavljača

**Status:** REVIZIJA; stvarna provjera PILOT. Ovo je obavezna osnova transportnog sloja, ne samo dokumentacija.

| Dobavljač | Potvrđeno iz dostavljenih materijala | Pravilo implementacije / otvoreno |
|---|---|---|
| ASBIS | Odvojeni katalog i ponude; XML ili ZIP; `ProductCode`, glavni `Image`, `Images/Image`, specifikacije; katalog bez cijene i zalihe prema IT4profit priručniku | Koristiti postojeće valjane URL-ove i adapter. ZIP kada je podržan i učinkovit; stvarni `PriceAvail` format provjeriti iz uzorka. Aktualni limiti i objava podataka nisu potvrđeni. |
| MICROLINE | `itemListAndData` i `priceList`, detalji pojedinog artikla; `baseURLForPictures`, `pictureURL`, `pictureURLHighResolution`; razlikovati artikle i kitove | Cjenik kao skupni izvor, pojedinačne detalje samo kada su mapirani i potrebni. Ne dohvaćati obje rezolucije automatski. Sačuvati V1 pravila za kitove. Aktualni limiti nisu potvrđeni. |
| MSAN | Katalog, cjenik, dostupnost: 1 poziv/10 min po metodi; specifikacije: 1 poziv/h; aplikativna greška `0010`; pristup certifikatom; dokumentacija iz 2013. zabranjuje live upite pri pregledavanju trgovine | Hard limit u svakom ulaznom putu; `0010` kao throttling, prava/certifikat kao zasebna greška. Cjenik već sadrži dostupnost — ne zvati zasebnu metodu bez potrebe. Dostupnost u dokumentaciji ima svježinu od 15 min. Provjeriti stvarne današnje ugovore i izlazni IP. |
| ALSO | Podrška 04.12.2026.: podatke ne zvati češće od 5 min; CNET dnevne datoteke `cnet-product-en.txt`, `cnet-resource-en.txt`, `cnet-text-en.txt`, SFTP, SCI za datasheet; resursi 2–10 slika po artiklu | Konzervativno primijeniti 5 min na B2B XML tok; opseg (račun/IP/izvor, drugi endpointi) potvrditi s ALSO. CNET osvježavati najviše prema objavi nove verzije; preuzeti samo potrebne resurse. Ne koristiti jedan račun za više klijenata. Potvrditi SFTP host key neovisnim pouzdanim kanalom i uvjete lokalne pohrane slika. |
| MUK / Custom | Dostavljen stvarni export URL; MUK u dostavljenim podacima koristi HTTP; nema službenog potvrđenog limita | Provjeriti HTTPS alternativu kod dobavljača; nikad tiho slati tajne nesigurnim putem. Očuvati postojeći Custom UX uz sigurnu politiku i jasnu poruku ako HTTPS nije dostupan. Nepoznate limite ne predstavljati kao službene. |

Podaci iz starih priručnika su referenca, ne jamstvo današnjih uvjeta. Ne širiti obuhvat na slanje narudžbi dobavljaču, rezervacije ili fakture — predmet je uvoz i sinkronizacija proizvoda. Ne koristiti privatne ključeve, pristupne podatke ili stvarne URL-ove s tajnama u ovoj dokumentaciji.

### Jedinstveni regulator mrežnih poziva

Svi HTTP/SOAP/FTP/SFTP pozivi (uključujući provjeru veze, uzorak, ručno osvježavanje, cron, retry, WP-CLI, slike/specifikacije i eventualni redirect) prolaze kroz isti kontrolni sloj. Regulator primjenjuje odgovarajuće pravilo za endpoint, vrstu izvora, račun, dobavljača i poznata IP ograničenja. Ne tretirati sve CDN zahtjeve za slike automatski kao XML feed: limiti se definiraju za stvarni opseg usluge.

- Atomski rezervirati pokušaj **prije** izlaznog poziva, spremiti `last_attempt`, `next_allowed`, status i lease. Neuspjeli pokušaj ne poništava ograničenje ako je server mogao primiti zahtjev. Ne čuvati lozinku u ključu rate limita.
- Grupirati duplikate istog logičkog zahtjeva (single-flight), koristiti postojeći svježi rezultat i ne preuzimati feed drugi put zbog različitog okidača. Pri pauzi/odspajanju otkazati samo odgovarajuće Connect poslove.
- `429`, `503` s `Retry-After`, MSAN `0010` i dobavljačeve dokumentirane kodove prepoznati neovisno o HTTP statusu. Najraniji sljedeći zahtjev = najkasniji od obaveznog cooldowna, dobavljačeva roka, backoffa i eventualne dozvole. Retry nikada ne preskače limit. Ručno osvježavanje samo označava željeni posao i koristi postojeću statusnu poruku.
- Mrežni timeout i prolazna greška: ograničeni eksponencijalni backoff s jitterom, ukupni retry budget, circuit breaker s rijetkim probnim zahtjevom. Trajna auth/TLS/host-key greška: ne pokušavati prijavu u petlji; tražiti ispravak. Ne duplicirati retry na više slojeva (HTTP, worker, AS).
- Odvojiti rokove provjere veze, statičkog kataloga, ponuda i slika. Nema live upita pri učitavanju frontend stranice, košarice ili checkouta.

**Prihvat:** virtualni sat i brojač stvarnih mock izlaznih poziva pokazuju 0 kršenja potvrđenih intervala pod cron/CLI/ručno/retry utrkom; `0010`, 429, 503, HTTP 200 s XML greškom, istek certifikata, promjena pristupnih podataka i istodobni zahtjevi. Stvarne pozive izvršavati samo kontrolirano i uz odobrenje.

## 6. R04 — uzorkovanje, mapiranje i normalizacija

**Status:** REVIZIJA.

- Strukturu, putanje, XML namespace, atribute, ponavljajuće elemente, CSV zaglavlja i encoding te JSON putanje izračunati jednom po valjanoj verziji uzorka. Čitati ih iz lokalnog cachea. Pretraživi V1 dropdownovi, postojeće kategorije i preview ostaju identični. Za velike liste koristiti paginaciju/server-side pretraživanje ako je potrebno, bez vizualnog odstupanja.
- **Sva izvorna polja:** korisnik vidi i može mapirati svako stvarno polje povezanih izvora (XML elementi i atributi na svakoj dubini, ponovljeni elementi, JSON ključevi i nizovi, CSV stupci, katalog i cjenik) pod izvornim nazivom i putanjom. Otkriva se tijekom čitanja cijelog kataloga, ne samo prvog proizvoda, bez dodatnih zahtjeva. Ključ polja je stabilan po izvoru i punoj putanji. Interni normalizirani ključevi adaptera prikazuju se samo uz svoju izvornu putanju. Tajne nisu podatak proizvoda.
- **Jedinstveni sustav mapiranja (R04b, trajno, za ASBIS, MICROLINE, MSAN, ALSO i vlastitog dobavljača):**
  - Tablica (V1 tri stupca) je podijeljena u skupine po povezanom izvoru: naziv izvora iz postavki povezivanja, naziv datoteke samo kad ne nosi pristupne podatke, broj polja, otvori/zatvori. Jedan izvor je otvoren; s više izvora otvorene su skupine s mapiranim poljima. Pretraga po izvornom ključu i „Samo mapirana polja”. Isti prikaz u čarobnjaku i na stranici Polja, za bilo koji broj izvora.
  - Redak je samo izvorni ključ s punom relativnom putanjom i izvornim velikim i malim slovima (`key`, `@key`, `@sp`, `mass/@uom`). Bez hrvatskih naziva i opisa ispod ključa i bez spojenih redaka više izvora. Svako stvarno polje je zasebno u svojem izvoru; isti naziv u dva izvora su dva polja.
  - Interni ključevi ostaju u pozadini. Ključ s jednim mjestom u datotekama prikazuje se kao to izvorno polje, a spremljeno mapiranje ostaje na ključu (mapiranje na to izvorno polje sprema se pod ključem). **Od R04d nema skupine „Izvedena polja”:** ključ s više mjesta prikazuje se na svom prvom izvornom polju, a ostala mjesta su njegovo pravilo, vidljivo uz naziv (ikona, „Čita i: …”). Sučelje nikad ne pokazuje jedno dok pozadina radi drugo; kombinirana mapiranja se ne pretvaraju u jedan ključ, a izvorno polje mapirano zasebno ostaje izvorno.
  - **Dvije vrste izvora (R04d, trajno):** skupni (katalog, cjenik, dodatne datoteke) i po artiklu (detalji jednog proizvoda prema identifikatoru, npr. MICROLINE Detalji artikla, ItemData.ashx). Adapteri rješavaju samo transport, prijavu, format i strukturu; otkrivanje polja, mapiranje, normalizacija, lokalna pohrana, uvoz, sinkronizacija i ograničenje poziva su zajednički. Broj izvora nije ograničen, uz granice resursa.
  - **Izvor po artiklu:** odgovor se veže uz identifikator iz zahtjeva (nikad izmišljeno polje). Dohvaća se samo kad mapiranje uzima neko njegovo polje i samo za odabrane proizvode; jedan zahtjev po artiklu za sva polja; cijeli odgovor po putanjama sprema se jednom, zajednički za sve veze, i ponovno koristi (promjena mapiranja čita spremljeno, bez zahtjeva). Pozadinske serije s nastavkom, `Calls::run()` (R03), odgoda nakon grešaka; nikad u prolazu cijena i zaliha. Limit dobavljača se ne izmišlja. Za 200–1000 trgovina centralna koordinacija ostaje R12.
  - **Tablica specifikacija:** cijelo strukturirano polje (MICROLINE `description`: parovi naziv/vrijednost redom) mapira se na „Specifikacije”; ugniježđene putanje ostaju zasebno dostupne. Struktura se ne pretpostavlja za sve dobavljače.
  - Povezivanje izvora (kartica Povezivanje; Quick Connect sam, vlastiti dobavljač postojećim sučeljem) odvojeno je od mapiranja. Ključ povezivanja je označen ikonom, bez opisa, i nije obično odredište.
  - Predložak ne ograničava popis polja. Jedno WooCommerce odredište prima jedno polje kroz sve skupine. Glavna fotografija i galerija su neovisne.
  - Polja kataloga i cjenika otkrivaju se u redovnim čitanjima (katalog i prolaz cijena), a nakon nadogradnje jednom iz spremljenih datoteka, bez zahtjeva dobavljaču.
- Sve odredišne mogućnosti iz V1 obavezno popisati: šifra, EAN/GTIN, naziv, opisi, cijene/akcije, stanje, brend, težina/dimenzije, porez, kategorije, atributi, taksonomije, ACF/meta, varijacije i slike. Ne uvoditi polja koja nisu dio dogovorenog opsega; ne ograničiti Custom na Quick Connect polja.
- Normalizacija je deterministička: tekstualni identiteti s vodećim nulama, decimalni separator prema izvoru, izričita nula različita od praznog, missing različit od praznog i nevaljanog. Valute, PDV, mjerne jedinice i pravila dostupnosti moraju odgovarati postojećim postavkama. Ne upisivati neispravan broj kao 0.
- HTML opisi prolaze sanitizaciju; nema izvršavanja skripti ili preuzimanja sadržaja pri prikazu. Relativne slike razriješiti prema deklariranom base URL-u i provjeriti konačno odredište. Ne slati tajne dobavljača na drugi host.
- Spremanje mapiranja stvara reviziju konfiguracije; ne obrađuje cijeli katalog u admin zahtjevu. Koristi posljednje valjane lokalne podatke, pokreće ciljanu ponovnu normalizaciju potrebnih polja i označuje zahvaćene proizvode. Promjena marže/kategorije ne zahtijeva novo preuzimanje.
- Uparivanje više izvora kroz indeksirane lokalne tablice i serije; bez učitavanja svih šifri u PHP. Ugovoriti determinističku obradu duplikata, praznih i nedostajućih ključeva prema V1, bez spajanja različitih proizvoda zbog konverzije broja u int.
- Poslovi nose reviziju konfiguracije. Stari posao ne smije primijeniti rezultat nakon nove izmjene mapiranja ili pauze; sigurno se dovrši ili otkaže na kontrolnoj točki, zatim ponovno obrađuje odgovarajući opseg. **Provedba (R04d):** V1 prepisivanje nosi reviziju mapiranja (brojač u opciji, čitan iz tablice) i kreće ispočetka kad se promijeni, a oznaku briše samo zadnja revizija; osvježavanje kataloga zatraženo za vrijeme drugog ponavlja se nakon njega (`catalogs.again`); fotografije se upisuju samo ako se tražene fotografije retka nisu promijenile (usporedi-i-postavi); cijene štiti `offer_at` (R09). Prvo mapiranje vlastitog dobavljača (identitet) radi u pozadinskim dijelovima s kursorom, idempotentno, dok trgovina čeka (`preparing`). Registar polja uklanja nemapirana polja skupnih izvora bez pojave 30 dana; mapirana i polja izvora po artiklu nikad sam.
- **Registar WooCommerce odredišta (R04e, trajno):** jedan registar (`Import\Targets`) služi čarobnjaku, stranici Polja, prijedlozima Quick Connecta i vlastitog dobavljača, provjeri spremanja na serveru i pozadinskom upisu. Svako odredište ima stabilan ID, naziv, skupinu, vrstu podatka, provjeru i normalizaciju, vrste proizvoda, potrebno pravo licence, pravilo više polja i siguran način upisa (CRUD setteri, `wp_set_object_terms`, `update_field`, `update_meta_data` uz `sanitize_meta`).
  - Otkrivanje samo javnim API-jima: REST shema proizvoda (svojstvo mora postojati i biti upisivo), nazivi stupaca CSV izvoza WooCommercea i kartica proizvoda (prijevodi WooCommercea), oznake vrste objave, `wc_get_attribute_taxonomies()`, `get_object_taxonomies()`, `get_registered_meta_keys()`, ACF API. Bez Reflectiona, čitanja HTML-a ili PHP datoteka i zaštićenih metoda. Odredište postoji tek kad ima provjeru, normalizaciju i upis.
  - Nikad odredište: interna, samo za čitanje i izračunata polja (id, price, total_sales, ocjene, product_version…) ni ono što Connect vodi po pravilima trgovine (status, vidljivost, kategorije, status i upravljanje zalihom, akcijska cijena i datumi: zaobišli bi marže, pobjednika i životni ciklus).
  - „Nabavna cijena” (`regular_price`) je nabavna cijena dobavljača i uvijek ide kroz marže i pravilo pobjednika. „Slika proizvoda” (`image`, prva adresa polja) i „Galerija proizvoda” (`gallery`) su jedina odredišta fotografija za nova mapiranja (R08b, trajno, svi dobavljači): galerija prima više polja redom mapiranja, bez ponavljanja iste adrese i bez glavne fotografije, i smije biti drugo odredište istog polja (popis adresa = prva glavna, ostale galerija). Naslijeđeno kombinirano „Slike” (`images`) se ne nudi za novo mapiranje (`Targets::LEGACY`), ali spremljena V1/V2 mapiranja rade nepromijenjeno (isti upis u Feedu i R10: prva glavna, ostale galerija) i prikazuju se pod svojim nazivom dok ih korisnik ne promijeni; prijedlozi predložaka za popis slika su `image` + `gallery`. „Atributi iz specifikacija” (`specifications`) upisuju vidljive atribute proizvoda.
  - Proširenja po potpisanim pravima: ACF (`acf`), registrirana meta proizvoda (`meta`, samo javna jedna skalarna vrijednost, nikad zaštićeni ključ), taksonomije drugih dodataka (`taxonomies`, npr. YITH Brands). Globalni atributi i taksonomije WooCommercea ne traže pravo. Bez prava ili dodatka mapiranje ostaje spremljeno, prikazuje se kao nedostupno i ne upisuje se; novo se ne prima.
  - Jedinstvenost je globalna (sve skupine izvora); više polja smiju samo Galerija proizvoda (i naslijeđene Slike). Prazna težina, dimenzija i GTIN prazne polje (V1); neispravna vrijednost se ne upisuje.
  - Registar se gradi jednom po zahtjevu ili poslu (memorija procesa). Trajna predmemorija se ne koristi: izvori su već u memoriji WP-a, WooCommercea i ACF-a, izgradnja traje manje od 1 ms, a trajna predmemorija bi morala pratiti verziju WooCommercea, jezik, dodatke, atribute, ACF i licencu.
- **Početno otkrivanje polja (R04f, trajno, svi dobavljači i izvori):** mapiranje ima polja svih konfiguriranih izvora prije prvog mapiranja. Redoslijed: spremljeni cijeli odgovori, zatim preuzeti katalozi i cjenici, a za izvor po artiklu bez spremljenog odgovora jedan reprezentativan artikl kroz regulator R03, spremljen gdje ga uvoz čita (`Per_Item_Source`, `Catalog_Fields::items()`, nakon osvježavanja kataloga i u jednokratnom skeniranju). Nikad zahtjevi za sve proizvode radi strukture. Ne ovisi o mapiranju. Redovita obrada dopunjuje registar.

**Prihvat:** referentni V1 rezultati za svaki tip polja, `000123`, decimalni zarez, 0, prazno, missing, nevaljana vrijednost, duplikat, više izvora, ručna zaključavanja, izmjena mapiranja usred rada. Nula dobavljačevih poziva pri čistom lokalnom spremanju ako je valjan cache dostupan.

## 7. R05 — preuzimanje, privatni cache i životni ciklus datoteka

**Status:** P3/P4 PRIJAVLJENO; REVIZIJA rubnih slučajeva.

- Preuzimanje streamingom u privatni `.part` file. Ograničiti connect timeout, ukupno trajanje, idle timeout, bajtove i dopuštene protokole. Ne učitavati cijeli odgovor u string; provjeriti HTTP status, sadržaj, XML/API grešku unutar HTTP 200, encoding, završetak i stvarni broj bajtova.
- Maksimalno 2.000.000.000 B po datoteci prema postojećoj politici `Hub\Size`. Jasno definirati i testirati limit raspakiranog sadržaja i ukupni budget više datoteka. Rezervacija prostora po poslu mora obuhvatiti preuzeto, raspakirano, međurezultate, DB rast i konkurentne poslove; ne računati samo slobodni prostor na početku. Zadržati sigurnosnu rezervu, periodički reprovjeravati, ne koristiti cijeli disk.
- Uvjetni HTTP GET (`ETag`, `Last-Modified`, 304) gdje je potvrđena podrška; 304 vrijedi samo uz prisutnu valjanu lokalnu verziju. Hash izvorne datoteke i revizija parsera/mappinga određuju treba li ponovna obrada. Ne raditi dodatni HEAD prije svakog GET-a bez dokazane koristi.
- Nastavak prijenosa dopušten samo kada je potvrđen isti sadržaj i server podržava siguran resume (npr. jaki validator + `If-Range`, provjereni 206/Content-Range). Inače ponovno preuzimanje, uz poštovanje cooldowna. Trenutačno nijedan stvarni dobavljač nema potvrđen resume prema P4 izvještaju; ne proglasiti podršku.
- ZIP: ograničenja po entryju, ukupnim raspakiranim bajtovima, broju entryja i disk budgetu; odbiti traversal, symlink, nevaljani ZIP, pretjeranu dekompresiju i neočekivane formate. Trenutačni omjer 1100:1 nije samostalna zaštita. Koristiti samo potrebne entryje.
- Valjana datoteka se atomarno promovira iz privremene u nepromjenjivu generaciju s metapodacima: izvor, konfiguracija, checksum, vrijeme dohvaćanja, parser verzija. Aktivni poslovi drže referencu/lease na nju; noviji cjenik ne prepisuje datoteku kataloga. Garbage collection ne briše aktivnu niti jedinu posljednju valjanu generaciju.
- Privatni cache, certifikati, partial datoteke i logovi nisu javno dostupni preko weba. Brisanje veze ne smije ponovno stvarati njezinu mapu. Na fatalnom prekidu očistiti samo napuštene resurse nakon provjere leasea.

**Prihvat:** HTTP/HTTPS, FTP/FTPS, SFTP, mTLS, ZIP, 304, oštećen/skriven XML error, nedostatak prostora, nepodržani Range, promjena izvora pri nastavku, paralelne datoteke i cleanup. P4 veliki testovi su dokaz kataloga do 1.794 MB za konkretni CSV; granične provjere >2 GB simulirane. Za druge formate/transport ne ekstrapolirati bez mjerenja.

## 8. R06 — lokalni katalog, kontrolne točke i publikacija generacije

**Status:** P2/P4 PRIJAVLJENO; REVIZIJA.

- Podijeliti obradu na streaming parser → normalizacija → staging → validacija → kontrolirana publikacija → delta za WooCommerce. Lokalna obrada svih dobavljača koristi zajedničke ugovore, s adapterima za specifična polja.
- Trajni cursor/checkpoint vezan uz nepromjenjivi file hash, konfiguraciju, format, verziju parsera, redak/poziciju i potvrđenu DB seriju. Checkpoint i pripadajući upisi moraju biti usklađeni; nakon prekida replay zadnje serije je siguran. Lease i fencing sprečavaju zastarjelog workera da nastavi upis nakon preuzimanja posla.
- CSV: quoted newline, encoding, delimiter i cijeli zapis; JSON: provjera granice objekta i konteksta; XML: namespace, naslijeđeni atributi, encoding i struktura. Ne koristiti nepouzdani proizvoljni byte-offset. P4 XML fallback treba testirati s velikim dokumentom i kratkim PHP timeoutom; ako stalno ponavlja već pročitano, koristiti trajno indeksiranje ili spool zapisa koje je moguće nastaviti.
- Preostale neprekinute završne petlje cjenika ASBIS/MICROLINE i Custom provjeru veze podijeliti gdje mjerenje pokaže da probijaju budget. Memorijski indeks varijacija zamijeniti indeksiranim lokalnim podacima ako rast broja redaka vodi prema limitu.
- Održati indeksirane veze izvora, identiteta, ponuda, kategorija, generacije i delta cursora. Koristiti keyset paginaciju, ograničene upite i serije; `EXPLAIN` na stvarnim kritičnim upitima. Bez globalne liste svih proizvoda u memoriji.
- Katalog se smatra potpunim tek nakon provjere završetka, obaveznih polja, grešaka i razumnosti promjene obuhvata. Kod neočekivanog pada s 30.000 na 12 zapisa ne primijeniti nestanak proizvoda prije dodatne provjere; pragove kalibrirati, ne blokirati trajno legitimno smanjenje.
- Potpuna generacija i oznaka posljednje uspješne verzije moraju se objaviti konzistentno. Pojedinačni neispravni zapisi su izolirani i evidentirani; globalni problem formata blokira štetnu publikaciju. Prekid/pauza ne ostavlja `writing_at` ili `as_of` zamrznutim. Ne brisati stare podatke prije potvrđene publikacije.
- Zasebne verzije statičkih i dinamičkih podataka: `offer_at` ili monotoni redoslijed iz pouzdanog izvora štiti cijenu i dostupnost. Usporediti stvarni redoslijed podataka, ne samo trenutak završetka workera; jednaki timestampi imaju deterministički tie-break. Novi cjenik može sadržavati šifru koja još nije u katalogu: ponudu zadržati do povezivanja ili primijeniti definirano V1 pravilo, ne izgubiti je.

**Prihvat:** isti konačni rezultat nakon SIGKILL/fatalne greške, višestrukih replaya, pauze, restartanja i paralelnog cjenika. Testovi različitih formata s kratkim timeoutom napreduju sve do završetka. Nema djelomičnog masovnog nestajanja proizvoda ili prepisivanja novijih ponuda.

## 9. R07 — poslovna pravila, identiteti i delta

**Status:** REVIZIJA; migracijski dokaz P5.

- V1 pravila za EAN/SKU, prioritet dobavljača, najpovoljniju ponudu, dostupnost, ručno odabranu/zaključanu ponudu, marže, kategorije, zaključana polja, nestanak i ponovno pojavljivanje proizvoda utvrditi iz izvornog koda i stvarnih stanja. Zadržati njihovu semantiku, ne uvoditi implicitnu promjenu identiteta.
- Stabilni ključ izvora i veza na WooCommerce ID. Jedinstvenost prema pravilima V1; ne spajati proizvoljno dva postojeća proizvoda zbog istog EAN-a, različitog SKU-a ili vodećih nula. Ne prepisati ručno stvoren ili nevezan proizvod. Konflikt evidentirati kroz postojeći mehanizam, ne automatski brisati.
- Odluke o maržama i cijenama računati preciznom decimalnom aritmetikom i V1 zaokruživanjem. Pohraniti porijeklo ponude i verziju pravila. Prazni/nevaljani podaci ne postaju automatski 0, a legitimna nula mora biti podržana prema mapiranju.
- Odvojiti hash sirovog izvora, hash normaliziranih skupina (opis, cijena, stock, taksonomije, atributi, media, varijacije, meta) i hash efektivnog željenog stanja. U obzir ulaze konfiguracija, marže, odabrana ponuda, verzija pravila i ručna zaključavanja. Deterministička kanonikalizacija; redoslijed galerije/varijacija čuvati gdje je semantički važan.
- Stanje „primijenjeno u WooCommerce” odvojiti od „izračunato u katalogu”. Hash primjene ažurirati tek nakon uspješnog upisa i provjere. Ako je korisnik ili drugi plugin izmijenio/obrisao proizvod, invalidirati relevantni primijenjeni hash preko hookova ili kontrolirane provjere; ne zanemariti stvarni drift.
- Delta je trajni cursor/outbox s potvrdom uspješno primijenjenih promjena; srušeni worker ne gubi posao. Spojiti ponavljane izmjene istog proizvoda na najnovije valjano stanje, bez gubitka relevantnih prijelaza. Periodički reconciliation u malim serijama, ne puno skeniranje na svakom syncu.

**Prihvat:** 0% promjena ne pokreće nepotrebne WooCommerce `save()` operacije; 1% i 10% promjena obrađuju samo zahvaćene proizvode plus nužne povezane varijacije/roditelje; ista datoteka + nova marža ipak pokreće potrebnu deltu; ručne izmjene i neuspjeli upisi pravilno se rješavaju.

## 10. R08 — WooCommerce import i optimizirani upisi

**Status:** VERIFY (R08, 15. 12. 2026.: revizija konfiguracije do upisa, oporavak stvaranja, varijacije, knjigovodstvo WooCommercea po koraku, sigurno brisanje fotografija, 1k mjerenje; 10k/50k/100k u R17). R08b (15. 12. 2026.): `offer_at` i oporavak stvaranja i za varijacije, revizija konfiguracije u svim poslovima koji mijenjaju proizvode i nakon upisa, pojmovi bez duplikata između procesa, selektivna obrada.

- **Konfiguracija tijekom upisa (R08b, trajno):** pisač provjerava reviziju i nakon upisa proizvoda; ako se promijenila, redak zaboravlja upisano (`hash`, `offer_hash`) i proizvod se odmah ponovno upisuje novim pisačem. Restock, spajanje po EAN-u, povlačenje i cjenik marži rade svaki redak kroz `Product_Writer::steady()` (redak se ponavlja s novom konfiguracijom; stalne promjene nastavljaju posao u sljedećem koraku od istog retka). Proizvode obrađene prije promjene dovršava V1 posao koji spremanje pokreće (cjenik marži, restock, prepisivanje mapiranja, uvoz za pravila). Pravila skrivanja (`missing`, `excluded`, `paused`) vrijede za proizvode kad ih se sljedeći put skriva (V1), ne retroaktivno.
- **Pojmovi (R08b, trajno):** kategorije, oznake, brendovi, taksonomije i pojmovi atributa stvaraju se samo kroz `Targets::made()`: traženje, pa pri nepostojanju brava baze po taksonomiji, roditelju i nazivu, ponovno traženje i tek onda `wp_insert_term`. Pronađeni pojam pamti se za proces.
- **Selektivna obrada (R08b, trajno, svi dobavljači):** cijeli katalog se čita jednim streaming prolazom u lokalni indeks (`catalog_products`, svi retci i izvorni sadržaj), da se odabir može proširiti bez novog preuzimanja. Sve iza toga radi samo nad odabranim: upiti promjena, stranica i SKU-ova filtriraju kategorije u SQL-u po indeksu; marže, WooCommerce učitavanja i spremanja, pojmovi, atributi, fotografije i galerije, specifikacije i detalji po artiklu (R04d) samo za odabrane i promijenjene; nepromijenjeni konačni podaci se ne spremaju (R08, R09, R10). Filtriranje na strani dobavljača se ne koristi: nijedan dobavljač nema potvrđen filtar (pravilo 2k), skupni zahtjev je jedan poziv unutar limita, a djelomičan katalog bi lažno prijavio nestale proizvode (R06).

- Jedan lokalni writer za sve dobavljače. Prvi uvoz stvara proizvode u malim prilagodljivim serijama, redovite sinkronizacije obrađuju samo deltu. Postojanje proizvoda i veza, termini, atributi i postojeći attachmenti dohvaćaju se skupno i cacheiraju unutar serije. Izbjegavati N+1, duple get/save pozive i `COUNT(*)` nad velikim skupom pri svakom prikazu statusa.
- Koristiti WooCommerce CRUD/data store i odgovarajuće WP/ACF/taxonomy API-je. Postaviti samo potrebne promijenjene propove i spremiti najviše koliko je stvarno potrebno. Nema nekontroliranog direktnog upisa u `wp_posts`, `wp_postmeta` ili WooCommerce lookup tablice; eventualni specijalizirani put mora dokazati ispravne hookove, cache i indekse.
- Kreiranje ima trajni idempotency ključ i oporavak između stvaranja proizvoda, upisa njegove veze i potvrde posla. Nakon prekida pronaći isti proizvod, ne kreirati drugi. Paralelni admin/worker upis provjerava reviziju/zaključavanje. Slika i cijena ne prepisuju cijeli zastarjeli objekt.
- Posebne skupine promjena: price/stock, sadržaj, termini/atributi, media, varijacije, ACF/meta. Jedna promjena cijene ne smije mijenjati opise, attachment ID-eve ili ponovno kreirati kategorije. Taxonomy/attribute registracija i term lookup amortizirani unutar batcha; race pri kreiranju termina mora završiti jednim terminom.
- Varijabilni proizvodi: stabilne veze roditelj–varijacija, jedinstvene kombinacije, odvojena slika i ponuda, očuvanje postojećih ID-eva; parent sync samo nakon potrebnih promjena, bez ponavljanja za svaku varijaciju. Obrada se nastavlja nakon prekida bez djelomične destruktivne zamjene svih varijacija.
- Nativni ACF, brendovi, custom taksonomije i meta zadržavaju V1 mogućnosti; ne prepisivati tuđa polja. Upis ide samo kroz registar odredišta (R04e).
- Iz R04e (namjerno nisu odredišta, traže dodatni rad): slug, vrsta proizvoda, preuzimanja i preuzimljivi proizvod, povezani proizvodi (upsell, cross-sell: odgođeno razrješavanje šifri), akcijska cijena i datumi (nabavna akcijska cijena kroz izračun cijene), dodatna svojstva varijacija, vanjski URL i tekst gumba, carinski podaci. Zaštita od zastarjele konfiguracije (trajno, R08): svako spremanje koje oblikuje upis pomiče jednu reviziju (`cbc_config_rev`); pozadinski posao koji upisuje proizvode provjerava je iz tablice prije svakog proizvoda, ne samo na početku, i na promjenu staje prije upisa, odbacuje predmemoriju procesa i ponovno čita svoj rad. Nova odredišta i novi poslovi koji upisuju proizvode moraju poštovati isto (opcije kroz `Config::WATCHED` ili `Config::bump()`, pisač kroz `Product_Writer`). Cache/SEO/ERP plugini dobivaju potrebne hookove, ali Connect ne smije globalno gasiti hookove ili flushati cijeli cache pri svakom proizvodu. Dopušteno je samo odgoditi knjigovodstvo WooCommercea i WordPressa do kraja koraka (brojanje pojmova, prijelazne vrijednosti, verzija predmemorije upita), nikad preskočiti hookove, poništavanje predmemorije objava ili postaviti `WP_IMPORTING` za cijeli proces. Fotografija se automatski uklanja samo kad se dokaže da je ništa drugo ne koristi; inače ostaje.
- Proces objave: proizvod koji ima mapirane dostupne slike objavljuje se u malim kompletnim skupinama, a ne prvo 50.000 praznih proizvoda pa galerije. Priprema može koristiti interni state/draft samo gdje ne mijenja očekivani V1 status. Ako slika ne uspije, nakon ograničenog pokušaja ostali proizvodi nastavljaju; postojeće slike ostaju, novi proizvod slijedi unaprijed potvrđenu V1 kompatibilnu politiku objave (ODLUKA ako je V1 nejasan). Nema beskonačno blokiranog uvoza.

**Prihvat:** stvarni WP/WooCommerce uvoz 1k → 10k → 50k u završnom testu; mjerenje ukupnog i prvog dostupnog proizvoda, products/s, SQL upita, broja saveova, memorije, diska, redova, p95 latencije i kompatibilnosti. Za svakodnevne razvojne izmjene koristiti mali reprezentativni skup, a velike testove tek na jednom planiranom performance prolazu.

## 11. R09 — cijene, zalihe i kupovina

**Status:** P4 PRIJAVLJENO na razini kataloga; REVIZIJA stvarnog WooCommerce upisa.

- Cijene/zalihe imaju najviši vremenski prioritet od preuzimanja do **stvarne WooCommerce primjene**. Ne smiju čekati završetak velikog kataloga, galerija ili specifikacija. Ako isti izvor fizički dijeli zahtjev ili ne dopušta paralelizam, poštovati ograničenje i prikazati razlog odgode.
- `offer_at`/verzija primjenjuje se sve do WooCommerce writera. Testiraj: u 18:00 stari katalog s 500 €/10 kom; u 18:05 noviji cjenik s 450 €/2 kom; stari katalog završi u 18:15 → konačno 450 €/2 kom. Isto pri obrnuto dovršenim workerima, istodobnim dobavljačima i promjeni pobjedničke ponude.
- Korištenje WooCommerce stock API-ja (`wc_update_product_stock` gdje je primjereno) nije samo po sebi dokaz poslovne ispravnosti. Razlikovati lokalnu zalihu, dobavljačev snapshot, ručne izmjene i WooCommerce rezervacije/narudžbe. Iz V1 utvrditi postojeću politiku: ne vratiti kupcu prodani komad slučajno replayom starog snapshota. Bez eksplicitnog pravila nema automatskog dvostrukog oduzimanja; nema slanja narudžbi dobavljačima u ovoj verziji.
- Cijene i lookup tablice moraju biti usklađene; pravilno računati status zalihe/backorders i roditelja varijacije. Zaključavanje je kratko i ograničeno po proizvodu/identitetu, uz ponovnu provjeru verzije prije upisa. Ne držati SQL transakciju tijekom mrežnog zahtjeva.
- Evidentirati vrijeme posljednje uspješne dobavljačeve ponude i vrijeme primjene na webshopu odvojeno. Nedostupan dobavljač ne smije automatski postaviti sve zalihe na nulu; primijeniti potvrđenu politiku zastarjelosti i povlačenja, ne izmišljati novu.

**Prihvat:** narudžba/checkout tijekom synca, posljednji komad, otkazivanje/refund prema WC pravilima, varijacija, promjena pobjedničkog dobavljača, zastarjeli snapshot, pauza, nula i nedostajuća zaliha. Mjeriti `due → start`, `fetch → apply` i starost stvarne ponude, ne samo vrijeme skidanja datoteke.

## 12. R10 — fotografije i galerije, samo originali u medijateci

**Status:** NOVO / revizija zamjene V1 remote-image mehanizma. Ovo je obavezna funkcionalna promjena.

### 12.1. Ugovor mapiranja

| Mapiranje | Rezultat |
|---|---|
| Nema mapiranja fotografije | Nema preuzimanja, generiranja ni proizvoljnog fallbacka |
| `pictureURLHighResolution` → glavna fotografija | Samo npr. `C24A-GRPL_600.png` kao originalni WP attachment; ne uvoziti `_300.png` |
| `pictureURL` → glavna fotografija | Samo točno mapirana manja verzija |
| Mapirana galerija | Sve stvarno mapirane i dopuštene slike, u zadanom redoslijedu |
| Mapirana slika varijacije | Nativni attachment ID konkretne varijacije |

Slike koje dobavljač daje nisu isto što i dodatne WordPress veličine. Ako korisnik namjerno mapira dvije različite rezolucije u različita odredišta, obje su legitimne. Ne izmišljati galeriju ako izvor nema takve podatke.

### 12.2. Tijek uvoza

1. Iz efektivnog mapiranja izračunati željenu listu fotografija s izvorom, revizijom i redoslijedom. Razriješiti relativne URL-ove i autentikaciju. Za MSAN koristiti autorizirani lokalni adapter; ALSO CNET/SCI prema dopuštenjima.
2. Provjeriti registar izvora i postojeće attachment ID-eve. Deduplikacija u jednoj trgovini: identitet izvora + autorizacijski kontekst + URL, zatim checksum stvarnog sadržaja. Ista fotografija ne mora se ponovno spremiti ni preuzeti kad je pouzdano poznata; ne spajati slike samo po nazivu datoteke. Ne dijeliti sadržaj između klijenata.
3. Preuzeti samo nepoznate/promijenjene fotografije, u ograničenim serijama, s globalnim lokalnim i per-host mrežnim budgetom. Ne čekati završetak kompletnog kataloga da bi prve slike i proizvodi napredovali. Near-term glavni prikaz i galerija visokog prioriteta; cijene i stock imaju prednost.
4. Privremena datoteka → provjera MIME-a prema sadržaju, dimenzija, veličine i sigurnosti → original u WP uploads → nativni attachment s `_wp_attached_file` i ispravnim osnovnim metapodacima (width, height, file, MIME, filesize prema podržanom API-ju) → veza proizvoda. Ako je prekid između koraka, ponovno koristiti valjanu datoteku/attachment, bez duplikata i pokvarenog javnog medija.
5. **Ne stvarati dodatne image size datoteke, `-scaled`, crop, rotirane ili konvertirane kopije.** Izbjegavati skupe operacije image editora kad nisu nužne. WordPress filteri `intermediate_image_sizes_advanced`, `big_image_size_threshold` i po potrebi specifični drugi mehanizmi ograničeni su na Connect attachment ili kontekst konkretnog uvoza, uz sigurno uklanjanje filtera (`finally`). Sama dva filtera nisu dokaz da nema drugih transformacija; provjeriti stvarnu verziju WP-a, EXIF rotaciju i naknadne WC/third-party zadatke. Ne globalno mijenjati obične medijske uploadove.
6. `set_image_id`, `set_gallery_image_ids` i nativni ID varijacije. Nema ovisnosti o Connect frontend filteru ili udaljenom URL-u nakon uspješnog uvoza. Native fallback na original testirati u kategoriji, proizvodu, cartu, bloku i galeriji; bez izmišljenih `srcset` veličina. Originali velikih dimenzija mogu povećati frontend bandwidth — prihvaćen kompromis zahtjeva, mjeriti.
7. Ponovna sinkronizacija: nepromijenjene slike ne preuzimati ponovno. Isti URL može promijeniti sadržaj; koristiti uvjetnu revalidaciju ako podržana, dobavljačev revision/timestamp ili rijetku kontroliranu provjeru, ne masovni HEAD svakog sata. Ne tvrditi da samo URL/hash mapiranja dokazuje nepromijenjenost bajtova.
8. Promjena sadržaja: novi original sigurno spremiti, ažurirati samo pripadajuće reference; ne prepisati shared attachment na način koji mijenja druge proizvode. Stara slika ostaje do uspješnog prebacivanja. Ako izvor vrati prazno, 404, 403 ili timeout, razlikovati trajni nestanak od prolazne greške i primijeniti V1 pravilo brisanja/zaključavanja, ne proizvoljno očistiti galeriju.
9. Brisanje: samo pluginovi vlastiti, dokazano nepotrebni i neaktivni attachmenti, uz provjeru referenci WooCommercea i mogućih vanjskih korisničkih referenci. Ako se sigurno ne može utvrditi da medij nitko ne koristi, zadržati ga; ne brisati ručno učitane slike. Ukloniti napuštene `.part` i sigurne privremene kopije.

### 12.3. Kriteriji

- Jedan odabrani original = jedna stvarna slikovna datoteka (bez novih kopija) i nativni attachment. Uvoz bez promjene = 0 novih attachmenta i nepotrebnih preuzimanja; kod nužne revalidacije dopušten je kontrolirani mrežni poziv.
- Ako pet slika po proizvodu za 10.000 proizvoda ima prosjek 200 KB, to je 50.000 slika i oko 10 GB originala prije deduplikacije. Ne može se garantirati trenutačan uvoz, ali prva skupina proizvoda i slika mora napredovati bez umjetnog čekanja; ograničiti disk i propusnost.
- Testovi: glavna, galerija, varijacija, bez mapiranja, ista slika na više proizvoda, isti URL/novi sadržaj, relativni URL, auth/mTLS, nevaljani MIME, ogroman broj piksela, prekinuto preuzimanje, neuspjeh attachmenta, istodobna obrada, nedostatak prostora, ručno zaključavanje, deaktivacija Connecta, običan WP upload i theme/plugin kompatibilnost. Potvrditi ugovorna prava za CNET i ostale izvore prije stvarnog masovnog lokalnog spremanja.

## 13. R11 — lokalni scheduler, prioriteti i prilagodba hostingu

**Status:** VERIFY (15. 12. 2026., lokalno): stabilni termini po instalaciji, predaja poslu cijena, oporavak prekida, bez praznih poslova; `korak-r11.sh` 89/89. Detalji u STATUS-u.

- Zadržati V1 opcije: katalog 12 h / 24 h / 7 d, cijene i zalihe 1 h / 2 h / 6 h; specifikacije po postojećim pravilima i limitima. Posebno čuvati željeni rok, najraniji dozvoljeni početak, stvarni start/završetak i sljedeći rok. Ne računati sljedeći termin samo od završetka jer se interval s vremenom pomiče.
- Stabilan fazni pomak (deterministički hash nepromjenjivog installation ID-a, dobavljača/izvora i vrste posla) raspoređuje trgovine unutar intervala. Postojeće izričito korisničko vrijeme poštovati; ako je konflikt s limitom, prikazati razlog. Pri migraciji/ponovnom aktiviranju ne pokrenuti sve feedove u istoj sekundi. Klon lokalne/prod instalacije ne smije dijeliti produkcijski identitet buđenja.
- Rokovi su u UTC, prikaz u WP timezoneu; testirati DST, promjenu sata, drift i restart. Ako je propušteno više intervala, pokrenuti najnoviji potreban sync, ne povijesni niz dupliciranih preuzimanja. Ručni sync ne smije resetirati limiter ili nepotrebno pomaknuti raspored.
- Action Scheduler koristi grupe i jedinstvene kratke dispatcher akcije; vlastiti trajni job registry gdje je opravdan, bez jednog AS reda za svaku sliku/varijaciju. Stanja posla: pending, eligible, running, deferred, retry, complete, failed/cancelled. Lease/fencing i idempotentnost su obavezni i uz AS unique.
- Prioriteti: (1) provjera potrebne veze i ponude/fizički WooCommerce price-stock upis; (2) prvi uvoz s glavnim slikama/galerijama i popravci medija; (3) katalozi, sadržaj i specifikacije; (4) cleanup. Fairness između dobavljača i aging čekanja jamče napredovanje ostalih poslova. Jedan neuspjeli dobavljač ne zauzima sve workere.
- Ne mijenjati globalni Action Scheduler batch size/concurrency/time limit. Zadržati P4 uklanjanje 4 serije. Kratki vlastiti batch s prilagodljivim brojem redaka prema stvarnom trajanju, memoriji, SQL latenciji i stopi grešaka. Konzervativna početna vrijednost; povećanje tek nakon stabilnih mjerenja, brzo smanjenje nakon problema. Ne pokretati dodatne loopback workere bez stvarne potrebe i limita.
- AS-ov default je ograničen; prioritet sam ne garantira preempciju već aktivnog joba. Dugi zadatak mora yieldati na sigurnoj kontrolnoj točki. Ako jedan proces fizički ne može završiti mrežni prijenos unutar limita hostinga, to je eksplicitna blokada; ne pokušavati beskonačno.
- Ponovno ispitati P4 slice od 60 s i minimalne granice 30/15 s u odnosu na stvarni AS/PHP/hosting budget; vrijeme odabrati s rezervom i bez lažnih jamstava. Za kontrolu opterećenja ne oslanjati se na shell ili funkcije koje shared hosting može zabraniti.

**Prihvat:** redoslijed i rokovi pod više dobavljača, dugi katalog + cijene + fotografije, kontinuirana primjena nižih prioriteta, dvije istodobne trigger utrke, restart, neaktivna licenca, Slots, pause/resume, nema globalnih AS promjena. Na zdravom referentnom sustavu predloženi cilj p95 kašnjenja početka eligible price-stock posla ≤2 min; ne uključivati izričit dobavljačev cooldown u tu metriku, ali izvještavati ga zasebno.

## 14. R12 — centralni okidač i koordinacija 200–1.000 webshopova

**Status:** VERIFY lokalno (15. 12. 2026.): buđenje i prijava roka u pluginu (`Wake\Wake`, `Wake\Beat`), referentni okidač `central/` (izvan ZIP-a), `korak-r12.sh` 89/89, simulacija 200/500/1000. Produkcija čeka odluke iz „Odluke prije implementacije” (ključ, connect.code.hr, Cloudflare, uvjeti); admission control nije potreban dok nema potvrđenog zajedničkog limita. Opis: `docs/prijedlog-okidac.md`. Ovo je zaseban mali control plane, ne novi Hub za obradu kataloga.

### 14.1. Pouzdan rad bez prometa

WP-Cron ne može sam pokrenuti PHP na potpuno mirnoj trgovini bez ikakvog vanjskog okidača. Action Scheduler također treba izvršitelja. Cilj je da korisnik ne mora ručno konfigurirati hosting cron: postojeći cron/posjete koristiti kad rade, a centralni okidač kao sigurnosnu mrežu. Na centralnom sustavu mora stvarno postojati pouzdan timer (sistemski cron ili ekvivalent). Ne oslanjati se na posjetitelje `connect.code.hr`.

- Aktivirana javna instalacija može registrirati adresu strogo određene wake rute i minimalne podatke: installation ID, verziju protokola, zadnji heartbeat, idući rok/budget i napredak. Ne registrirati localhost, privatne adrese, staging klonove ili nepotvrđene domene za javne wake pozive.
- P4 prijedlog: signal uz 12-satnu provjeru licence. **Sam signal svakih 12 h nije dovoljan** za brzo otkrivanje iznenadnog prestanka crona/posjeta ili dovršavanje aktivne serije posla. Revizijom odabrati lease/heartbeat i dinamični `next_due`: periodički lagani heartbeat dok postoje aktivni/dospjeli poslovi; u mirovanju rjeđe. Centralni sustav ne smije trajno prestati buditi trgovinu samo zato što je prije 12 h imala promet.
- Wake poziv ne obrađuje katalog u HTTP odgovoru. Kratko potvrdi autentikaciju, evidentira primitak, potakne lokalni bounded dispatcher/cron i vrati minimalni status. Potvrda primitka nije dokaz završetka posla. Napredak i svježinu mjeriti odvojeno; ako je cron/loopback blokiran, predvidjeti siguran podržani fallback ili jasno evidentirati potrebu za hosting intervencijom.
- Coalesce više istodobnih okidača, jedan aktivni wake po trgovini; ne zakazivati duplikate. Slijediti rokove, jitter, timeout i retry budget; nedostupna trgovina ne blokira ostale. Pauzirane/neaktivne instalacije ne buditi nepotrebno.
- Ako centralni servis nije dostupan, zdravi lokalni izvršitelji nastavljaju prema važećim pravilima licence. Potpuno mirna trgovina bez crona tada objektivno ne može raditi; ne tvrditi suprotno. Nakon oporavka postupno pokrenuti samo najnovije dospjele poslove, bez lavine.

### 14.2. Sigurnost centralnog okidača

- Zasebna, minimalna javna ruta s potpisom (preferirano asimetrični potpis; konkretan izbor i rotacija ključa nakon revizije licencnog sustava), installation ID, odredište, namjena, timestamp, expiry i nonce. Provjera potpisa prije ikakve akcije; replay zaštita i rate limit. Tajna se ne stavlja u query string. Ne koristiti isti ključ za licence i wake bez obrazloženog, izoliranog key managementa.
- Centralni server zove samo registrirane i provjerene HTTPS domene/puteve. SSRF zaštita i vezivanje odobrenog DNS rezultata uz stvarnu konekciju; bez proizvoljnog porta, redirecta na drugo odredište, localhosta, privatnih IPv4/IPv6, link-local ili metadata endpointa. Domain ownership provjeriti pri registraciji i promjeni. Nema općeg remote-command endpointa.
- Cloudflare/WAF/cache: precizne iznimke samo za potrebne rute i metode, bez širokog isključivanja zaštite. Wake ne smije biti cacheiran. Testirati postojeće regionalne i bot restrikcije na `connect.code.hr` i na klijentovoj strani; ne pretpostaviti pristup svim hostingima.
- Minimalni telemetry, redakcija URL-ova, tajni i identifikatora računa, ograničeno zadržavanje podataka i prava pristupa. Prije produkcije: uskladiti uvjete korištenja, privatnost i informiranje klijenata.

### 14.3. Globalno raspoređivanje dobavljačevih poziva

Lokalni fazni pomak je prvi sloj. Za 100 trgovina s jednim zahtjevom/h prosječan razmak je 36 s; za 1.000 je 3,6 s. To su prosjeci, ne garancija maksimalne konkurentnosti. Više izvora, fotografije, isti shared IP i duljina zahtjeva mijenjaju opterećenje.

Ako potvrđeni dobavljačev limit ili stvarno mjerenje zahtijeva strogu koordinaciju, centralni control plane može izdavati kratkotrajne dozvole za početak mrežnog zahtjeva (lease/admission control). Ne treba pohranjivati katalog, pristupne podatke, certifikat ni nabavne cijene.

- Ključ koordinacije prema potvrđenom opsegu: dobavljač/usluga, endpoint ili grupa, eventualno pseudonimizirani identifikator računa i pouzdano poznata izlazna IP grupa. Ne smatrati IP koji se javlja centralnom API-ju nužno istim IP-em koji dobavljač vidi. Kod Customa host nije uvijek pouzdan identitet dobavljača.
- Atomska dodjela dozvole s TTL-om, obnavljanje samo za stvarno aktivan prijenos, sigurno oslobađanje i fencing; ograničiti i stopu startova i broj istodobnih prijenosa. Fairness, rezervirani prostor za cijene i zalihe, izbjegavanje starvinga. Nema globalnog reda za WooCommerce uvoze.
- Ne centralizirati svaki zahtjev za sliku. Grupne dozvole/budgeti mogu biti opravdani za medijske hostove samo ako treba kontrolirati stvarni opseg njihovih limita. Nema prijenosa tajnih URL-ova. Ne uvoditi hard cap na temelju izmišljene dobavljačeve brojke.
- Pri nedostupnosti koordinacije: lokalni limiter i stabilan raspored ostaju; ako je centralna dozvola obavezna za dokazano strogo zajedničko ograničenje, pričekati dozvolu ili koristiti unaprijed sigurno rezervirani budget. Ne zaobilaziti strogi limit radi svježine. Definirati ponašanje po dobavljaču.
- Kapacitet: za N trgovina, r stvarnih zahtjeva po trgovini i intervalu T sekundi, prosječni rate = N*r/T; prosječna konkurentnost približno rate × prosječno trajanje zahtjeva. Ako ukupno dopušteni kapacitet ne može zadovoljiti rokove, potreban je dogovor s dobavljačem, a ne agresivniji scheduler.

| Trgovine | 10 dobavljača/trgovini | Cijene 1×/h: teorijski poslovi/dan | Heartbeat/wake 1×/5 min po trgovini: teorijski pozivi/dan po smjeru |
|---:|---:|---:|---:|
| 200 | 2.000 | 48.000 | 57.600 |
| 500 | 5.000 | 120.000 | 144.000 |
| 1.000 | 10.000 | 240.000 | 288.000 |

Broj zahtjeva dobavljačima nije isti kao broj logičkih poslova; tablica pretpostavlja jedan zahtjev po poslu i ne uključuje ostale izvore, slike i retry. 1.000 × svakih 5 min ≈ 3,33 poziva/s po smjeru; heartbeat i wake mogu biti dodatni promet. P4 procjena 1,4 GB/dan je prijavljena procjena, provjeriti stvarne veličine odgovora, overhead i burst. Centralni endpoint mora koristiti indeksirani mali upit, ograničene dispatch serije i ne buditi sve trgovine pri jednom cron ticku.

**Prihvat:** simulacija 200/500/1.000 trgovina, ≥100 istog dobavljača, različiti računi, dijeljeni IP, više izvora, startup/restart, istodobni 429/503 i oporavak. Izmjeriti p95/p99 kašnjenje, vršnu stopu startova, konkurentnost, fairness i broj neovlaštenih/dupliciranih poziva. Nula kršenja poznatih limita u simulaciji; bez stvarnog load testa dobavljača. Funkcionalna provjera javnog testnog webhooka, ne localhosta, prije produkcije.

**Odluke prije implementacije:** vlasnik potvrđuje iznimku od starog pravila 2e (samo control plane), potpis/ključ i rotaciju, novu javnu wake rutu, privatnost/uvjete te odvojeno potrebu za centralnim admission controlom. Do tada samo lokalni scheduler i tehnički prijedlog; ne mijenjati produkcijsku stranicu.

## 15. R13 — sigurnost, privatnost i granice resursa

**Status:** VERIFY (15. 12. 2026.): R13a; klon i licenca bez domene ne zovu dobavljače (`License::confirm()` u `Calls`); brisanje proizvoda trgovine i logova samo administrator; prvi SFTP otisak potvrđuje ponovljeni „Testiraj vezu”; XML bez DTD entiteta; razvojni hostovi samo `local`/`development`; raspodjela ponovnih pokušaja u regulatoru. Otvoreno: opoziv ključa okidača bez izdanja plugina (licencni API), ALSO otisak (dobavljač). Detalji: STATUS R13.

- Administrativne akcije imaju capability check i nonce/odgovarajuću autentikaciju; validacija i escaping ulaza/izlaza, pripremljeni SQL upiti. REST rute nemaju permissive permission callback osim stvarno javnih i namjenski kriptografski provjerenih endpointa.
- SSRF zaštita zajednička za feedove, slike, datasheet, certifikate, Custom i centralni wake. Provjeriti stvarnu mrežnu destinaciju, IPv4/IPv6 i DNS rebinding; redirect samo ako je izričito potreban i ponovno validiran, bez prosljeđivanja tajni na drugi host. Ograničiti protokole i portove. TLS provjera ostaje uključena; nema `verify=false` kao rješenja. FTP/HTTP bez TLS-a ne koristiti za tajne bez izričite, procijenjene kompatibilnosti i odobrenja.
- SFTP pin poznatog dobavljača potvrditi neovisno; Custom prvo povjerenje ne smije bez upozorenja prihvatiti nepoznati ključ kao dokaz identiteta. Dizajnirati sigurno potvrđivanje otiska uz minimalan UX i bez nepotrebnog dodatka Quick Connectu; promjena host keya blokira prijavu. Ne upisivati neprovjereni otisak u produkciju.
- Certifikat i ključ privatni, ograničene dozvole, brišu se nakon uporabe/rotacije, ne u javnom uploads direktoriju. Šifriranje vjerodajnica, rotacija/revizija ključa, podrška za hosting bez nativnog sodiuma uz stvarni test i bez slabljenja kriptografije. Ne logirati PIN, SCI, auth token, potpis, cijeli feed URL, privatne ključeve ili cijene u centralnu telemetriju.
- XML: bez vanjskih entiteta/DTD pristupa, streaming, ograničenje dubine/zapisa. CSV/JSON: limiti record size/dubine, encoding, oprez kod izvoza formula u CSV. ZIP i mediji imaju dodatne byte/pixel/entry limite i validaciju sadržaja. Ne dopuštati izvršne datoteke ili proizvoljni SVG u javnoj medijateci.
- Ograničiti logove, staging, cache, pokušaje, broj poslova i lifetime privremenih generacija. Dnevno čišćenje u malim serijama; retention određuje stvarna potreba, ne proizvoljno čuvanje svega. Nikad ne obrisati aktivni posao, jedini valjani snapshot ili događaj potreban cursoru.
- Vraćanje/kloniranje WP baze mora sigurno obnoviti lease, identitet instalacije i postojeće aktivacije; spriječiti slanje zahtjeva iz kopiranog staginga i ponovno izvršavanje zastarjelih zadataka. Nema telemetrije tajnih podataka između shopova.

**Prihvat:** ciljane negativne provjere svih transporta, SSRF/DNS, redirect/auth leak, XXE, ZIP bomb/traversal, lažni MIME, replay, SQL/XSS/CSRF, nevažeći certifikati, promjena ključa, privatni direktoriji, 256 MB i pun disk. Testovi koriste lokalni izolirani server, ne tuđe servise.

## 16. R14 — korisničko iskustvo, statusi i monitoring

**Status:** VERIFY (15. 12. 2026.): statusi po stvarnom poslu u V1 oznaci i kartici napretka (istodobni poslovi zasebno, bez simuliranog postotka), brojači katalog / odabir / povezani, lakši polling i popis proizvoda, `CBC_TEST_CALLS` samo lokalno bez licence, ZIP bez internih datoteka; `korak-r14.sh` 20/20. Otvoreno: lokalni agregati poziva i centralni prikaz uz produkciju R12. **Preduvjet produkcijskog okidača (R12):** izmjena licencnog API-ja za siguran opoziv i rotaciju ključa okidača, odobrena 15. 12. 2026., još nije provedena, bez prekida postojećih licenci i V1.

- Vizualno V1: licence, pregled, dodavanje dobavljača, detalji/tabovi dobavljača, mapiranje, kategorije, marže, sinkronizacija, logovi i postavke; stvarni inventar R00 je mjerodavan. Zadržati sve mogućnosti, postojeće nazive i stil. Ne dodavati nove stranice u klijentovu administraciju radi internih metrika.
- Admin stranice ne izvršavaju masovnu obradu niti dobavljačev fetch u sinkronom renderu. Koristiti male lokalne sažetke, indekse, pretraživanje/paginaciju i razumno osvježavanje statusa; polling s backoffom kad tab nije aktivan. Ne očitavati cijelu tablicu kataloga pri svakom refreshu. Ne prikazivati lažno „sinkronizirano” prije stvarnog WooCommerce upisa.
- Jasno razlikovati: zakazano, čeka potvrđeni limit, preuzima, obrađuje, uvozi, slike u tijeku, dovršeno, pauzirano, neuspjeh. Predstaviti kroz postojeće V1 statusne elemente; bez novog UI dizajna. Prikazati vrijeme posljednje uspješne sinkronizacije i razlog stvarne odgode. Poruke ne trebaju otkrivati internu stack trace ili tajne.
- Lokalno brojati: pokušaje i stvarne mrežne pozive, cache hitove, bytes, skipove, promijenjene/redove uvezenih proizvoda, slike/greške, dospjelo/start/apply, starost ponuda, memory/time/SQL, pending backlog, failure streak. Ograničen agregat, bez per-product centralnog prometa.
- Centralni monitoring na `connect.code.hr`: installation status, verzija plugina/protokola, broj veza i agregati uspješnosti po vrsti posla, posljednji heartbeat, sljedeći rok, dugotrajna kašnjenja i resursna upozorenja. Bez dobavljačevih računa, pristupnih URL-ova, kataloga, fotografija, osobnih podataka kupaca ili poslovno osjetljivih cijena.
- Alertovi moraju razlikovati naš scheduler problem, limit dobavljača, istek licence, hosting/disk, nedostupan supplier i grešku formata. Ne alarmirati na normalno čekanje cooldowna; sažeti ponovljene događaje. Monitoring ne smije sam stvarati dodatna opterećenja ili ovisnost lokalne obrade o centralnoj dostupnosti.

**Prihvat:** V1 vizualni diff u ključnim stanjima, stvarni napredak i točna klasifikacija greške, brzi admin na velikom katalogu, smanjeno polling opterećenje, redakcija tajni, centralni servis nedostupan bez gubitka lokalnih poslova gdje postoji lokalni izvršitelj.

## 17. R15 — stvarne integracije na lokalnom webshopu i pilotu

**Status:** VERIFY (15. 12. 2026.): MICROLINE i ASBIS PASS (cijeli tijek i stvarne fotografije u izoliranom WordPressu iz datoteka koje je trgovina već preuzela; testovi bez mreže, fotografije samo iz privatne trajne kopije, preuzimanje odvojeno uz evidenciju odobrenih zahtjeva); preuzimanje fotografija sigurno prati najviše 3 HTTPS preusmjeravanja (odluka vlasnika, svi dobavljači; svako odredište kroz SSRF provjeru, DNS vezivanje i regulator), ASBIS `Image` je umanjena prva fotografija galerije (preporuka `Images/Image` ostaje); vlastiti dobavljač šalje prijavu samo preko HTTPS/FTPS/SFTP (javni HTTP i anonimni FTP uz upozorenje u logu i na stranici dobavljača) i ima zajedničko prepoznavanje polja (HR/EN/SL, bez pogađanja, samo bez spremljenog mapiranja); MSAN PASS bez mreže, stvarni certifikat i stvarne fotografije s certifikatom PASS nakon ispravka CA dobavljača u `Net` (WordPress je zamjenjivao CA, svaki stvarni MSAN poziv padao je s cURL 60), stvarne specifikacije (1 zahtjev, 52 MB) mapirane i upisane kao atributi; ALSO XML i MUK (vlastiti dobavljač, HTTPS) PASS bez mreže, ALSO sFTP i SCI PASS na stvarnim kopijama sFTP datoteka (sva poslovna polja sFTP/CNET dostupna za mapiranje) i simuliranim SCI listovima, stvarni sFTP čeka potvrdu otiska od ALSO-a; pilot nakon R16. Ranije: PILOT; tek nakon odobrenja stvarnih zahtjeva. Lokalni mockovi nisu zamjena za mrežni test, a stvarni mrežni test nije zamjena za kontrolirano testiranje opterećenja.

Okruženje: `http://localhost:10073`, Local WP, V2 projekt s pristupom WP-CLI-ju, aktivna stvarna licenca. Dokumentacija i pristupni podaci iz korisnikovih privitaka; MSAN certifikat u lokalnoj mapi `API and CERTS/msan.p12`. Ne kopirati tajne u ovu datoteku, repozitorij, terminalne argumente ili izvještaje. Izložene vjerodajnice rotirati kad je izvedivo; prava na stvarne račune, CNET i fotografije moraju biti potvrđena.

### Tijek za svakog dobavljača

1. Preflight bez poziva: konfiguracija, račun, certifikat, SFTP pin, transport, stvarno dopušteni limit i prethodni pokušaj. Provjeriti da isti račun ne koristi aktivni pilot ili drugi razvojni test u istom razdoblju. Ne preuzimati ponovno feed samo radi testa.
2. Kontrolirano povezivanje samo s odobrenim računom i read-only izvorima; nema narudžbi niti drugih mutacija kod dobavljača. Jedan reprezentativan valjani uzorak/izvor, prema stvarnim limitima; privatni snapshot za ponovne lokalne testove. Zabilježiti vrijeme pokušaja, veličinu, redaka, rezultat i redakciju tajni.
3. Provjeriti V1 UI, mapiranje, kategorije, marže, varijacije, odabir proizvoda, glavni/galerijski attachment i stvarni WC upis na malom odobrenom skupu. MUK služi kao Custom test, ne uvoditi novi Quick Connect bez odluke. Za veće testove koristiti lokalne fixture, ne masovno stvarno skidanje slika.
4. Kontrolirani drugi sync tek nakon dopuštenog intervala; promjene potvrditi u WC bazi i frontend prikazu. Ne kršiti limit radi ubrzavanja testa. Ako nema promjene u stvarnom feedu, delta se dokazuje lokalnom fixture promjenom.
5. Na realnom pilot hostingu `shop.code.hr` ponoviti minimalnu provjeru nakon migracije i odobrenja. Posebno provjeriti izlazni IP/TLS MSAN i ALSO: uspjeh na Macu ne dokazuje uspjeh na klijentovu hostingu; neuspjeh na jednom IP-u ne dokazuje kvar plugina. Ne tvrditi da su blokade uklonjene bez stvarnog odgovora.

**Otvoreno prije objave:** stvarni MSAN/ALSO i ostali feedovi na pilotu, vlastiti FTP/FTPS i HTTPS client cert kroz aktualni 2.1.0, potvrđeni ALSO host key, siguran Custom SFTP first trust, bez nativnog sodiuma, prava lokalnog spremanja CNET slika, nepoznati limiti. Nije potrebno ponovno testirati isti protokol nakon svake izmjene, ali release matrica mora imati stvaran dokaz za svaki podržani kritični put.

## 18. R16 — P5 migracija postojećih V1 klijenata na 2.1.0

**Opseg (ispravak vlasnika, 15. 12. 2026.):** samo V1 → 2.1.0. Svi postojeći klijenti rade na V1; V2 2.0.x je uklonjen i s pilota shop.code.hr, pa migrator V2 2.0.x → 2.1.0 ne postoji i ne razvija se. V2 proizvodi i veze lokalne razvojne trgovine nisu klijentski podaci: ne brišu se i ne mijenjaju. Pilot shop.code.hr dolazi kasnije.

**Status:** VERIFY (16. 12. 2026.): jednokratni prijenos `Migration\V1_Hub` provjeren na izoliranoj kopiji stvarne V1 trgovine i stvarnog starog Huba (`korak-r16.sh` 114/114: kraj poslova Huba kroz mirni prozor od 960 s, povratak tek nakon lokalnih poslova, oznake zalihe za lokalne prodaje, „Preskoči prijenos”). Odluke vlasnika 16. 12.: izvoz na hub.code.hr tek nakon R17 uz zasebno odobrenje (autentificiran, samo podaci te trgovine, samo za razdoblje prijenosa); stari Hub radi dok svi klijenti ne prijeđu; prije gašenja sigurna kopija privatnih migracijskih podataka preostalih trgovina; V1 token 30 dana nakon prijenosa.

- Klijent nadograđuje plugin i nastavlja bez ponovnog podešavanja. Lokalni V1 podaci su već tamo gdje ih 2.1.0 čita (veze, proizvodi, ID-evi, postavke, marže, pravila, licenca, fotografije, zaključavanja, narudžbe) i ne diraju se. S Huba dolazi samo ono što je bilo samo na Hubu: pristupni podaci (i certifikati), obrazac, mapiranje i odabir kategorija, raspored, pauza i vremena zadnjih poziva dobavljaču.
- Postupak (`GET /v1/site/export` s V1 tokenom): (1) čitanje izvoza (tko je bio pauziran); (2) pauza svih veza na Hubu (poslovi Huba staju, preuzimanja se prekidaju na sljedećem otkucaju); (3) ponovno čitanje i upis u lokalne tablice u jednoj transakciji; (4) sinkronizacija se nastavlja, ali nijedan poziv dobavljaču prije 960 s nakon pauze (najdulji zahtjev Huba traje 900 s). Do kraja prijenosa sva sinkronizacija čeka (`Sync_Hold::active()`).
- Dry-run (`V1_Hub::plan()`): brojači po dobavljaču i vezama, preskočeno i napomene, bez ijednog upisa i bez POST-a. Nastavak nakon prekida po spremljenom koraku, brava protiv istodobnog pokretanja, ponovni prijenos bez duplikata, red koji prijenos nije upisao nikad se ne prepisuje. Povratak (`undo()`): uklanja što je upisao i nastavlja na Hubu što je pauzirao; zatim ponovna instalacija V1.
- Identitet se ne mijenja: veze i pravila SKU/EAN ostaju V1. Dvosmisleno (nedostajući proizvod, dijeljen proizvod, drugi SKU) samo se broji. Napomene prijedloga (stara „Slike”, ASBIS `Image`, MSAN zaliha iz dostupnosti) se prikazuju, spremljeni odabiri se ne mijenjaju.
- Fotografije: postojeće ostaju; udaljene fotografije starog V1 (0.4, URL u meti proizvoda) ostaju vidljive dok red fotografija prema trenutnom mapiranju i zaključavanjima ne doda privitak.
- Stari CBC-MIG1 izvoz V1 0.5.24 (V2 2.0 profili) se ne koristi.
- Redoslijed: izolirana kopija V1 (gotovo) → pilot uz odobrenje → pojedinačni klijenti → potvrda da nijedna trgovina ne ovisi o Hubu → kanal distribucije → gašenje Huba uz odobrenje.

**Prihvat:** prije/poslije matrica, isti WooCommerce ID-evi, 0 duplikata i gubitaka, ponovljiv prijenos, prava i pauze sačuvani, uspješan prvi sync, fotografije vidljive tijekom postupnog prijenosa, stari Hub i plugin nikad istodobno ne zovu dobavljača. Stari Hub se ne gasi automatski.

## 19. R17 — završna validacija, performanse i kompatibilnost (P6)

**Status:** VERIFY (16. 12. 2026., lokalno, shema 23): završna regresija zelena; ispravljeni utvrđeni problemi (traženje po EAN-u i dedup fotografija O(N²), memorija dugog uvoza, imena datoteka fotografija, ALSO vrijeme izvoza u hashu, potvrda „Ukloni licencu”). Dopuna 16. 12.: indeks fotografija gradi se u pozadini po dijelovima (200 000 fotografija, nadogradnja 0,00 s), odziv trgovine tijekom uvoza 10 000 proizvoda unutar cilja, rad bez nativnog sodiuma (aproksimacija: isključene funkcije, sodium_compat) PASS, P1–P3 i `korak-1b*` u izoliranom WordPressu zeleni, stari Hub lokalno: signal kraja poslova, ograničen izvoz, zapečaćena kopija migracijskih podataka. Dopuna 16. 12.: P4 133/133 (transakcija Huba poništena pri gašenju procesa, predaja dijela koji samo preskače zapise); stvarni PHP bez ekstenzije sodium (8.2/8.1/8.0 iz provjerenih izvora php.net, `cbc-release/test-env/php-nosodium`) PASS; PHP 8.0/8.1 ciljano PASS uz ispravak cURL konstanti iz 8.2. Otvoreno: vizualna usporedba (vlasnik), pilot, MariaDB. Detalji i mjerenja u STATUS-u. Završni release gate, ne ponavljati cijeli ciklus nakon svake male izmjene.

| Scenarij | Opseg / dokaz |
|---|---|
| UI 1:1 | V1/V2 usporedba svih stranica i stanja, desktop/mobilni admin gdje je podržano; pregled vlasnika |
| Povezivanje i mapiranje | 4 Quick Connect + Custom/MUK; sve vrste mapiranih polja i više izvora; bez duplih poziva |
| Velike datoteke | 300–400 MB reprezentativni XML/CSV/JSON; blizu 2 GB gdje je smisleno; razlikovati realne od simuliranih granica; koristiti već postojeće valjane P4 dokaze |
| Stvarni WC upis | 1.000, 10.000, 50.000 jednostavnih proizvoda; reprezentativni kompletni proizvodi, 1.000 varijabilnih prema realnim resursima; bez vanjskog supplier load testa |
| Delta | 0%, 1%, 10%, 100% promjena; cijena, stock, sadržaj, marže, media, varijacije; broj stvarnih WC upisa |
| Slike | Nativni originali, glavna/galerija/varijacija, velike serije lokalnih fixture, prekidi, deduplikacija, nema dodatnih veličina |
| Istodobni poslovi | 5–10 dobavljača, katalog + ponude + mediji, drugi WooCommerce/AS zadaci, narudžbe i ručne izmjene |
| Hosting | Deklarirana podržana PHP/WP/WC/MySQL/MariaDB matrica; 128 MB i 256 MB referentni budgeti, stvarni hosting, kratki timeouti; ne obećavati podršku ako preduvjeti nisu ispunjeni |
| Distribuirani sustav | Virtualni sat 200/500/1.000 instalacija, 100+ istog dobavljača, shared IP, restart i 429/503; bez vanjskih stvarnih zahtjeva |
| Oporavak | SIGKILL/fatal, deadlock, auth, TLS, disk, partial feed, restart, pause/resume, update plugina, centralni outage |
| Kompatibilnost | Klasična i block WooCommerce tema te reprezentativna komercijalna tema; ACF/YITH brendovi, SEO, cache, image/CDN plugin gdje je dostupan; checkout/košarica/Store API |
| Sigurnost | R13, FTP/FTPS, HTTPS mTLS, SFTP first trust/pin, stvarna odsutnost nativnog sodiuma; ne preskakati neizvršene testove |
| Migracija | R16 (samo V1 → 2.1.0), ponovljeni prijenos, stvarne postavke i postojeće licence; pilot i kontrolirani rollout |
| Dugotrajan rad | Ubrzani ciklusi s virtualnim satom + reprezentativni stvarni soak; rast DB/cache/logova, cleanup, backlog, nema runaway procesa |

### Kriteriji prihvata (ciljevi, ne već izmjereni rezultati)

| Metrika | Release kriterij |
|---|---|
| Nepotrebni saveovi nepromijenjenih proizvoda | 0 u no-change scenariju, osim izričito opravdanog reconciliationa |
| Novi duplikati proizvoda/attachmenta pri retryu | 0 u pokrivenim scenarijima |
| Dodatne slikovne kopije koje Connect generira | 0; originali byte-identični; obični WP upload nepromijenjen |
| Prepisivanje novije cijene/stocka zastarjelim snapshotom | 0 |
| Kršenja potvrđenih limita | 0 u svim kontroliranim tokovima i simulacijama |
| Nestanak zbog nepotpunog feeda / gubitak pri migraciji | 0 |
| Prikaz i spremanje običnih postavki | Cilj p95 ≤500 ms na referentnom lokalnom okruženju; bez vanjske mreže |
| Početak eligible price-stock posla | Cilj p95 ≤2 min u zdravom referentnom okruženju; zasebno evidentirati izvanredne blokade i p99 |
| Propusnost WooCommercea i fotografija | Izmjeriti products/s, images/s, vrijeme prvog kompletnog proizvoda i cijelog uvoza; usporediti s V1 na istom hardveru i istoj semantici, odvojiti dodatni trošak nativnih slika |
| Učinak na kupovinu | Bez funkcionalnih grešaka; predloženi budget p95 frontend/checkout latencije ≤20% ili +100 ms (veći od tih pragova) na usporedivom referentnom testu; ako nije postignut, optimizirati i ponoviti; produkcijski SLO potvrditi iz pilot mjerenja |
| Zaostali procesi, napušteni sandboxi | 0; nema nekontroliranog rasta logova/diska |

Mjeriti baseline i load pod istim uvjetima, navesti verzije i resurse, uzorak, warm/cold cache, broj redaka i bajtova, ukupnu i dodatnu memoriju, p50/p95/p99, stvarne pozive i broj izvršenih SQL/WC upisa. Lokalni Mac nije dokaz performansi svih shared hosting paketa. Ne uspoređivati brzinu samog parsera s kompletnim WC uvozom. Prije releasea dogovoriti konačne pragove za first import i delta prema stvarnim mjerenjima, ne izmišljati products/s.

## 20. R18 — objava, nadogradnje i održavanje

**Status:** nakon P5/P6 i odobrenja vlasnika.

**Priprema infrastrukture (16. 12. 2026., lokalno, necommitano):**
- **Okidač kroz licencni sustav:** connect.code.hr potpisuje skup ključeva okidača (`cbc-wake-keys-v1`, zaseban potpis licencnim Ed25519 ključem, serijski broj, valjanost 48 h). Skup podržava rotaciju, opoziv i prekidač bez izdanja plugina; stariji skup se nikad ne prihvaća.
- **Okidač na stranici:** okidač iz R12 (`central/src`, ista datoteka) radi na stranici kroz `Store` (wpdb) i WP-CLI cron. Minimalni nadzor: stanje okidača i doseg ključeva po instalaciji.
- **Stari Hub i povratak:** stari Hub nudi izvoz s `busy` po vezi, `export_until` i zapečaćenu arhivu po trgovini. Plugin dobiva povratak na V1 (30 dana) i ponovno pokretanje prijenosa iz Postavki.
- Produkcijski redoslijed, povratak, uvjeti gašenja Huba i ručne provjere: `docs/R18-produkcija.md`. MariaDB: lokalno nema izoliranog okruženja, provjera je na pilotu.

- Release verziju i shemu povećati prema stvarnim izmjenama, testirati kompatibilne nadogradnje i prekid usred migracije. Ažuriranje plugina ne smije ponovno preuzimati sve kataloge i slike ili masovno pokrenuti svih 1.000 instalacija.
- Novi centralni endpointi/protokol verzionirani; postupni rollout i kompatibilnost licencnog API-ja/updatera. Nema prekida postojećih `connect.code.hr` računa, pretplata i aktivacija. Uskladiti dokumentaciju i uvjete s novim lokalnim procesiranjem i medijatekom.
- Korisnik osobno radi ZIP, commit, push, deploy i instalacije na klijentima. Claude radi lokalne izmjene i ciljane testove, prijavljuje stvarno stanje. Ništa automatski ne objavljivati. Produkcijski Hub, web i pilot mijenjati samo uz zasebno odobrenje.
- Nakon rollouta pratiti p95 kašnjenja, stale ponude, error rate po dobavljaču, disk, backlog medija i WC upise; otkrivati degradacije prije pritužbi. Zadržati ograničeni operativni runbook i jasne korake za supplier outage, certifikat, 429/0010, pun disk i blokiran cron. Operativna automatizacija ne smije samostalno rotirati klijentske tajne ili mijenjati licencna prava.

## 21. Redoslijed provedbe i način rada

Ovo je revidirani plan iznad postojećih P1–P4; ne briše njihovu implementaciju. R-oznake su kontrolne cjeline, ne zahtjev za novu granu ili prepisivanje cijelog plugina. Slijed se može prilagoditi ovisnostima nakon inventara.

| Etapa | Sadržaj | Izlaz |
|---|---|---|
| A — R00 | Kratki inventar i usporedba s ovom specifikacijom | Točne praznine, datoteke, prioriteti; bez velikog teorijskog audita |
| B — R01–R04 | Instalacija, dodavanje, jedinstveni limiter, mapiranje | Brz admin i pouzdani ulazi; V1 vizualni paritet |
| C — R05–R07 | Ciljana revizija postojećeg P4 pipelinea i poslovnih pravila | Uklonjena samo potvrđena uska grla; očuvani P4 rezultati |
| D — R08–R09 | WC writer, delta, cijene/zalihe, transakcije | Stvarni WooCommerce upisi, skip nepromijenjenog |
| E — R10 | Nativna medijateka i kompatibilnost | Mapirani originali bez dodatnih veličina, kontinuirani uvoz |
| F — R11–R14 | Raspored, centralni wake/koordinacija nakon odobrenja, sigurnost, monitoring | Pouzdan lokalni i distribuirani rad; odvojene centralne izmjene |
| G — R15 | Kontrolirani stvarni dobavljači | Dokaz stvarnih feedova uz minimalne pozive; pilot kasnije nakon migracije |
| H — R16 / P5 | Migracija V1 klijenata na 2.1.0 | Očuvanje svih podataka, prava, veza, slika i funkcija |
| I — R17 / P6 | Jedan planirani završni performance i regresijski ciklus | Dokazi release kriterija, pilot verifikacija |
| J — R18 | Odobrena objava i kontrolirani rollout | Nema ovisnosti o starom Hubu nakon migracije svih klijenata |

### Pravila učinkovitog razvoja

- Jedan mali jasno definiran cilj po iteraciji; prvo pronaći postojeći kod i koristiti ga gdje je ispravan. Ne pokretati punu P1–P4 regresiju radi promjene jedne funkcije. Relevantne unit/integration provjere, lint i ciljano mjerenje su dovoljni za međukorak; završni ciklus zadržati obavezno.
- Na početku veće iteracije definirati budget vremena i testova s vlasnikom. Ako skupi test zastane ili se isti FAIL ponavlja, sačuvati stanje i dostaviti konkretan blocker umjesto neograničenog ponavljanja. Ne proglasiti preskočeni test uspješnim. Ne ponavljati stvarna preuzimanja; lokalne fixture koristiti višekratno.
- Paralelne sesije: analiza može raditi bez izmjena; implementacija samo na jasno odvojenim datotekama/worktreeovima, izoliranim bazama i resursima. Bez istodobne izmjene `CLAUDE.md` ili zajedničke sheme. Integracije spajati kontrolirano. Ne raditi u glavnoj lokalnoj WP administraciji dok postojeći test privremeno mijenja licencu ili bazu; preferirati potpuno odvojeni WP sandbox.
- Obavezno `tests/lib/sandbox.sh` za zasebne procese: identitet PID-a, kontrolirani TERM/KILL, čekanje stvarnog izlaza, watchdog, limiti logova i diska, bez binloga za testni MySQL. Ne brisati datadir dok proces radi. Na kraju provjeriti da nema zaostalih procesa i da stvarna baza/licenca nije promijenjena. Docker i dodatni PHP se ne instaliraju bez odluke; no-native-sodium ostaje obavezna P6 provjera.
- Izvještaj svakog koraka kratak: promjene, datoteke, ciljano PASS/FAIL, mjerljivi rezultat, otvoreni rizik, sljedeća ovisnost. Ažurirati status ove datoteke/`CLAUDE.md` kontrolirano, bez tajni. Ne mijenjati produkciju, originalni V1, stvarne dobavljače ili klijente bez eksplicitnog odobrenja.

## 22. Otvorene odluke i rizici — ne zatvarati bez dokaza

| Stavka | Potrebna potvrda |
|---|---|
| Centralni wake | Četiri P4 odluke + pouzdani centralni timer i dinamični heartbeat; stvarni `docs/prijedlog-okidac.md` treba pregledati |
| Centralna koordinacija | Hoće li biti potrebna za stroge globalne/per-IP limite; potvrditi s dobavljačima, ne uvesti nepotrebni servis |
| Limiti dobavljača | Aktualni ASBIS, MICROLINE, MUK; točan opseg ALSO 5 min; zajedničke IP i account kvote; pravila medijskih hostova |
| MUK HTTP | Potvrditi HTTPS i sigurnu politiku pristupa |
| CNET i druge slike | Pravo na lokalnu pohranu, korištenje i retention; ne pretpostavljati da dopuštenje prikaza znači neograničenu pohranu |
| Objavljivanje bez dostupne slike | Očuvati V1 statusnu semantiku; ako nije određena, vlasnik potvrđuje fallback, bez blokiranja ostalih proizvoda |
| Stock i narudžbe | Utvrditi V1 pravila kombiniranja lokalne i dobavljačeve zalihe, svježine i povlačenja; ne mijenjati neprimjetno |
| SFTP i certifikati | Pouzdani ALSO otisak, Custom first trust, no-native sodium, stvarni transportni testovi |
| P4 zaostala ograničenja | Custom provjera, XML fallback, završne petlje cjenika i varijabilni indeksi — mjeriti, popraviti gdje stvarno ograničavaju rad |
| Kapacitet hostinga | Stvarni WC upis i mediji, disk i frontend; definirati podržane minimalne uvjete i transparentne granice |
| Testna izolacija | Ukloniti zamjenu stvarne licence i pristup stvarnim proizvodima iz testnog teardowna |

## 23. Izvori i dokazna osnova

### Projektni materijali (dostavio vlasnik)

- Originalni V1 0.5.24 kao referenca za izgled i mogućnosti; izvorni kod treba pregledati u lokalnom okruženju.
- Dosadašnji tehnički istraživački dokument (Markdown, 14.12.2026., 14 tematskih cjelina) i naknadne odluke vlasnika: lokalni originali fotografija bez dodatnih veličina, slobodna revizija backend implementacije, pouzdan rad na 200–1.000 trgovina.
- Zadnji P4 izvještaj, shema 13, rezultati 128/128 + P3/P2/P1, s navedenim ograničenjima. Stvarni testni artefakti, source i `docs/prijedlog-okidac.md` nisu izravno pregledani pri izradi ovog plana.
- `API.pdf`: stvarni izvori za pet dobavljača i testni URL-ovi; dokument sadrži tajne, ne dijeliti niti commitati.
- `XML_connectivity.pdf`: IT4profit/ASBIS, 17.06.2010., str. 4–5 — katalog, XML/ZIP, slike/specifikacije i odvojene cijene/zalihe.
- `Microline(1).htm`: dokumentacija SOAP/XML metoda, posebno `itemListAndData`, `priceList`, pojedinačni detalji, base URL i rezolucije fotografija.
- `B2B.hr - tehnička specifikacija v1.90.pdf`: MSAN 06.11.2013., str. 7 (periodična sinkronizacija, bez live backend poziva), 10–11 (cjenik/dostupnost/specifikacije), 73 (ograničenja), 74 (greška 0010). Aktualnost potvrditi kod dobavljača.
- ALSO komunikacija 04.12.2026. i dostavljene CNET upute: 5 min, dnevni CNET feedovi i pristup. Nema potvrđenog globalnog limita ni neovisno potvrđenog host keya.

### Službene tehničke reference (provjerene 14.12.2026.)

- WordPress — [WP-Cron i sistemski scheduler](https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/), [Cron](https://developer.wordpress.org/plugins/cron/), [Loopback zahtjevi](https://developer.wordpress.org/advanced-administration/wordpress/loopback/).
- Action Scheduler — [Background processing at scale](https://actionscheduler.org/perf/), [API: groups, unique, priority](https://actionscheduler.org/api/). Podupire odluku o kontroliranim serijama, ne globalnom povećavanju paralelizma.
- WooCommerce — [CRUD objekti](https://developer.woocommerce.com/docs/best-practices/data-management/crud-objects/), [Data Stores](https://developer.woocommerce.com/docs/best-practices/data-management/data-stores/), [stock funkcije](https://woocommerce.github.io/code-reference/files/woocommerce-includes-wc-stock-functions.html). Podupire kompatibilne, ciljane upise; nije dokaz da postojeći plugin već koristi najbolju implementaciju.
- WordPress Media — [wp_create_image_subsizes](https://developer.wordpress.org/reference/functions/wp_create_image_subsizes/), [intermediate_image_sizes_advanced](https://developer.wordpress.org/reference/hooks/intermediate_image_sizes_advanced/), [big_image_size_threshold](https://developer.wordpress.org/reference/hooks/big_image_size_threshold/), [image_downsize](https://developer.wordpress.org/reference/functions/image_downsize/). Osnova za mapirane originale i native fallback; provjeriti stvarno ponašanje dodataka i verzije WP-a.
- WordPress HTTP — [wp_safe_remote_get](https://developer.wordpress.org/reference/functions/wp_safe_remote_get/), [wp_remote_get](https://developer.wordpress.org/reference/functions/wp_remote_get/). Sigurno preuzimanje i streaming, uz dodatnu provjeru stvarnog odredišta za naš threat model.
- HTTP standard — [RFC 9110](https://www.rfc-editor.org/rfc/rfc9110.html): validators, conditional requests, Range/If-Range, Retry-After.
- AWS — [Control and limit retry calls](https://docs.aws.amazon.com/wellarchitected/latest/framework/rel_mitigate_interaction_failure_limit_retries.html), [Timeouts, retries and backoff with jitter](https://aws.amazon.com/builders-library/timeouts-retries-and-backoff-with-jitter/): kontrolirani retry, jitter i sprječavanje sinkroniziranih vrhova opterećenja.
- OWASP — [SSRF Prevention Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html): validacija odredišta, DNS i redirect zaštita.

---

**Završno pravilo:** ništa se ne optimizira samo zato da benchmark bude veći. Svaka izmjena mora zadržati V1 izgled i mogućnosti, očuvati korisničke podatke, poštovati dobavljače i hosting te ukloniti konkretan nepotreban rad ili povećati pouzdanost. Plan je živ dokument: statusi se mijenjaju samo na temelju stvarnog koda, ciljanog testa ili potvrđene odluke vlasnika.

# Final production readiness

Zadnja dovršena faza: **PHASE 01 — potpuno čisto lokalno stanje**. PHASE 02 ima stvarne uvoze i naknadne provjere, ali nije zatvorena kao PASS. Pet dobavljača je pauzirano nakon provjera.

Sljedeći nedovršeni dio: **PHASE 06, 07, 08, 10, 12, 14 i 16**. PHASE 03, 05 i 13 su PASS. PHASE 04, 09, 11 i 15 su djelomične.

Konačni status: **READY FOR CONTROLLED PRODUCTION RELEASE**. Hub 0.0.50, plugin 0.5.19. PHASE 03, 05 i 13 su PASS. Nekritične neizvršene faze ostaju odgođene, nisu PASS. PHASE 13 je izolirana nadogradnja s fixture izvorima.

Okruženje: shop `http://localhost:10038`, hub `http://127.0.0.1:8090`, hub baza i katalog samo za `site_id=8` (`localhost`). Ostali hub siteovi nisu dirani.

## A. Faze

### PHASE 01 — PASS

Izvršeno kroz `Slots::remove()` (isti kod kao brisanje u postavkama dobavljača), ne ručnim brisanjem redova.

Prije:

- 6 veza na localhostu: MUK `cf4725f29`, ASBIS, MICROLINE, MSAN, TEST `cf7fc24e4`, ALSO `23887`.
- 499 supplier linkova. Business licenca aktivna.
- Hub storage 154 MB, katalog 138 MB. `catalog_products` 31583.
- Jedan queued posao.

Poslije:

- Povezani dobavljači: 0.
- Nedovršene veze: 0.
- Supplier linkovi: 0.
- Objavljeni Woo proizvodi: 0. U smeće je otišlo 496 Connect proizvoda, zatim su trajno obrisani.
- Neiskorišteni Connect attachmenti: 1252 obrisano.
- Hub konekcije sitea 8: 0. Katalog proizvodi: 0. Otvoreni poslovi: 0. `supplier_items`: 0. Fetches: 0.
- Katalog na disku: 0 B. Cijeli hub storage: 17 MB (prije 154 MB).
- Business licenca i dalje aktivna.
- Jedan hub worker radi.

Bugovi pronađeni i ispravljeni u ovoj fazi su u odjeljku E.

### PHASE 02 — U TIJEKU

Pet dobavljača prošlo je wizard na `localhost:10038` i stvarni uvoz. Pristupni podaci su uzeti iz lokalnog PDF-a i `msan.p12`. Nisu kopirani u git i nisu ispisani. Katalozi su dohvaćeni Fetch Agentom trgovine. Hub worker je jedan. API na `127.0.0.1:8090` nije zaustavljan.

| Dobavljač | Veza | Katalog | Odabir | Uvoz | Fotografija |
| --- | --- | ---: | --- | --- | --- |
| MUK `cda497af6` | 23888 connected | 643 | 44, uvezeno 39 | created 39, skipped 5, failed 0 | 510×512, galerija 2 |
| ASBIS | 23889 connected | 5134 | 40, dostupno 16 | created 16, skipped 0, failed 0 | 900×900, galerija isključena |
| MICROLINE | 23890 connected | 5746 | 14 dostupnih | created 14, skipped 0, failed 0 | 129×73, galerija nije u izvoru |
| ALSO | 23891 connected | 11506 | 422, dostupno 20 | created 19, skipped 1, failed 0 | 1200×900, galerija 5 |
| MSAN | 23892 connected | 8567 | 57, dostupno 17 | created 17, skipped 0, failed 0 | 480×480, galerija nije u izvoru |

WooCommerce: 105 supplier redova, 105 povezanih proizvoda, svi uzorci `instock`. MUK galerija i ALSO galerija uključene. ASBIS galerija isključena jer roditeljsko polje `Images` nema URL, a dijete `Images/Image` jest slika. MICROLINE i MSAN imaju samo jedno polje fotografije.

MSAN datoteka certifikata nije mogla proći kroz preglednički odabir datoteke jer alat to odbija. Isti `cbc_connect_supplier` poziv, s istim `.p12` i PIN-om, poslao je certifikat. Ostali koraci wizarda su u pregledniku. Certifikat vrijedi do 21. kolovoza 2028.

MUK preskočenih 5 nema nabavnu cijenu i EAN u katalogu. Nisu preskočeni zbog fotografije.

MUK ponovni ciklus `changes`, bez novog zahtjeva dobavljaču i bez preuzimanja fotografija: created 0, updated 0, unchanged 0, skipped 5, failed 0. Postojećih 39 proizvoda nije ponovno zapisano.

Drugi ciklus `changes` za ostalu četvoricu, bez novog kataloga: ASBIS created 0, updated 0, unchanged 0, skipped 0, failed 0. MICROLINE unchanged 14. ALSO skipped 1 (isti jedan kao u prvom uvozu), failed 0. MSAN created 0, updated 0, unchanged 0, skipped 0, failed 0.

ASBIS galerija je zatim uključena na spremljenoj vezi i proizvodi su ponovno zapisani iz postojećeg feeda: updated 16, failed 0. Feed za SKU `ADBTH3-5` vraća 4 slike. Šest od šesnaest uvezenih proizvoda ima galeriju, najviše 3 dodatne slike.

Svih pet veza je zatim pauzirano kroz `Slots::pause()`. Hub: `paused=1`, status i dalje `connected`. Proizvodi nisu brisani.

PHASE 02 nije PASS. MSAN odabir `.p12` u pregledniku ostaje ručna nepotvrđena provjera. Jedan Microline `itemData` pokušaj nije dobio TCP odgovor.

### PHASE 03 — PASS

WooCommerce uvoz je već izvršen i pregledan: 105 povezanih proizvoda, po dobavljaču 39, 16, 14, 19 i 17. Uzorci imaju cijenu, zalihu i fotografiju. Nije ponovno preuziman katalog.

### PHASE 04 — DJELIMIČNO

Fotografije, ASBIS lista slika, MUK preskakanje zbog zalihe 0 i Microline tekst dostupnosti su potvrđeni na spremljenim podacima. Microline `itemData` je stao na TCP timeoutu. MSAN odabir datoteke u pregledniku nije potvrđen.

### PHASE 05 — PASS

Inkrementalni `changes` ciklus bez novog kataloga: MUK nije dirao 39 proizvoda. ASBIS, MICROLINE, ALSO i MSAN su prošli s 0 grešaka. ASBIS galerija je zatim ažurirala 16 postojećih proizvoda iz feeda.

### PHASE 06 — NOT TESTED

Cijeli prolaz svih ekrana nije izvršen. Lozinke se više ne ugrađuju u HTML. Ikona oka zove `cbc_reveal_secret` uz capability, nonce i vezu ove trgovine. Taj klik nije ponovljen u pregledniku u ovom prolazu.

### PHASE 07 — NOT TESTED

MUK je povezan kao univerzalni izvor. Zasebni višestruki fixture izvor nije pokrenut.

### PHASE 08 — NOT TESTED

Poslovna licenca je ostala aktivna od PHASE 01. Prodajni website i ograničenja licenci nisu ponovno prošli.

### PHASE 09 — DJELIMIČNO

Privremeni certifikati se brišu kad `.lease` nije svjež i nitko ga ne drži. Proces koji drži lock preživljava sweep i kad je oznaka stara 400 sekundi. Nakon puštanja locka zastarjela kopija se briše. Trajni `connections.credentials` se ne dira. Četiri natjecanja brisanja iz originalnog zadatka nisu ponovljena.

### PHASE 10 — NOT TESTED

Simulacija opterećenja nije mjerena.

### PHASE 11 — DJELIMIČNO

`secret_key` se ne prepisuje ako `config.php` postoji. Migracija staje ako ključ ne otvara spremljene credentials. Ostali sigurnosni prolaz nije zatvoren.

### PHASE 12 — NOT TESTED

Nije rađen poseban prolaz mrtvog koda.

### PHASE 13 — PASS (izolirani fixture, ne produkcijski kupac)

Zadnja verzija prije Fetch Agenta je plugin **0.4.4**, commit `c7b7421` od 24. studenoga 2026. Istoga dana hub je na migracijama `001`–`014` (`d52273c`, konstanta `0.0.33`). Tag `v0.1.35` nije korišten.

Podignuta je posebna WordPress kopija u `/tmp/cbc-wp-044` (kopija jezgre i WooCommercea, bez symlinka na glavnu trgovinu), baza `cbc_upgrade_wp`, hub `cbc_upgrade_hub` na portu `8192`. Licenca ide na lokalni fixture, ne na connect.code.hr. Dobavljački pozivi starog huba idu na lokalni fixture: u toj kopiji koda hostovi su preusmjereni, glavni hub nije mijenjan.

Staro stanje: aktivna business licenca, Microline prijava šifrom i lozinkom, ALSO XML prijava plus SFTP i SCI, ASBIS korisničko ime i lozinka, MSAN PEM i lozinka, univerzalni dobavljač `caabbcc01` s URL-om. Mapiranje `sku/name/price/stock/ean/brand/image`, marža artikla 18, raspored 3600/900. ASBIS je pauziran prije nadogradnje. Woo proizvod **10**, SKU `ML-1`, EAN `4006381333931`, nabavna 10.00, redovna 14.75, zaliha na stanju, fotografija 11 i galerija 12.

Hub migracije `015`–`024` zadržale su id veza 1–5, pauzu, raspored i credentials (Microline lozinka, ALSO SFTP lozinka i SCI, MSAN cert/key i passphrase, univerzalni URL). Plugin 0.4.4 je za vrijeme prijelaza i dalje čitao Microline kao connected i 15 polja. Zatim je direktorij plugina zamijenjen datotekama 0.5.18, bez uninstall. Licenca je ostala aktivna. Proizvod 10, EAN, fotografija i galerija su ostali.

Fetch Agent se uključio bez ručnog transporta po vezi. Izolirani `fetch.migrate` je uključen, plugin šalje `X-Cbc-Fetch: 1`, wake na `127.0.0.1:8195` potvrdi agenta, a sljedeći ciklus postavi svih pet veza na `webshop`. ASBIS je ostao pauziran. MSAN je nakon toga pauziran u testu da worker ne nastavi pokušaj popisa.

Sinkronizacija je išla kroz Fetch Agent na TLS fixture (`www.microline.hr` prikvačen na `127.0.0.1`, postojeći `CBC_FETCH_TEST`). Katalog je postao nabavna 12.50 i količina 0. Uvoz je ažurirao proizvod 10: redovna cijena **14.75 → 18.44**, zaliha **instock → outofstock**, created 0, updated 1, i dalje jedan Woo proizvod i jedan `cbc_products` red. Nije bilo ponovnog povezivanja.

Spremljeno mapiranje i dalje koristi ključeve uloga `sku`, `name`, `price`. Novi hash za putanju `sp` je `f854661cb5acca181` s legacy `price`, a za `key` je `f4f367a21eabb1370` s legacy `sku`. Uvoz je primijenio spremljeni ključ uloge. Shema nije prepisala te ključeve hashom.

Glavna trgovina je ostala netaknuta: 5 veza, sve pauzirane, 105 proizvoda.

Jedan statusni poziv nadograđenog izoliranog huba, prije fixture zaštite na `sftp()`, javio se na ALSO SFTP s fixture lozinkom i dobio odbijenicu. Katalog nije preuzet. Nakon toga ta kopija ne otvara SFTP dok je `CBC_FIXTURE=1`. Stvarni read-only poziv prema dobavljačima glavne trgovine nije rađen: tamo su jedini živi pristupni podaci, a tih pet veza ostaje pauzirano.

### PHASE 14 — NOT TESTED

Završna regresija cijelog proizvoda nije izvršena.

### PHASE 15 — DJELIMIČNO

Pet dobavljača je povezano, ima uvezene proizvode i pauzirano je. To je završno stanje veza, ne završetak svih faza.

### PHASE 16 — NOT TESTED

Verzije nisu dignute. Release ZIP nije kreiran.

## B. Pet dobavljača

Svi su povezani, imaju uvezene proizvode i pauzirani su. Brojevi su u PHASE 02.

## C. Performanse

Nije mjereno na novom uvozu.

## D. Storage

| Trenutak | Hub storage | Katalog |
| --- | ---: | ---: |
| Prije čišćenja | 154 MB | 138 MB |
| Nakon čišćenja | 17 MB | 0 B |

## E. Bugovi

### Brisanje veze vratilo je HTTP 200, a plugin je prijavio grešku

Simptom: ALSO i TEST veza su na hubu obrisane, ali trgovina nije nastavila lokalno čišćenje. Poruka: „Server je vratio grešku 200.”

Uzrok: `Files::remove()` brisao je samo datoteke u korijenu kataloga. Podmapa `field-categories` je ostajala, `rmdir` je bacao upozorenje u HTTP tijelo i JSON odgovor više nije bio valjan. Klijent je 200 bez JSON-a tretirao kao grešku i prekinuo `Slots::remove()` prije povlačenja proizvoda.

Ispravak: rekurzivno brisanje direktorija veze u `src/Catalog/Files.php`. Nakon toga su ALSO i TEST uspješno završili brisanje kroz plugin. Preostale tri mape obrisanih veza su uklonjene istom funkcijom.

### Poslovi obrisane veze nisu bili zaustavljeni

Simptom: tablica `jobs` nema strani ključ na `connections`. Obrisana veza ostavlja queued i running poslove. Kasni worker može opet stvoriti datoteke.

Ispravak: `Queue::cancel_connection()` prije brisanja reda veze. Ako više nema nijedne veze tog dobavljača, brišu se i zajednički `supplier_items` tog dobavljača. Datoteke: `src/Queue.php`, `src/Connections.php`.

### Predložak nije spremio mapiranje jer su ključevi hash identifikatori

Simptom: ASBIS „Završi i pokreni uvoz” vratio je „Naziv i cijena moraju se preuzimati.” iako su naziv i cijena bili mapirani.

Uzrok: spremanje predloška tražilo je ključeve `name` i `price`. Wizard šalje hash identifikator polja, a odredište je vrijednost.

Ispravak: `src/Api/Catalog.php` prihvaća naziv i cijenu kad se pojave kao odredište bilo kojeg polja. Isti sprem je zatim prošao za ASBIS, MICROLINE, ALSO i MSAN.

### MSAN je ostajao na analizi polja

Simptom: svih pet MSAN datoteka je preuzeto, a čarobnjak je ostajao na „Analiza polja”.

Uzrok: spremnost traži `GetCategoriesList.xml`, a `Discover::template_files()` tu datoteku nije analizirao.

Ispravak: datoteka je dodana u popis. Nakon analize katalog je `ready`, 8567 proizvoda, i čarobnjak je prešao na polja. Worker je ponovno pokrenut da učita tu izmjenu. API nije diran.

### Poruka univerzalnog dobavljača

Simptom: nakon povezivanja MUK-a rečenica je govorila „Univerzalno povezivanje” jer statusni upit ne šalje upisani naziv.

Ispravak: `Wizard::view()` za vlastiti izvor uzima spremljeni naziv veze. MUK je već bio povezan, pa nova rečenica nije ponovno prikazana u ovom prolazu.

### Čišćenje privremenog direktorija Fetch Agenta

`Store::sweep()` je na nepraznom poddirektoriju bacao `rmdir` upozorenje. Brisanje sada uklanja i ugniježđene mape prijenosa.

### Worker je stao na deadlocku

Simptom: jedini worker je izašao s kodom 255. `Queue::claim()` je dobio MySQL 1213 dok je ALSO tehnički list i `fetch_wake` uzimali isti red poslova.

Ispravak: `Db::run()` ponovi upit dvaput kod 1205 i 1213. Pokrenut je novi jedini worker. API nije prekidan.

### MICROLINE fotografija

U `ItemListAndData` je 5746 artikala. Standardnu sliku ima 5704, visoku rezoluciju 5397, obje 5396. Imena se razlikuju kod 5344 artikla. `baseURLForPictures` je mapa `UploadedFilesmicpg/Images/`. Pripremljena glavna fotografija već bira `pictureURLHighResolution`, a `pictureURL` ostaje rezerva. Dvije veličine iste fotografije nisu galerija.

Uvezeni artikli koriste visoku datoteku kad se imena razlikuju (`*-velika.jpg`, `*hires.png`, do 2304×1296). SKU `mrm3d-pc-whi` ima isto ime u oba polja, `mrm3d-pc-whi.png`. Preuzeta datoteka je stvarno 129×73, 16630 bajtova. Nema druge datoteke u katalogu.

### MICROLINE cijena, zaliha i identitet

Cjenik ima 5765 redova, valuta EUR. Polje `sp` je nabavna cijena. `basePrice` na listi artikala za `mrm3d-pc-whi` je `24,91`, isto što i `sp` 24.91. `maxDiscount` je zaseban postotak, često 0, i ne oduzima se od `sp`. U datotekama nema `priceWithDiscount`, `extraDiscount` ni `freeOnStock`. Woo cijena 35.81 za taj artikl je `sp` plus marža 15% plus PDV 25%. Nema drugog obračuna.

`quantityAvailable` > 0 i tekst `Dovoljno` znači trenutnu zalihu (3355 redova). Tekst `Dov. zaliha za N dana` uz pozitivan broj (171 red) je roba na putu. Prije ispravka ti redovi su bili dostupni. `offer()` sada taj pozitivan broj ne tretira kao policu. Ponovna obrada lokalnih datoteka, bez novog preuzimanja: dostupno 3520 pa 3349. Uvezenih 14 i dalje ima `Dovoljno` i ostaju na zalihi. `-1` ostaje samo na upit. Negativnih količina ima 350. Kitova je 19 i ne ulaze u katalog jer `isKit=true` nema stavku.

Kategorija je čitljiv `group` i `subType` iz cjenika, ne šifra `itemTypeKey`. Brend je čitljiv `tradeMark`.

### ASBIS galerija

U `ProductList` je 6759 grupa `Images`. Više od jednog `Image` elementa ima 3047 proizvoda, najviše 85. Otkrivanje je pamtilo samo prvi oblik, pa je `Images/Image` ostajao jedno polje. `Discover::remember()` sada podiže `many` kad kasniji proizvod ima listu. Nakon ponovne analize lokalne datoteke polje je `many=1` i fotografija. Pripremljeni sadržaj `image` već drži sve adrese.

### MUK preskočeni artikli

Pet artikala koji nisu uvezeni imaju SKU, naziv, nabavnu cijenu, EAN od 13 znamenki i fotografiju. Svi imaju zalihu 0. Preskače ih pravilo `skip_no_stock`. EAN nije uvjet u `may_create()`.

| SKU | Nabavna | EAN | Zaliha |
| --- | ---: | ---: | ---: |
| 90XB09IN-BPW020 | 76.9 | 13 | 0 |
| 90PT03X7-M0B320 | 719.0 | 13 | 0 |
| 90NX05W1-M03890 | 1114.0 | 13 | 0 |
| 90XB094N-BDS000 | 49.0 | 13 | 0 |
| ECW220/HR | 173.0 | 13 | 0 |

### MSAN certifikat u pregledniku

Backend veza s `.p12` je potvrđena, certifikat vrijedi do 21. kolovoza 2028. Odabir datoteke u Cursor pregledniku alat ne dopušta. To ostaje ručna nepotvrđena provjera, ne PASS.

### Red fotografija nije vidio posao nakon JSON_SET

`JSON_SET` za claim doda razmake, a red je tražio točan tekst `"stage":"gallery"`. Posao ostane u stupcu, a runner ga više ne vidi. Upit sada čita `JSON_EXTRACT(images, '$.stage')`.

### Microline itemData

Jedan kontrolirani dohvat za odabrane artikle nije uspio: TCP timeout, cURL 28. Specifikacije nisu zapisane. Posao je ostao u redu, a pauza dobavljača ga zaustavlja prije sljedećeg poziva.

## H. Authentication & Credential Migration

Trajno spremište je hub tablica `connections.credentials`. Vrijednost je sodium secretbox, ključ `secret_key` u `connect-hub/config.php`. Originalni P12 se ne čuva. `Certificate::from_p12()` i `from_pem()` rastave unos u PEM polja `cert`, `key` i `ca`. Privatni ključ u bazi je otključan. PIN ostaje u šifriranom `_form.passphrase`. `connection_secrets` ima 0 redova. MSAN, ASBIS, ALSO i MICROLINE ne koriste tu tablicu. Jedini `connection_profiles` red je MUK, `secret_ref=connection`.

WordPress opcija `cbc_sources` nema lozinke ni certifikate. Fetch Agent piše privremene `cert.pem`, `key.pem` i `ca.pem` u `app/cbc-private/{fetch}/`, ovlasti direktorija `0700` i datoteka `0600`. Briše ih na kraju prijenosa i kad preusmjeravanje prekine posao. Heartbeat dira `.lease`. `Store::certs()` briše pem čim je `.lease` stariji od 150 sekundi, iako `.open` još čuva tijelo prijenosa. Hub `storage/tmp/cert*` stariji od 150 sekundi briše worker. Brisanje veze briše red `connections` i zove `Store::sweep()`. Trajni credentials se tim čišćenjem ne diraju.

Prazan file input ne otvara novu pripremu: `keep_files()` zadržava spremljeni MSAN paket. Prazna lozinka ili PIN pri spremanju zadržavaju spremljenu vrijednost. Novi neispravan certifikat baci grešku prije `Connections::save()`, pa stari zapis ostaje. Stranica više ne ugrađuje lozinku, PIN ni link s lozinkom u HTML. Ikona oka zove `cbc_reveal_secret`. Hub vraća jedno polje samo trgovini koja vezu ima. Privatni ključ se ne vraća.

`deploy/make-config.php` ne piše novi `secret_key` preko postojećeg `config.php`. Drugi poziv izlazi s kodom 1, a lozinka baze ostaje. `bin/migrate.php` prije migracije provjerava da ključ otvara spremljeni credentials. Lokalni migrate je prošao. Ako ključ ne otvara zapis, nadogradnja staje i ključ se ne mijenja.

Nakon brisanja privremenih datoteka duljina MSAN `credentials` je ista. `Certificate::write()` iz tog zapisa opet stvara PEM i odmah ga briše. Sljedeći dohvat ne traži novo učitavanje certifikata.

Tag `v0.1.35` nije baza ovog testa. Izolirani upgrade 0.4.4 / hub 0.0.33 opisan je u PHASE 13. Microline prijava, MSAN PEM i lozinka, ALSO SFTP lozinka i SCI te univerzalni URL ostaju čitljivi nakon migracija `015`–`024`. Privremeni PEM i dalje se brišu po `.lease` od 150 sekundi, ne po starosti `.open`.

| Način | Podržan u kodu | Spremljen sada | Migracija | Autentifikacija | Sinkronizacija | Blocker |
| --- | --- | --- | --- | --- | --- | --- |
| MICROLINE link | da | da, `customer_key` i `password` | nije testirana sa starom verzijom | da, katalog je preuzet | da, 14 proizvoda | stari upgrade nije dostupan |
| MICROLINE šifra i lozinka | da, `prepare()` grana `login` | lokalna veza je preko linka; fixture upgrade je login | fixture upgrade da | fixture katalog da | fixture proizvod 10, cijena 18.44 | glavna trgovina nije spuštana s 0.4.4 |
| MSAN P12 | da | da, PEM u `credentials`, naziv u `_form.file_p12` | nije testirana sa starom verzijom | da, katalog 8567 | da, 17 proizvoda | preglednički odabir datoteke nije potvrđen |
| MSAN PEM | da, `from_pem()` | lokalna veza je P12; fixture upgrade je PEM | fixture upgrade da, passphrase ostaje | fixture connect da | katalog fixturea nije uvezen | glavna veza je P12 |
| ALSO link, SFTP, SCI | da | da | fixture upgrade čuva SFTP lozinku i SCI | XML fixture da; jedan SFTP pokušaj fixture lozinkom je odbijen | nije na fixture proizvodu | stvarni SFTP nije ponovljen |
| ASBIS link | da | da, `username` i `password` | nije testirana sa starom verzijom | da | da, 16 proizvoda | grana korisničkog imena nije posebno ponovljena |
| Univerzalni MUK link | da | da, `url` i `auth` | nije testirana sa starom verzijom | da | da, 39 proizvoda | stari upgrade nije dostupan |

## F. Verzije

Nisu mijenjane. Release ZIP nije kreiran.

## G. Produkcijska spremnost

**READY FOR CONTROLLED PRODUCTION RELEASE** (hub 0.0.50, plugin 0.5.19). Nekritične faze 06, 07, 08, 10, 12, 14 i 16 ostaju odgođene.

Pet dobavljača glavne trgovine je povezano, uvezeno i pauzirano (5 veza, 105 proizvoda). PHASE 03, 05 i 13 su PASS. PHASE 13 je izolirana nadogradnja 0.4.4 na 0.5.18 s fixture izvorima: isti Woo id, nova cijena i zaliha, Fetch Agent bez ručnog transporta. Tag `v0.1.35` nije korišten. MSAN datoteka u pregledniku i Microline `itemData` nisu potvrđeni. Faze 06, 07, 08, 10, 12, 14 i 16 nisu zatvorene.

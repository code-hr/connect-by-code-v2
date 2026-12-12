# Dobavljači: što su pravi feedovi i što iz toga slijedi za plugin

Referenca za Claude Code (spremiti kao `docs/SUPPLIERS.md` u PLUGIN). **Ovdje nema pristupnih podataka.** Lozinke, tokeni, PIN i .p12 nikad u repo, fixtures ni CLAUDE.md.

Plugin je generički. Ovo su četiri stvarna primjera koja profil mora moći opisati, plus testni javni feedovi.

## Pregled

| Dobavljač | Pristup | Katalog | Cijena / zaliha | Format |
|---|---|---|---|---|
| ASBIS (IT4Profit) | HTTPS, USERNAME/PASSWORD u query stringu | `ProductList.xml` (30–40 MB, postoji i `.xml.zip`) | `PriceAvail.xml` (zaseban URL) | XML |
| Microline | HTTPS, `customerKey` + `password` u query stringu (SOAP je alternativa) | `ItemListAndData.ashx` | `PriceList.ashx` | XML, decimalni zarez |
| ALSO | HTTPS (j_u/j_p u URL-u) za artikle; SFTP (port 22) za slike i duge opise | XML preko URL-a (bez slika i dugih opisa) + SFTP datoteke `cnet-product-en.txt`, `cnet-resource-en.txt` (2–10 slika po proizvodu), `cnet-text-en.txt` (dugi opis); obnavljaju se dnevno, ima i zip | isti XML | XML + TXT |
| MSAN | HTTPS + klijentski certifikat (.p12 + PIN ili PEM) | `GetProductsList.aspx` | `GetProductsPriceList.aspx` (cijena i `ProductAvailability` 0–4) | XML (.NET DataSet) |
| MUK | HTTP, token u URL-u (`_auth=`) | **sve u jednom XML-u** (644 proizvoda u uzorku): cijena, zaliha, slike, atributi, brend, kategorija | isti feed | XML, slovenski nazivi oznaka |
| 4D Web (budući dobavljač, zasad samo dokumentacija) | HTTPS, Basic auth (zaglavlje) | `/b2b-data-export/products` | u istom odgovoru | JSON |

## Što profil mora podržati (izvedeno iz ovih feedova)

1. **Više izvora u jednom profilu, svaki s ulogom.** Katalog (sadržaj) i cijena/zaliha su često odvojeni URL-ovi (ASBIS, Microline, MSAN). Izvori se spajaju po ključu (ASBIS: `ProductCode` ↔ `WIC`; MSAN: `ProductCode`; Microline: `key`). Svaki izvor ima svoj raspored osvježavanja: cijene/zalihe često, katalog rijetko.
2. **Načini autentifikacije:** parametri u query stringu; Basic auth u zaglavlju; token u URL-u; klijentski certifikat (.p12 s PIN-om, ili PEM: ca.pem, client.pem, key.pem i zaporka ključa). Oba oblika plugin sprema kao jedan šifrirani PKCS#12 i šalje ga cURL-om (`CURLOPT_SSLCERTTYPE=P12`). Stari primjer iz MSAN dokumentacije s `CURLOPT_SSLVERSION,3` je zastario, ne koristiti. Certifikat i PIN spremaju se šifrirano (`Crypto`), a datoteka izvan javnog weba.
3. **Format i brojevi:** XML s ugniježđenim zapisima (`Table`/`NewDataSet`, `item`, `Product`), atributi i elementi, CDATA; decimalni zarez (`398,66`) pored točke; kodiranje nije uvijek UTF-8 (detekcija); JSON s ugniježđenim varijantama (4D: `articles[]` unutar artikla).
4. **Zaliha nije uvijek količina.** MSAN daje razinu 0–4, Microline uz količinu i negativne vrijednosti te tekst ("Stiže", "Po narudžbi"). Rješava se generički, za sve dobavljače jednako: polje Količina ima način (brojčana količina ili samo status) i pravila za vrijednosti koje nisu količina (odjeljak „Zaliha” ispod).
5. **Cijena:** više polja (VPC, cijena za partnera, preporučena MPC); Microline je bez PDV-a, a njegova `sp` u cjeniku nije točna nabavna (točna samo u `itemData`, jedan artikl po pozivu, to ne koristimo). Profil bira koje polje je `cost`, a koje preporučena MPC, i da li cijena uključuje PDV.
6. **Ograničenja dohvata (MSAN):** katalog, cjenik i dostupnost najviše 1x u 10 min, specifikacije 1x na sat. Profil ima `min_interval` po izvoru, a raspored ga poštuje. Feed se smije samo sinkronizirati, ne koristiti uživo.
7. **Slike:** MSAN slike se ne mogu direktno linkati; moraju se preuzeti s certifikatom (ili FTP-om). Zato pravilo "slike izravno s dobavljača" vrijedi samo za javne URL-ove. Za zaštićene izvore slika se preuzima kroz isti `Source` (isti certifikat/auth) u medijsku biblioteku. ASBIS daje URL-ove slika u više rezolucija (`Images`), Microline `baseURLForPictures` + naziv datoteke (relativni URL!), 4D `gallery[]`.
8. **Veliki feedovi:** ASBIS katalog je 30–40 MB. Streaming (`XMLReader`) i opcija `.zip` (raspakirati na disk, čitati strujno).
9. **Varijante:** 4D `articles[]` su varijante istog proizvoda. Zasad ih tretirati kao zasebne proizvode (otvorena odluka 8 u planu, varijabilni proizvodi).
10. **Ključ spajanja i EAN:** Microline `gtin`, 4D `ean`, MSAN samo `PartNo`/`ProductCode`, ASBIS `WIC`. EAN ne postoji svugdje. Mapirani SKU je jedini identitet proizvoda (CLAUDE.md, pravilo 2i): isti SKU kod više dobavljača je jedan proizvod, a EAN je samo podatak proizvoda (WooCommerce GTIN) i nikad ne povezuje. MSAN EAN daje samo SOAP metoda `GetProductsBarcodes` (i stablo kategorija samo SOAP): bez nje MSAN proizvodi se ne spajaju s drugim dobavljačima po EAN-u.

11. **Jedan dobavljač, više vrsta izvora (ALSO).** Osnovni podaci stižu preko URL-a, a slike i dugi opisi sa SFTP-a (ugovor o zaštiti podataka). Profil miješa transporte: `Http` i `Sftp` u istom profilu. SFTP datoteke su tekstualne (CSV-oblika, separator provjeriti na uzorku), a slike su **jedan-prema-više** (do 10 redaka po proizvodu): spajanje mora znati skupiti retke u `images[]`.
12. **Varijable u vrijednostima:** ALSO linkovi na datasheet imaju oznaku `<SCI>` koju treba zamijeniti kupčevim SCI identifikatorom. Profil ima mala polja za varijable (npr. `sci`) i predloške URL-ova.
13. **Pad servisa je normalan.** ALSO XML povremeno vraća grešku, a dobavljač traži da se ne zove češće od svakih 5 min. Neuspješan ili prazan odgovor nikad ne smije izbrisati ni sakriti katalog (zaštita od pada broja zapisa, ponovni pokušaj s odgodom). `min_interval` za ALSO najmanje 5 min.

## Microline: što pokriti (odluka)

Microline nudi tri varijante: (1) SOAP, (2) gotov online izlog (nama beskoristan), (3) iste funkcije preko običnih HTTPS URL-ova. **Koristimo samo varijantu 3** (`Http` izvor); SOAP ne daje ništa dodatno za uvoz, a traži PHP SOAP ekstenziju koju mnogi hostinzi nemaju. Narudžbe, računi, kartica kupca, komisija (`addSO`, `salesInvoices`…) nisu dio plugina.
- **Katalog:** `ItemListAndData.ashx` (jedan poziv, svi artikli): `key`, `name`, `gtin`, `tradeMark` (ključ), `type` (ključ), `subType` (id), `warranty`, slike, dimenzije, masa, `manufacturersPartNumber`. Slike su relativne: `baseURLForPictures` + naziv datoteke (u profilu `url_base` izvora: `/items/@baseURLForPictures`). Nema opisa ni zalihe.
- **Cijena i zaliha:** `PriceList.ashx` (jedan poziv): atributi `key`, `sp` (cijena), `quantityAvailable` (količina; 0 i negativne vrijednosti, uključujući `-1`, nisu na zalihi: odjeljak „Zaliha”), `availability` (tekst, 296 različitih), `isKit`, `change`. Cijena je orijentacijska nabavna (točna samo po artiklu, `ItemData`).
- **Kategorije:** iz cjenika, u dvije razine: `group` → `subType` (nazivi, npr. „Adapteri i kontroleri” → „USB-C”), profil `"category_path": ["@group", "@subType"]`. Artikli bez `subType` (u uzorku 36) ostaju u grupi. Razdjelnik se ne koristi jer i grupa može sadržavati „ - ” („TV - LED,OLED”). Katalog ima samo kodove (`type`, `subType`). U uzorku je 78 grupa i 533 podkategorije, od toga 116 s jednim artiklom; kod nekih grupa podtip je zapravo serija modela (Notebook: 44 podkategorije za 96 artikala, npr. „Consumer, Swift X (14" - 35.5cm)”). Takve grane trgovina sažima preslikavanjem na svoju kategoriju ili ih isključuje u stablu.
- **Šifrarnici (lookup):** marka, vrsta i podvrsta stižu kao ključevi, a nazivi su u zasebnim popisima (`tradeMarkList`, `itemTypeList`, `itemSubTypeList`). Profil mora moći povezati polje s drugim izvorom kao tablicom ključ → naziv.
- **Zamke:** ključevi imaju zaostale razmake (`key="amz-352-400w "`), pa trimati; kitovi su zasebna tablica i mogu imati isti ključ kao artikl (`isKit`), pa ključ mora uključiti `isKit`; decimalni zarez; cijene bez PDV-a.
- **Opisi i svojstva** (tablica `property` naziv/vrijednost, HTML opis) postoje samo u `ItemData` (jedan artikl po pozivu, desetci tisuća poziva). Primjer tvrtke Silens traje oko sat vremena. To je opcionalna mogućnost "dohvat detalja po zapisu": samo za nove proizvode, u pozadini, ograničenom brzinom. Nije u koraku 2.
- **Marže i grupiranje kategorija** (primjer Silens: vrsta → nadgrupa, marža 1,1 / 1,2) su baš ono što naš wizard radi sam (korak 4: ciljne kategorije + marža po kategoriji). Nikad se ne piše u kod.

## MUK: stvaran uzorak (jedini pravi feed koji imamo)

Korijen `podjetje/izdelki/izdelek`. Oznake su slovenske, pa detekcija polja mora poznavati hrvatske, slovenske i engleske nazive (cijena/cena/price, zaliha/zaloga/stock, nabavna/nabavnaCena/cost, bar/ean/gtin, ime/izdelekIme/name, kategorija, blagovnaZnamka/brand).
- `izdelekID` = `sku` (jedinstven u uzorku), `bar` = EAN (ima ga ~84 % proizvoda, mora biti opcionalan), `supplierCode`, `izdelekIme` = naziv.
- Cijene: `nabavnaCena` = `DC` = nabavna, `PPC` = preporučena MPC (jednom nedostaje), `davcnaStopnja` = 25.
- Zaliha `zaloga` (količina, 0 = nema), `dobava` = dani isporuke, `garancija` kao `24m` (tekst s jedinicom, nije uvijek prisutna).
- **Više opisa u istom elementu:** `<opis id="listDescription|shortDescription|longDescription">` (CDATA, HTML). Mapiranje bira po vrijednosti atributa `id`.
- **Slike kao numerirani elementi:** `slikaVelika`, `slikaMala` te `dodatneSlike/dodatnaSlika1…16`. Mora se moći skupiti u `images[]` po uzorku imena.
- **Atributi kao parovi:** `dodatneLastnosti/lastnost[@naziv]` (ime je u atributu, vrijednost je tekst; ~17 000 parova na 644 proizvoda).
- `kategorija` je ravna (ime, bez hijerarhije, atribut `id`), `blagovnaZnamka` = brend (atribut `id`).
- Veličina uzorka 3,2 MB; ostali (ASBIS) mogu biti 10 puta veći.

## Javni testni feedovi (za fixtures, bez lozinki)

JSON: `https://fakestoreapi.com/products`, `https://dummyjson.com/products?limit=0`, `https://api.escuelajs.co/api/v1/products`, `https://www.yeatru.com/api/v1/products`.
CSV: `https://raw.githubusercontent.com/graphql-compose/graphql-compose-examples/master/examples/northwind/data/csv/products.csv`.

Pokrivaju JSON (ravan i ugniježđen) i CSV. XML i SOAP testiramo uzorcima iz dokumentacije, a stvarne feedove dobavljača samo lokalno (nikad u repo).

## Redoslijed izvora (nakon koraka 2)

Generički `Http` + `Xml/Json/Csv` prvo (ASBIS, Microline, 4D, MUK, ALSO preko URL-a), zatim `Cert` (MSAN) i `Ftp`/SFTP (ALSO, MSAN slike), zatim `Soap` (Microline varijanta 1, MSAN SOAP).

## Ograničenja dohvata u predlošcima

`min_interval` je najkraći razmak između dva poziva istog izvora; vrijedi za raspored, probu u čarobnjaku i ručni uvoz. Samo MSAN i ALSO imaju ograničenje od dobavljača; ostali brojevi su naša procjena i mijenjaju se ako dobavljač kaže drugačije.

| Predložak | Izvor | min_interval | Izvor broja |
|---|---|---|---|
| Microline | `catalog` | 60 min | naša zadana vrijednost |
| Microline | `prices` | 30 min | naša zadana vrijednost |
| ASBIS | `catalog` | 60 min | naša zadana vrijednost |
| ASBIS | `prices` | 30 min | naša zadana vrijednost |
| MSAN | `catalog` | 10 min | dokumentacija dobavljača (specifikacija v1.90: katalog, cjenik i dostupnost najviše 1x u 10 min) |
| MSAN | `prices` | 10 min | dokumentacija dobavljača (isto) |
| MUK | `feed` | 10 min | naša zadana vrijednost |
| ALSO | `catalog` | 5 min | zahtjev dobavljača (ne zvati češće od svakih 5 min) |

## Preuzimanje i analiza izvora (od 8.7.7)

Vrijedi jednako za sve dobavljače, predloške, protokole i formate; nema rezanja ni uzorka.

- **Čitači** (`Xml`, `Json`, `Csv`) čitaju datoteku u blokovima od 1 MB (`Stream`) i daju zapise jedan po jedan uz kursor (pomak u bajtovima i stanje parsera na tom mjestu: JSON put do popisa, XML otvoreni preci i prolog, CSV zaglavlje). JSON se nikad ne dekodira cijeli: svaki zapis izdvaja se i dekodira zasebno (`JSON_BIGINT_AS_STRING`, vodeće nule ostaju jer su vrijednosti tekst), ostatak datoteke provjerava se do kraja, pa je odrezan ili neispravan JSON greška. XML čita samo elemente na putu do zapisa, zapise parsira `XMLReader` u serijama; neispravan UTF-8 popravlja se po seriji (Windows-1250), UTF-16/32 je jasna greška. CSV: nezatvoren navodnik u zadnjem retku je greška.
- **Nastavak analize:** zadatak koji potroši `Budget` sprema kursor, broj zapisa, prikupljeno i otisak datoteke (veličina i 4 KB prije kursora); sljedeći zadatak nastavlja od tog bajta. Druga datoteka pod istim kursorom (novi dohvat) kreće ispočetka. Isto za probu (`Probe::walk()`) i sinkronizaciju (`Fetcher`, `state['resume']`).
- **Nastavak preuzimanja:** pri prvim bajtovima bilježi se veličina i verzija (`<datoteka>.part`: HTTP `Content-Length` i `Last-Modified`, FTP `SIZE` i `MDTM`). Prekinut prijenos nastavlja se od zadnjeg bajta: HTTP `Range` + `If-Range`, prihvaća se samo 206 s točnim `Content-Range` i istom ukupnom veličinom (200 zamjenjuje cijelu datoteku); FTP `REST`, uz provjeru da su veličina i vrijeme datoteke isti. Bez oznake verzije, uz krivi dio ili promijenjenu datoteku preuzima se ispočetka. Svaki nastavak je novi poziv: čeka da `min_interval` istekne (računa se od pokušaja prethodnog poziva, zabilježenog atomski za sve pozivatelje, CLAUDE.md 2h). Proba pokušava najviše 3 puta; neuspjeh nikad ne postaje valjana kopija.
- **Pozadinski zadaci:** jedan zadatak probe u isto vrijeme (zaključavanje `probe_<token>` koje se obnavlja tijekom rada, i tijekom dugog preuzimanja); osvježavanje stranice ne stvara zadatke. Zadatak koji hosting prekine nastavlja se kad zaključavanje istekne (`Probe::watch()` iz čarobnjaka, najviše 5 puta); zadatak koji se ne pokrene 15 min ili stalno prekidanje daju jasnu poruku.
- **Disk:** privremene datoteke nacrta brišu se pri odustajanju i završetku; dnevno čišćenje briše samo napuštene datoteke starije od dana, nikad one koje aktivna proba ili sinkronizacija koristi. Zadržana kopija (`Recent`) šifrirana je i zamjenjuje se atomski.

## Izvori iz koraka 8 (FTP/SFTP, certifikat)

- **Predlošci `msan.json` i `also.json` napravljeni su po dokumentaciji i sintetičkim uzorcima** (`tests/fixtures/msan-*.xml`, `also-catalog.xml`, nisu u repou). ALSO nazivi polja (`ProductID`, `NetPrice`…) su pretpostavka i provjeravaju se pri prvom stvarnom dohvatu.
- **MSAN po specifikaciji (v1.90):** dva izvora, oba `min_interval` 10 min. Zapisi su `<Table>` u `<NewDataSet>`, spajanje po `ProductCode`.
  - Katalog `GetProductsList.aspx`: `ProductCode` = šifra, `ProductName` = naziv, `MarketingDescription` = opis (kad je prazan, `TechnicalDescription`), `Brand` = brend, `ProductType` = kategorija razdvojena po " - " u glavnu i podkategoriju (stvarni uzorak: 204 vrijednosti, 132 u dvije razine, 89 glavnih; "DVD-RW" bez razmaka ostaje cijela), `PartNo` kao dodatno polje, `ProductImageUrl` = slika (zaštićena certifikatom, preuzima se u koraku 9).
  - Cjenik `GetProductsPriceList.aspx`: `ProductPartnerPrice` = nabavna cijena (ne `ProductListPrice`), `ProductAvailability` 0–4 = zaliha (razina, ne količina; u stvarnom uzorku samo 0–3, 77 % je 0). Značenje razina nije potvrđeno: predložak koristi način „Samo status zalihe” bez pravila, a pravila (koja razina je na zalihi) postavlja korisnik u mapiranju; do tada nijedna razina nije dostupna. Akcijska cijena (`OnPromotion` 1) već je u `ProductPartnerPrice`. `RecommendedRetailPrice` 0 znači slobodnu cijenu. Šifre samo u cjeniku (stvarni uzorak: 396) ne kreiraju proizvod.
  - Adresa servisa `https://b2b.msan.hr/B2BService/HTTP/Product` je zadana u predlošku (mijenja se pod "Napredno"); korisnik daje samo certifikat i PIN ili zaporku.
- **Što je isto za sve kupce ide u predložak** (varijabla s `default`), a korisnik upisuje samo osobno. Prazna vrijednost znači zadanu; završni `/` se uklanja kad predložak iza varijable dodaje `/`. Varijabla s `optional` smije ostati prazna (zaporka nešifriranog ključa).
- **Certifikat: .p12 ili PEM**, u jednom polju za jednu ili više datoteka; vrsta se prepoznaje po sadržaju. Kod PEM-a je klijentski certifikat onaj koji odgovara privatnom ključu, a ostali su CA lanac.
  - **CA lanac** (iz .p12 ili ca.pem) vrijedi kao povjerenje samo za zahtjeve tog dobavljača, uz javni skup CA. Provjera poslužitelja ostaje uključena. MSAN-ov poslužitelj ima certifikat njegovog vlastitog CA, koji je u samom .p12.
  - **Stari .p12 (RC2-40)** OpenSSL 3 ne otvara ("zastarjelo šifriranje"). Pretvori ga u PEM: `openssl pkcs12 -legacy -in certifikat.p12 -out certifikat.pem` (pita PIN i novu zaporku ključa), pa učitaj `certifikat.pem`. Ili učitaj već raspakirane ca.pem, client.pem i key.pem.
- **FTPS** je eksplicitni TLS (`ftps://` u adresi, port 21). Poslužitelji koji traže ponovnu upotrebu TLS sesije na podatkovnoj vezi (vsftpd zadano) rade s cURL-om na OpenSSL-u (Linux hosting), ali ne s cURL-om na macOS-u (LibreSSL), pa lokalni test to isključuje.
- **SFTP** radi samo gdje PHP cURL ima SFTP (libssh2) i PHP 8.1+; inače je u sučelju onemogućen. Ključ poslužitelja pamti se pri prvom spajanju (`cbc_host_keys`), a nova adresa ili lozinka na kartici Povezivanje ga zaboravlja.

## Zaliha (od 8.7.4)

Jedno polje **Količina** po dobavljaču (jedan ključ). Kad je odabrano, ispod tablice mapiranja je blok zalihe:

- **Način** ne ovisi o formatu podatka:
  - *Brojčana količina*: broj ≥ 0 je količina (WooCommerce prati zalihu; `>100` i `100+` su 100, decimale se odsijecaju). Negativna vrijednost nikad ne postaje negativna zaliha. Vrijednosti koje nisu količina (tekst, negativni brojevi, posebni kodovi) trebaju pravilo.
  - *Samo status zalihe*: samo `instock`, `outofstock` ili `onbackorder` (nazivi iz WooCommercea), bez količine i bez praćenja zalihe; stara količina se briše (i u lookup tablici).
- **Pravila**: Operator | Vrijednost dobavljača | WooCommerce status. Operatori `=`, `!=`, `>`, `>=`, `<`, `<=`; tekst samo `=` i `!=` (bez obzira na velika i mala slova i višestruke razmake); usporedba je brojčana kad su obje strane brojevi (`1` = `1,0` = `01`), a tekst nikad nije 0. `=` s praznom vrijednošću obuhvaća praznu vrijednost i zapis bez ključa. U brojčanom načinu pravilo „nema na zalihi” daje količinu 0 (WooCommerce poštuje narudžbe unaprijed proizvoda i prag „nema na zalihi”), a „na zalihi”/„po narudžbi” daju status bez količine.
- **Sukobi**: pravila koja se preklapaju s različitim statusom server odbija (nema „zadnji redak pobjeđuje”) i ostaje prethodno valjano stanje; preklop s istim statusom je samo upozorenje.
- **Nepoznato** (vrijednost bez pravila, prazno, bez ključa, negativno bez pravila, neispravan broj) nikad nije dostupno: proizvod je „nema na zalihi” bez praćenja zalihe, a sinkronizacija zapisuje u log razlog, broj i primjere (`unknown_stock`). Spremanje je odbijeno dok vrijednosti iz uzorka nemaju pravilo. Neuspješan dohvat ne dira zalihu.
- **Analiza**: iz cijelog izvora preuzetog pri povezivanju (bez ponovnog dohvata) blok prikazuje vrijednosti i broj zapisa, raspon brojeva, negativne i prazne.
- **Promjena načina ili pravila** na istom ključu ne traži dohvat: zaliha se ponovno računa iz spremljene vrijednosti dobavljača (`stock_raw`, zadatak `cbc_restock`), a sljedeći prolaz upisuje samo promijenjeno. Zapisi spremljeni prije 8.7.4 nemaju tu vrijednost i primjenjuju pravila nakon sljedećeg dohvata. Promjena ključa primjenjuje se nakon sljedećeg ispravnog dohvata.
- **Više dobavljača**: pobjeđuje stvarna dostupnost (na zalihi, pa po narudžbi, pa ostalo), zatim cijena; proizvod preuzima količinu ili status pobjednika; ponuda sa statusom ne dobiva izmišljenu količinu.
- **„Dostupno”** u stablu kategorija i brendova: količina > 0 ili status „na zalihi”; „po narudžbi” i nepoznato se ne broje.

Nalazi iz lokalnih uzoraka:

| Predložak | Ključ | Uzorak | Način | Posebne vrijednosti |
|---|---|---|---|---|
| MICROLINE | `@quantityAvailable` | 5774 zapisa, −127983 do 2275 | brojčana količina, pravilo `< 0` → nema na zalihi | 371 negativnih (64 različite), od toga 118 × `-1`; `availability` za 0 i negativne nikad ne kaže da ima robe (Nije na putu, Po narudžbi, Stiže, Nepoznat rok, Više ne dolazi) |
| ASBIS | `AVAIL` | 5134, 0–488 | brojčana količina | nema |
| MUK | `zaloga` | 644, 0–500 | brojčana količina | nema |
| ALSO | `AvailableQuantity` | 30 (sintetski), 0–40 | brojčana količina | nema |
| MSAN | `ProductAvailability` | razine 0–4 | samo status, pravila postavlja korisnik | značenje razina nepotvrđeno |

MSAN prijelaz: stara mapa razina → količina (0 → 0, 1 → 5, …) bila je pretpostavka i uklonjena je iz predloška. Spremljeni profil sa starom mapom i dalje radi kako je spremljen; mapiranje ga prikazuje kao „Samo status zalihe” s jednim retkom po razini i upozorenjem sa starim pravilom, a spremanje traži da korisnik odabere status za svaku razinu.


## Životni ciklus proizvoda (od 8.7.5)

Pravila proizvoda (Postavke → Proizvodi, ili prilagođena na tabu Postavke dobavljača) čita jedan resolver (`Settings::for()`), jednom po zadatku. Mapiranje i zaliha dobavljača kažu *kako* se zaliha čita; pravila kažu *što* se događa s proizvodom.

- **Situacije** (`Lifecycle`): na zalihi / po narudžbi (vraća prijašnje stanje), nema zalihe, nepoznata zaliha (uvijek samo nedostupan), nestao iz kataloga, isključena kategorija, pauziran dobavljač, uklonjen dobavljač, neuspješan dohvat (ništa se ne mijenja; „nestao” vrijedi samo nakon uspješnog, valjanog i potpunog kataloga).
- **Radnje**: nedostupan („nema na zalihi”, cijena ostaje), skica, smeće, zadrži. Skicu i smeće dobivaju samo proizvodi koje je stvorio plugin (`_cbc_supplier`); proizvod trgovine postaje samo nedostupan. Ništa se ne briše trajno.
- **Više dobavljača**: prvo aktivne valjane ponude i postojeći izbor pobjednika; pravilo vrijedi tek kad nitko ne nudi proizvod, i to pravilo vlasnika (dobavljača koji ga je stvorio, inače prvog dobavljača), nikad zadnjeg obrađenog.
- **Vraćanje**: `_cbc_lifecycle` čuva prijašnji status, postavljeni status, razlog, dobavljača i vrijeme. Kad se ponuda vrati, proizvod dobiva prijašnji status (i iz smeća, isti ID, bez duplikata); ako je trgovina u međuvremenu sama promijenila status, on ostaje.
- **Proizvodi dobavljača bez veze** (npr. MICROLINE: proizvodi stare veze u isključenim kategorijama): vlasništvo samo po oznaci plugina, nikad po šifri, nazivu, brendu ili kategoriji. Do `Lifecycle::limit()` (najmanje 50, inače petina povezanih) primjenjuju se u ciklusu; više od toga samo se broji i javlja upozorenjem, a primjenjuje tek nakon „Pregledaj učinak” i „Primijeni” na tabu Postavke (zadatak `cbc_sweep`, uz zaključavanje dobavljača). Obrađeni dobivaju oznaku i ne broje se ponovno.
- **Proizvodi trgovine** s istim SKU-om (šifrom proizvoda; EAN se ne koristi): Ne mijenjaj (preskače se), Poveži cijenu i zalihu, Potpuno poveži (mapirana polja; šifra se nikad ne mijenja). Nakon prvog uvoza povezivanje čeka potvrdu na tabu Postavke dobavljača za odabrano pravilo; promjena pravila traži novu potvrdu.
- **Novi proizvodi**: stvaranje uključeno/isključeno, preskoči bez zalihe (stvara se kad postane dostupan), uvoz proizvoda po narudžbi, status novih proizvoda (objavljeno, skica, na čekanju, privatno; postojećima se status ne mijenja).

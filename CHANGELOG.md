# Connect by CODE. — promjene

## 2.1.6 (pripremljeno 18. 12. 2026., nije objavljeno)

MSAN dostupnost (Megabajt, 18. 12. 2026.): MSAN „Dostupnost” bila je spremljena kao „Ne preuzimaj” (zadano starog Huba) i zaključana u čarobnjaku, pa statusi zalihe MSAN proizvoda nikad nisu pratili MSAN. Cijene su se ažurirale. Bez nove sheme.

### MSAN
- Dostupnost dolazi iz cjenika (`GetProductsPriceList`, polje `ProductAvailability`) u redovnom rasporedu cijena i zaliha, bez dodatnog poziva `GetProductsAvailability`.
- 0 = nema na zalihi, 1–4 = na zalihi. Razina nikad nije broj komada.
- Nepoznata, prazna, neispravna ili izostavljena vrijednost (i vrijednost izvan 0–4, prije zaokružena na 4) ne mijenja stanje proizvoda: ostaje zadnje poznato. Novi proizvod s nepoznatom razinom nije „na zalihi”.
- Proizvod koji vodi količinu (trgovina, drugi dobavljač ili zastarjela količina prethodnog dobavljača) zadržava količinu, lokalne prodaje, status koji WooCommerce iz nje računa i objavu. MSAN ga ne skriva i ne vraća.
- Proizvod bez poznate razine (nikad u cjeniku, npr. nema partnersku cijenu) zadržava i zalihu i objavu: ne skriva se pravilom „Nema zalihe” i ne objavljuje ponovno. Nedostatak u cjeniku nije razina 0.
- Kod više ponuda MSAN ponuda bez poznate razine nije potvrđena zaliha: ne pobjeđuje ponudu drugog dobavljača sa zalihom (prije se računala kao „na zalihi”).
- Novi MSAN proizvod bez valjane cijene (nije u cjeniku) se ne stvara.

### Mapiranje (svi dobavljači)
- Polje zalihe više nije zaključano kod gotovih dobavljača. Preporuka za nova povezivanja ostaje (MSAN: Dostupnost → Zaliha). Spremljena mapiranja se ne mijenjaju sama i mogu se mijenjati i dok je dobavljač pauziran.
- Promjena samo odredišta zalihe ponovno upisuje samo cijenu i zalihu povezanih proizvoda (pri sljedećem uvozu, nakon nastavka rada). Opisi, nazivi, fotografije, kategorije i SKU-ovi se ne prepisuju. Usporedba ide nad spremljenim postavkama prije i poslije spremanja, pa vrijedi i za veze prenesene sa starog Huba.

### Više ponuda
- Kod proizvoda s ponudama više dobavljača o količini odlučuje postavka dobavljača pobjedničke ponude, a ne dobavljača čiji uvoz upravo radi. Prije je npr. uvoz MSAN-a mogao isključiti upravljanje količinom na proizvodu na kojem pobjeđuje dobavljač s količinama.

## 2.1.5 (pripremljeno 18. 12. 2026., nije objavljeno)

Ispravak MSAN veze (Megabajt, 18. 12. 2026.): na hostingu s OpenSSL 1.1.1 svaki MSAN poziv završavao je s cURL 56, a Connect je to prikazivao kao odbijen certifikat. Bez nove sheme.

### MSAN
- Zahtjevi idu bez zaglavlja `Connection: close` koje WordPress dodaje svakom zahtjevu. S njim MSAN šalje odgovor bez duljine i zatvara vezu bez TLS završetka, pa cURL na OpenSSL 1.1.1 ne može potvrditi da je odgovor cijeli. Bez njega MSAN šalje odgovor u dijelovima s poznatim krajem.
- Svi MSAN pozivi (popisi, provjera veze, fotografije) idu kroz HTTP/1.1 i TLS 1.2, jer MSAN certifikat traži renegocijacijom, koja postoji samo u TLS 1.2. CA lanac, certifikat, ključ, kompresija i puna provjera poslužitelja ostaju.
- cURL 56 bez TLS upozorenja o certifikatu je prekinut prijenos: privremena greška s novim pokušajem kroz regulator. Primljeno se ne koristi. Odbijen certifikat (TLS upozorenje, HTTP 401/403) i dalje zaključava iste pristupne podatke.
- Nakon nadogradnje prva provjera rasporeda uklanja oznaku „odbijeni podaci” koju je 2.1.4 postavio zbog cURL 56 i ponovno provjerava tako neuspjelu vezu. Vremena regulatora i ručna pauza ostaju.

## 2.1.4 (pripremljeno 17. 12. 2026., nije objavljeno)

Sigurnosni popravak nakon incidenta na Techmallu (17. 12. 2026.): ALSO-ove CNET datoteke nisu bile na sFTP-u, a 2.1.3 je to pročitao kao „proizvod nema fotografija” i uklonio postojeće fotografije. Shema 26.

### Nedostupni ili nepotpuni izvori (svi dobavljači)
- Dostupnost se prati po izvoru, ne po nazivu polja. Izvor koji osvježavanje nije pročitalo u cijelosti (ALSO: CNET datoteka nema, zaliha bez stock.txt; vlastiti dobavljač: cjenik koji se ne može povezati s katalogom) je nepročitan.
- Polje fotografija iz nepročitanog izvora je nepoznato, i kad je vrijednost prazna. Proizvod u trgovini zadržava fotografije, a red fotografija ne dobiva zahtjev za uklanjanje.
- Izvor pročitan u cijelosti: prazna ili izostavljena vrijednost znači „nema”, kao u V1 (npr. MUK zapis bez dodatnih slika je proizvod samo s glavnom fotografijom).
- Novi proizvod s poznatom glavnom fotografijom stvara se i kad je galerija nepoznata; galerija se dodaje kad se izvor pročita. Uz „Preskoči nove proizvode bez fotografije” proizvod bez ijedne poznate fotografije se ne stvara.
- Izvor postaje nepročitan čim osvježavanje to utvrdi, a ponovno pročitan tek nakon što je cijeli katalog upisan s njim.
- Upozorenje na stranici dobavljača i jedan zapis u logu po promjeni.
- Samo potvrđen prazan popis (izvor stvarno kaže „nema fotografije”) uklanja fotografije, kao u V1.
- Zahtjevi za uklanjanje koje je 2.1.3 ostavio u redu bez te potvrde se odbacuju, i nakon nadogradnje i nakon nastavka rada. Fotografije ostaju.

### ALSO
- CNET datoteka koje nema (Product, Text, Resource) više nije „prazna”: galerija i opisi iz nje ostaju u trgovini kakvi jesu dok datoteka ne stigne.
- Log jednom po promjeni bilježi „Dio veze nije dostupan” s nazivima datoteka i razlogom (nema je na poslužitelju, pristup odbijen). Stranica dobavljača prikazuje upozorenje dok stanje traje.
- Nadogradnja uklanja prazna CNET polja koja je 2.1.3 spremio u lokalni katalog dok datoteke nema i označava CNET kao nepročitan do prvog osvježavanja.
- Osvježavanje cijena (samo stock.txt) više ne briše upozorenje o CNET datotekama.

### Pauza
- Pauza zaustavlja uvoz na sljedećem proizvodu, a red fotografija na sljedećem retku. Ranije je posao u tijeku završavao svoj korak.
- Obavijest na stranici pauziranog dobavljača kaže stvarno stanje: trgovina se ne mijenja, a spremanje i priprema kataloga rade.

### Pravila proizvoda
- „Poveži cijenu i zalihu” vrijedi i za varijacije: upisuju se samo cijena i zaliha.
- Uz „Preskoči nove proizvode bez fotografije” Connect ne objavljuje ponovno skicu bez ijedne fotografije kad se zaliha vrati. Objavljeni proizvodi se ne mijenjaju zato što nemaju fotografiju. Bez tog pravila vrijedi V1.

### Pregled dobavljača
- Tablica proizvoda ima stupac „Dodan / ažuriran”: datum i vrijeme zadnjeg upisa proizvoda u trgovinu (vremenska zona trgovine).

## 2.1.3 (pripremljeno 17. 12. 2026., nije objavljeno)

Popravci nakon prve nadogradnje klijenta (Techmall): veza koja zapne nakon prijenosa, ALSO SCI i čekanje regulatora, te nova pauza dobavljača. Sve iz 2.1.2 ostaje. Bez nove sheme, bez ponovne migracije.

### Pauza dobavljača (novo pravilo, svi dobavljači)
- Ručna pauza zaustavlja samo upis u trgovinu. Proizvodi, ponude, cijene, zalihe, statusi i fotografije ostaju točno kakvi jesu: bez označavanja „nije na stanju”, skica, smeća ili brisanja.
- Dok je dobavljač pauziran, veza, provjera, pristupni podaci, katalog, cijene i zalihe pripremaju se lokalno po rasporedu (kroz regulator). Kategorije, polja, marže, PDV i raspored mogu se mijenjati i spremati.
- Pauza tijekom uvoza zaustavlja ga nakon koraka u tijeku. Ponovni izračun cijena i red fotografija preskaču pauziranog dobavljača.
- Kod proizvoda s više dobavljača pauza sama ne mijenja pobjednika: zadnja ponuda pauziranog dobavljača ostaje kakva jest.
- „Nastavi rad” pokreće jedan uvoz sa spremljenim mapiranjem i pripremljenim katalogom te cijene po pravilima spremljenima tijekom pauze. Ponovljeni klik ne stvara drugi uvoz.
- Pravilo „Kad plan ne pokriva dobavljača” (Postavke → Proizvodi) vrijedi samo kad licenca ima manje mjesta nego dobavljača.

### Veza nakon prijenosa i nadogradnje
- Veza koju stari poslužitelj ostavi u stanju „provjera” ili „neuspjelo” na trgovini se ponovno provjerava sa spremljenim pristupnim podacima. Pauza i regulator se poštuju, bez ponovnog povezivanja i mapiranja.
- Provjera bez pripadajućeg posla dobiva svoj posao. Povezana veza bez lokalnog kataloga dobiva preuzimanje kataloga. Oboje se provjerava pri svakom pokretanju rasporeda.
- Neuspjela provjera zbog dobavljača ili mreže ponavlja se nakon sat vremena. Odbijena prijava, kriva datoteka ili ključ poslužitelja čekaju radnju trgovca.
- Nadogradnja s 2.1.2 sama popravlja vezu koju je 2.1.2 zaustavio zbog ALSO SCI odgovora 403.

### ALSO
- SCI (tehnički listovi) je dodatni izvor: njegova greška više ne ruši vezu. Katalog, cijene i zalihe rade, a specifikacije čekaju. Zapis u logu je „Dio veze nije dostupan”.
- HTTP 403 nije dokaz krivog SCI broja (ALSO tako odgovara i poslužitelju kojem ne dopušta pristup). Poruka navodi oba uzroka, a SCI se ne zaključava kao odbijena prijava.
- Već spremljene specifikacije, ACF polja i fotografije ostaju kad SCI nije dostupan.
- Preuzeti XML katalog ponovno se koristi samo ako je svjež i istog računa (broj kupca). Nedovršena datoteka (`.part`) nikad se ne koristi.

### Regulator i čekanje
- Uklonjena lažna poruka „60 min”. Čekanje uvijek navodi stvarni razlog i sat sljedećeg pokušaja: interval dobavljača, poziv u tijeku, licenca ili prijenos. Posao se nastavlja sam, bez ponovnog klika.
- Nove pristupne podatke spremljene tijekom intervala dobavljača trgovina sprema i provjerava na kraju intervala. Veza se više ne označava kao neuspjela.
- Ponovljeni „Poveži” s istom prijavom ne pokreće novu provjeru ni dodatno preuzimanje.
- Uvoz koji čeka katalog prikazuje razlog i sljedeći pokušaj, bez trake napretka. Ne provjerava se svakih 60 s. Nedostajući posao kataloga se zakazuje, a uvoz se nastavlja čim je katalog spreman.
- Uzrok koji traži trgovca (odbijena prijava, plan) završava uvoz s jasnom porukom umjesto beskonačnog čekanja.

### Sučelje i log
- Kartica Cijene odmah prikazuje spremljene vrijednosti dobavljača (marža, minimalna zarada, PDV, zaokruživanje), i prije učitavanja kataloga. Postavke nikad ne izgledaju kao vrijednosti dobavljača.
- Novi zapisi u logu: Provjera veze, Dio veze nije dostupan, Katalog zakazan, Uvoz čeka katalog (jednom po promjeni razloga). U logu su i „Veza provjerena” i „Katalog osvježen”.
- SCSS: `assets/css/_sync-progress.scss` (`.is-waiting`); kompajlira se `assets/css/admin.scss` → `admin.css`.

## 2.1.2 (pripremljeno 17. 12. 2026., nije objavljeno)

Sigurna nadogradnja V1 0.5.24 → 2.1.2 kroz WordPress (učitavanje ZIP-a, „Zamijeni postojeće”): bez ponovnog povezivanja, izvoza ili ponovnog mapiranja. Sve iz 2.1.1 ostaje. Bez nove sheme.

### Prijenos sa starog poslužitelja
- Nepotpun izvoz (nepoznat dobavljač, bez pristupnih podataka, spremljene postavke bez mapiranja ili kategorija, dobavljač iz V1 kojeg izvoz nema) se ne prenosi. Prijenos čeka, a sinkronizacija stoji.
- **Prva sinkronizacija nakon prijenosa:** provjerava sve povezane proizvode prema novom lokalnom katalogu. Proizvodi koje bi uklonila (nema ih u katalogu ili odabiru) čekaju.
  - Trajno brisanje (pravilo „Trajno obriši”) uvijek čeka potvrdu, bez obzira na broj.
  - Ostalo do 3 proizvoda ili 1 % veza ide prema pravilima trgovine. Više od toga čeka potvrdu.
  - Potvrda: obavijest na stranici dobavljača s gumbom „Potvrdi uklanjanje” (samo administrator) i zapis u logu.
  - Potvrda vrijedi samo za pravila uz koja je dana. Promijenjeno pravilo traži novu potvrdu.
  - Prije izvršenja svaki se proizvod ponovno provjerava u katalogu. Uklanja se samo ako i dalje vrijedi isti razlog i isti ishod.
  - Uklanjanje nađeno nakon potvrde čeka svoju potvrdu.
  - Uklanjanje ponude sa zajedničkog proizvoda također čeka.
  - Pauza dobavljača se ne mijenja.
- Uvoz čeka dok lokalni katalog prenesenog dobavljača nije jednom cijeli pročitan. Prazan katalog više ne može značiti da su svi proizvodi nestali.
- ALSO: preneseno mapiranje „Slike” zadržava značenje starog poslužitelja: CNET galerija, a slika iz kataloga samo kad galerije nema. Nove V2 veze i mapiranja se ne mijenjaju.
- ALSO: dok sFTP prvi put ne odgovori (nema ranije kopije), katalog se ne prihvaća bez zalihe, slika i opisa. Postojeće fotografije i podaci ostaju, a osvježavanje se ponavlja.

### Proizvodi „Poveži cijenu i zalihu”
- Proizvod trgovine preuzet tim pravilom u V1 ostaje „samo cijena i zaliha” i nakon nadogradnje (V1 ga je označavao s `1`, a provjeravao samo `yes`). Naziv, opisi, slike i kategorije trgovine se ne prepisuju. Okvir na stranici proizvoda prikazuje oznaku.

### Nedovršene veze
- Popis prikazuje i veze kojima povezivanje nije uspjelo. Takva veza ne zauzima mjesto licence.
- Radnje po stanju:
  - povezivanje u tijeku: „Otkaži povezivanje”;
  - neuspjelo: „Pokušaj ponovno”, „Uredi podatke”, „Ukloni vezu”;
  - povezano, a nije postavljeno: „Nastavi”, „Ukloni vezu”.
- Ponovni pokušaj ide kroz regulator.

### Povezivanje
- Dok dobavljač ne odgovara, čarobnjak prikazuje obavijest s vremenom sljedećeg pokušaja umjesto zaslona čekanja. Stranicu se smije napustiti.
- Tehnički podaci su u zatvorenom dijelu obavijesti, uz gumb „Kopiraj”.
- Transport, TLS, certifikati, rokovi i regulator nisu mijenjani.

### Mapiranje
- Odredišta WooCommercea su grupirana:
  - Polja proizvoda;
  - Atributi;
  - dodatak po stvarnom nazivu (YITH Brands; ACF, odnosno ACF PRO);
  - Taksonomije;
  - Prilagođena polja.
- Grupe su u jednom bloku, isto u čarobnjaku i na stranici Polja. Ključevi mapiranja i prava se ne mijenjaju.

## 2.1.1 (pripremljeno 17. 12. 2026., nije objavljeno)

Nalazi prvog pilota na shop.code.hr i završne izmjene prije 2.1.1. Shema 25.

### Fotografije
- Red fotografija radi i izvan wp-admina (WP-Cron, ruta buđenja, Action Scheduler): potrebne WordPressove funkcije učitavaju se same.
- Prekinuto preuzimanje (PHP greška) ostavlja red netaknut. Novi pokušaj je za 5 min. Problem „Fotografije se ne preuzimaju” vidi se na Pregledu i u logu (`images.error` / `images.ok`) dok jedno izvršavanje ne prođe.
- **Oporavak neuspjelih fotografija:** fotografija koja nakon 3 pokušaja nije preuzeta ne ostaje trajno neuspjela.
  - Privremena greška (istek, 5xx, neispravna datoteka): ponovni pokušaj nakon 6 h, 1 dana, 3 dana, zatim jednom tjedno. Svaki krug je jedan zahtjev.
  - 404/410: novi upit tek nakon 30 dana.
  - Svaki pokušaj ide kroz regulator i poštuje Retry-After. Dedup je po URL-u i SHA-256.
  - Postojeća fotografija ostaje dok nova nije preuzeta i spremljena.
  - Oznaka `_cbc_photo_lost` na proizvodu (`gone:` / `failed:` + vrijeme) briše se kad stigne zadnja fotografija.
- Nadogradnja: proizvodi čiju je fotografiju 2.1.0 odustao jednom se ponovno upisuju pri sljedećoj sinkronizaciji. Fotografije se tako vraćaju u red. Ostali proizvodi se ne diraju.

### Detalji artikla (MICROLINE ItemData, ALSO SCI)
- Detalji se traže samo kad mapiranje uzima specifikacije ili polja detalja, i samo za proizvode u trgovini sa sadržajem tog dobavljača. Ne traže se za zaključane proizvode, proizvode „samo cijene” ni proizvode u smeću.
- Uvoz koji stvori proizvode odmah stavlja u red jedan posao detalja. Prazan odgovor ne briše spremljene detalje. Cijene i zalihe nikad ne traže detalje.
- Spremljeni detalji osvježavaju se nakon 30 dana (prije 7), svaki artikl na svoj dan unutar sljedećih 7 dana. Novi artikli idu prvi, a svako četvrto mjesto pripada najstarijem zastarjelom artiklu, pa novi proizvodi ne blokiraju osvježavanje. Artikl bez odgovora ponovno se traži za 1 dan.

### Sučelje
- Kartica napretka prikazuje samo uvoz u trgovinu (uvoz ili cijene i zalihe). Katalog, detalji i fotografije ne prikazuju zasebnu karticu, a „Dovršeno” se ne prikazuje dok rade.

### Dijagnostika (MSAN pilot)
- Svaki poziv dobavljaču bilježi tehničke podatke zadnjeg pokušaja: fazu, cURL/HTTP kod, kratku poruku bez tajni i trajanje. Ti se podaci prikazuju u porukama čarobnjaka i logu. Poruka čekanja daje stvarno vrijeme sljedećeg pokušaja.

### Verzija
- `CBC_VERSION` 2.1.1: preglednik ponovno učitava JS i CSS administracije.

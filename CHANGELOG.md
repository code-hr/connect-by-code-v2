# Connect by CODE. — promjene

## 2.1.7 (21. 12. 2026., razvoj zaključen; objavu radi vlasnik)

### Mapiranje
- Nijedno mapiranje više nije zaključano (i SKU, naziv i cijena kod MICROLINE, ASBIS, MSAN i ALSO). „Vrati preporučeno mapiranje” vraća preporuku; sprema se tek na „Spremi”.
- Spremanje ne traži nijedno polje. Novi proizvod nastaje samo uz SKU, naziv i valjanu cijenu (vrijedi za sve dobavljače). Bez toga se ažuriraju samo proizvodi koji su već u trgovini; čarobnjak navodi što nedostaje.
- Nabavna cijena se zasad preuzima samo iz polja cijene dobavljača, jer ga osvježava i cjenik (šire u 2.1.8).
- WooCommerce SKU je zasebno mapiranje. Identitet proizvoda ostaje šifra dobavljača (vlastiti dobavljač: polje prvog spremanja, `identity`), pa promjena SKU-a više ne preimenuje redove kataloga.
- Novi SKU vrijedi za nove proizvode. Proizvodi u trgovini ga dobivaju tek nakon pregleda (promjene, sudari, prazne vrijednosti) i potvrde administratora. Potvrda mijenja samo SKU, u pozadini: fotografije, opisi, nazivi, kategorije i ostali sadržaj se ne prepisuju. Sudar se ponovno provjerava pri svakom upisu. SKU koji već ima drugi proizvod se ne mijenja i zapisuje se u log.

### Zaliha (svi dobavljači)
- Odredišta „Količina zalihe” i „Status zalihe”, zasebno ili zajedno. Zaliha smije ostati i nemapirana (tada se ne upisuje). Obavijest na kartici Polja kaže koje ponašanje vrijedi i jesu li pravila preporučena ili prilagođena.
- **Uklonjeno odredište „Zaliha (dosadašnje ponašanje)”** (iz izbornika, registra odredišta, preporuka, provjere spremanja i pozadinske obrade), zajedno s postavkom „Zaliha” u Postavkama i prekidačem „Uvozi zalihe” u čarobnjaku, koji su služili samo njemu. API ga odbija.
- **Ponovno mapiranje nakon nadogradnje:** spremljeno mapiranje koje još šalje polje na uklonjeno odredište ne pretvara se samo. Kartica Polja prikazuje obavijest i polje kao nemapirano. Dok trgovac ne spremi novo mapiranje (Količina, Status ili bez zalihe), Connect ne mijenja nijedan proizvod tog dobavljača: proizvode, količine, cijene, fotografije, statuse ni veze. Katalog se i dalje osvježava, a ništa se ne skriva (nije pauza paketa). Spremanje radi i dok je dobavljač ručno pauziran; tada se upisi rade nakon „Nastavi rad”, inače odmah (samo cijena i zaliha).
- Preporuke Quick Connecta: MSAN Dostupnost → Status zalihe (0 nema, 1–4 na zalihi, ostalo bez promjene; nikad komadi); MICROLINE Zaliha → Količina i Status zalihe (−1 = po narudžbi); ASBIS Zaliha → Količina zalihe; ALSO Status → Status zalihe („Raspoloživo”, „Na upit”). Količinu iz stock.txt ALSO trgovina mapira sama.
- Količina zalihe: veća od 0 je na zalihi, 0 ili manje nije (negativno se upisuje kao 0). Prazna ili neispravna vrijednost nikad nije 0 i ne mijenja proizvod.
- Bez poznate zalihe (nemapirana zaliha ili nepoznata vrijednost) pravila skrivanja ne mijenjaju objavu proizvoda: skriven zbog zalihe ostaje skriven, objavljen ostaje objavljen. Vrijedi za sve dobavljače (prije samo MSAN).
- Kod više ponuda samo potvrđena zaliha vrijedi kao zaliha, za sve dobavljače: ponuda bez mapirane ili s nepoznatom zalihom nikad ne pobjeđuje ponudu sa zalihom (najjeftinija, najskuplja i najveća zaliha). Bez ijedne potvrđene zalihe odlučuje cijena. Nemapirana zaliha znači samo da se zaliha ne upisuje.
- Usklađivanje odabira (prolaz kroz popis šifri) ne stvara nove proizvode koje postavke uvoza isključuju („preskoči bez zalihe”, „na upit”), ni kad zaliha nije mapirana.
- Pravila zalihe vrijede za sve dobavljače i čitaju stvarna izvorna polja, i iz više izvora:
  - brojčane usporedbe, raspone, tekstualne usporedbe i popise vrijednosti;
  - uvjete unutar pravila spojene s I, a pravila međusobno s ILI;
  - prvo ispunjeno pravilo odlučuje, inače vrijedi zadani rezultat (Na zalihi, Nema na zalihi, Po narudžbi ili Bez promjene).
- Nepoznata, prazna ili neispravna vrijednost nikad ne zadovoljava uvjet i ne mijenja zalihu ni objavu proizvoda. Stvarna nula i poznata vrijednost bez odgovarajućeg pravila su poznate vrijednosti.
- Količina zalihe: WooCommerce vodi stvarne komade dobavljača. Lokalne prodaje ostaju dok dobavljač javlja istu količinu.
- Oba odredišta zajedno:
  - komadi odlučuju je li proizvod na zalihi;
  - pravilo samo dopušta narudžbu proizvoda bez komada, i to samo uz uključen „uvoz artikala na upit”;
  - upravljanje količinom ostaje uključeno.
  - Connect vraća samo dopuštenje narudžbe koje je sam dao.
- Samo status: proizvod kojem trgovina ili drugi dobavljač vodi količinu zadržava količinu i lokalne prodaje (kao MSAN u 2.1.6).
- Promjena pravila preračunava lokalni katalog bez poziva dobavljaču. Preračun se nastavlja nakon prekida, a uvoz za to vrijeme čeka, pa nikad ne miješa stara i nova pravila. Zatim se ponovno upisuju samo cijena i zaliha. Spremanje radi i dok je dobavljač pauziran.
- Shema 27: dva prazna stupca kataloga i oznaka preračuna. Nadogradnja ne mijenja proizvode, mapiranja ni hasheve.
- Jedan rezultat zalihe za sve odluke: odabir proizvoda i kategorija, brojači dostupnih artikala (kategorije, marke, katalog), početni uvoz, redovno ažuriranje cijena i zaliha, „Preskoči bez zalihe”, uvoz artikala na upit, odabir pobjedničke ponude te skrivanje i ponovna objava.
- Količina s pravilom „Bez promjene”: poznata pozitivna količina znači „na zalihi”, pa se novi proizvod uvozi prema postavkama trgovine. Nepoznata količina nikad nije zaliha.
- Cjenik koji promijeni samo polje koje pravilo čita prepoznaje se u redovnom osvježavanju cijena i zaliha. Stariji katalog ne prepisuje vrijednosti novijeg cjenika.
- Brojači se osvježavaju nakon preračuna pravila i nakon cjenika koji promijeni zalihu.
- Kod više ponuda dobavljač s količinom zadržava vođenu količinu i lokalne prodaje i kad njegova ponuda pobijedi ili se zaliha vraća.
- Bez mapirane zalihe odabir i brojači čitaju stupce dobavljača kao u 2.1.6; zaliha proizvoda se ne mijenja.
- Uređivač pravila (zupčanik uz „Status zalihe”): svaki uvjet je jedan redak (izvorno polje, operator, vrijednost, rezultat). „I” dodaje uvjet u isto pravilo, „Dodaj grupu pravila” dodaje novo pravilo (ILI). Redoslijed pravila se mijenja strelicama; odlučuje prvo ispunjeno. Operator i unos prate vrstu podatka (broj, tekst, raspon, više vrijednosti). Na kraju se bira rezultat za poznate vrijednosti bez pravila; nepoznato ostaje „Bez promjene”.
- Pregled iz lokalnog kataloga, istim pravilima kao sinkronizacija: stvarne vrijednosti s brojem artikala i dobivenim statusom, zbroj (na zalihi, nema, po narudžbi, bez promjene), očekivane promjene proizvoda u trgovini, proturječja količine i statusa te neispravne količine. Djelomičan pregled (vremensko ograničenje) i više od 300 vrijednosti jasno su označeni. Pregled i odustajanje ništa ne spremaju; pravila se spremaju tek sa „Spremi”.
- MICROLINE, ASBIS, MSAN i ALSO imaju preporučena pravila (MICROLINE −1 = po narudžbi, MSAN 1–4 na zalihi i 0 nema, ALSO „Raspoloživo” / „Na upit”), koja se mogu urediti ili vratiti. Pravila čitaju izvornu vrijednost cjenika, pa MICROLINE −1 ostaje −1.
- Nakon spremanja kartica Polja prikazuje lokalni preračun i kad će se promjene upisati u WooCommerce (odmah nakon preračuna ili nakon nastavka rada pauziranog dobavljača).

### Fotografije: stvarni i interni 404 (svi dobavljači)
- Samo stvarni HTTP 404 dobavljača znači da fotografija ne postoji (sljedeći pokušaj za 30 dana).
- Kad adresa više nije u aktualnom katalogu (promijenjena adresa, proizvod izvan kataloga ili odabira, promijenjeno mapiranje), zahtjev za tu fotografiju se odmah odbacuje, bez čekanja i bez oznake izgubljene fotografije. Fotografije koje proizvod prikazuje ostaju, galerija se samo dopunjuje. Aktualnu adresu donosi sljedeći upis sadržaja.
- Nepovezan dobavljač i ostale interne greške su privremene greške s uobičajenim ponovnim pokušajima.

### Objava novih proizvoda nakon glavne fotografije (svi dobavljači)
- Uz „Preskoči nove proizvode bez fotografije” novi proizvod s mapiranom fotografijom nastaje kao skica koja čeka glavnu fotografiju i objavljuje se čim se fotografija spremi u medijateku. Prije objave ponovno se provjeravaju zaliha, cijena, licenca, odabir kategorija, pauza dobavljača i postojeće zaštite. Galerija ne odgađa objavu.
- Uvoz i preuzimanje fotografija se izmjenjuju: korak uvoza novih proizvoda nakon 20 s ustupa red fotografijama, pa se prvi proizvodi objavljuju dok uvoz još traje. Prolaz cijena i zaliha ima prednost kao i prije. Nema paralelnih zahtjeva istom hostu.
- Red fotografija ima tri razine (glavne fotografije proizvoda koji čekaju objavu, ostale glavne fotografije, galerije i ponovni pokušaji) i čita se kroz indeks umjesto sortiranja cijele tablice (150 000 redaka: 77 ms → 0,1 ms).
- Kartica napretka prikazuje „Pripremljeno”, „Čeka fotografiju” i „Objavljeno”.
- Objavljeni proizvodi, ručne skice, zaključani proizvodi i proizvodi „samo cijene i zalihe” se ne mijenjaju. Nadogradnja ne pokreće preuzimanje fotografija.
- Ako je pravilo isključeno, novi proizvodi se objavljuju odmah, kao i prije.
- Glavna fotografija novog proizvoda koji čeka objavu, a dobavljač je nema (stvarni HTTP 404), traži se ponovno 1, 3 i 7 dana nakon prvog 404, zatim svakih 30 dana. Ostale fotografije koje ne postoje i dalje svakih 30 dana.
- Objava i upis istog proizvoda (uvoz, prolaz cijena, povrat zalihe, promjena pobjedničke ponude kod više dobavljača) ne mogu se preklopiti: odluka o objavi uvijek čita stanje nakon zadnjeg upisa.
- Proizvod koji je dobio fotografiju, ali se tada nije smio objaviti (licenca istekla ili uklonjena, pauza, proizvod zauzet drugim upisom), objavljuje se sam pri sljedećoj provjeri nakon što prepreka nestane, i kad se podaci dobavljača ne promijene.

### Fotografije: 404 više ne zaustavlja host (svi dobavljači, MSAN)
- Fotografija koje nema kod dobavljača (404 ili nedopušteno preusmjeravanje) odgađa samo svoj zahtjev. Prije je kod MSAN-a (fotografije s certifikatom) svaki takav 404 produljivao čekanje za sve fotografije istog poslužitelja (nakon šest uzastopnih oko 16 min). 429, Retry-After, privremeni 5xx i greške prijenosa i dalje zadržavaju poslužitelj.

### Nepročitani izvori (svi dobavljači)
- Proizvod stvoren dok izvor nije bio pročitan u cijelosti (npr. samo s glavnom fotografijom jer je galerija bila nepoznata) dobiva galeriju i ostale podatke tog izvora čim se izvor ponovno pročita, i kad se sadržaj kataloga nije promijenio. Spremaju se samo proizvodi kojima se nešto stvarno promijenilo.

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

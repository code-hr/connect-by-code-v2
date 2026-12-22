# Connect by CODE. — promjene

## 2.1.8 (u razvoju; objavu radi vlasnik)

### Izvorna polja dobavljača (svi dobavljači)
- Kartica Polja prikazuje samo stvarna izvorna polja dobavljača, svako sa svojim izvornim nazivom, izvorom i vlastitim primjerom vrijednosti. Polja istog naziva iz različitih izvora su zasebna.
- Connect više ne prikazuje kao izvorno polje ključ koji sam puni iz više polja (prvo jedno, a ako je prazno, drugo). Svako od tih polja je zaseban redak, a preporuka ide na prvo. Promjena se odnosi na Naziv (ALSO, ASBIS, MICROLINE) te na ASBIS Kratki opis, Brend, EAN i Jamstvo. Nove preporuke:
  - ALSO: Opis → Naziv;
  - ASBIS: DESCRIPTION → Naziv i Kratki opis (cijeli tekst, bez skraćivanja do zareza), Vendor → Brend, EAN iz cjenika → GTIN;
  - MICROLINE: katalog `name` → Naziv.
- Jedinica istog polja ostaje dio polja (MICROLINE jamstvo s `warranty/@uom`).
- ALSO: „Status” (XML katalog) i „AvailableQuantity” (stock.txt) su dva zasebna polja. Status ima tekstualni primjer i preporuku Status zalihe. AvailableQuantity ima brojčani primjer, bez preporuke. Mapiraju se neovisno. Artikl kojeg nema u stock.txt ima nepoznatu količinu, nikad 0.
- Spremljena mapiranja se ne mijenjaju:
  - mapiranje na spojeni ključ iz starije verzije radi kao dosad i označeno je oznakom „Spojeno: provjeri”, s opisom koja polja čita, dok trgovac ne odabere izvorno polje i ne spremi;
  - spremljeni Status zalihe čija pravila čitaju izvorni Status prikazuje se na tom polju.
- Marže po brendu, popis brendova za marže i spajanje ponuda po EAN-u čitaju polje mapirano na Brend ili EAN. Bez mapiranja i za staro spojeno mapiranje vrijedi dosadašnja vrijednost.
- Redak „Spojeno: provjeri” služi samo za prijelaz na izvorna polja: nudi samo spremljeno odredište ili „Ne uvozi” (tada nestaje), a pravila zalihe ga ne nude. Poslužitelj prihvaća nepromijenjeno spremanje i uklanjanje, a novo ili drugo odredište na takvom ključu odbija.
- **Vlastiti dobavljač, polje istog naziva u katalogu i cjeniku:** to su dva polja (Katalog i Cjenik), svako s vlastitim primjerom. Mapiranje, pravila zalihe, pregled pravila, puni uvoz i sinkronizacija cijena i zaliha čitaju samo odabrani izvor. Vrijednost iz cjenika nikad ne zamjenjuje kataloško polje samo zbog istog naziva, a nedostupan cjenik ne prebacuje čitanje na katalog (ni obrnuto). To vrijedi za količinu, status zalihe i cijenu.
  - Postojeće mapiranje takvog polja (zaliha ili cijena) radi kao dosad, tj. čita cjenik, dok trgovac ne potvrdi izvor. Kartica Polja prikazuje obavijest „Potvrdi izvor polja”. Spremanje je potvrda: redak Kataloga čita katalog, a za cjenik se mapira redak tog polja u Cjeniku.
- Nadogradnja ne mijenja proizvode, mapiranja, zalihe ni fotografije i ne pokreće uvoz. Bez nove sheme.

### Atributi (svi dobavljači)
- Grupa „Atributi” na kartici Polja nudi samo „Atribut proizvoda” i „Atributi iz specifikacija”; popis globalnih atributa WooCommercea više se ne nudi.
- „Atribut proizvoda”: naziv polja postaje naziv atributa, a vrijednost polja vrijednost atributa (npr. Color: Black, Memory: 16 GB). Više polja smije na to odredište; svako je zaseban atribut proizvoda, bez stvaranja globalnih taksonomija. Naziv se mijenja zupčanikom uz mapiranje; izvorni ključ ostaje.
- Dva polja istog naziva atributa se ne spajaju: čarobnjak i poslužitelj odbijaju spremanje uz poruku.
- Connect zamjenjuje i uklanja samo atribute koje je sam dodao (`_cbc_attribute_keys`); ručni atributi trgovine i atributi iz specifikacija ostaju.
- Spremljena mapiranja na globalne atribute rade kao dosad i prikazuju se, ali se ne pretvaraju.

### Čarobnjak vlastitog dobavljača
- Novi redoslijed: Odabir dobavljača, Povezivanje, Polja, Kategorije, Marža po brendu. Spremanje je na zadnjem koraku. Quick Connect je nepromijenjen.
- Uklonjen je prozor „Ključevi kataloga”. Nakon povezivanja katalog se odmah priprema, a čarobnjak vodi na Polja. Brend i zaliha mapiraju se samo na kartici Polja.
- Kartica Kategorije ima izbornik „Izvor kategorija” (polje kataloga ili „Bez kategorija”). Promjena ponovno čita već preuzete datoteke, bez novog zahtjeva dobavljaču, i traži potvrdu kad su kategorije već odabrane.
- Marža po brendu prikazuje brendove iz polja mapiranog na Brend. Bez tog mapiranja korak se preskače.

### Izvori vlastitog dobavljača
- Vlastiti dobavljač može imati proizvoljan broj izvora (datoteka). Svaki izvor ima naziv, način povezivanja (adresa, adresa s certifikatom, FTP/FTPS/SFTP), vlastite ili tuđe pristupne podatke („Isti kao izvor …”) i raspored osvježavanja (s katalogom ili s cijenama i zalihom).
- Na kartici Povezivanje i u čarobnjaku izvori su kompaktan popis u kartici: vrsta izvora, naziv, oznaka „Glavni izvor”, sigurni sažetak adrese (naziv datoteke i poslužitelj, nikad pristupni podaci ni upit), stanje (Nije postavljeno, Spremno za provjeru, Provjera u tijeku, Povezano, Greška, Potrebno odabrati ključeve) te radnje Provjeri, Uredi i Ukloni. „Povezano” se prikazuje tek nakon uspješne provjere na poslužitelju.
- „Dodaj izvor podataka” i Uredi otvaraju prozor izvora (naziv, osvježavanje, pristupni podaci, način veze, adresa, prijava, ključevi povezivanja) s kompaktnim izbornicima umjesto velikih kartica. „Spremi izvor” mijenja samo popis; vezu i dalje sprema „Poveži” ili „Spremi”. „Odustani” vraća izvor kakav je bio.
- Svaki izvor ima trajnu oznaku neovisnu o nazivu. Preimenovanje ne mijenja polja, mapiranja ni pravila i ne traži novu provjeru veze.
- Polja svakog dodatnog izvora prikazuju se pod njegovim nazivom. Polje istog naziva iz drugog izvora je zasebno polje.
- Izvor koji se ne može preuzeti ili povezati ne ruši osvježavanje: njegova polja su nepoznata (nikad prazna ni 0), a ostali izvori rade.
- Izvor s rasporedom cijena i zaliha preuzima se u prolazu cijena. Ostali izvori preuzimaju se samo s katalogom.
- Promjena izvora za polje istog naziva (katalog ili drugi izvor) sprema se samo uz potvrdu u prozoru koji navodi polje, dosadašnji i novi izvor. Spremanje drugih postavki ne potvrđuje promjenu.
- Postojeći vlastiti dobavljači (katalog i cjenik) rade bez pretvorbe: ista polja, mapiranja, pravila, ključevi spajanja i pristupni podaci. Novi oblik upisuje se tek kad trgovac spremi vezu.
- Lozinke, tokeni, certifikati i adrese s pristupnim podacima ne vraćaju se u obrazac: prazno polje pri uređivanju čuva spremljenu vrijednost.

### Preuzimanje izvora vlastitog dobavljača
- HTTP i HTTPS izvori: HTTP adresu Connect prvo otvara preko HTTPS-a (isti poslužitelj, putanja i parametri, i pristup iz adrese), pa trgovac ne mora ispravljati adresu koju je dobio od dobavljača. Poslužitelj bez HTTPS-a zapamti se na dan.
- Preusmjeravanja se prate do 3 puta, svako odredište uz iste provjere adrese (javna adresa, bez prijave u adresi). Nikad s HTTPS-a na HTTP; pristupni podaci nikad na drugi poslužitelj; pri prelasku na HTTPS istog poslužitelja zadržavaju se putanja i parametri. Parser dobiva samo konačni uspješni odgovor, nikad tijelo preusmjeravanja.
- Dobavljač samo s HTTP-om: izvor bez prijave radi uz upozorenje „Nešifrirana veza”; izvor s prijavom (ključ u adresi, korisnik i lozinka, ključ u zaglavlju) ne šalje se dok trgovac u izvoru za „Nešifrirani HTTP” ne odabere „Dopusti”. HTTP adresa s prijavom više se ne odbija pri spremanju.
- „Zadržan je zadnji ispravan katalog” prikazuje se samo kad prethodni katalog postoji; kod prvog povezivanja poruka to više ne tvrdi.

### Povezivanje zapisa vlastitog dobavljača
- Za svaki dodatni izvor trgovac bira polje glavnog izvora i polje izvora po kojima se zapisi povezuju („Prema prijedlogu” ili odabrano polje), u obrascu izvora na čarobnjaku i na kartici Povezivanje. Šifre se uspoređuju kao tekst (vodeće nule ostaju, `000101` nije `101`).
- Connect predlaže ključ prema stvarnim vrijednostima. Izvor koji se može povezati na više jednakovrijednih načina ostaje nepovezan dok trgovac ne odabere ključeve; njegova polja su do tada nepoznata. Odabir ključeva slaže katalog iz spremljenih datoteka, bez novog preuzimanja.
- Izvor s više redaka po proizvodu daje sve retke: fotografije prema mapiranju (polje na „Slika proizvoda” daje samo prvu kao glavnu; „Galerija proizvoda” sve redom u galeriju, bez glavne fotografije; nemapirana polja ništa), specifikacije (naziv i vrijednost iz svakog retka), oznake, atributi i ostala polja s više vrijednosti. Nikad se ne zadržava samo zadnji redak.
- Novi proizvod čija se kategorija ne može odrediti (različite kategorije u više redaka) ne ulazi u trgovinu ni uz aktivan odabir kategorija; postojeći zadržava svoju kategoriju.
- Polje s jednom vrijednošću (cijena, zaliha, naziv, brend, EAN, opis, kategorija…) s različitim vrijednostima u više redaka se ne upisuje: trgovina zadržava dosadašnju vrijednost, a kartica Polja prikazuje obavijest s poljima i brojem proizvoda.
- Gumb „Provjeri” uz izvor ponovno preuzima i provjerava samo taj izvor (kroz regulator, u pozadini) i prikazuje njegov status. Promjena adrese ili prijave jednog izvora preuzima samo taj izvor. Provjera ne pokreće uvoz i ne mijenja proizvode; nove vrijednosti upisuje sljedeća redovna sinkronizacija.
- „Isti kao izvor” nudi samo raniji izvor s vlastitom prijavom (bez kružnih i neispravnih veza). Uklanjanje izvora čiju prijavu koriste drugi traži potvrdu, a ti izvori zadržavaju kopiju prijave.
- Polja „Dodatna šifra” i „Putanja tablice”, koja nijedan dio Connecta nije koristio, više se ne prikazuju vlastitom dobavljaču; spremljene vrijednosti ostaju.

### Cijene (svi dobavljači)
- Tri odvojena odredišta cijene u istom registru za Quick Connect i vlastite dobavljače: **Nabavna cijena** (kao dosad: marže po kategoriji, brendu i artiklu, minimalna zarada, PDV pravila cijena i zaokruživanje), **Prodajna cijena** i **Akcijska cijena**. Preporuke Quick Connecta se ne mijenjaju; nova odredišta trgovac bira sam.
- **Prodajna cijena** dobavljača upisuje se kakva jest: bez marže i minimalne zarade, zaokruživanje samo kad ga trgovac odabere. Kad je mapirana, ona odlučuje cijenu (obavijest na kartici Polja); nabavna se i dalje čuva, ali se ne koristi, ni dok je prodajna nepoznata.
- **PDV prodajne i akcijske cijene:** zupčanik uz polje otvara postavke („Cijena izvora uključuje PDV” ili „bez PDV-a”, zaokruživanje). Uz uključene poreze WooCommercea vrijedi osnovna stopa porezne klase proizvoda (neoporezivi bez poreza), a cijena se sprema s porezom ili bez njega kako trgovina upisuje cijene. Uz isključene poreze vrijedi stopa PDV-a iz pravila cijena. PDV se nikad ne dodaje ni ne oduzima dvaput. Promjena postavki preračunava cijene iz spremljenih ponuda, bez zahtjeva dobavljaču.
- **Akcijska cijena:** upisuje se samo kad je niža od redovne cijene. Connect pamti akciju koju je sam upisao (`_cbc_sale_applied`) i uklanja samo nju, i to samo kad dobavljač potvrdi kraj (prazno ili 0) ili akcija više nije niža od redovne. Akcija trgovine (druga vrijednost, vlastiti datumi) i akcija koju je trgovina promijenila se ne diraju. Nedostupan izvor ili neispravna vrijednost ne mijenja ništa.
- Prazna, nedostupna, neispravna ili negativna cijena nikad nije 0: proizvod zadržava dosadašnju cijenu i ne prelazi na drugu cijenu. Novi proizvod uz mapiranu prodajnu cijenu nastaje samo s valjanom prodajnom cijenom.
- Cijene se čitaju iz točno mapiranog izvora i polja u prvom uvozu, prolazu cijena i zaliha, promjeni pobjednika i preračunu nakon promjene postavki.
- **Nabavna cijena iz bilo kojeg izvornog polja** i kod Quick Connect dobavljača (npr. MSAN ProductListPrice umjesto preporučenog ProductPartnerPrice). Preporuka ostaje preporuka. Polje iz izvora koji prolaz cijena ne čita označeno je satom („Osvježava se s katalogom”); nikad se ne zamjenjuje drugim poljem cjenika. Spremljena mapiranja rade kao prije.
- **PDV nabavne cijene:** zupčanik uz Nabavnu cijenu nudi „Kao dosad” (zadano, nadogradnja ništa ne mijenja), „Ne uključuje PDV” i „Uključuje PDV”. Uz izbor trgovca marža se računa na neto, a PDV jednom: uz poreze WooCommercea prema poreznoj klasi proizvoda i načinu upisa cijena (bez dvostrukog PDV-a), bez njih prema pravilima cijena.
- **Pobjednik:** dok svi dobavljači proizvoda koriste nabavnu cijenu, pravila su ista. Čim jedan koristi prodajnu cijenu, uspoređuju se izračunate redovne cijene svih ponuda. Potvrđena zaliha ostaje prva; ponuda bez poznate cijene ne pobjeđuje na cijeni, a pobjednik bez poznate cijene ne mijenja cijenu proizvoda.
- Nadogradnja (shema 29) samo dodaje prazne stupce; spremljena mapiranja, cijene, hashevi i proizvodi ostaju nepromijenjeni, bez uvoza.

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

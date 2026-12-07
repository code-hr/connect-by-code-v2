# ALSO — analiza stvarnih izvora veze 23887

Izvor su lokalne datoteke veze 23887. Nisu ponovno preuzimane. Zipovi više nisu spremljeni kao zip: na disku su raspakirani tekstovi. U izvještaju je zato naveden i udaljeni naziv i lokalni naziv.

URL-ovi su skraćeni na host i vrstu datoteke. Parametri nisu ispisani. U `DatasheetUrl` datoteka doslovno sadrži znakove `<SCI>`, ne razriješenu tajnu.

U sedam datoteka ima **52 stupca**, plus atribut korijena XML-a `ItemsCollected`. Raniji broj 50 nije broj stupaca u datotekama: CNet proizvodna datoteka ima `CategoryText1`, `CategoryText2` i `CategoryText3`, tri odvojena stupca.

## 1. Datoteke

| Udaljeni naziv | Lokalni naziv | Bajti | Zapisi | Jedinstveni ključ | Namjena |
|---|---|---:|---:|---:|---|
| XML katalog | `also-catalog.xml` | 9.953.379 | 11.491 proizvoda | 11.491 `BrojArtikla` | Cijena, naziv, EAN, status, jedna slika, tri razine kategorije |
| `stock.txt` | `also-stock.txt` | 463.934 | 12.341 | 12.341 `ProductID` | Količina i sljedeća najavljena količina |
| `apoc-en.txt` | `also-apoc-en.txt` | 38.284 | 806 | 806 `CategoryIDN` | Englesko stablo kategorija |
| `apoc-hr.txt` | `also-apoc-hr.txt` | 37.435 | 806 | 806 `CategoryIDN` | Hrvatski nazivi istog stabla |
| `cnet-product-en.txt.zip` | `also-product.txt` | 4.076.910 | 11.248 | 11.248 `ProductID` | Specifikacijski naziv, tri razine kategorije, veza na tekst, tehnički list, jedna slika |
| `cnet-text-en.txt.zip` | `also-text.txt` | 4.203.553 | 7.283 | 7.283 `ID` | Marketinški tekst |
| `cnet-resource-en.txt.zip` | `also-resource.txt` | 37.146.326 | 253.011 | 11.640 `ProductID` | Fotografije u više veličina i PDF dokumenti |

Sve tekstne datoteke su TSV: prvi red je zaglavlje, separator je tabulator, tekst je pod navodnicima. XML je UTF-8. Korijen je `RecroKatalog`, atribut `ItemsCollected="11491"`. Svaki proizvod je element `viewCustomerDiscount` s ravnim potelementima. Nema atributa na potelementima. `ItemsCollected` jednak je broju elemenata.

## 2. Svih 52 polja

Prazno znači da element ili stupac postoji, ali je vrijednost prazna. Gdje datoteka ne definira šifru, to je navedeno i značenje nije dodano.

### XML katalog

Prisutno na svih 11.491 proizvoda, osim gdje je naveden broj praznih.

| Naziv polja | Tip | Stvarni primjer | Značenje | Moguća namjena u WooCommerceu |
|---|---|---|---|---|
| `BrojArtikla` | tekst, jedinstven | `1007881` | ALSO-ov broj artikla. Nema duplikata. | SKU i ključ prema ostalim datotekama |
| `EAN_Code` | tekst | `848412012699` | Barkod. Prazno 1.405. Duljine: 13 znamenki 5.471, 12 znamenki 4.250, ostalo kraće od 12. | EAN, samo kad vrijednost postoji |
| `Klasifikacija` | tekst | `C6035A`, `DES-1008D/E`, `C13S041068` | Kratka šifra na svakom proizvodu. Datoteka ne opisuje šifrarnik. | Šifra proizvođača ili klasifikacije, kao meta |
| `Proizvodjac` | tekst | `D-LINK`; za artikl `1007881` vrijednost je `BMG` | Vrijednost iz ovog polja. Prazno na 1 proizvodu. Na papiru čiji naziv počinje s HP vrijednost nije HP. Datoteka ne objašnjava šifru `BMG`. | Brend, uz provjeru da nije isto što i riječ u nazivu |
| `Naziv` | tekst | `D-LINK DES-1008D/E 8xRJ45 Switch` | Kraći naziv. Popunjen na svim zapisima. | Naziv proizvoda |
| `Opis` | tekst | `D-LINK DES-1008D/E 8xRJ45 10/100 unmanaged 8port Switch` | Dulji jednoredni naziv, ne HTML. Popunjen na svim zapisima. | Kratki opis ili alternativni naziv |
| `ListPrice` | decimalni broj s točkom | `10.3` | Iznos uz `NetoPrice`. Prazno ili nula na dijelu zapisa, vidi odjeljak o cijenama. | Usporedna cijena samo ako se razlikuje od nabavne |
| `Rabat` | decimalni broj | `0.000` na svih 11.491 | U ovom izvatku nema druge vrijednosti. | Nema opažene namjene dok su sve vrijednosti nula |
| `WebNarudzba` | decimalni broj | `0.000` na svih 11.491 | U ovom izvatku nema druge vrijednosti. | Nema opažene namjene dok su sve vrijednosti nula |
| `NetoPrice` | decimalni broj s točkom | `10.3` | Iznos uz `ListPrice`. Najčešće mu je jednak. | Nabavna cijena |
| `Status` | tekst, dvije vrijednosti | `Raspoloživo` 1.227; `Na upit` 10.264 | Oznaka dostupnosti, bez količine. | Status zalihe, uz količinu iz `stock.txt` |
| `image` | URL | host `cdn.cs.1worldsync.com`, nastavak `.jpg` | Jedna slika. Prazno 802. | Glavna slika samo kao rezervni izvor; često je to srednja veličina |
| `WEB_NadGrupa` | tekst | `Network & Smart Home` | Prva razina kategorije. Prazno 10. | Tekst kategorije, prije prevođenja |
| `WEB_Grupa` | tekst | `Network` | Druga razina. Prazno 10. | Tekst kategorije |
| `WEB_Podgrupa` | tekst | `Switch - Unmanaged` | Treća razina. Prazno 11. | Tekst kategorije, list |
| `Garantni_rok` | cijeli broj ili prazno | `24`, `36`, `12`, `60`, `99` | Broj na 9.096 zapisa, prazno 2.395. Datoteka ne navodi jedinicu. Vrijednost `99` stoji 33 puta i nije objašnjena. | Garancija, ako se jedinica potvrdi izvan ove datoteke |

Sve vrijednosti `Garantni_rok`: `24` 3.545, `36` 2.426, prazno 2.395, `12` 2.091, `60` 808, `30` 100, `10` 43, `99` 33, `6` 13, `72` 10, `90` 9, `3` 6, `62` 5, `48` 5, `1` 2.

Atribut `ItemsCollected` nije polje proizvoda. Vrijednost `11491` broji elemente kataloga.

### stock.txt

| Naziv polja | Tip | Stvarni primjer | Značenje | Moguća namjena u WooCommerceu |
|---|---|---|---|---|
| `ProductID` | tekst, jedinstven | `1007881` | Isti niz znakova kao `BrojArtikla` kad zapis postoji u obje datoteke. | Samo povezivanje |
| `AvailableQuantity` | cijeli broj 0–10 | `5` | Jedina brojčana količina. Nema decimala ni riječi. Nema vrijednosti iznad 10. Datoteka nema legendu. | Količina na zalihi |
| `AvailableNextDate` | `YYYYMMDD` ili `0` | `20261222` | 40 različitih vrijednosti. Najčešće su datumi nakon `20261207`. Na 68 redaka vrijednost je prazna ili `0`. | Meta o sljedećem dolasku, ne trenutna zaliha |
| `AvailableNextQuantity` | cijeli broj 0–10 | `10` uz datum `20261215` | Najavljena količina, iste brojčane granice. 256 redaka ima trenutnu količinu 0 i sljedeću količinu veću od 0. | Meta, ne trenutna zaliha |
| `AvailabilityDate` | `YYYYMMDD` | `20261207` na svih 12.341 | Jedan datum cijele datoteke. | Datum izvatka, ne datum proizvoda |
| `AvailabilityTime` | šest znamenki | `134400` 4.975, `134357` 4.753, `134402` 2.579 | Osam vrijednosti. Tri nose 12.307 od 12.341 redaka i međusobno su udaljene nekoliko sekundi. Datoteka ne definira značenje dalje od naziva stupca. | Nije pouzdano polje proizvoda |

Raspodjela `AvailableQuantity` u cijelom `stock.txt`: `0` 10.923, `1` 203, `2` 150, `3` 105, `4` 98, `5` 86, `6` 48, `7` 39, `8` 49, `9` 45, `10` 595.

### apoc-en.txt i apoc-hr.txt

Stupci su isti. Svaki `CategoryIDN` postoji točno jednom u svakoj datoteci. Par je 806 prema 806, bez retka koji postoji samo u jednom jeziku.

| Naziv polja | Tip | Stvarni primjer | Značenje | Moguća namjena u WooCommerceu |
|---|---|---|---|---|
| `Language` | tekst | `EN` u engleskoj, `HR` u hrvatskoj datoteci | Konstanta datoteke. | Nije polje proizvoda |
| `CategoryIDN` | tekst | `13533` | Numerički identifikator čvora. Ključ između jezika. | Samo povezivanje |
| `ParentCategoryIDN` | tekst | `13150`; prazno samo na korijenu | Roditelj. Svi roditelji postoje. Nema cikličkog prekida u provjeri roditelja. | Gradnja stabla |
| `CategoryID` | tekst | `X14011002` | Šifra putanje. Razina 0 je `X`, razina 1 `X14`, razina 2 `X14011`, razina 3 `X14011002`. | Samo povezivanje i redoslijed |
| `CategoryLevel` | cijeli broj 0–3 | `3` | Dubina. Engleski i hrvatski imaju isti broj po razini: 1, 21, 142, 642. | Dubina kategorije |
| `CategoryText` | tekst | EN `Large Format Papers`, HR `Papiri Velikog Formata` | Naziv čvora. Na 672 od 806 parova tekst se razlikuje. Na 134 para tekst je isti, uključujući korijen `X-Class`. | Naziv Woo kategorije; za prikaz hrvatski red istog `CategoryIDN` |

`CategoryID`, `ParentCategoryIDN` i `CategoryLevel` engleskog i hrvatskog para se ne razlikuju. Razlikuje se `CategoryText`, i `Language`.

27 engleskih naziva nije jedinstveno: ti nazivi pokrivaju 55 redaka od 806. Zato sam naziv nije dovoljan ključ. Podudaranje mora ići od roditelja prema djetetu.

### cnet-product, lokalno `also-product.txt`

| Naziv polja | Tip | Stvarni primjer | Značenje | Moguća namjena u WooCommerceu |
|---|---|---|---|---|
| `ProductID` | tekst, jedinstven | `1007881` | Isti niz kao `BrojArtikla` kad oba zapisa postoje. | Samo povezivanje |
| `CategoryText1` | tekst | `Print, Scan & Supplies` | Prva razina, engleski. Popunjeno na svih 11.248. | Tekst kategorije |
| `CategoryText2` | tekst | `Supplies - Paper` | Druga razina. Popunjeno na svim recima. | Tekst kategorije |
| `CategoryText3` | tekst | `Large Format Papers` | Treća razina. Popunjeno na svim recima. | Tekst lista |
| `Description` | tekst | `HP Bright White Inkjet Paper - Matte - bright white - Roll A1 …` | Jednoredni specifikacijski naziv, bez HTML-a u pregledanim zapisima. | Kratki opis |
| `MarketingTextID` | tekst | `1001273098` | Pokazivač na `also-text.txt` stupac `ID`. Prazno 1.575. | Samo povezivanje |
| `DatasheetUrl` | URL predložak | `https://cby.also.com/cop/product/1007881/<SCI>/datasheet.do` | Predložak tehničkog lista. Znakovi `<SCI>` stoje u datoteci. Nema praznih vrijednosti. Ova sedam datoteka ne sadrže sadržaj tog lista. | Poveznica na dokument, ne tablica specifikacija |
| `StandardImage` | URL | host `actebis-images.com`, nastavak `.jpg` | Točno jedna slika po retku, na svih 11.248. Ni jedan `URI` iz resursa nije jednak ovom URL-u. Širina nije u datoteci. | Glavna fotografija, jedan URL bez duplikata veličina |

### cnet-text, lokalno `also-text.txt`

| Naziv polja | Tip | Stvarni primjer | Značenje | Moguća namjena u WooCommerceu |
|---|---|---|---|---|
| `ID` | tekst, jedinstven | `1001273098` | Cilj `MarketingTextID`. | Samo povezivanje |
| `Text` | HTML tekst | `An inkjet paper so white… <br/>` | Duljina od 29 do 4.040 bajtova, prosjek 565. | Dugi opis |

7.121 različitih `MarketingTextID` ima tekst. 162 tekstova nema nijedan proizvod. 9.673 proizvoda ima ID, a jedinstvenih ID-eva je 7.121, pa više proizvoda dijeli isti tekst.

### cnet-resource, lokalno `also-resource.txt`

| Naziv polja | Tip | Stvarni primjer | Značenje | Moguća namjena u WooCommerceu |
|---|---|---|---|---|
| `ProductID` | tekst | `1007881` | Veza na artikl. Jedan artikl ima više redaka. | Samo povezivanje |
| `ResourceID` | tekst | `10041968887` | Identifikator jednog retka, dakle jedne datoteke. | Samo povezivanje |
| `Description` | tekst | `Product shot Front`, `Data Sheet` | 81 različitih vrijednosti. Uz MIME razlikuje fotografiju od dokumenta. Prazno na 3.228 redaka. | Odabir kadra ili vrste dokumenta |
| `URI` | URL | `cdn.cs.1worldsync.com` `.jpg` ili `.pdf`; 83 PDF-a na `www.also.com` | Adresa datoteke. Nema praznih. | Slika ili dokument |
| `MimeType` | tekst | `image/jpeg` 250.573; `application/pdf` 2.438 | Točno dvije vrijednosti. | Filtar fotografija i dokumenata |
| `ImageID` | tekst | `11934720` | Zajednički identifikator istih kadrova različitih veličina. Na PDF-ovima je prazan. | Grupiranje duplikata veličine |
| `Width` | cijeli broj ili prazno | `2400`, `640`, `75` | Širina u pikselima. Prazno na 2.725 redaka. | Odabir najveće verzije |
| `Height` | cijeli broj ili prazno | `1800`, `480`, `75` | Visina. Prazno uz praznu širinu. | Omjer, ne zasebna fotografija |

Najčešće dimenzije, broj redaka: `200x150` 37.701, `75x75` 37.701, `400x300` 37.151, `640x480` 33.631, `800x600` 32.274, `1024x768` 29.114, `1200x900` 27.115, `2400x1800` 15.599, bez dimenzija 2.725.

## 3. Povezivanje

Odnosi su provjereni jednakošću vrijednosti.

| Odnos | Kardinalnost | Provjera |
|---|---|---|
| `BrojArtikla` = `ProductID` u `stock.txt` | 1:1 kad oba postoje | 11.432 zajednička, 59 samo u XML-u, 909 samo u zalihi. Nema duplikata ključa ni u jednoj datoteci. |
| `BrojArtikla` = `ProductID` u CNet proizvodu | 1:1 kad oba postoje | 10.684 zajednička, 807 samo u XML-u, 564 samo u CNet proizvodu. |
| `BrojArtikla` = `ProductID` u resursima | 1:N | 10.962 XML proizvoda ima bar jedan resurs. 529 XML proizvoda nema resurs. 678 proizvoda resursa nije u XML-u. |
| `CategoryIDN` EN = `CategoryIDN` HR | 1:1 | 806 parova, nula viška na bilo kojoj strani. `CategoryID`, roditelj i razina se podudaraju. |
| `ParentCategoryIDN` → `CategoryIDN` | N:1 | Svako dijete ima postojećeg roditelja, osim korijena `13045`. |
| `MarketingTextID` = `ID` teksta | N:1 | Svih 7.121 upotrijebljenih ID-eva ima tekst. Više proizvoda dijeli isti ID. |
| `ImageID` → retci resursa | 1:N | 31.336 vrijednosti `ImageID`. Svaka ima najmanje dvije širine. Nijedna nema samo jednu širinu. |
| `ResourceID` | 1 redak | Jedna datoteka, jedna veličina ili jedan PDF. |
| `StandardImage` = `URI` | nema podudaranja | 0 redaka. |
| XML `image` = `URI` istog proizvoda | 1:1 kad se URL podudara | 8.952 od 10.689 popunjenih XML slika. |
| `DatasheetUrl` | nema cilja u ovih sedam datoteka | Predložak URL-a, nije stupac druge lokalne datoteke. |
| Tri teksta kategorije → stablo | N proizvoda : 1 čvor | Proizvod nema `CategoryID`. Veza je tekstom, uz roditelja. |

```mermaid
flowchart LR
    xml["XML katalog<br/>BrojArtikla"]
    stock["stock.txt<br/>ProductID"]
    prod["CNet proizvod<br/>ProductID"]
    text["CNet tekst<br/>ID"]
    res["CNet resursi<br/>ProductID"]
    en["apoc-en<br/>CategoryIDN"]
    hr["apoc-hr<br/>CategoryIDN"]

    xml -->|"1:1 BrojArtikla = ProductID"| stock
    xml -->|"1:1 BrojArtikla = ProductID"| prod
    xml -->|"1:N BrojArtikla = ProductID"| res
    prod -->|"N:1 MarketingTextID = ID"| text
    prod -->|"tekst 1-2-3, uz roditelja"| en
    xml -->|"WEB_NadGrupa, WEB_Grupa, WEB_Podgrupa"| en
    en -->|"1:1 CategoryIDN"| hr
    en -->|"N:1 ParentCategoryIDN"| en
```

Na 10.684 proizvoda koji imaju i XML i CNet proizvod, sva tri CNet teksta nađu se u engleskom stablu ako se traže redom od roditelja. To vrijedi za sva tri nivoa, 10.684 od 10.684.

Isti par datoteka ima i izravan tekstualni spoj XML-a i CNet-a: sva tri nivoa jednaka na 9.912 od 10.684. `WEB_NadGrupa` = `CategoryText1` na 10.110, `WEB_Grupa` = `CategoryText2` na 10.022, `WEB_Podgrupa` = `CategoryText3` na 9.954.

Kad se razlikuju, list nije isti. Artikl `1013446`: XML `Large Format Papers`, CNet `Office & Photo Papers`. Artikl `1298373`: XML `Inks & Ink Printheads`, CNet `LFP Maintenance & Cleaning Kits`. To su različite klasifikacije, ne dva naziva istog čvora.

## 4. Fotografije i dokumenti

`MimeType` ima točno dvije vrijednosti.

| MimeType | Redaka |
|---|---:|
| `image/jpeg` | 250.573 |
| `application/pdf` | 2.438 |

PDF opisi, svi pronađeni:

| Opis | PDF redaka |
|---|---:|
| Data Sheet | 956 |
| User Manual | 705 |
| Quick Start Guide | 694 |
| HP Poly Headset Model Selection Guide | 30 |
| HP Poly Mission Comparison Guide | 15 |
| Lenovo Docking Solutions Overview | 10 |
| HP USB-C Display Guide 25 26 | 10 |
| HP USB-C Displays 2024 2025 Benchmark | 4 |
| HP USB-C Display Matrix 2024 | 4 |
| Lenovo Webcam Overview | 2 |
| HP Poly Headset SKU Selection Guide | 2 |
| HP Poly Headset SKU Selection Guide EN NEW | 2 |
| HP USB-C display matrix 2024 | 2 |
| HP Smart Tank 580 PDF specifikacija | 1 |
| Data sheet - Vero MST Dock M33 - 100 W | 1 |

Zbroj je 2.438. Nema trećeg MIME tipa. 2.355 PDF-ova je na `cdn.cs.1worldsync.com`, 83 na `www.also.com`.

Fotografije su svi `image/jpeg` retci: 250.573. Jedinstvenih kadrova, mjereno po `ImageID`, ima 31.336. Proizvoda u datoteci resursa ima 11.640: 5.587 s više `ImageID`, 6.048 s jednim `ImageID`, 5 bez ijednog JPEG-a. PDF ima 1.445 proizvoda.

Svaki `ImageID` ima više širina. Raspodjela broja širina po `ImageID`: 2 širine 421, 3 širine 1.639, 4 širine 1.049, 5 širina 2.350, 6 širina 1.885, 7 širina 10.412, 8 širina 13.580. Ista fotografija je zato više redaka, s različitim `ResourceID` i `URI`, a istim `ImageID` i istim `Description`.

Najveći broj JPEG redaka jednog proizvoda je 176. To nisu 176 različitih kadrova.

XML `image` koji se podudara s `URI` istog proizvoda: 8.952. Od tih podudaranja 8.181 ima širinu 640, 735 širinu 400, 36 nema širinu. Nijedno podudaranje nije 1200 ni 2400. Samo 1.350 tih podudaranja jest najveća širina svojeg `ImageID`. 7.566 nije. Najčešći opis podudarenog retka je `Product shot Front`, 3.019, ali to nije pravilo: slijede bočni kut, pakiranje i lifestyle.

`StandardImage` je drugi URL, uvijek `actebis-images.com` i `.jpg`. Jednakost s bilo kojim `URI` je 0. Datoteka ne sadrži njegovu širinu.

Pouzdan odabir iz ovih datoteka, bez spajanja različitih pravila u jedan URL:

- Glavna fotografija bez duplikata veličina: `StandardImage`, jedan URL po CNet proizvodu. Za 807 XML proizvoda bez CNet retka ostaje XML `image`.
- Galerija iz resursa: samo `image/jpeg`, jedna adresa po `ImageID`, ona s najvećom `Width`. Time ispadaju 75, 200 i ostale manje kopije istog kadra.
- PDF ne ulazi u galeriju: `MimeType` je `application/pdf`, `ImageID` je prazan, širina je prazna.
- XML `image` nije pouzdan izbor najveće fotografije. U ovoj datoteci je to najčešće širina 640.

## 5. Cijene i dostupnost

`NetoPrice` i `ListPrice` su jednaki na 11.392 proizvoda. `NetoPrice` je manji na 23, veći na 21. Oba su nula na 55. `Rabat` je `0.000` i na tim recima, pa razlika nije zapisana u `Rabat`.

Primjeri razlike, svi `Na upit` i količina 0: `1453437` list 32.50 neto 34.11; `1511986` list 30.00 neto 29.15; `1629182` list 35.00 neto 34.11.

`Status` i `AvailableQuantity` na 11.432 proizvoda koji imaju oba zapisa:

| Status | Količina 0 | Količina 1–9 | Količina 10 | Nema retka zalihe |
|---|---:|---:|---:|---:|
| `Raspoloživo` | 5 | 681 | 540 | 1 |
| `Na upit` | 10.204 | 1 | 1 | 58 |

`Raspoloživo` ima 1.221 proizvod s količinom od 1 do 10. `Na upit` ima količinu 0 na 10.204 proizvoda. Neslaganja su 5 + 2 na spojenim recima.

Brojčana količina postoji samo u `AvailableQuantity`. `Status` nema broj komada. Maksimalna opažena količina je 10, a 540 raspoloživih proizvoda stoji točno na 10. Datoteka nema tekst koji bi rekao da 10 znači „10 ili više”. Zato se 10 ovdje bilježi kao vrijednost 10, ne kao šifra.

`AvailableNextQuantity` je druga količina, uz datum. Nije trenutno stanje. Na artiklu `1017537` trenutno je 4, a sljedeće je 10 dana `20261215`.

Najpotpunija brojčana dostupnost je `AvailableQuantity` spojen po `BrojArtikla`. `Status` je zasebna oznaka s dvije vrijednosti i na 11.425 od 11.432 spojenih proizvoda prati to je li količina nula ili nije.

## 6. Kategorije

Stablo ima korijen i tri razine ispod njega. `CategoryLevel` 0 je jedan čvor, `13045`, šifra `X`, tekst `X-Class` na oba jezika, bez roditelja. Zatim 21 čvor razine 1, 142 razine 2 i 642 razine 3.

Proizvod ne nosi `CategoryID`. Nosi tri engleska teksta. U XML-u su to `WEB_NadGrupa`, `WEB_Grupa`, `WEB_Podgrupa`. U CNet proizvodu `CategoryText1`, `CategoryText2`, `CategoryText3`. Hrvatski naziv je `CategoryText` retka iz `apoc-hr.txt` s istim `CategoryIDN`.

Primjer artikla `1007881`. XML i CNet imaju isti put.

| Razina | CategoryIDN | CategoryID | Roditelj | Engleski | Hrvatski |
|---|---|---|---|---|---|
| 0 | 13045 | X | | X-Class | X-Class |
| 1 | 13059 | X14 | 13045 | Print, Scan & Supplies | Ispis, Skeniranje i Potrošni materijal |
| 2 | 13150 | X14011 | 13059 | Supplies - Paper | Potrošni materijal - Papiri |
| 3 | 13533 | X14011002 | 13150 | Large Format Papers | Papiri Velikog Formata |

Hrvatski list ovog proizvoda je `Papiri Velikog Formata`. Traženje ide redom: razina 1 po tekstu, zatim dijete tog `CategoryIDN` za razinu 2, zatim dijete za razinu 3. Samo po tekstu lista nije dovoljno jer 27 naziva nije jedinstveno.

Kad se XML put i CNet put razlikuju, hrvatski naziv ovisi o tome koji se put odabere. Na `1013446` XML vodi u `Large Format Papers`, a CNet u `Office & Photo Papers`.

## 7. Tri proizvoda

Zapisi nisu miješani. URL je skraćen na host.

### 1007881

XML:

- `BrojArtikla` 1007881
- `EAN_Code` 848412012699
- `Klasifikacija` C6035A
- `Proizvodjac` BMG
- `Naziv` HP paper bright white 610mm 45,7m 90g/m
- `Opis` HP Bright White Inkjet Paper Roll A1 24inch 61.0cm x 45.7m 90g/m2
- `ListPrice` 16.9, `NetoPrice` 16.9, `Rabat` 0.000, `WebNarudzba` 0.000
- `Status` Raspoloživo
- `image` `cdn.cs.1worldsync.com` `.jpg`
- kategorija Print, Scan & Supplies / Supplies - Paper / Large Format Papers
- `Garantni_rok` prazan

Zaliha: količina 5, sljedeći datum 20261222, sljedeća količina 0, datum izvatka 20261207, vrijeme 134357.

CNet proizvod: iste tri kategorije. Opis: HP Bright White Inkjet Paper - Matte - bright white - Roll A1 (61.0 cm x 45.7 m) - 90 g/m² - 1 roll(s) paper - for DesignJet 11X, 45XX, T1100, T1120, T120, T1200, T1300, T2300, T520, T790, Z5200, Z6200. `MarketingTextID` 1001273098. `StandardImage` `actebis-images.com` `.jpg`. Tehnički list je predložak na `cby.also.com` s `<SCI>`.

Tekst `1001273098`: An inkjet paper so white, color graphics pop off the page. Specially formulated to enhance the output of color inkjet printers, helping them produce bolder, brighter colors that resist smearing, even when exposed to water drips. HP Bright White Inkjet Paper is engineered to produce superior, smear-resistant color images that reflect your best efforts.

Hrvatski list: Papiri Velikog Formata. Puna putanja je u tablici iz odjeljka 6.

Resursi, 12 redaka, 3 grupe:

| Vrsta | Opis | ImageID | Veličine |
|---|---|---|---|
| application/pdf | Data Sheet | prazan | bez dimenzija, 1 datoteka |
| image/jpeg | Package view Right-angle | 11934720 | 75, 200, 400, 640, 800, 1024, 1200, 2400 |
| image/jpeg | Package view Front | 9433279 | 75, 200, 400 |

Objedinjeno: jedan artikl 1007881, nabavna 16.9, na zalihi 5, status raspoloživ, hrvatska kategorija Papiri Velikog Formata, dugi opis je gornji engleski tekst, glavna CNet slika je `StandardImage`, galerija su najveće verzije dva `ImageID` (2400 i 400), dokument je jedan PDF Data Sheet. Garancija u XML-u nema vrijednost. Specifikacije kao parovi naziv/vrijednost nisu u ovim datotekama.

### 1017537

XML:

- `BrojArtikla` 1017537
- `EAN_Code` 848412013641
- `Klasifikacija` Q1396A
- `Proizvodjac` BMG
- `Naziv` HP paper bond universal 24inch 45,7m 80g
- `Opis` HP Universal Bond Bright white Paper Roll A1 24inch 61.0cm x 45.7m 80g/m2
- `ListPrice` 12.15, `NetoPrice` 12.15, `Rabat` 0.000, `WebNarudzba` 0.000
- `Status` Raspoloživo
- `image` `cdn.cs.1worldsync.com` `.jpg`
- ista kategorija kao 1007881
- `Garantni_rok` prazan

Zaliha: količina 4, sljedeći datum 20261215, sljedeća količina 10, datum izvatka 20261207, vrijeme 134357.

CNet opis: HP Universal - Wood fibre - matte - 4.2 mil - bright white - Roll A1 (61.0 cm x 45.7 m) - 80 g/m² - 21 lbs - 1 roll(s) bond paper - for DesignJet 45XX, T1100, T1120, T120, T1200, T1300, T1500, T2300, T520, T920, Z2600, Z… `MarketingTextID` 1001264223. `StandardImage` `actebis-images.com` `.jpg`.

Tekst `1001264223`: HP Universal Bond Paper features industry-leading whiteness, sharp black text, crisp line resolution and high-contrast color. HP Universal Bond Paper is the economical choice for technical draft and proofing applications that demand precision and clarity and enables you to produce more economically while still ensuring HP quality.

Resursi, 17 redaka, 3 grupe:

| Vrsta | Opis | ImageID | Veličine |
|---|---|---|---|
| application/pdf | Data Sheet | prazan | 2 datoteke, bez dimenzija |
| image/jpeg | Package view Right-angle | 12437345 | 75 do 2400, osam širina |
| image/jpeg | Product shot Left-angle | 6010976 | 75 do 1200, sedam širina |

Objedinjeno: artikl 1017537, cijena 12.15, trenutno 4 komada, najavljeno 10 na datum 20261215. Hrvatska kategorija ista kao kod 1007881. Dva PDF-a nose isti opis Data Sheet i dva različita `ResourceID`. Galerija bez duplikata veličine ima dva kadra.

### 1008949

XML:

- `BrojArtikla` 1008949
- `EAN_Code` 790069217715
- `Klasifikacija` DES-1008D/E
- `Proizvodjac` D-LINK
- `Naziv` D-LINK DES-1008D/E 8xRJ45 Switch
- `Opis` D-LINK DES-1008D/E 8xRJ45 10/100 unmanaged 8port Switch
- `ListPrice` 10.3, `NetoPrice` 10.3, `Rabat` 0.000, `WebNarudzba` 0.000
- `Status` Na upit
- `image` `cdn.cs.1worldsync.com` `.jpg`
- Network & Smart Home / Network / Switch - Unmanaged
- `Garantni_rok` 24

Zaliha: količina 0, sljedeći datum 20261229, sljedeća količina 0, datum izvatka 20261207, vrijeme 134357.

CNet: iste tri kategorije. Opis: D-Link DES 1008D - Switch - unmanaged - 8 x 10/100 - desktop. `MarketingTextID` 1001264592. `StandardImage` `actebis-images.com` `.jpg`.

Tekst počinje: This compact palm-sized switch is designed for the home and small offices. It provides 8 10/100Mbps ports to connect to 8 workstations and servers.

Engleski čvorovi razine 1–3 za ovaj put nisu ispisani kao zasebna tablica; tekstovi se podudaraju s XML-om, pa hrvatski naziv lista slijedi isti `CategoryIDN` postupak kao u odjeljku 6. Hrvatski par postoji za svaki engleski čvor.

Resursi, tri JPEG grupe, bez PDF-a:

| Opis | ImageID | Veličine |
|---|---|---|
| Product shot Left-angle | 15239213 | 75, 200, 400, 640, 800, 1024, 1200 |
| Product shot Front | 15238969 | 75, 200, 400, 640, 800, 1024, 1200 |
| Product shot Top | 15238985 | 75, 200, 400, 640, 800, 1024, 1200 |

Objedinjeno: artikl 1008949, cijena 10.3, količina 0, status na upit, garancija zapisana kao 24, proizvođač D-LINK. Tri različita kadra, svaki u sedam veličina. Glavna slika iz `StandardImage` nije nijedan od tih `URI`. Dokumenta u resursima nema. Tehnički list i dalje postoji samo kao URL predložak.

## 8. Preporučeno mapiranje

Ovo ne mijenja spremljeno mapiranje. Predložak slijedi ono što je u datotekama.

| Odredište | Izvor i polje | Razlog |
|---|---|---|
| SKU | XML `BrojArtikla` | Jedinstven na 11.491 proizvoda i jednak `ProductID` u ostalim datotekama. |
| Naziv | XML `Naziv` | Popunjen na svakom XML proizvodu i kraći je od `Opis`. |
| Nabavna cijena | XML `NetoPrice` | Novčani iznos na svakom proizvodu. `ListPrice` mu je jednak na 11.392 od 11.491. |
| EAN | XML `EAN_Code` | Jedino barkod polje. Prazno na 1.405 proizvoda; ti ostaju bez EAN-a. |
| Brend | XML `Proizvodjac` | Jedino polje proizvođača. Na dijelu zapisa nije ista riječ kao početak naziva. |
| Garancija | XML `Garantni_rok` | Jedino takvo polje. Prazno na 2.395. Jedinica nije u datoteci. |
| Dostupnost | `stock.txt` `AvailableQuantity` | Jedina brojčana količina. `Status` je oznaka, ne broj komada. |
| Kategorije | XML tri `WEB_*` teksta, pa `apoc-hr.txt` `CategoryText` istog `CategoryIDN` | XML pokriva gotovo sve proizvode. Hrvatski naziv stoji u paru po `CategoryIDN`. CNet put se na 772 proizvoda ne poklapa s XML putem, pa se ne miješa u isti lanac. |
| Kratki opis | XML `Opis` | Jedan red na svakom proizvodu. CNet `Description` je dulji specifikacijski naziv i postoji na 10.684 proizvoda. |
| Dugi opis | `also-text.txt` `Text` preko `MarketingTextID` | Jedini HTML opis. Nema ga 1.575 CNet proizvoda i 807 XML proizvoda bez CNet retka. |
| Glavna fotografija | CNet `StandardImage`, inače XML `image` | Jedan URL po proizvodu. Nije kopija veličina iz resursa. |
| Galerija | resurs `URI` gdje je `image/jpeg`, najveća `Width` po `ImageID` | Tako ostaje jedan kadar, bez 75 i 200 kopija i bez PDF-a. |
| Specifikacije | nema polja u ovih sedam datoteka | Nema parova naziv/vrijednost. `DatasheetUrl` i PDF nisu raspakirane specifikacije. |
| Tehnički dokumenti | resurs `URI` gdje je `application/pdf` | 2.438 datoteka, opisi Data Sheet, User Manual, Quick Start Guide i ostali iz tablice. `DatasheetUrl` je dodatni predložak, nije lokalni PDF. |
| Usporedna cijena | XML `ListPrice` samo na 44 proizvoda gdje se razlikuje od `NetoPrice` | Na ostalima je isti broj. `Rabat` tu razliku ne objašnjava. |
| Šifra uz SKU | XML `Klasifikacija` | Popunjena svugdje, drugog značenja datoteka ne daje. |
| Sljedeći dolazak | `AvailableNextDate` i `AvailableNextQuantity` | Odvojeni od trenutne količine. Na 256 redaka trenutno je 0, a sljedeća količina nije. |

Polja samo za povezivanje i obradu, ne kao samostalna Woo vrijednost: `ProductID`, `CategoryID`, `CategoryIDN`, `ParentCategoryIDN`, `CategoryLevel`, `Language`, `MarketingTextID`, `ID`, `ResourceID`, `ImageID`, `Width`, `Height`, `AvailabilityDate`, `AvailabilityTime`.

`Width` i `Height` služe odabiru najveće datoteke. `Description` uz MIME odvaja kadar od dokumenta. `Rabat` i `WebNarudzba` u ovom izvatku nemaju drugu vrijednost osim `0.000`.

## 9. Što ovaj izvadak ne sadrži

Nema tablice tehničkih specifikacija. Nema drugog MIME tipa osim JPEG i PDF. Nema objašnjenja jedinice `Garantni_rok`, šifre `BMG`, ni značenja količine 10 iznad doslovnog broja. `AvailabilityTime` nema definiciju osim naziva stupca i opažene raspodjele. CNet kategorija i XML kategorija nisu uvijek isti čvor.

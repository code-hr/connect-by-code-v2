# Pripremljena polja — implementacija

Verzije nisu mijenjane: Hub `0.0.49`, plugin `0.5.18`. Nema nove migracije baze.

## Što je već postojalo

- Webshop Fetch Agent preuzima datoteke, Hub ih analizira i gradi katalog.
- `Discover` struji XML, JSON, CSV/TSV i ZIP te cacheira descriptore uz datoteku.
- Stabilni field ID je hash izvora i putanje.
- ALSO katalog već spaja zalihu, hrvatski naziv lista i CNet tekst preko `MarketingTextID`.
- Galerija je već birala jednu širinu po `ImageID` i izostavljala PDF.
- Feed čita vrijednost iz `content` po spremljenom ključu, uključujući stariji ključ.
- Prazan popis fotografija ne briše postojeće slike. Prekidači glavne slike i galerije već su odvojeni.

## Što je nadograđeno

- Sirovi stupci se više ne slažu u jedan niz. `CategoryText1`, `CategoryText2` i `CategoryText3` ostaju tri polja.
- Uz sirova polja postoje pripremljena polja: glavna fotografija, galerija, dugi opis, trenutna dostupnost, hrvatska i engleska hijerarhija, tehnički dokumenti.
- Pripremljena vrijednost ima isti field ID u descriptoru i u `content`, pa je import feed čita kao i sirovo polje.
- Automatski prijedlog za ALSO bira ta polja i ne dira spremljenu mapu.
- Dropdown na Poljima prvo nudi polja koja odgovaraju odredištu, a ostala su iza „Prikaži sva polja”, grupirana po izvoru.
- Izvor resursa zove se CNet resursi.
- Uzorak `DatasheetUrl` ne sadrži `<SCI>` ni query.
- Hrvatsko i englesko stablo dijele identitet čvora iz engleskog puta. Odabir pripremljenog polja kategorije čita te putanje iz kataloga.
- Nedostajući redak zalihe ne postaje količina 0.
- `Relate` potvrđuje kardinalnost iz stvarnih ključeva, ne iz sličnosti naziva.

## ALSO polja

Sirova polja, 52:

| Datoteka | Broj | Stupci |
|---|---:|---|
| XML katalog | 16 | BrojArtikla, EAN_Code, Klasifikacija, Proizvodjac, Naziv, Opis, ListPrice, Rabat, WebNarudzba, NetoPrice, Status, image, WEB_NadGrupa, WEB_Grupa, WEB_Podgrupa, Garantni_rok |
| Zaliha | 6 | ProductID, AvailableQuantity, AvailableNextDate, AvailableNextQuantity, AvailabilityDate, AvailabilityTime |
| Kategorije EN | 6 | Language, CategoryIDN, ParentCategoryIDN, CategoryID, CategoryLevel, CategoryText |
| Kategorije HR | 6 | isti stupci |
| CNet proizvodi | 8 | ProductID, CategoryText1, CategoryText2, CategoryText3, Description, MarketingTextID, DatasheetUrl, StandardImage |
| CNet tekst | 2 | ID, Text |
| CNet resursi | 8 | ProductID, ResourceID, Description, URI, MimeType, ImageID, Width, Height |

`ItemsCollected` nije među njima.

Pripremljena polja, 7: Glavna fotografija, Galerija fotografija, Dugi opis, Trenutna dostupnost, Kategorije — hrvatski, Kategorije — engleski, Tehnički dokumenti.

Uz SCI i dalje postoji zasebno polje specifikacija u izvoru Tehnički listovi. Ono čeka postojeći dohvat listova i nije izvedeno iz sedam datoteka.

## Automatsko mapiranje

| Odredište | Polje |
|---|---|
| SKU | XML BrojArtikla |
| Naziv | XML Naziv |
| Nabavna cijena | XML NetoPrice |
| EAN | XML EAN_Code |
| Brend | XML Proizvodjac |
| Garancija | XML Garantni_rok |
| Dostupnost | Pripremljena trenutna dostupnost |
| Kratki opis | XML Opis |
| Dugi opis | Pripremljeni CNet tekst |
| Glavna fotografija | Pripremljena glavna fotografija |
| Galerija | Pripremljena galerija |
| Kategorije | Pripremljena hrvatska hijerarhija |
| Specifikacije | Postojeće polje tehničkih listova, kad je SCI upisan |

Jedinica garancije nije dodana. Količina 10 ostaje broj 10. `StandardImage` se ne zamjenjuje drugim kadrom: nijedan `URI` mu nije jednak, pa se ne veže na `ImageID`. XML `image` se podiže na najveću dopuštenu verziju istog kadra samo kad je rezervna glavna slika i kad se URL podudara s resursom širine 400 ili 640. Galerija tada taj kadar izostavlja. Inače galerija sadrži sve kadrove, po jedan URL, najširi do postojećeg limita 1200 px, najviše 8.

## Provjere na datotekama veze 23887

Nema novog dohvata. Obrada je `preview()` istim funkcijama koje katalog zove nakon što su datoteke na disku. Redovi u bazi nisu prepisani, jer bi osvježenje kataloga zbog isteka svježine XML-a ponovno zvalo dobavljača.

| Provjera | Rezultat |
|---|---|
| 52 sirova polja, jedinstveni ID-evi, bez `ItemsCollected` | Da. 52 sirova, 7 pripremljenih, 0 duplikata ID-a |
| `CategoryText1/2/3` odvojeno | Da |
| Tekst preko `MarketingTextID` | Da, za sva tri artikla, bez SCI u tekstu |
| Hrvatski put preko istog čvora | 1007881 i 1017537: Papiri Velikog Formata. 1008949: Mreža i Pametna Kuća > Mreža > Switch - Unmanaged |
| Galerija bez PDF-a i bez manjih kopija | 1007881: 2 kadra i 1 PDF. 1017537: 2 kadra i 2 PDF-a. 1008949: 3 kadra i 0 PDF-a |
| Glavna slika | `actebis-images.com` `.jpg` na sva tri |
| Feed ćelija sirovog i pripremljenog polja | Naziv, Opis, NetoPrice i količina vraćeni kroz `Feed::cell` |
| Nedostajuća zaliha nije 0 | Artikl 1699292 nema pripremljenu količinu, ćelija je prazna |
| Artikl kojeg nema u XML-u | 9999999 nije nastao |
| Promjena mape ne dohvaća katalog | Prijedlog mape samo čita descriptore. Tijekom provjere nije nastao fetch |
| Univerzalni spoj | Skup ključeva 1:1 je potvrđen. Jedan identifikator prema više redaka označen je 1:N. Dva JPEG-a istog ID-a i jedan PDF daju 2 kadra, veći URL i bez PDF-a |

Vrh memorije tijekom pripreme tri artikla, uz jedan prolaz kroz sve resurse, bio je 84 MB. Otkrivanje polja ostalo je na 2 MB jer ne drži retke. Oba prolaza trajala su ispod jedne sekunde na već spremljenim datotekama.

## Datoteke

Hub:

- `src/Catalog/Discover.php`
- `src/Catalog/Prepare.php`
- `src/Catalog/Relate.php`
- `src/Catalog/AutoMap.php`
- `src/Catalog/Feed.php`
- `src/Catalog/Field_Categories.php`
- `src/Suppliers/Also_Catalog.php`

Plugin:

- `includes/Suppliers/class-catalog.php`
- `assets/js/wizard.js`

SCSS nije mijenjan. Dropdown koristi postojeće klase.

## Ograničenja

- Glavna CNet slika i kadar u resursima nisu pouzdano isti URL, pa se galerija ne skraćuje za taj kadar.
- Najveća verzija kadra i dalje staje na postojećih 1200 px i na osam kadrova.
- Spremljeni retci veze 23887 u bazi još nose prethodni `content`. Novi feed nastaje kad katalog ponovno prođe obradu bez novog dohvata, odnosno dok su datoteke još svježe.
- Specifikacije i dalje dolaze iz SCI listova, ne iz sedam osnovnih datoteka.

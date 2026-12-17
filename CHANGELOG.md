# Connect by CODE. — promjene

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

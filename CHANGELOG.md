# Connect by CODE. — promjene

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

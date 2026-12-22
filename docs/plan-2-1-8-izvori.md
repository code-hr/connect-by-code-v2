# 2.1.8 — univerzalni izvori vlastitog dobavljača (tehnički plan)

Odluka vlasnika (21. 12. 2026.): puni opseg u 2.1.8 (faze A–E). Naplata i licenciranje ostaju za 2.1.9.

## Polazno stanje (analiza koda)

- Vlastiti dobavljač ima jedan način veze i jedne pristupne podatke (`Hub\Suppliers\Custom::prepare()`), dvije datoteke (`url`/`catalog_path` = katalog, `offers_url`/`offers_path` = cjenik), fiksne izvore `katalog`/`cjenik` (`Custom_Catalog::sources()`, `scan_fields()`, `with_offer()`, `offer_fields()`, `Gaps`, `Api\Catalog::twin()`), jedan par ključeva spajanja (`probe.join`, `Codes` sa stranama 0/1) i jedan redak cjenika po šifri (`Lookup`).
- `extra_code` i `sheets_path` se samo spremaju; nijedan kod ih ne čita.
- Modal „Ključevi kataloga” daje samo kategoriju, brend i stupac zalihe (`map`); šifra, naziv i cijena dolaze iz Polja (`with_saved_fields()`), identitet iz prvog spremanja (`custom_identity`). Katalog se gradi tek nakon modala.
- Stari V2 engine (do `9b384fa`, korak 8.2 `d08c310`, 8.7.7.9 `4d9009e`, 8.8.2 `c666121`, 8.8.3 `beb329a`) imao je stabilni `id` izvora uz uređivi naziv, spajanje izvora na glavni po ključu, višestruke zapise kao popise (nikad „zadnji redak pobjeđuje”), zadržavanje zadnjih valjanih vrijednosti neuspjelog izvora. Preuzimaju se ta pravila i scenariji testova, ne kod (`cbc_feed`, `Staging`, `Resolver` ne postoje).

## Model izvora (faza B)

- `credentials.sources` (JSON tekst u šifriranim pristupnim podacima, kao `map`/`probe`): popis izvora
  `{ id, name, mode (link|cert|ftp), url | host/port/path, auth…, cert…, same (id izvora čije pristupne podatke koristi), join: { main, own }, multi }`.
- **Identitet izvora** je `id`, nikad naziv. Prvi (glavni) izvor ima `id` `katalog`, preneseni cjenik `cjenik`, novi izvori `s` + 8 heks znakova. Zato preneseni dobavljači zadržavaju sve ključeve polja (`Source_Fields::id( 'cjenik', … )`), mapiranja, `stock_catalog`, `price_catalog` i pravila zalihe bez ikakve pretvorbe.
- **Prijenos (faza E):** bez posla nadogradnje. `Custom_Sources::of( $credentials )` čita `sources` ako postoje, inače ih slaže iz starih polja (`url`/`offers_url`/`catalog_path`/`offers_path`, zajednički način i prijava, `probe.join`). Sljedeće spremanje veze upisuje novi oblik. Čitanje je idempotentno, prekid ne ostavlja polustanje, ništa se ne uvozi ponovno.
- **Polja izvora:** glavni izvor kao danas (stupac pod svojim nazivom). Svaki dodatni izvor: svaki stupac pod `Source_Fields::id( id_izvora, putanja )`; običan naziv samo kad ga nijedan raniji izvor nema (pravilo `cjenik` iz 2.1.8 vrijedi za sve). Istoimena polja nikad ne zamjenjuju jedno drugo.
- **Datoteke:** `custom-<id>.body` po izvoru (`katalog` i `cjenik` zadržavaju stare nazive `custom-catalog.body`/`custom-offers.body`). Svaka datoteka je zaseban poziv kroz `Calls::run` (identitet poziva = lokacija), bez paralelnih preuzimanja.
- **Raspored (izvedeno):** izričit izbor po izvoru `every` (`catalog` | `offers`), bez zaključivanja iz mapiranja: `cjenik` zadano `offers`, ostali `catalog` (sučelje novom izvoru predlaže `offers`). Prolaz cijena preuzima samo izvore `offers` i ponovno gradi katalog iz lokalnih datoteka; stari oblik (katalog + cjenik) radi kao prije.
- **Spajanje u fazi B:** prijedlog po stvarnim vrijednostima pri provjeri veze (`probe.joins[id]`, `cjenik` = `probe.join`); spremljeni `join_main`/`join_own` imaju prednost. Odabir u sučelju u fazi C.

## Povezivanje zapisa (faza C)

- Svaki dodatni izvor spaja se samo na glavni: `join.main` (polje glavnog izvora) = `join.own` (polje izvora). Prijedlog po stvarnim vrijednostima (postojeći `Codes`/`join_pair`, poopćen na strane po izvoru), korisnik mijenja. Bez lanaca.
- **Tablica po izvoru:** `Lookup` po izvoru (ključ = vrijednost `join.own`). Izvor s više redaka po ključu (`multi`, otkriva se pri čitanju) sprema popis redaka; vrijednost polja je popis u izvornom redoslijedu (fotografije, specifikacije, kategorije), nikad zadnji redak.
- **Gradnja kataloga:** glavni izvor se čita streamingom kao danas; za svaki redak dodaju se podaci svakog dodatnog izvora (`with_offer()` poopćen u `with_sources()`), samo pod identitetom tog izvora.
- **Prolaz cijena:** preuzimaju se samo izvori po rasporedu cijena; njihove tablice se pune iznova, zatim se prolazi spremljeni katalog po serijama od 500 (`sku`, `content`) i računaju samo cijena i zaliha iz stvarno mapiranih polja (`Offer_Writer`). Ostali izvori se ne preuzimaju ni ne parsiraju.
- **Nedostupan izvor:** `Gaps::unread()` po `id` izvora: polja tog izvora su nepoznata (nikad prazna ni 0), zaliha nepoznata (nikad potvrđena), fotografije i sadržaj ostaju; ostali izvori rade.

**Provedeno (faza C, razlike od plana):** nema zasebne oznake `multi`: svaka tablica izvora čuva popis redaka, a polje dobiva popis samo kad se vrijednosti razlikuju (`cbc_many`). Polja jedne vrijednosti s popisom su nepoznata (ne upisuju se), polja koja primaju popis (fotografije, galerija, oznake, specifikacije, atributi, taksonomije) primaju sve vrijednosti. `with_offer()` je zadržao naziv. Uz to: dvojbeni izvor (više jednakovrijednih ključeva) ostaje nepovezan do odabira, provjera jednog izvora (`/sources/{id}/check`), spremanje preuzima samo promijenjene izvore (`Custom_Sources::changes()`), `extra_code`/`sheets_path` skriveni uz zadržane vrijednosti.

## Cijene (faza D)

- Odredišta: Nabavna cijena (postojeći obračun marži, minimalne zarade, PDV-a i zaokruživanja), Prodajna cijena (izravno, bez marže; uz oznaku uključuje li PDV) i Akcijska cijena (zasebno; Connect pamti vrijednost koju je sam upisao i uklanja samo nju).
- Nabavna i izravna prodajna istodobno: izričit odabir načina (bez kombiniranja).
- Postojeće trgovine: bez promjene dok trgovac ne promijeni mapiranje.

## Sučelje (faza A, za puni sustav)

- Vlastiti dobavljač: Odabir → Povezivanje → Polja → Kategorije → Marža po brendu. Quick Connect nepromijenjen.
- Bez modala „Ključevi kataloga”: nakon provjere veze katalog se gradi sam (kategorija prema prijedlogu, brend i zaliha iz Polja); izvor kategorija bira se na kartici Kategorije (lokalna ponovna gradnja iz spremljenih datoteka, bez zahtjeva dobavljaču).
- Povezivanje: naziv i logo, zatim popis izvora (kompaktni retci), „Dodaj izvor podataka”, obrazac izvora (način, polja samo za taj način, napredno sklopivo), polja spajanja tek nakon čitanja datoteka i samo uz više izvora.
- Marža po brendu čita brend iz Polja (i nespremljeni odabir čarobnjaka).
- Serverska zaštita starih spojenih ključeva: dopušteno isto ili uklanjanje, odbijeno novo ili drugo odredište.

## Testovi (ciljano)

Faza A: spremanje i učitavanje mapiranja, validacija, tok čarobnjaka (R217 custom/qc, R15 MUK, twin). Faza B: 1 izvor, 4 izvora, nadogradnja postojećeg. Faza C: različiti ključevi, višestruki zapisi, istoimena polja, nedostupan izvor. Faza D: nabavna, prodajna, akcijska, PDV, sinkronizacija. Faza E: sigurna nadogradnja, jedan puni tok, QC samo ako je zajednički kod mijenjan.

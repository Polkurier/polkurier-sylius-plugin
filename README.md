# Polkurier Sylius Plugin

**English:** [README.en.md](README.en.md)

Integracja [Polkurier.pl](https://www.polkurier.pl) dla sklepów [Sylius](https://sylius.com): tworzenie przesyłek
z zamówień, mapowanie metod dostawy na usługi przewoźników, etykiety i śledzenie przesyłek.

## Wymagania

| Składnik | Wersja |
|---|---|
| PHP | ^8.4 (PHP 8.3 nie jest już obsługiwane) |
| Sylius | ^2.3 |
| Baza danych | MySQL / MariaDB (na innej platformie migracje pluginu przerywają się z komunikatem) |
| Adapter maszyny stanów Sylius | `symfony_workflow` (domyślny w Sylius) — wymagany przez zabezpieczenie finalizacji zamówienia z metodą punktową (listener checkoutu nasłuchuje zdarzeń Symfony Workflow). Z adapterem winzou plugin działa, ale zabezpieczenie `complete` i czyszczenie punktów przesyłek nie są wtedy aktywne; walidacja kroku dostawy i finalizacji działa (szczegóły: [Punkt odbioru w checkout](#punkt-odbioru-w-checkout)) |
| Konto Polkurier.pl | aktywne, z tokenem API |

Rozszerzenia PHP (źródło: `composer.lock` pluginu i jego zależności — Sylius 2.3, Symfony, SDK Polkurier,
Halite; lista zweryfikowana dla wersji z lockfile, nie dla każdej przyszłej wersji zależności):

- **wymagane** (Composer odmówi instalacji bez nich): `ctype`, `dom`, `exif`, `fileinfo`, `filter`, `gd`, `hash`,
  `intl`, `json`, `mbstring`, `openssl` (JWT w Sylius: `lcobucci/jwt`, `lexik/jwt-authentication-bundle`; także
  TLS), `simplexml`, `sodium` (szyfrowanie tokenów API przez Halite), `xml`, a dla połączenia z bazą `pdo_mysql`;
- **zalecane**: `curl` (szybszy i pewniejszy klient HTTP Symfony i Guzzle niż strumienie PHP), `opcache`
  (wydajność produkcji), `apcu` (cache aplikacji) oraz `iconv`.

Brak `sodium` oznacza brak możliwości zapisania tokenu (patrz [Rozwiązywanie problemów](#rozwiązywanie-problemów)).

## Instalacja

```bash
composer require polkurier/sylius-plugin
```

Plugin nie ma własnej recepty Symfony Flex, więc kroki 2–3 wykonaj ręcznie (tak samo robi to aplikacja testowa
w repozytorium deweloperskim pluginu, `tests/TestApplication/config`; katalogu `tests/` nie ma w paczce Composera):

1. Sprawdź rejestrację bundla w `config/bundles.php` aplikacji sklepu. W sklepie z Symfony Flex (tak jest
   w Sylius-Standard) `composer require` dopisuje ten wpis sam (recepta generowana automatycznie); bez Flex dodaj
   go ręcznie. Wpis ma wystąpić dokładnie raz:

   ```php
   Polkurier\SyliusPlugin\PolkurierSyliusPlugin::class => ['all' => true],
   ```

2. Zaimportuj konfigurację pluginu (hooki Twig panelu administracyjnego i bloku punktu odbioru w sklepie;
   migracje bundle rejestruje sam), np. w
   `config/packages/polkurier_sylius.yaml`:

   ```yaml
   imports:
       - { resource: "@PolkurierSyliusPlugin/config/config.yaml" }
   ```

   Ustawienia instalacji (`polkurier_sylius:`, [niżej](#ustawienia-instalacji)) trzymasz w tym samym pliku; wszystkie
   mają wartości domyślne, więc na start wystarczy sam import.

3. Zaimportuj trasy panelu administracyjnego, np. w `config/routes/polkurier_sylius.yaml`:

   ```yaml
   polkurier_sylius_admin:
       resource: "@PolkurierSyliusPlugin/config/routes/admin.yaml"
   ```

   Trasy muszą leżeć w obrębie firewalla panelu (`sylius.security.admin_regex`), żeby niezalogowany użytkownik trafiał
   na stronę logowania. Niezależnie od prefiksu i firewalla plugin sam wymaga roli `ROLE_ADMINISTRATION_ACCESS` na
   każdej trasie `polkurier_sylius_admin_*` — poza firewallem żądanie dostaje 403. Plugin nie definiuje tras sklepu;
   plik `@PolkurierSyliusPlugin/config/routes/shop.yaml` może zostać zaimportowany (aplikacja testowa to robi), ale
   nic nie zmienia.

4. Klucz szyfrowania tokenów API. Plugin szyfruje tokeny w bazie kluczem z pliku wskazanego przez
   `polkurier_sylius.encryption.key_path`, domyślnie tym samym, którego Sylius używa do szyfrowania danych płatności
   (`SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH`). Sylius-Standard ustawia tę zmienną w pliku `.env` na
   `config/encryption/test.key` — klucz opublikowany w jego repozytorium. Poza środowiskiem deweloperskim wskaż
   własny plik (zmienna środowiskowa serwera albo `.env.local`, np.
   `SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH=/ścieżka/poza/repozytorium/payment.key`) i, jeśli jeszcze nie istnieje,
   wygeneruj go:

   ```bash
   bin/console sylius:payment:generate-key
   ```

   Polecenie tworzy plik z prawami wynikającymi z umask (przy typowym `022` czytelny dla wszystkich) — ogranicz go do użytkownika aplikacji (np. `chmod 600`;
   `polkurier:diagnose` ostrzega przed zbyt szerokimi prawami).
   Plik klucza trzymaj poza repozytorium i poza bazą danych, ale w kopii zapasowej: bez niego zapisane tokeny są
   nie do odczytania. Wymiana klucza bez ponownego zaszyfrowania tokenów (oraz danych płatności, przy wspólnym
   kluczu) unieruchamia integrację. Brak lub zły klucz blokuje zapis tokenu w panelu; plugin nigdy nie zapisuje
   tokenu jawnym tekstem.

5. Wykonaj migracje bazy danych (plugin rejestruje własne migracje w przestrzeni nazw
   `Polkurier\SyliusPlugin\Migrations`; tworzą tabele z prefiksem `polkurier_`):

   ```bash
   bin/console doctrine:migrations:migrate
   ```

   Migracje pluginu są przygotowane dla MySQL/MariaDB.

6. Zainstaluj zasoby publiczne pluginu (skrypt checkoutu w `public/bundles/polkuriersyliusplugin/`). Zwykle robi
   to Composer po instalacji; ręcznie:

   ```bash
   bin/console assets:install
   ```

   Bez tego kroku krok dostawy w sklepie pokazuje blok punktu odbioru dla każdej metody z punktem naraz, zamiast
   tylko dla zaznaczonej metody.

7. Komponenty interaktywne panelu. Plugin wymaga `symfony/ux-live-component` (i `symfony/ux-icons`) w wersji
   co najmniej 2.36.5 lub 3.9.1 (poprawki bezpieczeństwa Symfony UX z 2026-12-16). Wydania starsze niż 2.36.3 i 3.8.1
   obsługiwały dodatkowo komponenty panelu przez domyślną trasę `/_components`, poza regułą dostępu do panelu.
   Composer odmówi instalacji ze starszą wersją niż wymagana. Jeśli sklep
   importuje domyślną trasę `/_components` (`@LiveComponentBundle/config/routes.php`), a nie używa komponentów
   na żywo poza panelem i sklepem Syliusa, możesz ten import usunąć — Sylius ma własne trasy komponentów
   panelu i sklepu. Po każdej aktualizacji `symfony/ux-live-component` przebuduj zasoby frontendu sklepu
   (np. `yarn build`), inaczej skrypt w przeglądarce nie pasuje do wersji serwera.

Pakiet jest publikowany w [Packagist](https://packagist.org) z repozytorium
[`Polkurier/polkurier-sylius-plugin`](https://github.com/Polkurier/polkurier-sylius-plugin) (wersje to tagi `X.Y.Z`,
zmiany: `CHANGELOG.md`).

## Konfiguracja

Plugin działa domyślnie w trybie `mock`: nie łączy się z Polkurier, a wyniki (np. test połączenia) są oznaczone
jako symulowane.

Kanał konfiguruje się w sekcji **Polkurier** panelu, zwykle w tej kolejności:

1. wymagane do utworzenia Zlecenia: [konto Polkurier](#konto-polkurier-per-kanał-panel-administracyjny),
   [mapowanie metod dostawy](#mapowanie-metod-dostawy-na-usługi-polkurier), [nadawca](#nadawcy)
   i [szablon paczki](#szablony-paczek);
2. przy pobraniu: [metody płatności za pobraniem](#płatności-za-pobraniem) i [konto bankowe](#konta-bankowe);
3. opcjonalnie: [ustawienia wysyłki](#ustawienia-wysyłki) (bez nich obowiązują wartości wbudowane)
   i [adres na etykiecie](#adresy-na-etykiecie).

Nadawcy, szablony paczek, konta bankowe, adresy na etykiecie i ustawienia wysyłki należą do kanału, a nie do
środowiska: przełączenie sandbox ↔ produkcja ich nie zmienia. Kanału rekordu nie można zmienić po zapisie, a nazwa
musi być unikalna w kanale (do 64 znaków). Listy tych ekranów filtruje się po kanale.

### Konto Polkurier per kanał (panel administracyjny)

**Polkurier → Konta API Polkurier** w panelu Sylius. Każdy kanał ma własne ustawienia z dwoma niezależnymi profilami,
**sandbox** i **produkcja**, każdy z adresem API, loginem i tokenem:

- nowe ustawienia zawsze startują w środowisku sandbox; przejście na produkcję wymaga zaznaczenia potwierdzenia
  przy każdym przełączeniu i kompletnego profilu produkcyjnego; plugin nigdy nie przełącza środowiska sam;
- token jest polem tylko do zapisu: puste pole zachowuje zapisany token, wpisany token go zastępuje, a osobny
  checkbox usuwa; token nie jest wyświetlany ani zwracany przez formularz;
- gdy ustawienia kanału zapisał w międzyczasie inny administrator, zapis starszego formularza jest odrzucany
  (komunikat i formularz z aktualnymi wartościami); nic nie zostaje nadpisane po cichu. Tak samo działają formularze
  nadawców, szablonów paczek, kont bankowych, adresów na etykiecie, mapowań metod dostawy i ustawień wysyłki;
- adres API musi mieć dokładnie schemat, host i port jednego z `default_urls` albo wskazywać wpis
  z `additional_allowed_hosts` (`host` lub `host:port`) i używać https; http tylko dla dodatkowych hostów
  przy `allow_insecure_http: true`;
- karta **Test połączenia** (przyciski **Testuj profil sandbox** i **Testuj profil produkcyjny**) sprawdza zapisany
  profil wybranego środowiska (`heartbeat`, potem `test_auth_api`) — wyłącznie metody tylko do odczytu; w trybie `mock` wynik jest wyraźnie oznaczony jako symulacja;
- usunięcie kanału usuwa jego ustawienia Polkurier razem z tokenami;
- zmiany środowiska i poświadczeń trafiają do logu na kanale `polkurier` (bez wartości).

Panel jest interaktywny (Symfony UX Live Components z buildu panelu Sylius; plugin nie wymaga przebudowy frontu
panelu ani sklepu). Własne skrypty pluginu to statyczne pliki bez kodu inline, ładowane tylko na stronie szkicu
Zlecenia i, przy włączonej mapie punktów, na stronie edycji nadawcy (zob. „Strony panelu” w
[Ustawieniach instalacji](#ustawienia-instalacji)):

- wybór produkcji od razu pokazuje ostrzeżenie i pole potwierdzenia, a powrót na sandbox — informację; nic nie
  jest zapisywane przed kliknięciem „Zapisz”, a wpisany login, adres i token nie są wysyłane przy odświeżeniu
  formularza ani przez nie nadpisywane;
- **Test połączenia** i **Pobierz usługi** działają bez przeładowania strony: wynik i podsumowanie pobranych list
  pojawiają się w karcie; Polkurier jest wywoływany wyłącznie po kliknięciu, nigdy przy wyświetleniu strony;
- **Mapuj metodę dostawy** otwiera formularz mapowania z wybranym kanałem;
- bez JavaScriptu każda akcja działa jako zwykły formularz (wynik w komunikacie po przeładowaniu strony).

Profil „sandbox” wskazujący produkcyjny serwer Polkurier jest dozwolony: o tym, czy zlecenia są testowe, decyduje
tryb konta Polkurier, a test połączenia tego trybu nie sprawdza.

### Mapowanie metod dostawy na usługi Polkurier

**Polkurier → Mapowanie metod dostawy**. Metody dostawy tworzy się narzędziami Sylius; plugin przypisuje
istniejącej metodzie kanału usługę Polkurier: doręczaną do punktu odbioru (np. `INPOST_PACZKOMAT`) albo
kurierską, pod adres odbiorcy (np. `DPD`). Rodzaj mapowania wynika z usługi, nie wybiera się go ręcznie.
Mapowanie na usługę z punktem odbioru wskazuje, przy których metodach sklep wymaga punktu: krok dostawy pokazuje przy takiej metodzie blok
wyboru punktu, a bez ważnego punktu (właściwa sieć, kraj adresu dostawy, aktywne środowisko kanału) nie
przepuszcza kroku, finalizacji zamówienia w sklepie ani przez API (odpowiedź 422). Na transporcie `http` punkt
wybiera się na mapie punktów Polkurier; na transporcie `mock` blok oferuje punkty symulowane (szczegóły:
[Punkt odbioru w checkout](#punkt-odbioru-w-checkout)).

Wybrany punkt widać tylko do odczytu na kroku podsumowania zamówienia w sklepie oraz przy przesyłce na stronie
zamówienia w panelu (ze znacznikami „symulacja” i „Sandbox”). Oba bloki to hookable `polkurier_pickup_point`
pod hookami `sylius_shop.checkout.complete.content.form.summary.statuses.shipments.list`
i `sylius_admin.order.show.content.sections.shipments.item.general`; sklep może je wyłączyć przez `enabled: false`.

1. W ustawieniach Polkurier kanału kliknij **Pobierz usługi (sandbox)** i/lub **Pobierz usługi (produkcja)**. Listę usług
   pobiera wyłącznie ten przycisk (żądanie tylko do odczytu); wyświetlanie panelu nigdy nie łączy się z Polkurier.
   Pobrana lista jest przechowywana w puli cache (`carrier_catalog`) osobno dla każdego konta i oznaczana jako
   nieaktualna po `stale_after`.
2. Kliknij **Mapuj metodę dostawy** (albo „Utwórz” na liście mapowań) i wybierz kanał — lista metod dostawy
   i usług od razu zawęża się do tego kanału. Lista ma dwie grupy. **Usługi z punktem odbioru** — na liście
   co najmniej jednego konta kanału i z mapą punktów znaną pluginowi (wbudowana tabela albo
   `additional_point_services`). **Usługi kurierskie** — każde konto kanału, które je wymienia, opisuje je jako
   doręczane pod adres, bez punktu odbiorcy i nadawcy. Usługę wymagającą punktu nadania znanej sieci (np. `POCZTEX_PUNKT`)
   też można zmapować; punkt nadania pochodzi wtedy od [nadawcy](#nadawcy) kanału. Usługi kurierskie pojawiają się dopiero na liście pobranej wtyczką od wersji z
   opcjami usług (pobranie, ubezpieczenie) — starszą listę trzeba pobrać ponownie. Kodu usługi nie wpisuje się
   ręcznie.
3. Zapisz. Jedna metoda ma w danym kanale najwyżej jedno mapowanie; po zapisie można zmienić usługę, ale nie
   kanał ani metodę.

Mapowanie dotyczy kanału, nie środowiska — przełączenie na produkcję go nie zmienia. Lista mapowań pokazuje
status usługi osobno dla każdego konta: **dostępna**, **brak usługi na koncie**, **bez punktu odbioru**,
**niesprawdzona** (lista konta nie została pobrana albo wygasła w cache), a przy mapowaniu kurierskim także
**usługa wymaga teraz punktu odbioru** (konto zmieniło usługę — zmień mapowanie; do tego czasu draft Zlecenia
bez punktu pokazuje błąd). Oznaczenia **metoda wyłączona**,
**metoda zarchiwizowana** i **metoda odpięta od kanału** ostrzegają, że mapowanie zostało, choć metoda nie jest
już oferowana; **nieznana mapa punktów** oznacza usługę, której dostawcy mapy plugin nie zna (np. po usunięciu
wpisu z `additional_point_services`). Usunięcie kanału lub metody dostawy usuwa jej mapowanie.

### Nadawcy

**Polkurier → Nadawcy**. Adres nadawcy trafia do szkicu każdej przesyłki kanału; w szkicu można wybrać innego
nadawcę tego samego kanału. Kanał bez nadawcy daje w szkicu błąd, który blokuje utworzenie Zlecenia.

- **Nadawca domyślny.** Kanał z nadawcami ma zawsze dokładnie jednego domyślnego: pierwszy zapisany staje się nim
  sam, zaznaczenie **Domyślny nadawca kanału** przy innym przenosi na niego tę rolę, a jedynego domyślnego nie da się
  odznaczyć. Po usunięciu domyślnego rolę przejmuje najstarszy pozostały nadawca kanału. Szkic, w którym wybrano
  usuniętego nadawcę, wraca do domyślnego i pokazuje ostrzeżenie.
- **Dane.** Osoba kontaktowa, ulica, numer domu, kod pocztowy, miejscowość, e-mail i telefon są wymagane. Ulica
  z numerem domu i lokalu musi się zmieścić w 35 znakach, polski kod pocztowy ma format `NN-NNN`, a polski telefon
  9 cyfr (z prefiksem `+48` lub bez). Lista nadawców nie pokazuje osoby, e-maila, telefonu ani ulicy.
- **Punkt nadania** (opcjonalnie). **Sieć punktu nadania** i **Identyfikator punktu nadania** podaje się razem.
  Na stronie edycji zapisanego nadawcy karta **Punkt nadania** ma przycisk **Potwierdź punkt**, który sprawdza
  zapisany punkt w Polkurier. Potwierdzenie obowiązuje tylko w transporcie i środowisku, w którym go dokonano
  (np. „API Polkurier, sandbox”), a zapis zmienionego punktu lub sieci je zeruje; potwierdzenie w trybie `mock`
  jest symulacją. Punkt trafia do Zlecenia tylko przy usłudze, która przyjmuje punkt nadania tej sieci — przy innej
  plugin go pomija. Niepotwierdzony punkt daje w szkicu ostrzeżenie, które nie blokuje. Potwierdzić można tylko
  punkt, w którym da się nadać paczkę (flaga `send` w Polkurier); punkt tylko do odbioru jest odrzucany. Usługa
  `INPOST_INTERNATIONAL` przyjmuje punkt nadania z sieci InPost (paczkomaty krajowe).
- **Wybór na mapie** (domyślnie wyłączony, włącza go `admin_points_map.enabled: true`; zob. „Strony panelu” w
  [Ustawieniach instalacji](#ustawienia-instalacji)). W karcie **Punkt nadania** wybierz sieć i kliknij **Wybierz na mapie**: mapa Polkurier pokazuje
  tylko punkty tej sieci, w których można nadać paczkę. Wybrany punkt plugin od razu sprawdza w Polkurier i zapisuje
  razem z siecią i potwierdzeniem, a strona się przeładowuje — niezapisane zmiany w formularzu nadawcy przepadają.
  Jeśli w międzyczasie ktoś zapisał nadawcę, punkt nie zostanie zapisany. W trybie `mock` zamiast mapy karta pokazuje
  listę punktów symulowanych (także tylko przy włączonej mapie). Wpisanie identyfikatora w formularzu
  i **Potwierdź punkt** działają zawsze. Mapa jest dostępna dla zapisanego nadawcy — nowego najpierw zapisz.

### Szablony paczek

**Polkurier → Szablony paczek**. Szablon opisuje paczkę, od której zaczyna się szkic: **Typ przesyłki** (koperta,
paczka, paleta), **Typ opakowania**, wymiary w pełnych centymetrach (do 1000 cm) i wagę w kilogramach (do 2000 kg);
wymiary i waga muszą być większe od zera. Szablon domyślny działa jak nadawca domyślny (pierwszy zapisany,
zaznaczenie **Domyślny szablon kanału**, najstarszy pozostały po usunięciu domyślnego).

Szkic bierze z domyślnego szablonu wymiary i typ opakowania. Wagę liczy z zamówienia jako sumę wag wariantów
produktów, gdy każda sztuka ma wagę („suma wariantów produktów”), a w przeciwnym razie bierze ją z szablonu
(„waga z szablonu paczki”). Wagi produktów są czytane w jednostce z [ustawień wysyłki](#ustawienia-wysyłki). Kanał
bez szablonu daje w szkicu błąd paczek, chyba że paczki wpisano w szkicu ręcznie (**Dodaj paczkę**).

### Płatności za pobraniem

**Polkurier → Płatności za pobraniem**. Oznacz w każdym kanale metody płatności Sylius, przy których kurier pobiera
należność (np. „Płatność przy odbiorze”). Plugin nie zgaduje tego po nazwie ani bramce metody: bez oznaczenia szkic
zamówienia opłacanego przy odbiorze nie ma pobrania. `polkurier:diagnose` ostrzega (`cod.<KANAŁ>`), gdy kanał
z ustawieniami Polkurier nie ma żadnej oznaczonej metody.

### Konta bankowe

**Polkurier → Konta bankowe**. Rachunek, na który Polkurier wypłaca pobrania. Jest potrzebny, gdy sposób zwrotu
pobrania to **Przelew na konto** — wartość wbudowana, zmienia się ją w [ustawieniach wysyłki](#ustawienia-wysyłki).
Bez rachunku szkic z takim pobraniem ma błąd. Pole szkicu **Rachunek do wypłaty pobrania** pozwala wybrać inne konto
kanału; bez wyboru obowiązuje konto domyślne.

- **Numer konta**: polski NRB (26 cyfr) albo IBAN z prefiksem `PL`; spacje są dozwolone, cyfry kontrolne są
  sprawdzane. Numer jest zapisywany bez spacji, a lista kont pokazuje go zamaskowany.
- Konto domyślne działa jak nadawca domyślny (zaznaczenie **Domyślne konto kanału**).

Od API 1.18.0 Polkurier odmawia utworzenia Zlecenia z pobraniem zwracanym na rachunek, którego posiadacz nie złożył
oświadczenia. Szkic wraca wtedy do edycji, a w karcie pobrania pojawia się przycisk **Zweryfikuj rachunek**: strona
pokazuje oświadczenie Polkurier, po jego akceptacji Polkurier wysyła kod SMS, a po wpisaniu kodu (i PIN-u, jeśli konto
go wymaga) rachunek jest zweryfikowany. Rachunku, którego nie ma jeszcze w książce kont Polkurier, dodaje się tam pod
jego nazwą z tej listy. Zlecenie tworzy się potem ponownie, ręcznie. To samo można zrobić w panelu Polkurier
(**Ustawienia → Konta bankowe**).

Polkurier blokuje edycję rachunków całego konta po 5 błędnych PIN-ach w 15 minut, dlatego plugin wysyła najwyżej
3 PIN-y na 45 minut i 7 na dobę na konto Polkurier, łącznie dla wszystkich rachunków i kanałów tego konta (liczy się
każdy wysłany PIN). Limit korzysta z puli `rate_limit.cache_pool`: gdy jest niedostępna, PIN nie jest wysyłany
(spróbuj ponownie za chwilę albo zweryfikuj rachunek w panelu Polkurier).

### Adresy na etykiecie

**Polkurier → Adresy na etykiecie**. Adres drukowany na etykiecie zamiast prawdziwego adresu nadawcy. **Każda
przesyłka, która go używa, zamawia płatną usługę Polkurier** (według cennika Polkurier). Adres nie ma flagi
domyślnej: działa dopiero po wyborze w [ustawieniach wysyłki](#ustawienia-wysyłki) kanału albo w szkicu (pole
**Adres na etykiecie**; **Brak (drukuj adres nadawcy)** wyłącza go dla danej przesyłki).

- Adres dotyczy wyłącznie Polski. Pola i limity są jak u nadawcy, z dwiema różnicami: ulica z numerami może mieć
  40 znaków, a formularz nie ma kraju.
- Gdy wybrana usługa nie obsługuje adresu na etykiecie albo wybrany adres usunięto, szkic ma błąd.
- Adresu wskazanego w ustawieniach wysyłki kanału nie można usunąć — najpierw wybierz tam inny albo żaden. Adres
  wybrany tylko w szkicach można usunąć; te szkice mają wtedy błąd do czasu wyboru innego adresu.

### Ustawienia wysyłki

**Polkurier → Ustawienia wysyłki**. Wartości, od których startuje każdy szkic kanału; w szkicu można je zmienić.
Kanał ma najwyżej jeden wiersz ustawień. Bez niego (także po jego usunięciu) obowiązują wartości wbudowane:
kilogramy, opis `Zamowienie {number}`, bez ubezpieczenia, bez usług dodatkowych i bez adresu na etykiecie,
pobranie rozliczane standardowo i zwracane przelewem, bez logo przewoźników w checkoucie.

- **Jednostka wagi produktów** — kilogramy albo gramy, w jakich sklep wpisuje wagi wariantów. Zła jednostka mnoży
  albo dzieli wagę każdej paczki przez 1000.
- **Termin rozliczenia pobrania** (**Standardowy**, **1 dzień roboczy (dopłata)**, **4 dni robocze (dopłata)**)
  i **Sposób zwrotu pobrania** (**Przelew na konto**, **Przekaz pocztowy**, **Saldo pobrań (skarbonka)**). Przelew
  wymaga [konta bankowego](#konta-bankowe).
- **Szablon opisu zawartości** — `{number}` wstawia numer zamówienia. Polskie litery są zamieniane na litery bez
  ogonków, inne znaki spoza ASCII są odrzucane; opis z dziewięciocyfrowym numerem musi się zmieścić w 30 bajtach.
- **Domyślne ubezpieczenie** — **Brak**, **Wartość zamówienia** albo **Stała kwota** (większa od zera, najwyżej
  1 000 000 zł).
- **Domyślne usługi dodatkowe** — **Powiadomienie SMS dla odbiorcy** i **Kurier z etykietą**, obie płatne. SMS jest
  pomijany, gdy odbiorca nie ma polskiego numeru komórkowego, oraz dla krajowych usług UPS i UPS Access Point,
  które przyjmują flagę SMS, ale niczego nie wysyłają.
- **Adres na etykiecie** — [adres](#adresy-na-etykiecie) tego kanału, który dostaje każdy szkic (płatna usługa).
- **Loga przewoźników w checkoucie** — jedyna opcja, która dotyczy sklepu, nie szkicu: włącza
  [logo przewoźnika](#loga-przewoźników-w-checkout) przy metodach dostawy w kroku dostawy i w podsumowaniu zamówienia kanału. Domyślnie wyłączona.
- **Śledzenie przesyłek na koncie klienta** — pokazuje klientowi status, numer listu i link do przewoźnika na stronie jego zamówienia;
  zob. [Śledzenie na koncie klienta](#śledzenie-na-koncie-klienta). Domyślnie wyłączone.
- **Oznacz przesyłkę Sylius jako wysłaną** i **Wyślij klientowi e-mail Sylius o wysyłce** — reguła stanu zamówienia
  kanału; zob. [Oznaczanie przesyłki Sylius jako wysłanej](#oznaczanie-przesyłki-sylius-jako-wysłanej). Domyślnie
  „Nigdy”.

### Punkt odbioru w checkout

Przebieg na transporcie `http`:

1. Klient zaznacza w kroku dostawy metodę z mapowaniem i klika **Wybierz punkt na mapie**. Dopiero to kliknięcie
   pobiera z Polkurier token mapy i ładuje widżet mapy z hosta map środowiska kanału; samo wyświetlenie kroku
   nie łączy się z Polkurier.
2. Po wskazaniu punktu na mapie serwer sklepu potwierdza go w Polkurier (sieć, kraj) i zapisuje przy przesyłce
   koszyka. Potwierdzone punkty i tokeny mapy są przechowywane w `checkout.cache_pool`.
3. Krok dostawy, finalizacja zamówienia i finalizacja przez API sprawdzają punkt ponownie według bieżących zasad:
   zmiana kraju adresu dostawy, zmiana usługi w mapowaniu na usługę innej sieci punktów, przełączenie środowiska
   kanału albo przejście z transportu `mock` na `http` (punkt symulowany) sprawiają, że punkt
   zapisany w otwartym koszyku przestaje być ważny i klient musi wybrać go ponownie. Po złożeniu zamówienia punkt
   jest zamrożony przy przesyłce.

Wymagania:

- włączony JavaScript w przeglądarce klienta — bez niego punktu nie da się wybrać, więc zamówienia z metodą
  punktową nie da się złożyć;
- zasoby publiczne pluginu (`assets:install`, krok 6 instalacji);
- motyw sklepu renderujący hooki `sylius_shop.checkout.select_shipping.content.form.shipments.shipment`
  i `sylius_shop.checkout#javascripts` (jak motyw domyślny Sylius).

> **Transport `mock` na sklepie produkcyjnym:** na `mock` klienci wybierają punkty symulowane i mogą z nimi złożyć
> zamówienie. Nie twórz mapowań na sklepie dostępnym dla klientów, dopóki plugin działa na transporcie `mock`.

Ograniczenia:

- brak osobnego endpointu API do wyboru punktu — sklep headless nie wybierze punktu, a finalizacja przez API
  zamówienia z metodą punktową kończy się odpowiedzią 422;
- wybrany punkt widać na [stronie zamówienia w koncie klienta](#punkt-odbioru-na-koncie-klienta) (od razu) i w
  [e-mailu potwierdzenia zamówienia](#punkt-odbioru-w-e-mailu-potwierdzenia-zamówienia) po dołączeniu fragmentu przez
  sklep; nie ma go na stronie podziękowania za zamówienie, na stronie zamówienia pod adresem z tokenem (także dla
  gościa), w API sklepu ani w e-mailu o statusie przesyłki;
- zabezpieczenie finalizacji (odmowa przejścia `complete` dla zamówienia z metodą punktową bez ważnego punktu)
  i usuwanie punktów przesyłek, których ostateczna metoda punktu nie wymaga, działają tylko z adapterem maszyny
  stanów `symfony_workflow` (domyślnym w Sylius); z adapterem winzou działa walidacja kroku dostawy
  i finalizacji;
- kod, który finalizuje zamówienie z pominięciem checkoutu (np. import albo fixtures Syliusa z zamówieniami
  ładowane po utworzeniu mapowań), dla metody punktowej bez ważnego punktu dostaje odmowę przejścia `complete`.

### Loga przewoźników w checkout

Po zaznaczeniu **Loga przewoźników w checkoucie** w [ustawieniach wysyłki](#ustawienia-wysyłki) kanału krok dostawy
tego kanału pokazuje logo przewoźnika przy każdej metodzie dostawy zmapowanej na usługę Polkurier, między nazwą
metody a ceną. Opcja jest domyślnie wyłączona; kanał bez ustawień wysyłki (także po ich usunięciu) nie pokazuje logo.
Logo wynika z usługi w mapowaniu danego kanału: DPD, DHL, UPS, FedEx, GLS, InPost, Pocztex, ORLEN Paczka, Geis (także
ETL), Raben i Suus. Metody bez mapowania i usługi bez znanej marki (np. Ambro) nie mają logo. Loga są dołączone do
pluginu (`assets:install`, krok 6 instalacji) i ładowane z domeny sklepu; nie trzeba ich wgrywać ani zmieniać CSP.

To samo logo pokazuje podsumowanie zamówienia w ostatnim kroku checkoutu, zaraz za nazwą metody każdej przesyłki (na
ekranach węższych niż 576 px logo jest tam ukryte, żeby zmieściły się nazwa i adres punktu odbioru). Lista przesyłek
na koncie klienta logo nie pokazuje: po złożeniu zamówienia mapowanie metody mogło się zmienić, a przesyłka mogła pójść
inną usługą (logo sieci przy [punkcie odbioru na koncie klienta](#punkt-odbioru-na-koncie-klienta) wynika z punktu, nie
z mapowania). Motyw sklepu może ukryć logo w podsumowaniu, wyłączając hookable `polkurier_carrier_logo` pod hookiem
`sylius_shop.checkout.complete.content.form.summary.statuses.shipments.list` (`enabled: false`).

### Punkt odbioru na koncie klienta

Strona zamówienia na koncie klienta pokazuje pod listą przesyłek blok „Punkt odbioru” z punktem, do którego jedzie
paczka: nazwę (albo identyfikator punktu, gdy Polkurier nie podaje nazwy) i adres, a przy punkcie testowym albo
Zleceniu symulowanym (transport `mock`) plakietkę „symulacja”. Przy kilku przesyłkach z punktem nad każdym punktem jest nazwa metody dostawy. Gdy kanał
ma włączone **Loga przewoźników w checkoucie**, przy punkcie jest logo jego sieci. Blok jest **widoczny od razu**, bez
ustawienia w kanale; strona nie woła API Polkurier, tylko czyta punkty zapisane w bazie.

- **Który punkt widzi klient.** Dopóki dla przesyłki nie wysłano Zlecenia, klient widzi punkt wybrany w checkoutcie;
  zmiany w szkicu Zlecenia (inny punkt, inna usługa) nie mają na to wpływu. Po wysłaniu Zlecenia klient widzi punkt,
  do którego Zlecenie faktycznie wysłano — zapisany przy wysłaniu, więc także po odłączeniu Zlecenia („Dodatkowa
  paczka”) i po czyszczeniu danych (retencja). Przy kilku Zleceniach z różnymi punktami widzi każdy z nich. Punkt inny
  niż wybrany w checkoutcie ma dopisek „Sklep zmienił punkt wybrany przy zamówieniu.”. Zlecenie wysłane kurierem nie
  pokazuje punktu, a punkt z checkoutu wtedy nie wraca. Zlecenie, którego wynik jest jeszcze nieznany, liczy się jak
  wysłane; po anulowaniu wszystkich Zleceń wraca punkt z checkoutu.
- **Zlecenia wysłane przed aktualizacją:** migracja uzupełnia punkt tylko tam, gdzie jest pewny (zapisane żądanie
  wskazuje punkt z checkoutu albo punkt admina, albo slot bez punktu admina z usługą sieci punktu). Pozostałe takie
  Zlecenia nie pokazują punktu — zamiast ryzyka błędnego adresu.
- Klient **nigdy nie widzi** środowiska (sandbox), informacji o pobraniu w punkcie ani danych szkicu Zlecenia.
- **Funkcja Twig `polkurier_sylius_customer_pickup_points(order)` zwraca dane tylko właścicielowi zamówienia**
  (zalogowanemu klientowi sklepu); gościowi, innemu klientowi i poza sklepem zwraca pustą listę bez zapytania.
- **Goście** widzą punkt tylko w e-mailu (niżej): Sylius nie ma dla zamówień gości strony z przesyłkami.
- **Koszt**: jedno dodatkowe, indeksowane zapytanie SQL na stronę zamówienia na koncie, niezależnie od liczby przesyłek;
  w checkoucie żadnego.
- **Wyłączenie i motywy**: blok jest hookable `polkurier_pickup_point` pod hookiem
  `sylius_shop.account.order.show.content.main.summary.statuses.shipments` (między listą przesyłek a śledzeniem). Sklep
  wyłącza go w swoim `config/packages/sylius_twig_hooks.yaml`:

  ```yaml
  sylius_twig_hooks:
      hooks:
          'sylius_shop.account.order.show.content.main.summary.statuses.shipments':
              polkurier_pickup_point:
                  enabled: false
  ```

  Motyw nadpisujący kartę przesyłek albo sklep headless bloku nie dostanie bez własnego szablonu.
- **Adapter winzou**: jak w panelu admina, przy adapterze winzou punkt wybrany wcześniej dla metody z punktem może
  zostać przy przesyłce, której klient zmienił potem metodę na kurierską, i pojawić się na koncie klienta.

#### Punkt odbioru w e-mailu potwierdzenia zamówienia

Plugin nie nadpisuje szablonów e-maili Sylius. Sklep, który chce pokazać punkt w e-mailu potwierdzenia zamówienia,
nadpisuje szablon `@SyliusCore/Email/orderConfirmation.html.twig` (plik
`templates/bundles/SyliusCoreBundle/Email/orderConfirmation.html.twig`) i dołącza gotowy fragment po treści Sylius:

```twig
{% extends '@!SyliusCore/Email/orderConfirmation.html.twig' %}

{% block content %}
    {{ parent() }}
    {% include '@PolkurierSyliusPlugin/shop/email/_pickup_point.html.twig' %}
{% endblock %}
```

Ten sam szablon obsługuje ponowną wysyłkę potwierdzenia z panelu. E-mail wysyłany przy składaniu zamówienia pokazuje
punkt z checkoutu (Zlecenia jeszcze nie ma); późniejszy e-mail pokazuje punkt według reguł z bloku konta, z tym samym
dopiskiem. Fragment ma style inline, nie pokazuje logo i nic nie wypisuje, gdy żadna przesyłka nie ma punktu do
pokazania. Opcjonalna zmienna `shipment` zawęża go do jednej przesyłki
(np. w e-mailu „przesyłka wysłana”), `localeCode` wybiera język etykiet. Używa funkcji
`polkurier_sylius_customer_pickup_points_for_email(order)` bez kontroli zalogowanego klienta — wyłącznie do e-maili do
klienta zamówienia. Nie używaj jej na stronach sklepu: pokazałaby punkt odbioru z cudzego zamówienia każdemu, kto poda
jego adres URL. Błąd odczytu punktu nie zatrzymuje e-maila (ani składania zamówienia): e-mail wychodzi bez punktu,
a log kanału `polkurier` zapisuje samą klasę wyjątku.

### Śledzenie na koncie klienta

Po zaznaczeniu **Śledzenia przesyłek na koncie klienta** w [ustawieniach wysyłki](#ustawienia-wysyłki) kanału strona
zamówienia na koncie klienta pokazuje pod listą przesyłek blok „Śledzenie przesyłki”: dla każdego utworzonego Zlecenia
Polkurier jego status (np. „W drodze”, „Doręczona”), numer listu przewozowego, link „Śledź przesyłkę” do strony
przewoźnika oraz dopisek „Stan z …” z czasem ostatniego sprawdzenia (przy doręczonej przesyłce także data doręczenia).
Opcja jest **domyślnie wyłączona**, także po aktualizacji; kanał bez ustawień wysyłki nic nie pokazuje.

Klient **nigdy nie widzi**: numeru Zlecenia Polkurier, ceny, usługi, środowiska (sandbox) ani danych odbiorcy; surowy
kod statusu nie trafia do HTML (kod nieznany pluginowi jest pokazywany jako „W realizacji”). Nie widzi też Zleceń
symulowanych (transport `mock`), anulowanych i zastąpionych nowym Zleceniem. Dla przesyłki jeszcze niesprawdzonej blok
pokazuje „Przygotowywana do nadania” oraz numer i link, jeśli już są.

- **Wymaga crona statusów** [`polkurier:shipments:sync-statuses`](#automatyczne-sprawdzanie-statusów-zleceń): strona
  klienta nie woła API Polkurier, tylko czyta ostatni zapisany stan. Bez crona klient zobaczy nieaktualny status
  (łagodzi to dopisek „Stan z …” i link do przewoźnika).
- **Link ujawnia przewoźnika** (adres strony przewoźnika, z numerem listu jako jedynym parametrem, bez danych
  osobowych). Otwiera się w nowej karcie bez przekazywania referera, bo adres konta zawiera numer zamówienia. Tylko
  `https`; link do strony wymagającej logowania (Suus, `portal.suus.com`) jest ukryty, a numer listu zostaje.
- **Goście nie są objęci**: Sylius nie ma dla zamówień gości strony z przesyłkami.
- **Koszt**: jedno dodatkowe, indeksowane zapytanie SQL na każdą stronę zamówienia na koncie (także przy wyłączonej
  opcji), niezależnie od liczby przesyłek; w checkoucie żadnego.
- **Funkcja Twig `polkurier_sylius_order_tracking(order)` zwraca dane tylko właścicielowi zamówienia** — zalogowanemu
  klientowi sklepu (`sylius.context.customer`), którego id zgadza się z klientem zamówienia. Gościowi, innemu
  klientowi i tam, gdzie nie ma zalogowanego klienta (panel admina, CLI, worker, webhook), zwraca pustą listę bez
  zapytania. Fragment e-maila używa osobnej funkcji `polkurier_sylius_order_tracking_for_email(order)` bez tej
  kontroli — wolno jej używać wyłącznie w e-mailu do klienta zamówienia, nigdy na stronie, na którą da się wskazać
  dowolne zamówienie. Błąd odczytu nie zatrzymuje e-maila: blok jest pusty, a kanał logów `polkurier` dostaje
  ostrzeżenie.
- **Headless i motywy**: blok jest hookable `polkurier_tracking` pod hookiem
  `sylius_shop.account.order.show.content.main.summary.statuses.shipments`. Motyw nadpisujący kartę przesyłek albo
  sklep headless bloku nie dostanie bez własnego szablonu; motyw może go wyłączyć (`enabled: false`).

#### Numery i linki w e-mailu o wysyłce

Plugin nie nadpisuje szablonów e-maili Sylius. Sklep, który chce umieścić numery listów i linki w e-mailu „przesyłka
wysłana”, dołącza gotowy fragment w swoim nadpisanym szablonie `shipmentConfirmation.html.twig` (zwykle
`templates/bundles/SyliusCoreBundle/Email/shipmentConfirmation.html.twig`), w bloku `content`:

```twig
{% block content %}
    {# ...treść e-maila Sylius... #}
    {% include '@PolkurierSyliusPlugin/shop/email/_tracking.html.twig' with {order: order, shipment: shipment, localeCode: localeCode} only %}
{% endblock %}
```

Fragment pokazuje wyłącznie numery listów i linki do przewoźnika (bez statusu, który starzeje się w chwili wysyłki),
ma style inline i nie wypisuje niczego, gdy kanał wyłączył śledzenie albo nie ma numeru ani linku. `shipment` zawęża
listę do wysyłanej przesyłki (bez niego wypisuje wszystkie przesyłki zamówienia), `localeCode` wybiera język etykiet.
Dane pochodzą z tego samego odczytu co strona konta, więc obowiązuje ta sama zasada: tylko do klienta zamówienia.

### E-mail o statusie przesyłki

W [ustawieniach wysyłki](#ustawienia-wysyłki) kanału pole **E-mail do klienta o statusie przesyłki** wybiera statusy,
o których klient dostaje e-mail: **W drodze**, **Doręczona**, **Problem z doręczeniem**, **Zwrot do nadawcy**. Domyślnie
nic nie jest zaznaczone, także po aktualizacji; kanał bez ustawień wysyłki nie wysyła nic.

E-mail zawiera zdanie o statusie z numerem zamówienia Sylius, numer listu przewozowego, link „Śledź przesyłkę” do
przewoźnika (te same zasady co na koncie klienta: tylko `https`, bez stron wymagających logowania), a przy doręczeniu
datę doręczenia. Nigdy nie zawiera numeru Zlecenia Polkurier, ceny, usługi, środowiska ani adresu. Język wynika z
zamówienia (`localeCode`); plugin ma treści po polsku i angielsku.

- **Wysyła go cron statusów** [`polkurier:shipments:sync-statuses`](#automatyczne-sprawdzanie-statusów-zleceń), po
  sprawdzeniu statusów, w tym samym przebiegu. Ręczne „Odśwież status” w panelu niczego nie wysyła; e-mail wyjdzie przy
  najbliższym przebiegu crona. Bez crona e-maili nie ma. Wysyłka trwa najwyżej około 60 s i obejmuje do 100 e-maili
  na przebieg, a przed nią do około 60 s może trwać [reguła stanów zamówienia](#oznaczanie-przesyłki-sylius-jako-wysłanej),
  więc cały przebieg może trwać `status_sync.time_limit` + około 120 s; odstęp crona ustaw dłuższy. Blokada
  synchronizacji statusów jest zwalniana przed tymi fazami, a każda faza ma własną blokadę, więc nakładający się
  przebieg nie powtarza ich pracy.
- **Raz na paczkę i status.** Każde Zlecenie Polkurier (także dodatkowa paczka) dostaje osobny e-mail z własnym numerem
  listu; po e-mailu „Doręczona” albo „Zwrot do nadawcy” dla tej paczki nie wychodzi już nic. Status, który wraca (np.
  „W drodze” po „Problemie z doręczeniem”), nie powtarza e-maila.
- **Bez zaległości.** Wysyłane są tylko zmiany statusu zaobserwowane po zapisaniu listy statusów i nie starsze niż
  48 godzin, dla Zleceń z ostatnich 60 dni. Włączenie funkcji nie wyśle więc e-maili o przesyłkach sprzed włączenia, a
  każda zmiana listy statusów liczy od nowa.
- **Awaria wysyłki** (SMTP, błąd szablonu) nie zmienia wyniku synchronizacji. E-mail jest ponawiany w kolejnych
  przebiegach, łącznie do 3 prób; trzy porażki z rzędu kończą wysyłkę w danym przebiegu. Pojedyncza porażka nie zmienia
  kodu wyjścia polecenia; trzy porażki z rzędu albo błąd dziennika wysyłek dają
  [kod `3`](#automatyczne-sprawdzanie-statusów-zleceń). Proces przerwany w trakcie wysyłki gubi ten jeden e-mail —
  wtyczka woli brak powiadomienia niż duplikat. `polkurier:diagnose` i „Stan integracji” ostrzegają
  (`status_email.backlog`), gdy e-mail czeka dłużej niż 3 godziny albo gdy w ciągu 24 godzin co najmniej 3 e-maile
  przepadły po 3 próbach. Ostrzeżenie o zaległości gaśnie samo, gdy zmiana statusu ma 48 godzin: e-mail nie zostanie
  już wysłany.
- **Zlecenia symulowane** (transport `mock`) nigdy nie dostają e-maili; sandbox traktowany jest jak zwykłe Zlecenie.
- **Goście też dostają e-mail**: odbiorcą jest adres klienta zamówienia, jak w e-mailach Sylius. Adres nie trafia do
  logów, dziennika wysyłek ani wyjścia polecenia.
- **Panel**: karta statusu na stronie Zlecenia pokazuje „Klient powiadomiony” ze statusem, wynikiem i datą każdego
  e-maila. Dziennik wysyłek (`polkurier_status_email`) nie ma danych osobowych; wpisy starsze niż 90 dni są usuwane przy
  każdym przebiegu.
- **„W drodze” a e-mail Sylius „przesyłka wysłana”.** Sylius wysyła własny e-mail przy oznaczeniu przesyłki jako
  wysłanej — ręcznie albo przez [regułę kanału](#oznaczanie-przesyłki-sylius-jako-wysłanej). Sklep, któremu dwa
  e-maile przeszkadzają, nie zaznacza „W drodze” albo wyłącza e-mail Sylius w regule.
- **Kopia bazy produkcyjnej.** Środowisko z kopią bazy, prawdziwym `MAILER_DSN` i włączonym cronem wyśle e-maile do
  prawdziwych klientów (tak jak każdy e-mail Sylius); okno 48 godzin ogranicza skalę. Na takich środowiskach ustaw
  `MAILER_DSN=null://null` albo wyłącz e-mail jak niżej.

Plugin rejestruje e-mail Sylius o kodzie `polkurier_shipment_status` z szablonem
`@PolkurierSyliusPlugin/shop/email/shipment_status.html.twig`. Sklep może go wyłączyć, wskazać własny szablon albo
nadpisać plik w `templates/bundles/PolkurierSyliusPlugin/shop/email/shipment_status.html.twig`:

```yaml
# config/packages/sylius_mailer.yaml
sylius_mailer:
    emails:
        polkurier_shipment_status:
            enabled: false                                   # nic nie jest wysyłane ani oznaczane jako wysłane
            # template: 'email/polkurier_shipment_status.html.twig'
```

Szablon dostaje zmienne `order`, `shipment` (może być `null`), `channel`, `localeCode`, `status` (enum
`PolkurierOrderStatus`), `statusKey` (`in_transit`, `delivered`, `exception`, `returned`) i `tracking` (`waybills`,
`trackingUrl` — już sprawdzony pod kątem klienta, `deliveredAt`). Rozszerza `@SyliusCore/Email/layout.html.twig`, a każde
tłumaczenie dostaje `localeCode`, bo e-mail renderuje się z crona, bez żądania HTTP.

### Oznaczanie przesyłki Sylius jako wysłanej

W [ustawieniach wysyłki](#ustawienia-wysyłki) kanału pole **Oznacz przesyłkę Sylius jako wysłaną** wybiera moment, w
którym plugin wykona „Wyślij” przesyłki Sylius, tak jak przycisk w panelu:

- **Nigdy** — domyślnie, także po aktualizacji; kanał bez ustawień wysyłki zachowuje się tak samo.
- **Po utworzeniu Zlecenia z numerem listu** — odpowiednik reguły modułu PrestaShop „po nadaniu przesyłki”.
- **Gdy przesyłka jest w drodze** — przy statusie „W drodze” albo „Doręczona”, który przyjdzie pierwszy. Bezpieczniejszy
  wybór: anulowanie Zlecenia przed odbiorem przez kuriera nie zostawia przesyłki oznaczonej jako wysłana.
- **Gdy przesyłka jest doręczona** — przy pierwszym statusie „Doręczona”.

Plugin wykonuje wyłącznie przejście Sylius `ship` przez maszynę stanów Sylius, więc stan wysyłki zamówienia
(`partially_shipped`, `shipped`) i realizację opłaconego zamówienia (`fulfilled`) liczy dalej Sylius, a listenery
sklepu podpięte pod „Wyślij” (faktury, ERP) uruchamiają się jak przy przycisku. Płatności, w tym pobrania, plugin nie
rusza. Pusty numer śledzenia przesyłki Sylius dostaje numer listu przed zapisem.

- **Kiedy.** Od razu po utworzeniu Zlecenia, po **Sprawdź w Polkurier** i po ręcznym **Odśwież status** w panelu
  (wtedy panel pokazuje dodatkowy komunikat); przy wysyłce masowej, dla statusów zaobserwowanych przez cron i dla
  ponowień — w przebiegu [`polkurier:shipments:sync-statuses`](#automatyczne-sprawdzanie-statusów-zleceń), po
  sprawdzeniu statusów, a przed e-mailami o statusie. Przebieg oznacza najwyżej 50 przesyłek w około 60 s; resztę
  oznaczy kolejny.
- **Bez zaległości.** Liczą się tylko utworzenia Zleceń i zmiany statusu po zapisaniu reguły i nie starsze niż 7 dni.
  Włączenie reguły nie oznaczy więc przesyłek sprzed włączenia, a każda zmiana reguły liczy od nowa.
- **Raz i bez nadpisywania człowieka.** Przesyłka już wysłana albo anulowana (ręcznie albo razem z anulowanym
  zamówieniem) zostaje bez zmian, bez błędu i bez ponowień. Przesyłka z kilkoma Zleceniami (dodatkowa paczka)
  jest oznaczana przez pierwsze, które spełni regułę.
- **Nieodwracalne.** Graf Sylius nie ma przejścia z `shipped` z powrotem; anulowanie Zlecenia po oznaczeniu niczego nie
  cofa. Numer śledzenia anulowanego Zlecenia zostaje w przesyłce do czasu nadania nowego Zlecenia — wtedy plugin go
  zastępuje (zob. krok 7 w [Pracy z przesyłkami](#praca-z-przesyłkami)); e-maila o wysyłce nie wysyła ponownie.
- **E-mail.** Pole **Wyślij klientowi e-mail Sylius o wysyłce** (domyślnie zaznaczone) wysyła e-mail potwierdzenia
  wysyłki Sylius (`shipment_confirmation`), jak po kliknięciu „Wyślij”: najwyżej raz, dopiero po zapisaniu stanu, do
  klienta zamówienia. Awaria e-maila nie cofa oznaczenia. E-mail wyłączony w `sylius_mailer` nie wychodzi.
- **Zlecenia symulowane** (transport `mock`) nigdy nie oznaczają przesyłki; sandbox działa jak zwykłe Zlecenie, więc
  regułę można sprawdzić przed startem produkcji.
- **Awaria** przejścia albo listenera sklepu jest zapisywana w logu kanału `polkurier` (identyfikatory i identyfikator
  korelacji, bez danych osobowych) i ponawiana przez cron; nie zmienia wyniku utworzenia ani odświeżenia statusu.
  Przesyłka, której nie udało się oznaczyć albo której Sylius odmówił, trafia na koniec kolejki, więc nie blokuje
  pozostałych; jest ponawiana w 7-dniowym oknie i nie jest z niego wykluczana. Pojedyncze porażki nie zmieniają kodu
  wyjścia polecenia, przerwana faza daje [kod `3`](#automatyczne-sprawdzanie-statusów-zleceń). Plugin nie prowadzi
  osobnego dziennika: o tym, że przesyłka jest już wysłana, decyduje jej stan w Sylius. `polkurier:diagnose` i „Stan
  integracji” ostrzegają (`auto_ship.backlog`), gdy przesyłka czeka na oznaczenie dłużej niż 3 godziny, także wtedy, gdy
  sklep celowo blokuje „Wyślij” (np. do opłacenia zamówienia). Ostrzeżenie gaśnie samo po 7 dniach od zdarzenia:
  przesyłkę trzeba wtedy oznaczyć ręcznie.
- **Kopia bazy produkcyjnej.** Środowisko z kopią bazy, prawdziwym `MAILER_DSN` i włączonym cronem oznaczy przesyłki
  i wyśle e-maile do prawdziwych klientów, uruchamiając przy tym listenery sklepu; okno 7 dni ogranicza skalę. Na takich
  środowiskach wyłącz cron albo ustaw regułę na „Nigdy” przed jego włączeniem.

### Automatyczne sprawdzanie statusów Zleceń

Status utworzonych Zleceń (i numer listu przewozowego, jeśli Polkurier nada go później) sprawdza polecenie
`polkurier:shipments:sync-statuses`. Uruchamiaj je z crona co 15 minut jako użytkownik aplikacji:

```cron
*/15 * * * * www-data cd /var/www/shop && php bin/console polkurier:shipments:sync-statuses --no-interaction --env=prod
```

- Jedno Zlecenie jest sprawdzane najwyżej raz na godzinę (rzadziej, gdy jest starsze), aż zostanie anulowane, skończy 45 dni
  albo doręczenie potwierdzą dwa odczyty kontrolne (24 i 72 godziny po pierwszym statusie „doręczone”). Ręczne „Odśwież status” w panelu działa niezależnie od polecenia.
- Przebieg trwa najwyżej `status_sync.time_limit` sekund, sprawdza najwyżej `status_sync.batch_limit` Zleceń
  i wysyła najwyżej `status_sync.requests_per_minute` żądań na minutę. Drugi przebieg uruchomiony w trakcie
  pierwszego kończy się od razu. Na transporcie `mock` polecenie sprawdza tylko Zlecenia symulowane, bez ruchu sieciowego.
- Odpowiedź 429 albo pięć kolejnych błędów połączenia wstrzymuje wywołania do danego hosta API do końca przebiegu;
  błąd uwierzytelnienia wstrzymuje dany kanał i środowisko (sprawdź dane konta w panelu). Zlecenia wstrzymanego
  hosta lub kanału nie zajmują miejsc pozostałym: przebieg dobiera w ich miejsce kolejne Zlecenia innych kanałów
  i środowisk, więc licznik „Due” może wtedy przekroczyć `batch_limit`. Kod `3` w każdym przebiegu z ostrzeżeniem
  o tym samym kanale zwykle oznacza błędne dane konta tego kanału.
- Po sprawdzeniu statusów ten sam przebieg wykonuje [reguły stanów zamówienia](#oznaczanie-przesyłki-sylius-jako-wysłanej)
  kanałów (sekcja „Order state rules” w wyjściu: liczniki Due, Shipped, Refused by Sylius, Busy, Failed, E-mail failed),
  a potem wysyła [e-maile o statusie](#e-mail-o-statusie-przesyłki). Obie fazy działają także przy wyłączonej
  synchronizacji statusów i nigdy nie wołają API; pojedyncze porażki nie zmieniają kodu wyjścia, a przerwana faza daje
  kod `3` (niżej). `--dry-run` tylko je liczy, `--channel` je zawęża, `--environment` nie.
- Ustawienie `status_sync.time_limit` przyjmuje 10–3600 s, a opcja `--time-limit` 1–3600 s.
- Opcje: `--limit=N` (1–1000), `--time-limit=S` (1–3600), `--channel=KOD`, `--environment=sandbox|production`,
  `--dry-run` (tylko liczy Zlecenia do sprawdzenia per kanał i środowisko; bez wywołań API i zapisów).
- Kod wyjścia: `0` przy każdym zwykłym zakończeniu (także limit czasu, wyłączona synchronizacja, trwający przebieg),
  `1` gdy nie udało się odczytać z bazy listy Zleceń do sprawdzenia (także z `--dry-run`) albo zapisać wyniku sprawdzenia
  statusu, albo magazyn blokad jest niedostępny (szczegóły na kanale logów `polkurier`), `2` przy
  błędnych opcjach, `3` przy przebiegu niepełnym:
  - przebieg wstrzymał host (limit 429 albo seria błędów) lub profil kanału (błąd uwierzytelnienia) — Zlecenia tego
    hosta lub profilu nie zostały sprawdzone;
  - faza reguł stanów zamówienia przerwała się: nie dało się odczytać listy przesyłek, oznaczanie nie może dalej działać
    w tym procesie (zamknięty menedżer encji) albo wystąpiły 3 porażki z rzędu;
  - faza e-maili o statusie przerwała się: błąd dziennika wysyłek albo 3 porażki z rzędu;
  - magazyn blokad był niedostępny przy rozpoczęciu jednej z tych dwóch faz.

  Pojedyncze nieudane sprawdzenia, oznaczenia i e-maile nie zmieniają kodu `0`. Przy `3` z fazy reguł lub e-maili
  zajrzyj do jej sekcji w wyjściu i do logu kanału `polkurier`. Trwale nieudane przesyłki (np. listener sklepu rzuca
  wyjątek), które przerywają fazę — 3 porażki z rzędu albo zamknięty menedżer encji — sygnalizują `3` w każdym przebiegu
  nawet przez 7 dni, aż oznaczysz je jako wysłane ręcznie albo naprawisz listener.
- Każdy przebieg jest zapisywany w tabeli `polkurier_status_sync_run` (czas, powód zakończenia, liczniki,
  wstrzymane hosty; wiersze starsze niż 30 dni są usuwane przy kolejnym zapisie). Karta statusu Zlecenia w panelu
  pokazuje ostatni przebieg i ostrzega, gdy od 3 godzin żaden się nie zakończył — zwykle oznacza to brak crona.
- Zlecenie, które Polkurier zgłosi jako anulowane (status `A`, np. anulowane w panelu Polkurier), wtyczka tylko
  oznacza jako „wymaga uwagi” i przestaje je sprawdzać. Przycisk „Przenieś do historii i wróć do szkicu” w karcie
  statusu przenosi je do historii anulowanych Zleceń i przywraca szkic przesyłki (bez wywołania API).
- Zamiast crona można użyć Symfony Scheduler: zadanie `RecurringMessage::every('15 minutes', new RunCommandMessage('polkurier:shipments:sync-statuses --no-interaction'))`
  w harmonogramie aplikacji sklepu (wymaga `symfony/scheduler` i działającego `messenger:consume`). Plugin nie
  rejestruje własnego harmonogramu. `RunCommandMessage` domyślnie rzuca wyjątek przy niezerowym kodzie wyjścia, także
  przy `3`; jeśli niepełny przebieg nie ma kończyć się błędem wiadomości, użyj `new RunCommandMessage('…', throwOnFailure: false)`.

#### Pojemność

Jeden przebieg sprawdza najwyżej `P = min(batch_limit, time_limit × requests_per_minute / 60)` Zleceń, a godzinowo
`P × 60 / odstęp crona w minutach`. Zlecenie doręczone po T dniach kosztuje około `24 × T + 3` sprawdzeń
(niedoręczone — do około 200 w ciągu 45 dni), więc zostaw zapas około 30%:

| Ustawienia | Sprawdzeń na godzinę | Nowych Zleceń na dobę (doręczenie w 2 dni) |
|---|---|---|
| cron co 15 min, `batch_limit` 200 (domyślnie) | 800 | ok. 375 |
| cron co 5 min, `batch_limit` 200 | 2400 | ok. 1100 |
| cron co 5 min, `batch_limit` 500, `requests_per_minute` 125, `time_limit` 240 | 6000 | ok. 2800 |

Gdy brakuje pojemności, zwiększaj kolejno: `batch_limit` (do `time_limit × requests_per_minute / 60`), częstotliwość
crona, a na końcu `requests_per_minute` — limit Polkurier jest liczony na adres IP sklepu, wspólnie z panelem i
checkoutem. Wielkość kolejki pokazuje `polkurier:shipments:sync-statuses --dry-run --limit=1000`. `polkurier:diagnose`
ostrzega (`status_sync.backlog`), gdy Zlecenia czekają na sprawdzenie dłużej niż 3 godziny albo gdy trzy ostatnie
przebiegi skończyły się na limicie czasu z niesprawdzonymi Zleceniami; ta sama kontrola i kolumna „Nieosiągnięte”
(Zlecenia z listy przebiegu, do których nie doszedł przed limitem czasu) są na stronie „Stan integracji”.

### Ustawienia instalacji

Poniższe ustawienia dotyczą całej instalacji.

<!-- polkurier-config-reference:start -->
```yaml
# config/packages/polkurier_sylius.yaml
polkurier_sylius:
    transport: mock               # mock (domyślnie) | http — http łączy się z prawdziwym API
    order_submission:             # tworzenie Zleceń (create_order) w prawdziwym API
        enabled: true             # false wyłącza tworzenie Zleceń w całej instalacji; mock zawsze symuluje
        application_id: 'ea51f8ec-e0e6-4681-8a6d-ca4e98907b9d' # external_application_id wysyłany z każdym create_order: 1–50 liter, cyfr lub myślników, stały dla instalacji
    timeouts:
        connect: 5                # s, 0.1–30, nie więcej niż total
        total: 30                 # s, 1–55
    rate_limit:
        limit: 250                # żądań na host w oknie, 1–500; limit API to 500 / 60 s na adres IP, więc limit × 60 ≤ 500 × interval (przy interval 1 najwyżej 8)
        interval: 60              # s, 1–3600, okno przesuwne
        cache_pool: cache.app     # pula PSR-6 na stan blokady po 429
        lock_factory: lock.factory
    status_sync:                  # polecenie polkurier:shipments:sync-statuses (cron)
        enabled: true             # false: polecenie nic nie robi; ręczne odświeżanie w panelu działa dalej
        requests_per_minute: 60   # 1–250; razem z rate_limit najwyżej połowa limitu: rpm × interval ≤ 30 × limit
        batch_limit: 200          # Zleceń na przebieg, 1–1000 (domyślne --limit)
        time_limit: 240           # s, 10–3600 (domyślne --time-limit); krócej niż odstęp crona
    checkout:                     # wywołania API z checkoutu sklepu (punkt odbioru, token mapy)
        timeouts:
            connect: 2            # s, 0.1–10, nie więcej niż total
            total: 8              # s, 1–15; klient czeka, a sesja jest w tym czasie zablokowana
        cache_pool: cache.app     # pula PSR-6 na potwierdzone punkty (15 min) i tokeny mapy (3 h)
        shop_budget: 100          # wywołań ze sklepu w oknie rate_limit.interval, 1–500, ściśle mniej niż rate_limit.limit (reszta zostaje dla panelu)
        account_budget: 60        # wywołań jednego konta Polkurier w tym samym oknie, ≤ shop_budget; po pominięciu: 60 % shop_budget (min. 1), żeby jedno konto nie zagłodziło pozostałych; 0 wyłącza limit konta
        client_lookups:           # wywołań API (chybień cache) wywołanych przez jeden adres IP klienta
            limit: 20             # 1–1000; na adres IPv4 lub prefiks IPv6 /64
            network_limit: 100    # 1–5000, nie mniej niż limit; zbiorczo na prefiks IPv6 /56 (256 prefiksów /64); IPv4 bez limitu zbiorczego
            interval: 600         # s, 60–86400
        negative_cache_ttl: 120   # s, 0–900; jak długo pamiętać „punkt nie istnieje”; 0 wyłącza
        cart_attempts:
            limit: 30             # akcji punktu (mapa, wybór) jednego koszyka w oknie
            interval: 600         # s, 60–86400
    carrier_catalog:
        cache_pool: cache.app     # pula PSR-6 na pobrane listy przewoźników (per konto, 30 dni)
        stale_after: 86400        # s, 60–2592000; po tym czasie panel prosi o odświeżenie listy
    pickup_windows:
        auto_fetch: true          # szkic przesyłki sam pobiera godziny podjazdu kuriera po otwarciu (cache 30 min, po porażce przerwa 300 s); false: tylko przycisk „Pobierz terminy odbioru”
    update_check:
        enabled: true             # komunikat o nowszym wydaniu pluginu (Packagist, najwyżej raz na 12 h); false: bez ruchu do repo.packagist.org
    bulk:
        max_shipments: 50         # 1–200; najwięcej przesyłek na stronie „Wysyłka masowa” i numerów w jednej zbiorczej etykiecie lub protokole
        label_group_size: 20      # 1–200; zamówień w jednym pliku zbiorczej etykiety (jedno get_label), najwyżej max_shipments; większa grupa jest dzielona na pliki
        time_budget: 30           # s, 10–300; po tym czasie partia nie zaczyna kolejnego Zlecenia (trwające kończy się w czasie z „Limity czasu serwera”)
    additional_point_services: {} # usługi z punktem odbiorcy spoza wbudowanej tabeli: {KOD_USŁUGI: DOSTAWCA_MAPY}
    default_urls:                 # proponowane URL-e profili; dozwolone wyłącznie z tym samym schematem i portem
        sandbox: 'https://api-sandbox.polkurier.pl'
        production: 'https://api.polkurier.pl'
    additional_allowed_hosts: []  # dodatkowe hosty API: 'host' lub 'host:port' (1–65535), bez schematu i ścieżki; bez portu tylko 443/80
    allow_insecure_http: false    # http:// wyłącznie dla additional_allowed_hosts (lokalny serwer deweloperski)
    encryption:
        key_path: '%env(resolve:SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH)%' # plik klucza szyfrującego tokeny API
    points_map:                   # widżet mapy punktów w checkoucie, per środowisko API
        sandbox:
            script: 'https://maps-sandbox.polkurier.pl/assets/dist/points-map.bundle.js'
            stylesheet: 'https://maps-sandbox.polkurier.pl/assets/dist/points-map.css'
            base_url: 'https://maps-sandbox.polkurier.pl'
        production:
            script: 'https://maps.polkurier.pl/assets/dist/points-map.bundle.js'
            stylesheet: 'https://maps.polkurier.pl/assets/dist/points-map.css'
            base_url: 'https://maps.polkurier.pl'
    admin_points_map:             # mapa punktów w panelu: szkic Zlecenia (ADR-0012) i nadawca (ADR-0037)
        enabled: false            # true: „Wybierz na mapie” przy punkcie odbiorcy w szkicu i punkcie nadania nadawcy (skrypt hosta map w sesji admina); false: tylko wpisanie identyfikatora
```
<!-- polkurier-config-reference:end -->

Blok między znacznikami jest pilnowany testem w repozytorium deweloperskim
(`tests/Unit/Documentation/ReadmeConfigurationDriftTest.php`, poza paczką Composera):
drzewo kluczy i wartości domyślne muszą zgadzać się z `src/DependencyInjection/Configuration.php`. Zmieniając
konfigurację, popraw oba miejsca.

- **Sklep za reverse proxy lub load balancerem:** limit `checkout.client_lookups` rozpoznaje klienta po
  `Request::getClientIp()`. Skonfiguruj `framework.trusted_proxies` (i `trusted_headers`), inaczej wszyscy klienci
  dzielą adres proxy i jego limit (`php bin/console polkurier:diagnose` ostrzega przy pustym `trusted_proxies`). Adresy IPv6 są
  liczone per /64 oraz zbiorczo per /56 (`client_lookups.network_limit`); transport `mock` nie jest limitowany.
  Po przekroczeniu czasu połączenia z API wyszukiwanie punktów danego konta robi 30-sekundową przerwę bez wywołań.
- **Ruch rozproszony (boty):** limity `checkout.client_lookups` zatrzymują pojedynczego klienta i jedną sieć,
  a `shop_budget` i `account_budget` chronią limit API. Ruch z wielu adresów IP naraz może jednak wyczerpać wspólną
  pulę i do jej odnowienia wyłączyć wyszukiwanie punktów odbioru wszystkim klientom; plugin nie odróżni takiego ruchu
  od zwykłych klientów. Ochrona przed nim należy do brzegu sklepu: WAF, CDN albo limit żądań na reverse proxy dla tras
  checkoutu.
- **Domyślny budżet konta (zmiana w 0.2.0):** `checkout.account_budget` bez wpisu to 60 % `shop_budget`. Sklep z jednym
  kontem Polkurier może więc wykorzystać w checkoucie tylko tyle; ustaw `account_budget` jawnie albo `0`, aby wyłączyć limit konta.
- **Kilka serwerów aplikacji:** opcje `cache_pool` (także `checkout.cache_pool`) i `lock_factory` muszą wskazywać magazyn współdzielony przez wszystkie
  serwery (np. Redis). Domyślne `cache.app` i `lock.factory` są lokalne — każdy serwer liczyłby limit osobno,
  a blokada po odpowiedzi 429 nie obejmowałaby pozostałych.
- **Po odpowiedzi 429** plugin wstrzymuje ruch do danego hosta API na co najmniej 60 s; każda kolejna odmowa
  podwaja przerwę, najwyżej do 900 s, a do przerwy dochodzi losowe opóźnienie do kilku sekund, żeby kilka instalacji
  za jednym adresem IP nie wracało równocześnie. Nagłówek `Retry-After` z odpowiedzi może przerwę tylko wydłużyć:
  obowiązuje dłuższa z wartości (narastającej przerwy i `Retry-After`), a sam `Retry-After` jest obcinany do 3600 s.
  Po upływie przerwy przechodzi jedno żądanie próbne: jego odpowiedź zamyka bezpiecznik, kolejna odmowa otwiera go
  na dłużej. Gdy magazyn stanu jest niedostępny, wywołanie jest odrzucane przed wysłaniem. Dotyczy to wszystkich
  kanałów sklepu, bo Polkurier liczy limit na adres IP. Awaria magazynu wskazanego w `rate_limit.cache_pool` albo
  `rate_limit.lock_factory` (np. niedostępny Redis) zatrzymuje więc wywołania API Polkurier do czasu jego powrotu:
  w panelu, w cronie statusów i w checkoucie, gdzie działają tylko odpowiedzi zapamiętane wcześniej w
  `checkout.cache_pool`. To świadomy wybór — bez wspólnego stanu plugin nie umie dotrzymać limitu na adres IP. Zapewnij
  temu magazynowi taką samą dostępność jak bazie sklepu.
- **Pula `carrier_catalog.cache_pool`** przechowuje cztery rodzaje danych: pobrane listy usług przewoźników (osobno
  dla każdego konta, 30 dni; po `stale_after` panel prosi o odświeżenie, ale starsza lista nadal jest używana), pobrane
  godziny podjazdu kuriera (30 minut, a po nieudanym pobraniu przerwa 300 s bez automatycznego ponawiania), wynik
  sprawdzenia nowszego wydania pluginu (`update_check`, 12 h po sukcesie, 1 h po porażce) oraz pamięć o dostępności
  weryfikacji rachunku bankowego na koncie Polkurier (30 dni, z przerwą 300 s po nieudanym odczycie).
  Nie jest to trwała baza: po wyczyszczeniu puli lista usług trzeba pobrać ponownie przyciskiem **Pobierz usługi**
  (status usług w mapowaniach pokazuje wtedy „niesprawdzona”), a pozostałe wpisy odbudowują się przy użyciu.
  Na produkcji wskaż pulę trwałą i współdzieloną (np. Redis); domyślne `cache.app` zostaje domyślne.
- **Mapa punktów:** token mapy działa tylko na hoście map swojego środowiska, dlatego `points_map` ma osobne
  adresy dla sandboxa i produkcji (`script` i `stylesheet` mogą też być ścieżką na hoście sklepu, np. kopią plików;
  http wyłącznie z `allow_insecure_http`). Pliki widżetu nie mają wersji w nazwie i nie wysyłają nagłówków CORS,
  więc plugin ładuje je bez `integrity` (SRI). Widżet pojawia się tylko na transporcie `http`; transport `mock`
  pokazuje zamiast niego punkty symulowane.
- **Content Security Policy:** jeżeli sklep wysyła nagłówek CSP, dopuść dla strony checkoutu i — przy włączonym
  `admin_points_map` — dla stron szkicu Zlecenia i edycji nadawcy (host map to
  `maps.polkurier.pl` albo `maps-sandbox.polkurier.pl`, zależnie od środowiska):

  | Dyrektywa | Źródła |
  |---|---|
  | `script-src` | host map (albo tylko `'self'`, jeśli pliki widżetu są hostowane w sklepie) |
  | `style-src` | host map, `https://fonts.googleapis.com` (widżet dodaje czcionkę Roboto); możliwe, że także `'unsafe-inline'` |
  | `font-src` | `https://fonts.gstatic.com` |
  | `connect-src` | host map (zapytanie o punkty z ciasteczkami, poprzedzone CORS preflight) |
  | `img-src` | `https://tile.openstreetmap.org`, `https://www.polkurier.pl` (ikony), `data:` |

  `'unsafe-inline'` w `style-src` i `data:` w `img-src` nie są jeszcze potwierdzone przez Polkurier — sprawdź
  konsolę przeglądarki po włączeniu polityki. Skrypty wtyczki nie używają kodu inline i pochodzą z domeny sklepu
  (`script-src 'self'`). Loga przewoźników
  pochodzą z domeny sklepu (`img-src 'self'`).
- **Prywatność:** po kliknięciu **Wybierz punkt na mapie** przeglądarka klienta łączy się bezpośrednio z hostem
  map Polkurier (który widzi adres IP klienta i wpisaną frazę wyszukiwania) oraz z serwerami OpenStreetMap
  (kafelki mapy), Google Fonts (czcionka) i `www.polkurier.pl` (ikony). Uwzględnij to w polityce prywatności
  sklepu. Lista hostów opisuje widżet mapy w wersji z listopada 2026 i może się zmienić po stronie Polkurier.
  Przed kliknięciem strona checkoutu nie łączy się z żadnym z tych hostów.
- **Informacja o nowszym wydaniu pluginu** (`update_check.enabled`, domyślnie `true`): po otwarciu szkicu przesyłki
  panel pyta w tle serwer Packagist (`https://repo.packagist.org/p2/polkurier/sylius-plugin.json`, zwykły GET bez danych
  sklepu, stały `User-Agent`) i pokazuje komunikat, gdy jest nowsze wydanie; wynik jest pamiętany w cache (12 h po
  sukcesie, 1 h po porażce), a strona szkicu i „Stan integracji” czytają tylko cache. Przy transporcie `http` serwer
  musi więc móc połączyć się z `repo.packagist.org:443` (HTTPS) — dopuść ten host w firewallu wychodzącym albo wyłącz
  funkcję. Wersje inne niż stabilne `X.Y.Z` (gałąź, wydanie wstępne, repozytorium deweloperskie) nie są sprawdzane;
  transport `mock` niczego nie wysyła.
- **Logi** trafiają na kanał Monolog `polkurier` i nie zawierają loginów, tokenów ani danych odbiorców.
  Błąd pokazany w panelu ma identyfikator korelacji, który odnajduje wpis w logu.
- **Profiler Symfony:** w środowisku z włączonym profilerem (`dev`, czasem staging) dane formularza, w tym wpisany
  token API, trafiają jawnym tekstem do `var/cache/<env>/profiler`. Nie wpisuj produkcyjnych tokenów w takim
  środowisku; produkcja (`APP_ENV=prod`) nie zbiera tych danych.
- **Proxy wychodzące:** klient HTTP pluginu nie dziedziczy opcji `framework.http_client`, ale — jak każdy klient
  Symfony — używa zmiennych środowiskowych `HTTPS_PROXY`/`HTTP_PROXY`/`NO_PROXY`. Jeżeli serwer je ustawia,
  żądania do API Polkurier (z tokenem w treści) idą przez to proxy; TLS jest zestawiany end-to-end (CONNECT),
  ale proxy widzi host docelowy i czas żądań. Dodaj hosty API do `NO_PROXY`, jeśli ruch nie powinien przez nie iść.
- **Strony panelu:** plugin nie wysyła własnego nagłówka CSP na stronach panelu (poza `sandbox` dla pobieranej
  etykiety PDF). Szablony nie używają `|raw` ani skryptów inline. Statyczne pliki pluginu z domeny sklepu ładują
  tylko dwie strony: szkic Zlecenia (`bundles/polkuriersyliusplugin/admin-shipment-draft.js` — fokus wierszy paczek,
  zawsze; `checkout-pickup-point.js` — mapa punktów, przy usłudze punktowej i włączonej mapie) i edycja nadawcy
  (`checkout-pickup-point.js`, tylko przy włączonej mapie).
  **Mapa punktów w panelu jest domyślnie wyłączona** (`admin_points_map.enabled: false`). Po jej włączeniu kliknięcie
  **Wybierz na mapie** ładuje do strony panelu skrypt widżetu z hosta map Polkurier, bez `integrity` (SRI) — kod ten
  działa w sesji administratora. Przejęcie hosta map albo podmiana pliku dałaby mu dostęp do panelu (CWE-829), więc
  włączenie mapy to świadoma decyzja. Ogranicz to ryzyko: zostaw mapę wyłączoną (punkt wpisuje się identyfikatorem
  i potwierdza przyciskiem), hostuj pliki widżetu w sklepie (`points_map.*.script` i `stylesheet` jako ścieżka)
  albo wyślij na stronach panelu nagłówek CSP z tabeli wyżej. Przy ścisłym CSP mapa się nie otworzy, karta pokaże
  komunikat, a wpisanie identyfikatora punktu działa dalej. Host map widzi adres IP admina; skrypt mapy ładuje się
  dopiero po kliknięciu (ADR-0012, ADR-0037). W checkoutcie mapy nie da się wyłączyć — to jedyny sposób wyboru
  punktu przez klienta; ryzyko jest tam ograniczone do strony checkoutu.

## Praca z przesyłkami

Wszystkie akcje wykonuje administrator na stronie zamówienia Sylius, w karcie przesyłki. Każda przesyłka Sylius ma
własny szkic i co najmniej jedno Zlecenie Polkurier (kolejne powstają przez [dodatkową paczkę](#praca-z-przesyłkami),
krok 11); zamówienie z kilkoma przesyłkami ma więc kilka niezależnych szkiców, a przy każdym utworzonym Zleceniu
osobny przycisk etykiety. Tworzenie, anulowanie, pobieranie etykiety i odświeżanie
statusu to osobne, jawne akcje (formularze POST z tokenem CSRF); Zlecenie nie powstaje samo po złożeniu zamówienia.
Wyświetlenie strony szkicu ani strony Zlecenia nie tworzy ani nie zmienia niczego w Polkurier — wyjątkiem jest
automatyczne pobranie godzin podjazdu kuriera po otwarciu szkicu (`pickup_windows.auto_fetch`, tylko odczyt).
`create_order` niesie stałe pole `platform` identyfikujące wtyczkę (`pl.polkurier.sylius`), dzięki czemu Zlecenia są
w Polkurier przypisane do wtyczki Sylius.

1. **Szkic.** W karcie przesyłki kliknij **Otwórz szkic Polkurier** (dla przesyłki już oznaczonej jako wysłana:
   **Przygotuj Zlecenie Polkurier**). Szkic jest wyliczany z zamówienia i konfiguracji kanału: usługa z mapowania
   metody dostawy, [nadawca](#nadawcy), odbiorca, paczki ([szablon paczki](#szablony-paczek)), pobranie z metody
   płatności, punkt odbioru wybrany przez klienta oraz [ustawienia wysyłki](#ustawienia-wysyłki). Plugin pozwala utworzyć Zlecenie
   tylko dla zamówienia w stanie „nowe” lub „zrealizowane” i przesyłki „gotowej” lub „wysłanej”; w innych stanach
   szkic jest tylko do odczytu. Sekcja **Problemy** wypisuje braki i błędy; Zlecenie można utworzyć dopiero, gdy
   nie ma błędów (ostrzeżenia nie blokują; zamówienie nieopłacone bez pobrania wymaga potwierdzenia, krok 4).
2. **Edycja.** Formularz szkicu pozwala zmienić m.in. usługę, nadawcę, ulicę odbiorcy, paczki (**Dodaj paczkę**),
   pobranie, ubezpieczenie, usługi dodatkowe i pola przewoźnika, [adres na etykiecie](#adresy-na-etykiecie) oraz odbiór przez kuriera
   (**Pobierz terminy odbioru**, **Zapisz odbiór**) i punkt odbioru odbiorcy (**Sprawdź i zapisz punkt**; punkt jest
   sprawdzany w Polkurier). Przy usłudze punktowej **Wybierz na mapie** otwiera mapę punktów Polkurier (ten sam
   widżet co w checkoutcie); wybrany punkt jest sprawdzany i zapisywany tak samo jak wpisany ręcznie. Na transporcie
   `mock` zamiast mapy jest lista punktów symulowanych. Mapa (i lista symulowana) jest domyślnie wyłączona; włącza ją
   `admin_points_map.enabled: true` (zob. „Strony panelu” w [Ustawieniach instalacji](#ustawienia-instalacji)). **Zapisz szkic** zapisuje zmiany; **Przywróć** (przy sekcji) i **Przywróć wartości z zamówienia**
   wracają do danych zamówienia. Zmienione sekcje są oznaczone „Edytowany”. Usługi dodatkowe (płatne) to: dwa SMS-y
   do odbiorcy (po nadaniu i przy wydaniu do doręczenia; oba wymagają polskiego numeru komórkowego i nie są dostępne
   dla UPS), kurier z etykietą, dostawa weekendowa (tylko Paczkomat InPost, od czwartku 18:00 do piątku 18:00), zwrot
   dokumentów, wniesienie przesyłki, dostawa w sobotę, powiadomienie telefoniczne odbiorcy, opony, doręczenie do rąk
   własnych i „ostrożnie”. Szkic oferuje tylko usługi, które przewoźnik zgłasza jako dostępne; SMS-ów lista
   przewoźnika nie raportuje, więc decyduje Polkurier. Gdy zamówienie z pobraniem ma kilka
   przesyłek, kwotę pobrania trzeba wpisać ręcznie dla każdej z nich (inaczej szkic ma błąd „Zamówienie ma kilka
   przesyłek; każda dostałaby kwotę całego zamówienia…”).
3. **Wycena.** **Zapisz i wyceń** (lub **Wyceń** przy szkicu tylko do odczytu) pyta Polkurier o cenę zapisanego
   szkicu; **Porównaj ceny** wycenia go każdą usługą konta (ceny orientacyjne), a **Wybierz** przy usłudze
   podstawia ją do szkicu. Wycena jest dostępna, gdy szkic ma kompletne dane.
4. **Utworzenie Zlecenia.** **Zapisz i utwórz Zlecenie…** (przycisk jest tylko wtedy, gdy szkic nie ma błędów, a tworzenie
   nie zostało wyłączone przez `order_submission.enabled: false`) otwiera stronę potwierdzenia
   z podsumowaniem tego, co zostanie wysłane, i ostrzeżeniem środowiska („PRODUKCJA: to utworzy prawdziwe, płatne
   Zlecenie Polkurier.”). Przycisk **Utwórz Zlecenie** wysyła żądanie jednorazowo; plugin nigdy nie ponawia go
   automatycznie. Dla przesyłki już oznaczonej w Sylius jako wysłana trzeba dodatkowo zaznaczyć potwierdzenie, że
   paczka nie została nadana inną drogą, a dla zamówienia nieopłaconego bez pobrania — że kurier nie pobierze należności
   (szkic pokazuje wtedy czerwony alert z metodą płatności). Po utworzeniu strona **Przesyłka Polkurier** pokazuje numer Zlecenia, listy
   przewozowe, cenę, link śledzenia i próby (z identyfikatorem korelacji). Plugin nie zmienia stanu przesyłki ani
   zamówienia w Sylius, chyba że kanał ma włączoną [regułę](#oznaczanie-przesyłki-sylius-jako-wysłanej); list przewozowy zapisuje w polu śledzenia przesyłki Sylius tylko wtedy, gdy jest puste, i nie
   nadpisuje innego numeru (przy innym numerze zostaje numer Sylius, a przycisk **Zapisz numer w Sylius** zapisuje numer
   z Polkurier, gdy pole jest puste). Jedyny wyjątek to numer anulowanego Zlecenia tej samej przesyłki — patrz krok 7. Gdy Sylius wysyła przesyłkę („Wyślij”) z pustym polem śledzenia, np. z formularza
   otwartego przed utworzeniem Zlecenia, plugin wpisuje tam numer listu przed zapisem, więc trafia on też do e-maila
   o wysyłce. Numeru wpisanego w formularzu nie zmienia. Przy adapterze maszyny stanów winzou działa to tylko dla
   formularza w panelu.
5. **Etykieta.** **Pobierz etykietę (PDF)** na stronie Zlecenia albo w karcie przesyłki zamówienia pobiera plik na
   żądanie. Plugin niczego nie przechowuje: każde kliknięcie to osobne wywołanie Polkurier, a plik trafia do
   przeglądarki z nagłówkami `Cache-Control: private, no-store` i `Content-Disposition: attachment`. Obsługiwany jest
   wyłącznie PDF — gdy przewoźnik zwróci inny format (np. ZPL), plugin odmawia i trzeba ustawić PDF dla przewoźnika
   w panelu Polkurier. Przycisk jest dostępny tylko dla Zlecenia w stanie „Utworzone”. Etykieta, której Polkurier nie
   zwraca (anulowane Zlecenie, Zlecenie innego konta, etykieta jeszcze niegotowa), kończy się komunikatem
   „niedostępna”. Obok jest **Pobierz protokół (PDF)**: protokół zdawczo-odbiorczy tego Zlecenia z Polkurier, pobierany
   tak samo (na żądanie, bez przechowywania, tylko dla „Utworzone”). Polkurier wystawia protokół tylko Zleceniu
   z numerem listu przewozowego; bez numeru plugin prosi o odświeżenie statusu. Protokół zawiera dane nadawcy
   i odbiorcy, więc obowiązują te same zasady co przy etykiecie. Protokół wielu Zleceń naraz pobierzesz ze strony
   „Wysyłka masowa” (sekcja **Protokół zdawczo-odbiorczy**).
6. **Status.** Karta **Status w Polkurier** pokazuje ostatni znany status (`O`, `P`, `OC`, `WP`, `D`, `Z`, `W`, `A`
   z opisami w języku panelu). **Odśwież status** sprawdza go od razu (najwyżej raz na 60 s dla jednego Zlecenia); poza tym
   statusy odświeża cron ([Automatyczne sprawdzanie statusów Zleceń](#automatyczne-sprawdzanie-statusów-zleceń)).
7. **Anulowanie.** **Anuluj Zlecenie** otwiera stronę potwierdzenia: zaznacz „Potwierdzam, że chcę anulować to Zlecenie
   Polkurier.” i kliknij **Anuluj Zlecenie Polkurier**. Anulowanie w Polkurier może nie dotrzeć do przewoźnika
   (np. paczka została już odebrana), a środki mogą nie zostać zwrócone — sprawdź wynik w panelu Polkurier. Po
   potwierdzonym anulowaniu Zlecenie trafia do historii („Anulowane Zlecenia Polkurier”), a przesyłka wraca do
   szkicu i można ją nadać ponownie. Anulowanie nie zmienia stanu przesyłki w Sylius (przesyłki oznaczonej już jako wysłana też nie cofa).
   Numer listu anulowanego Zlecenia znika z pola śledzenia Sylius od razu, chyba że przesyłka jest już wysłana —
   wtedy zostaje (wysłana przesyłka nie traci numeru), a nowe Zlecenie tej przesyłki go zastępuje: przy utworzeniu,
   sprawdzeniu w Polkurier, odświeżeniu statusu, w cronie albo przyciskiem **Zastąp numerem z Polkurier** (strona Zlecenia
   pokazuje wtedy „Przesyłka Sylius ma numer listu anulowanego Zlecenia tej przesyłki”). Zastępowany jest wyłącznie numer
   identyczny z numerem anulowanego, niesymulowanego Zlecenia tej przesyłki; numer wpisany ręcznie zostaje. Plugin nie
   wysyła ponownie e-maila Sylius o wysyłce; jeśli klient dostał go ze starym numerem, wyślij go ponownie ikoną Sylius
   „Wyślij ponownie e-mail z potwierdzeniem wysyłki” przy przesyłce. Zmiana trafia do bazy bez zdarzeń Doctrine, więc
   integracje, które skopiowały numer przy „Wyślij”, zobaczą ją tylko po `updated_at` przesyłki.
8. **Wynik niepewny (Zlecenie).** Po timeoucie albo błędzie po wysłaniu żądania plugin nie wie, czy Zlecenie powstało:
   przesyłka dostaje stan **Nieznany wynik**, a ponowne utworzenie jest zablokowane. Użyj **Sprawdź w Polkurier**
   (sprawdza `get_orders`; znalezione Zlecenie zostaje przypięte do przesyłki, kolejne sprawdzenie jest możliwe po
   30 s). Jeśli Zlecenia w Polkurier nie ma, **Zwolnij Zlecenie** otwiera stronę **Zwolnij przesyłkę do ponownej
   próby**: po niedawnym (do 15 min) jednoznacznym sprawdzeniu wystarczy kliknąć **Zwolnij przesyłkę**, bez niego trzeba
   zaznaczyć oświadczenie, że w panelu Polkurier nie ma Zlecenia z tym identyfikatorem zewnętrznym, oraz „Rozumiem,
   że może to utworzyć zdublowane Zlecenie.”. Stan **Wysyłanie** starszy niż 120 s jest traktowany jak „Nieznany wynik”.
9. **Wynik niepewny (anulowanie).** Stan **Nieznany wynik anulowania** wymaga **Sprawdź anulowanie** albo, gdy
   to nie rozstrzyga, **Rozstrzygnij ręcznie**: znajdź Zlecenie w panelu Polkurier i zapisz, czy jest anulowane, czy
   nadal aktywne („Zapisz decyzję”). Błędny wybór rozjedzie przesyłkę z Polkurier.
10. **Zlecenie anulowane w Polkurier.** Status `A` wykryty przy odświeżeniu przenosi się do historii przyciskiem
    **Przenieś do historii i wróć do szkicu** (bez wywołania API); szczegóły w sekcji o automatycznym sprawdzaniu statusów.
11. **Dodatkowa paczka.** Gdy przesyłka ma już utworzone Zlecenie, a trzeba nadać jeszcze jedną paczkę (zapomniany
    towar, drugi karton, wymiana), na stronie Zlecenia kliknij **Nadaj dodatkową paczkę**. API Polkurier nie pozwala
    dopisać paczki do istniejącego Zlecenia, więc powstaje osobne Zlecenie, **płatne osobno**; liczba Zleceń jednej
    przesyłki nie jest ograniczona. Przed przypadkowym mnożeniem chronią dwa jawne kroki:
    1. **Przygotowanie.** Strona **Nadaj dodatkową paczkę** pokazuje Zlecenie, które pozostaje aktywne (etykieta,
       status i anulowanie nadal działają na jego stronie), i skutki akcji. Po zaznaczeniu „Rozumiem, że powstanie
       osobne, płatne Zlecenie, a obecne pozostaje aktywne.” i kliknięciu **Przygotuj dodatkową paczkę** (POST, CSRF,
       bez wywołania API) plugin odłącza dotychczasowe Zlecenie od szkicu i otwiera nowy szkic przesyłki. Dostępne
       tylko dla Zlecenia w stanie „Utworzone”: stany niepewne (kroki 8 i 9) trzeba najpierw rozstrzygnąć, a Zlecenie
       anulowane w Polkurier przenieść do historii (krok 10). Przy `order_submission.enabled: false` przygotowanie jest
       odmawiane. Odłączenia nie da się cofnąć; zapisuje się w dzienniku operacji.
    2. **Utworzenie.** Nowy szkic przejmuje decyzję o zamówieniu kuriera, ale dzień odbioru trzeba wybrać ponownie.
       Szkic edytujesz i tworzysz jak zwykle (kroki 2–4), ale strona potwierdzenia wylicza żywe Zlecenia
       przesyłki i wymaga zaznaczenia „Potwierdzam utworzenie dodatkowego Zlecenia obok wymienionych.”. Potwierdzenie
       jest związane z zestawem tych Zleceń: stary formularz po zmianie zestawu nie utworzy Zlecenia. Jeśli żądanie jest
       identyczne jak żywe Zlecenie, strona pokazuje czerwone ostrzeżenie (bez blokady).

    Nowy szkic dziedziczy nadawcę, nadpisanie odbiorcy, punkt odbioru, usługę, adres na etykiecie, usługi dodatkowe,
    pola przewoźnika i opis. **Wyzerowane** są: paczki (wypełnij od nowa), pobranie wraz z rachunkiem, ubezpieczenie
    i odbiór kuriera. Pobranie jest domyślnie **wyłączone**, a po ręcznym włączeniu wymaga wpisanej kwoty. Ubezpieczenie
    „wartość zamówienia” jest pomijane z ostrzeżeniem (stała kwota działa bez zmian).

    Pierwsze Zlecenie pozostaje aktywne: ma własną stronę (**Pozostałe Zlecenia tej przesyłki** → **Otwórz**) z etykietą,
    statusem i anulowaniem; każde żywe Zlecenie odświeża cron statusów osobnym `get_orders`. Pole śledzenia przesyłki
    Sylius (`tracking`) zachowuje numer najstarszego żywego, niesymulowanego Zlecenia i nie jest promowane po jego
    anulowaniu; numery pozostałych Zleceń widać w panelu (stan „inny numer”), a klient dostaje je tylko przez
    [śledzenie na koncie klienta](#śledzenie-na-koncie-klienta), jeśli je włączysz.

    Alternatywa, gdy przewoźnik **nie odebrał jeszcze** przesyłki: anuluj Zlecenie (krok 7) i nadaj je ponownie z kilkoma
    paczkami w jednym szkicu (**Dodaj paczkę**) — jedno Zlecenie, jedna opłata.

Lista prób wywołań API per przesyłka: **Polkurier → Dziennik operacji** ([Diagnostyka](#diagnostyka)). Akcje na
przesyłce wymagają roli administratora; zakres uprawnień: [Polityka zgodności](#polityka-zgodności).

### Szybka akcja na liście zamówień

Na liście **Sprzedaż → Zamówienia** (i na liście zamówień w karcie klienta) każde zamówienie z przesyłką wartą otwarcia
ma w kolumnie akcji ikonę ciężarówki. Prowadzi ona na stronę przesyłki Polkurier: szkic albo Zlecenie (ADR-0026).

- Kolor ikony to stan: zielony — Zlecenie utworzone (także szkic dodatkowej paczki obok żywych Zleceń), lazurowy —
  operacja w toku, pomarańczowy — wynik niepewny, czerwony — stan nieczytelny, szary — szkic. Podpowiedź pokazuje stan,
  numer Zlecenia, liczbę dodatkowych Zleceń („+N więcej”) i znacznik symulacji.
- Ikona szkicu pojawia się, gdy zamówienie i przesyłka pozwalają nadać Zlecenie (te same stany co na stronie
  zamówienia) **i** metoda dostawy ma mapowanie na usługę w kanale zamówienia albo szkic już istnieje. Przesyłkę
  metody bez mapowania (usługa wybrana w szkicu) otwierasz ze strony zamówienia.
- Ikona Zlecenia jest zawsze, niezależnie od stanów Sylius. Zamówienia anulowane bez Zlecenia i zamówienia bez
  przesyłki nie mają ikony.
- Zamówienie z kilkoma przesyłkami ma menu z pozycją na każdą przesyłkę.
- Lista niczego nie tworzy i nie wywołuje API: to tylko link. Stan wszystkich wierszy strony pochodzi z jednego
  zapytania SQL.

Usunięcie akcji z listy (np. przy własnej siatce zamówień albo zmienionych nazwach tabel Sylius) — mutator siatki
w sklepie (tak samo usuwasz zbiorczą akcję „Polkurier: wyślij zaznaczone”: `removeAction(OrderListShipmentActionMutator::BULK_ACTION, 'bulk')`):

```php
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\OrderListShipmentActionMutator;
use Sylius\Component\Grid\Attribute\AsGridMutator;
use Sylius\Component\Grid\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Mutator\GridMutatorInterface;

#[AsGridMutator(grid: 'sylius_admin_order', priority: -10)] // ujemny priorytet: po mutatorze wtyczki
final class RemovePolkurierOrderListAction implements GridMutatorInterface
{
    public function __invoke(GridBuilderInterface $gridBuilder): void
    {
        $gridBuilder->removeAction(OrderListShipmentActionMutator::ACTION, 'item');
    }
}
```

### Filtr „Polkurier” na liście zamówień

Lista **Sprzedaż → Zamówienia** (i lista zamówień w karcie klienta) ma filtr **Polkurier** (ADR-0038). Osobnej
kolumny nie ma — stan przesyłki pokazuje ikona ciężarówki w kolumnie akcji.

- Wartości filtra (`criteria[polkurier]=…`):

  | Wartość | Zamówienia |
  |---|---|
  | Do nadania (`to_send`) | szkic: zamówienie nowe, przesyłka gotowa, metoda zmapowana w kanale albo szkic istnieje, nic jeszcze nie nadano |
  | Zlecenie utworzone (`created`) | co najmniej jedno utworzone Zlecenie nieanulowane przez Polkurier (z doręczonymi) |
  | Doręczone (`delivered`) | Zlecenie ze statusem przewoźnika „doręczone” |
  | Wymaga uwagi (`attention`) | wynik niepewny, zawieszone wysyłanie lub anulowanie, Zlecenie anulowane przez Polkurier, problem z doręczeniem, zwrot |
  | Bez Zlecenia (`none`) | żadna przesyłka zamówienia nie ma żywego Zlecenia |

  Przy kilku przesyłkach wystarczy, że jedna spełnia warunek. Filtr nie rozróżnia sandboksa i produkcji.
- Stan jest efektywny, jak na stronie przesyłki: wysyłanie albo anulowanie zawieszone dłużej niż 2 minuty to wynik
  niepewny. Tak samo liczy go ikona ciężarówki: czerwona — Zlecenie anulowane przez Polkurier albo stan nieczytelny,
  pomarańczowa — wynik niepewny, problem z doręczeniem, zwrot.
- Koszt: filtr dokłada do zapytania siatki tylko warunek `EXISTS` w `WHERE` — bez złączeń, bez zmiany sortowania
  i paginacji — i tylko po wybraniu wartości.

Usunięcie filtra (akcja zostaje) — mutator siatki w sklepie, z ujemnym priorytetem, żeby wykonał się po mutatorze
wtyczki:

```php
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\OrderListShipmentFilterMutator;
use Sylius\Component\Grid\Attribute\AsGridMutator;
use Sylius\Component\Grid\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Mutator\GridMutatorInterface;

#[AsGridMutator(grid: 'sylius_admin_order', priority: -10)]
final class RemovePolkurierOrderListFilter implements GridMutatorInterface
{
    public function __invoke(GridBuilderInterface $gridBuilder): void
    {
        $gridBuilder->removeFilter(OrderListShipmentFilterMutator::FILTER);
    }
}
```

### Wysyłka masowa

Na liście **Sprzedaż → Zamówienia** zaznacz zamówienia (pola wyboru w pierwszej kolumnie, także „zaznacz wszystkie”)
i kliknij **Polkurier: wyślij zaznaczone**. Otwiera się strona **Wysyłka masowa** (ADR-0028): przegląd, potwierdzenie
i wynik w jednym miejscu.

Na liście zamówień wtyczka pozwala nagłówkom kolumn zawijać się, żeby dodatkowa kolumna pól wyboru mieściła się w tabeli.

- Strona niczego nie zapisuje i nie wywołuje API. Wiersze są pogrupowane per kanał, z banerem środowiska i konta;
  każdy pokazuje skrót Zlecenia (usługa, miasto i kraj odbiorcy, paczki, pobranie, ubezpieczenie, podjazd).
- Rodzaje wierszy: **gotowe** (zaznaczone), **gotowe z ostrzeżeniami** (do zaznaczenia świadomie), **do uzupełnienia**
  (błędy szkicu, link do szkicu), **tylko pojedynczo** (nieopłacone bez pobrania, przesyłka już wysłana, dodatkowe
  Zlecenie obok żywych — wymagają potwierdzenia na stronie szkicu), **utworzone**, **w toku albo niepewne**,
  **nie dotyczy** (brak mapowania usługi, stany Sylius zamykające szkic). Podjazd kuriera ustawia się w każdym szkicu;
  szkic bez wymaganego terminu jest „do uzupełnienia”. Po poprawieniu szkicu przycisk **Wróć do wysyłki masowej** na
  stronie szkicu wraca do tego samego zaznaczenia (zapamiętanego w sesji jako same identyfikatory).
- **Nadaj zaznaczone** tworzy Zlecenia po kolei, tą samą drogą co pojedynczy przycisk (te same blokady, odcisk żądania
  i sprawdzenie konta). Odmowa albo odrzucenie jednego wiersza nie zatrzymuje pozostałych. Wynik niepewny, timeout,
  błąd 5xx albo limit zapytań (429) zatrzymuje partię; błąd logowania albo konfiguracji pomija dalsze wiersze tego
  kanału; odmowa z powodu rachunku do zwrotu pobrania pomija dalsze wiersze z pobraniem tego kanału. Wyniku niepewnego
  partia nigdy nie ponawia — wyjaśnisz go na stronie Zlecenia (sekcja „Sprawdzenie w Polkurier”).
- Po `bulk.time_budget` sekundach (domyślnie 30) partia nie zaczyna kolejnego Zlecenia; reszta zostaje jako
  „nie rozpoczęto” z przyciskiem **Nadaj pozostałe**. Jedno zaznaczenie obejmuje najwyżej `bulk.max_shipments`
  przesyłek (domyślnie 50, czyli jedna strona listy). Numer listu trafia do przesyłki Sylius jak przy pojedynczym nadaniu.
- **Etykiety:** sekcja etykiet daje jeden scalony PDF na konto Polkurier dla Zleceń utworzonych, z numerem listu
  i nieanulowanych. Strona pokazuje, ile Zleceń i paczek powinno być w pliku. Polkurier może po cichu pominąć Zlecenie
  bez etykiety (np. list usunięty u przewoźnika), a strony układa po przewoźnikach, nie w kolejności zaznaczenia —
  porównaj liczbę etykiet z liczbą paczek. Gdy którekolwiek zaznaczone Zlecenie nie nadaje się do pobrania, wtyczka
  odmawia w całości, zamiast pominąć je bez słowa. Etykiety zaznaczonych Zleceń pobierzesz też z listy **Polkurier →
  Zlecenia** (akcja **Polkurier: etykiety i protokół zaznaczonych**). Jeden plik obejmuje najwyżej `bulk.label_group_size`
  Zleceń (domyślnie 20, ale nie więcej niż `bulk.max_shipments`): większa grupa konta jest dzielona na kilka plików
  z osobnymi przyciskami (50 Zleceń to 3 pliki), bo czas jednego `get_label` rośnie szybko z liczbą numerów. Pomiar na
  testowym API Polkurier (14.12.2026, sandbox, etykiety przykładowe, wartości orientacyjne od dołu): 1–10 numerów
  poniżej 0,4 s, 25 numerów 0,5–1,8 s, 50 numerów 17–23 s (plik 2 MB). Polkurier przetwarza numery po kolei, a brakującą
  etykietę pobiera od przewoźnika w trakcie żądania i zachowuje ją, więc ponowna próba tych samych numerów jest zwykle
  szybsza. Gdy pobranie zbiorczej etykiety nie powiedzie się po wysłaniu żądania (błąd sieci albo wynik niepewny,
  więcej niż jedno Zlecenie), komunikat podpowiada, żeby spróbować ponownie za chwilę albo zaznaczyć mniej Zleceń.
- **Protokół zdawczo-odbiorczy:** sekcja pod etykietami daje jeden protokół PDF na konto Polkurier dla tych samych
  Zleceń co etykiety (utworzone, z numerem listu, nieanulowane) — listę, którą podpisuje kurier. Polkurier sam grupuje
  protokół według przewoźnika i adresu nadawcy, zwykle po kilka Zleceń na stronie, dlatego plik nie jest dzielony po
  `bulk.label_group_size`, tylko powyżej `bulk.max_shipments`. Pomiar na testowym API Polkurier (15.12.2026, sandbox):
  50 Zleceń 0,7 s (571 KB), 150 Zleceń 1,6 s (1,3 MB). Zasady są jak przy etykietach: odmowa w całości, gdy któreś
  Zlecenie się nie nadaje, oczekiwana liczba Zleceń i paczek na stronie (Polkurier może po cichu pominąć Zlecenie, więc
  porównaj wiersze protokołu), plik bez przechowywania i z tymi samymi nagłówkami.
- **Limity czasu serwera:** jedno żądanie „Nadaj zaznaczone” w najgorszym razie trwa
  `bulk.time_budget + 2 × (timeouts.total + 2 × 3 s)`. Po budżecie partia nie zaczyna kolejnego Zlecenia, ale trwające
  obejmuje do dwóch wywołań API (sprawdzenie okna podjazdu i `create_order`), a każde może czekać na strażnika hosta
  API (do 3 s przed wywołaniem i po nim). Przy ustawieniach domyślnych to ok. 102 s, przy największych (`time_budget`
  300, `timeouts.total` 55) ok. 422 s. Limity serwera muszą być wyższe: nginx `fastcgi_read_timeout` albo
  `proxy_read_timeout`, Apache `ProxyTimeout`, PHP-FPM `request_terminate_timeout`, a za Cloudflare limit 100 s (stały,
  więc zmniejsz `bulk.time_budget`). `max_execution_time` nie jest tu ograniczeniem: na Linuksie liczy czas procesora,
  a akcja i tak go podnosi. Wtyczka nie widzi limitów proxy ani FPM; `polkurier:diagnose` zawsze podaje policzony czas
  (kontrola `bulk.request_time`).
  - **Timeout proxy nie zatrzymuje partii:** PHP pracuje dalej, a wynik trafia do sesji. Przeglądarka pokaże błąd, ale
    po ponownym otwarciu strony „Wysyłka masowa” dla tych samych przesyłek w ciągu 15 minut zobaczysz baner „Dostępny
    jest wynik ostatniej wysyłki zbiorczej dla tych przesyłek” z linkiem do wyniku. Zamknięcie karty przeglądarki też
    nie przerywa partii.
  - **Zabity proces** (`request_terminate_timeout`, brak pamięci, restart FPM) zostawia wiersz w stanie „w toku”, który
    po 120 s jest czytany jako niepewny („Sprawdź w Polkurier”). Blokada partii wygasa po `time_budget + 180 s`
    tylko w magazynach z wygasaniem (Redis, DBAL, Memcached); blokada plikowa (`flock`) i semafor zwalniają się
    razem z procesem.
- Strona przeglądu buduje szkic każdej przesyłki: przy 50 przesyłkach to kilkaset zapytań SQL, kilka sekund. „Nadaj
  zaznaczone” buduje przegląd tylko dla zaznaczonych wierszy: przy 2 z 10 zaznaczonych 58 zapytań zamiast 82.
- Zlecenie, w którym nadanie rzuciło nieoczekiwany wyjątek, jest pokazane jako niepewne („Sprawdź w Polkurier”), nie
  jako pominięte: wyjątek mógł wystąpić po udanym `create_order`. Partia zatrzymuje się, jak przy każdym wyniku
  niepewnym.

Usunięcie zbiorczej akcji z listy zamówień — mutator jak w „Szybka akcja na liście zamówień”
(`removeAction(OrderListShipmentActionMutator::BULK_ACTION, 'bulk')`), z listy Zleceń — mutator siatki
`polkurier_sylius_admin_polkurier_shipment` (`removeAction(PolkurierShipmentGrid::BULK_ACTION, 'bulk')`).

### Lista Zleceń

**Polkurier → Zlecenia** to przegląd przesyłek Polkurier wszystkich kanałów (od najnowszych). Akcje wykonuje się
na stronie przesyłki, do której prowadzi numer zamówienia z listy; jedyna akcja na liście to zbiorcze etykiety
zaznaczonych Zleceń („Wysyłka masowa”).

- Kolumny: kanał, środowisko, **Stan**, **Numer Zlecenia Polkurier**, listy przewozowe, **Status Polkurier**, ostatnie
  i następne sprawdzenie statusu oraz **Symulowane** (przesyłka z transportu `mock`).
- Stany: **Szkic**, **Wysyłanie**, **Utworzone**, **Nieznany wynik**, **Anulowanie w toku**, **Nieznany wynik
  anulowania**, **Anulowane**; co zrobić w stanach niepewnych — kroki 8 i 9 powyżej.
- Filtry: kanał, środowisko, stan, status Polkurier, symulowane, zakres dat utworzenia, **Numer zamówienia**
  i **Numer Zlecenia Polkurier**. Oba numery wyszukują tylko dokładną wartość, nie fragment.
- Każde Zlecenie jest osobnym wierszem: przesyłka z dodatkową paczką ma na liście kilka wierszy z tym samym numerem
  zamówienia (odłączone Zlecenie otwiera własną stronę, krok 11).
- Lista nie pokazuje danych odbiorcy.

## Przejście na produkcję

Plugin domyślnie nie łączy się z Polkurier (`transport: mock`) i nie tworzy prawdziwych Zleceń. Przed uruchomieniem
na produkcji sprawdź kolejno:

1. **Transport i tworzenie Zleceń.** `polkurier_sylius.transport: http`. Tworzenie Zleceń jest wtedy od razu aktywne
   (`order_submission.enabled: true` domyślnie); `false` wyłącza je w całej instalacji. Po przełączeniu z `mock` na `http` punkty symulowane zapisane w otwartych
   koszykach przestają być ważne ([Punkt odbioru w checkout](#punkt-odbioru-w-checkout)).
2. **Profil produkcyjny kanału i token.** W **Polkurier → Konta API Polkurier** uzupełnij dla każdego kanału profil
   produkcyjny (adres API, login, token), sprawdź go przyciskiem **Testuj profil produkcyjny** albo poleceniem
   `bin/console polkurier:connection:test --channel=KOD --environment=production`.
3. **Przełączenie środowiska.** Plugin nigdy nie przełącza środowiska sam: wybierz produkcję w ustawieniach kanału
   i zaznacz potwierdzenie przy zapisie. Od tej chwili akcje na przesyłkach tworzą i anulują prawdziwe, płatne Zlecenia.
   Potwierdzenia punktów nadania obowiązują w jednym transporcie i środowisku, więc potwierdź je ponownie
   ([Nadawcy](#nadawcy)).
4. **Klucz szyfrowania.** Plik klucza leży poza repozytorium i bazą, ale jest objęty kopią zapasową (bez niego tokeny
   są nie do odczytania); zalecany jest osobny klucz pluginu zamiast klucza płatności Sylius
   ([Klucz szyfrowania i rotacja](#klucz-szyfrowania-i-rotacja)). Zmiana klucza po zapisaniu tokenów wymaga polecenia
   `polkurier:encryption:rotate-key`. Uprawnienia pliku (np. `chmod 600`) sprawdza `polkurier:diagnose`.
5. **Kilka serwerów aplikacji.** `rate_limit.cache_pool`, `rate_limit.lock_factory`, `checkout.cache_pool`
   i `carrier_catalog.cache_pool` muszą wskazywać magazyny współdzielone (np. Redis). Sprawdź
   `bin/console polkurier:diagnose --require-shared-stores`: magazyn lokalny jest wtedy błędem (kod wyjścia `1`).
   Także na jednym serwerze wskaż trwałą pulę katalogu, żeby czyszczenie cache aplikacji nie kasowało list usług.
6. **Zaufane proxy.** Za reverse proxy lub load balancerem ustaw `framework.trusted_proxies` (i `trusted_headers`);
   inaczej limity checkoutu per klient widzą tylko adres proxy. Domyślne limity checkoutu: `shop_budget: 100`,
   `account_budget` 60 % (czyli 60), `client_lookups` 20 na adres IPv4 lub prefiks IPv6 /64 i 100 zbiorczo na prefiks /56
   w oknie 600 s, `cart_attempts` 30 w 600 s ([Ustawienia instalacji](#ustawienia-instalacji)); dostosuj do ruchu sklepu.
7. **Crony.** Statusy: `polkurier:shipments:sync-statuses` co 15 minut oraz retencja: `polkurier:retention:purge` raz na
   dobę ([Automatyczne sprawdzanie statusów Zleceń](#automatyczne-sprawdzanie-statusów-zleceń),
   [Retencja danych](#retencja-danych)). Bez crona statusy się nie odświeżają (karta statusu ostrzega po 3 godzinach),
   a dane odbiorców nie są usuwane.
8. **Logi.** Kanał Monolog `polkurier` z rotacją pliku ([Logi i rotacja](#logi-i-rotacja)).
9. **Mapa punktów.** Pliki widżetu mapy są ładowane bez `integrity` (SRI), bo nie mają wersji w nazwie i nie wysyłają
   nagłówków CORS, więc kod widżetu pochodzi z hosta map Polkurier (połączenie TLS) bez weryfikacji skrótu. Jeżeli
   sklep wysyła nagłówek CSP, dopuść host map i pozostałe źródła z tabeli w punkcie „Content Security Policy”
   sekcji [Ustawienia instalacji](#ustawienia-instalacji). Możesz też hostować pliki widżetu na własnym serwerze
   (`points_map.*.script` i `stylesheet` jako ścieżka na hoście sklepu), pamiętając o ich aktualizacji. Mapa w panelu
   (`admin_points_map.enabled`) jest domyślnie wyłączona: jej włączenie ładuje ten sam skrypt do sesji administratora.
10. **Adres na etykiecie.** Na etykiecie pierwszego Zlecenia każdego przewoźnika sprawdź ulicę z numerem domu i lokalu
    (wtyczka wysyła osobne pola `street`, `housenumber` i `flatnumber`; sposób składania ich przez każdego przewoźnika
    nie jest potwierdzony). Przy pierwszym Zleceniu pobierz też protokół (**Pobierz protokół (PDF)**) i sprawdź, czy
    zawiera to Zlecenie (kontrakt `get_protocol` potwierdzony na sandboxie).
11. **Ruch wychodzący.** Serwer musi móc połączyć się z hostem API z profilu kanału (HTTPS) oraz — dla informacji o
    nowszym wydaniu pluginu — z `repo.packagist.org:443`; jeśli firewall wychodzący tego nie dopuszcza, ustaw
    `update_check.enabled: false` ([Ustawienia instalacji](#ustawienia-instalacji)).
12. **Kontrola końcowa.** `bin/console polkurier:diagnose`, `bin/console polkurier:connection:test --channel=KOD`
    dla każdego kanału oraz pierwsze Zlecenie na koncie sandbox przed przełączeniem na produkcję.

## Diagnostyka

### Panel administracyjny

W sekcji **Polkurier** w panelu Sylius:

- **Dziennik operacji** — tylko do odczytu lista prób wywołań API per przesyłka (operacja, wynik, kategoria błędu,
  kody, `correlation_id`), bez danych osobowych i bez wolnego tekstu z odpowiedzi API;
- **Stan integracji** — zbiorczy widok: transport (`mock` / `http`), środowisko i konto per kanał, ostatni
  przebieg synchronizacji statusów, wstrzymane hosty API, informacja o nowszym wydaniu pluginu;
- **Zlecenia** — przegląd przesyłek Polkurier ze stanem i statusem ([Lista Zleceń](#lista-zleceń)).

### Polecenia konsoli

Polecenia uruchamiaj jako użytkownik aplikacji (jak `www-data`); komunikaty i logi są po angielsku.

| Polecenie | Cel |
|---|---|
| `polkurier:shipments:sync-statuses` | sprawdzanie statusów Zleceń z crona (opcje i kody wyjścia: [Automatyczne sprawdzanie statusów Zleceń](#automatyczne-sprawdzanie-statusów-zleceń)) |
| `polkurier:diagnose [--require-shared-stores] [--fail-on-warning]` | kontrola konfiguracji instalacji, m.in. rodzaju magazynów blokad i pul cache (lokalny / współdzielony / nieznany), ustawienia `framework.trusted_proxies` (ostrzeżenie, gdy puste), metod płatności oznaczonych jako pobranie w każdym kanale (`cod.<KANAŁ>`, ostrzeżenie, gdy brak) i czytelności zapisanych tokenów aktualnym kluczem (`encryption.tokens`). Z `--require-shared-stores` magazyn lokalny jest błędem — użyj na instalacji z kilkoma serwerami aplikacji. Kod wyjścia `0` albo `1` przy błędach; z `--fail-on-warning` także przy ostrzeżeniach (wynik „nieznany” się nie liczy). Na świeżej instalacji, przed pierwszym przebiegiem `sync-statuses`, sprawdzenie synchronizacji statusów jest ostrzeżeniem; zaległość synchronizacji statusów (`status_sync.backlog`, zob. „Pojemność”), zaległe oznaczanie przesyłek jako wysłane (`auto_ship.backlog`) oraz zaległe lub porzucone e-maile o statusie (`status_email.backlog`) też są ostrzeżeniami. Gdy przebiegów synchronizacji albo tych liczników nie da się odczytać, kontrola jest błędem. Kontrola `bulk.request_time` podaje najdłuższy czas żądania wysyłki masowej i przypomina o limitach proxy i PHP-FPM; ostrzega tylko w żądaniu webowym, gdy `max_execution_time` jest większy od zera, mniejszy od tego czasu i nie da się go podnieść. Kontrola `plugin.version` podaje wersję zainstalowaną i znaną najnowszą z cache (bez ruchu sieciowego) i jest zawsze OK, więc nie psuje `--fail-on-warning` |
| `polkurier:connection:test --channel=KOD [--environment=sandbox\|production]` | test połączenia zapisanego profilu kanału (`heartbeat`, `test_auth_api` — tylko odczyt); bez `--environment` aktywne środowisko kanału. Na transporcie `mock` wynik jest oznaczony jako symulacja. Kod wyjścia `0` (sukces), `1` (test nieudany), `2` (błędne opcje, nieznany kanał lub kanał bez ustawień Polkurier) |
| `polkurier:retention:purge [--days=N] [--dry-run]` | retencja danych odbiorców i prób odczytu (patrz [Retencja danych](#retencja-danych)) |
| `polkurier:encryption:rotate-key --new-key=ŚCIEŻKA [--dry-run]` | ponowne szyfrowanie tokenów nowym kluczem (patrz [Klucz szyfrowania i rotacja](#klucz-szyfrowania-i-rotacja)) |

Pełna lista opcji i kodów wyjścia: `bin/console <polecenie> --help`.

### Logi i rotacja

Plugin loguje na kanał Monolog `polkurier` (bez loginów, tokenów i danych odbiorców). Przykład osobnego pliku
z rotacją w `config/packages/prod/monolog.yaml` aplikacji sklepu:

```yaml
monolog:
    handlers:
        polkurier:
            type: rotating_file
            path: '%kernel.logs_dir%/polkurier.log'
            level: info
            max_files: 14
            channels: ['polkurier']
```

Do alertów wystarczą: niezerowy kod wyjścia crona `polkurier:shipments:sync-statuses` (`1` lub
[`3`](#automatyczne-sprawdzanie-statusów-zleceń)),
`polkurier:diagnose --fail-on-warning` uruchamiane okresowo oraz wpisy od poziomu `warning` na kanale `polkurier`
(np. osobny handler Monolog z `level: warning` i `channels: ['polkurier']` wysyłający powiadomienie).

Zwykły handler `main` w sklepie nadal może zapisywać ten kanał; jeśli nie chcesz duplikatów, dodaj do niego
`channels: ['!polkurier']`. Log nie rotuje się sam — bez `rotating_file` (albo `logrotate`) plik rośnie bez końca.

### Praca z `correlation_id`

Błąd pokazany w panelu (np. „Nie udało się utworzyć Zlecenia”) ma identyfikator korelacji. Ten sam identyfikator
jest w polu `correlation_id` wpisu w logu i w Dzienniku operacji. Znajdziesz wpis tak:

```bash
grep 'IDENTYFIKATOR' var/log/polkurier-*.log
```

Wpis logu zawiera operację, kanał, środowisko i kategorię błędu, ale nie dane odbiorcy ani token.

### Retencja danych

Zlecenia zapamiętują dane odbiorcy (migawka żądania, nadpisany adres, odcisk odbiorcy), a każda operacja API
wywołana z panelu lub przy wysyłce zostawia wiersz w `polkurier_shipment_attempt` (automatyczne sprawdzenia statusów
z crona wiersza nie zapisują). `polkurier:retention:purge` usuwa je po okresie retencji:

- **anonimizuje** Zlecenia, których nikt już nie obsługuje ani nie sprawdza od ponad N dni — anulowane (liczone od
  anulowania), utworzone ze statusem końcowym (liczone od ostatniej zmiany statusu) oraz pozostałe utworzone, których
  status nie był sprawdzany przez cały okres (liczone od ostatniego sprawdzenia, a bez niego od utworzenia Zlecenia);
  utworzone Zlecenie kwalifikuje się, gdy nie ma zaplanowanego sprawdzenia albo sprawdzenie jest zaległe dłużej niż
  N dni, więc retencja działa także bez crona statusów; powiązanie z przesyłką, numer Zlecenia i status zostają;
  Zlecenie anulowane w Polkurier (status `A`), które czeka na potwierdzenie w panelu, traci tylko migawkę żądania,
  a nadpisany adres zostaje na potrzeby ponownej wysyłki, dopóki ktoś go nie potwierdzi;
- **zeruje nadpisany adres odbiorcy i odcisk odbiorcy szkicu** niezmienianego od ponad N dni (liczone od ostatniego
  zapisu); szkic, paczki, nadawca, opis i punkt odbioru zostają, a strona szkicu pokazuje znowu adres z zamówienia;
- **usuwa** próby odczytu (`status_sync`, `get_orders`, `get_label`, `get_protocol`) starsze niż N dni, z wyjątkiem prób Zleceń
  wciąż otwartych;
- **nigdy nie rusza** prób `create`, `cancel`, `release` i `resolve`, przesyłek w stanie wysyłania, niepewnym,
  anulowania lub niepewnego anulowania ani opisu zawartości i pól dodatkowych przewoźnika.

Historia anulowanych Zleceń nie przechowuje migawki ani nadpisanego adresu już od chwili anulowania.

N to `--days` (domyślnie 90, zakres 30–3650); praca idzie partiami po 500 wierszy z krótką przerwą po każdej pełnej
partii. `--dry-run` tylko liczy.
Kod wyjścia `0` (sukces), `1` (baza odrzuciła krok — liczniki obejmują partie zatwierdzone wcześniej, szczegóły
w logu kanału `polkurier`), `2` (błędne `--days`). Przykład crona raz na dobę:

```cron
30 3 * * * www-data cd /var/www/shop && php bin/console polkurier:retention:purge --no-interaction --env=prod
```

Usunięcie przesyłki Sylius przez Doctrine (także razem z zamówieniem) usuwa w tej samej transakcji jej szkic
Polkurier, jeśli to jedyny wiersz tej przesyłki w `polkurier_shipment`, jest w stanie `draft` i nie ma żadnej próby
w `polkurier_shipment_attempt`. Przesyłki ze śladem Zlecenia (próba nadania, Zlecenie utworzone, anulowane lub
odłączone) nadal nie da się usunąć (klucz obcy `RESTRICT`) — to świadoma ochrona historii Zleceń; te wiersze znikają
tylko zgodnie z retencją. Surowy SQL omija ten mechanizm: przed `DELETE FROM sylius_shipment` usuń sam szkic, np.
`DELETE FROM polkurier_shipment WHERE shipment_id = :id AND state = 'draft' AND NOT EXISTS (SELECT 1 FROM
polkurier_shipment_attempt a WHERE a.shipment_id = :id)`, po sprawdzeniu, że przesyłka ma w `polkurier_shipment`
tylko ten jeden wiersz.

### Klucz szyfrowania i rotacja

Tokeny API są szyfrowane plikiem klucza Halite wskazanym w `polkurier_sylius.encryption.key_path` — domyślnie tym
samym plikiem, którego Sylius używa do szyfrowania danych płatności. Plik trzymaj poza bazą i kopiuj razem z kopiami
bazy: bez niego tokeny są nie do odczytania.

Zmiana klucza (`polkurier:encryption:rotate-key`):

1. Wygeneruj nowy klucz **w osobnym pliku** (`sylius:payment:generate-key` zawsze pisze do pliku klucza płatności,
   więc go tu nie używaj):

   ```bash
   php -r 'require "vendor/autoload.php"; ParagonIE\Halite\KeyFactory::save(ParagonIE\Halite\KeyFactory::generateEncryptionKey(), "config/encryption/polkurier.key");'
   ```

2. Sprawdź: `bin/console polkurier:encryption:rotate-key --new-key=config/encryption/polkurier.key --dry-run`.
3. W oknie serwisowym (bez edycji kont API w panelu) uruchom to samo polecenie bez `--dry-run`. Wszystkie tokeny są
   szyfrowane ponownie w jednej transakcji — albo wszystkie, albo żaden.
4. Ustaw `polkurier_sylius.encryption.key_path` na nowy plik i wykonaj `bin/console cache:clear`. Do tego momentu
   aplikacja nie odczyta tokenów (nie ma odszyfrowania dwoma kluczami).
5. Jeśli stary klucz był kluczem płatności Sylius — **nie usuwaj go**; Sylius nadal go potrzebuje.

Polecenie nie zmienia konfiguracji ani plików kluczy i odmawia, gdy nowa ścieżka to obecny klucz, plik zawiera ten
sam klucz albo nie jest kluczem, lub gdy któregoś tokenu nie da się odszyfrować obecnym kluczem (wtedy najpierw
`polkurier:diagnose` i ponowne wpisanie tokenu). Wypisuje tylko liczniki. Kod wyjścia `0`, `1` (odmowa lub błąd
wycofany w całości), `2` (brak `--new-key`).

## Polityka zgodności

Plugin stosuje [Semantic Versioning](https://semver.org/lang/pl/): zmiany niekompatybilne tylko w nowej wersji
głównej, nowe funkcje w wersjach pobocznych, poprawki w łatkach. Kroki po aktualizacji i zmiany niekompatybilne:
[`UPGRADE.md`](UPGRADE.md).

**Obsługiwane środowisko (1.x):** PHP ^8.4, Sylius ^2.3, baza MySQL lub MariaDB. PostgreSQL i inne platformy nie są
obsługiwane — migracje pluginu przerywają się z komunikatem zamiast cicho się pomijać. Schemat Sylius musi mieć
standardowe nazwy tabel (`sylius_*`): migracje pluginu tworzą klucze obce do tych tabel (m.in. `sylius_channel`,
`sylius_shipment`, `sylius_shipping_method`), a adaptery odpytują je po nazwie.

**Publiczne API pluginu w 1.x**, objęte gwarancją SemVer:

- klucze konfiguracji `polkurier_sylius` i ich wartości domyślne ([Ustawienia instalacji](#ustawienia-instalacji));
- polecenia konsoli (`polkurier:*`), ich opcje i kody wyjścia;
- nazwy tras panelu (`polkurier_sylius_admin_*`);
- hooki Twig pluginu (w tym hookable `polkurier_pickup_point`);
- schemat bazy danych, zmieniany wyłącznie przez migracje pluginu (tabele z prefiksem `polkurier_`).

**Poza gwarancją:** klasy PHP pluginu są wewnętrzne i mogą się zmienić także w wersji poprawkowej lub pobocznej. Porty
warstwy aplikacji (`Polkurier\SyliusPlugin\Application\Port`) są eksperymentalnymi punktami rozszerzeń: można je
implementować, ale ich sygnatury mogą się zmienić w wersji pobocznej, co zostanie opisane w `CHANGELOG.md`. Typy występujące w sygnaturach tych portów (obiekty
zapytań i wyników) podlegają tej samej polityce co same porty.
Tak samo eksperymentalne są funkcje Twig sklepu (`polkurier_sylius_order_tracking`,
`polkurier_sylius_order_tracking_for_email`, `polkurier_sylius_customer_pickup_points`,
`polkurier_sylius_customer_pickup_points_for_email`, `polkurier_sylius_customer_pickup_point_brand`), ścieżki szablonów
e-maili (`@PolkurierSyliusPlugin/shop/email/_tracking.html.twig`, `@PolkurierSyliusPlugin/shop/email/_pickup_point.html.twig`) i identyfikatory usług adapterów portów (np.
`polkurier_sylius.protocol_provider.http`).
Treść komunikatów w panelu, logach i w danych wyjściowych poleceń nie jest częścią API.

**Zdarzenia Zleceń (eksperymentalne).** Po utworzeniu, anulowaniu, odłączeniu Zlecenia i po zmianie jego statusu
plugin publikuje przez dyspozytor zdarzeń Symfony obiekty z `Polkurier\SyliusPlugin\Application\Port\Event`:
`ShipmentCreated`, `ShipmentCancelled`, `ShipmentDetached` i `ShipmentStatusChanged` (subskrypcja po klasie, np.
`#[AsEventListener(event: ShipmentCreated::class)]`). Niosą wyłącznie identyfikatory i kody, bez danych osobowych;
numer zamówienia Sylius odczytasz po `shipmentId`. Zdarzenie wychodzi po zapisie i zwolnieniu blokady przesyłki,
synchronicznie i najwyżej raz: awaria między zapisem a publikacją je gubi, więc integracja wymagająca pewności powinna
uzgadniać stan z bazy. Wyjątek nasłuchującego jest przechwytywany i logowany (sama klasa wyjątku) i nie cofa operacji.
Nasłuchujący działa także w poleceniach cron i w wysyłce masowej — powinien być szybki albo przekazywać pracę do
własnej kolejki. Zdarzenia podlegają tej samej polityce co porty.

**Uprawnienia w panelu.** Plugin wymaga roli `ROLE_ADMINISTRATION_ACCESS` (dostępu do panelu Sylius) i na tym kończy
kontrolę: każdy administrator panelu może wykonać wszystkie akcje pluginu — zmienić konta i tokeny Polkurier, tworzyć
i anulować Zlecenia, pobierać etykiety — dla dowolnego kanału. Sylius nie ma uprawnień per kanał, a plugin ich nie
dodaje (to założenie „pełnego administratora”). Jeśli w sklepie są administratorzy ograniczeni do wybranych kanałów,
traktuj dostęp do pluginu jako dostęp do wszystkich kanałów.

## Aktualizacja

Kroki po `composer update polkurier/sylius-plugin` (i wersje niekompatybilne): [`UPGRADE.md`](UPGRADE.md).
Zmiany w wersjach: [`CHANGELOG.md`](CHANGELOG.md). Zaktualizuj tylko ten pakiet (`composer update polkurier/sylius-plugin
--with-dependencies` w razie potrzeby), nie cały projekt. Powrót do poprzedniej wersji opisuje sekcja „Wycofanie
aktualizacji” w [`UPGRADE.md`](UPGRADE.md) (migracje cofa się przed zmianą pakietu).

Po aktualizacji sprawdź wersję (`composer show polkurier/sylius-plugin`): gdy zależność w `composer.lock` jest za stara,
Composer może zostawić poprzednią wersję pluginu bez błędu. Zaktualizuj wtedy tę zależność razem z pluginem, np. dla
`1.2.0`: `composer update polkurier/sylius-plugin polkurier/polkurier-sdk`. Wydanie z migracjami instaluj w przerwie
technicznej: do wykonania migracji sklep może zwracać błędy także poza stronami pluginu, np. przy opróżnianiu koszyka.

## Odinstalowanie

> **Uwaga: nieodwracalna utrata danych.** Usunięcie tabel kasuje konta Polkurier kanałów (zaszyfrowane tokeny),
> mapowania metod dostawy, nadawców, szablony paczek, konta bankowe, adresy na etykiecie, ustawienia wysyłki,
> oznaczenia płatności za pobraniem, powiązania przesyłek ze Zleceniami Polkurier, historię prób
> i przebiegów synchronizacji. Zrób kopię bazy przed rozpoczęciem. Samych Zleceń w Polkurier to nie anuluje.

1. Wyłącz crony z `polkurier:shipments:sync-statuses` i `polkurier:retention:purge` oraz ewentualne zadanie Schedulera.
2. Cofnij migracje pluginu, od najnowszej do najstarszej. Wersje wypisze
   `bin/console doctrine:migrations:list` (przestrzeń nazw `Polkurier\SyliusPlugin\Migrations`); dla każdej:

   ```bash
   bin/console doctrine:migrations:execute --down 'Polkurier\SyliusPlugin\Migrations\VersionRRRRMMDDGGMMSS'
   ```

   Migracje pluginu mają metody `down`, ale cofnięcie przerywa się, gdy tabela `polkurier_*` zawiera dane. Po kopii
   bazy uruchom je ze zmienną `POLKURIER_ALLOW_DESTRUCTIVE_DOWN=1` (tylko wartość `1`). Migracje działają wyłącznie na
   MySQL/MariaDB. Nie używaj `doctrine:migrations:migrate first` — cofnęłoby także migracje Syliusa.
3. Usuń import konfiguracji (`config/packages/polkurier_sylius.yaml`), import tras
   (`config/routes/polkurier_sylius.yaml`) i wpis w `config/bundles.php`.
4. `composer remove polkurier/sylius-plugin`, potem `bin/console cache:clear`. Usuń katalog zasobów publicznych
   `public/bundles/polkuriersyliusplugin/` (skrypt checkoutu, loga przewoźników), jeśli `assets:install` go nie usunął.
5. Jeśli któraś tabela `polkurier_*` została (np. przy migracji cofniętej ręcznie), usuń ją dopiero po
   sprawdzeniu `SHOW TABLES LIKE 'polkurier\_%'`. Plik klucza szyfrowania jest wspólny z płatnościami Sylius —
   nie usuwaj go.

## Po odtworzeniu bazy z kopii

Odtworzona baza cofa także tabele `polkurier_*`, a Zlecenia utworzone w Polkurier od czasu kopii zostają w Polkurier.
Plugin porównuje je z bazą tylko przez `external_order_id` zapisany w wierszu przesyłki ([Praca z przesyłkami](#praca-z-przesyłkami),
krok 8): Zlecenie bez wiersza w odtworzonej bazie jest dla niego nieznane i **nie zostanie przypięte automatycznie**.
Postępuj w tej kolejności:

1. Wyłącz crony z `polkurier:shipments:sync-statuses` i `polkurier:retention:purge` oraz ewentualne zadanie Schedulera
   i ustaw `polkurier_sylius.order_submission.enabled: false` (wyczyść cache), żeby żadna akcja nie utworzyła Zlecenia
   na nieaktualnych danych. Przesyłki oznaczone po kopii przez [regułę kanału](#oznaczanie-przesyłki-sylius-jako-wysłanej)
   wracają do stanu „gotowa”; pierwszy przebieg crona oznaczy je ponownie (i wyśle e-mail Sylius), jeśli zdarzenie
   mieści się w oknie 7 dni.
2. W panelu Polkurier przejrzyj Zlecenia utworzone od chwili wykonania kopii i porównaj je z przesyłkami w
   **Polkurier → Zlecenia**. Zlecenie, którego nie ma na liście, trzeba obsłużyć w panelu Polkurier; wtyczka go nie
   odtworzy ani nie przypnie do zamówienia.
3. Przesyłki odtworzone w stanie **Wysyłanie** albo **Nieznany wynik** rozstrzygnij przez **Sprawdź w Polkurier**
   (krok 8). Przesyłka odtworzona jako **Szkic**, której Zlecenie powstało już po kopii, nie wie o nim: ponowne
   utworzenie dałoby zdublowane, płatne Zlecenie, więc najpierw sprawdź ją w panelu Polkurier.
4. Dopiero po porównaniu włącz z powrotem `order_submission.enabled` i crony. Statusy odtworzonych Zleceń odświeży
   zwykły przebieg `polkurier:shipments:sync-statuses`. Podobną sytuację (powrót do kopii bazy i Zlecenia utworzone
   w międzyczasie) opisuje sekcja „Wycofanie aktualizacji” w [`UPGRADE.md`](UPGRADE.md).

## Rozwiązywanie problemów

| Objaw | Przyczyna i działanie |
|---|---|
| Karta statusu Zlecenia ostrzega, że od 3 godzin nie zakończył się żaden przebieg; statusy się nie zmieniają | Nie działa cron (albo działa jako zły użytkownik / w złym środowisku). Uruchom ręcznie `bin/console polkurier:shipments:sync-statuses --dry-run`, sprawdź wpis crona i `status_sync.enabled` |
| Statusy przestają się odświeżać, w logu odpowiedź 429 albo wstrzymany host | Bezpiecznik limitu API wstrzymuje host na co najmniej 60 s (do 15 min przy kolejnych odmowach) dla wszystkich kanałów sklepu; limit Polkurier liczy się na adres IP. Poczekaj; zmniejsz `status_sync.requests_per_minute`, jeśli ten sam adres IP obsługuje inne systemy |
| Lista usług w mapowaniu jest pusta albo „niesprawdzona” po czyszczeniu cache | Pobrane listy przewoźników leżą w puli `carrier_catalog.cache_pool` (domyślnie `cache.app`), która ginie z cache aplikacji. Kliknij **Pobierz usługi** ponownie; w produkcji wskaż trwałą, współdzieloną pulę (np. Redis) |
| Wpis `polkurier_status_email` zostaje w stanie `sending` | Proces przerwano między rezerwacją a zapisem wyniku; wpis `sending` nie jest już ponawiany, więc e-mail o tym statusie nie wyjdzie (plugin woli brak powiadomienia niż duplikat). Podgląd: `SELECT id, external_order_id, status_code, attempts, created_at FROM polkurier_status_email WHERE state = 'sending' ORDER BY created_at;`. Nie zmieniaj stanu ręcznie, jeśli nie masz pewności, że e-mail nie wyszedł: zmiana na `failed` pozwoli wysłać go ponownie i klient może dostać duplikat. Wpisy starsze niż 90 dni usuwa sam przebieg synchronizacji |
| Przesyłka Sylius nie została oznaczona jako wysłana mimo reguły kanału | Sprawdź po kolei: reguła i moment w ustawieniach wysyłki kanału zamówienia; Zlecenie utworzone (nie symulowane) i, dla „po utworzeniu”, z numerem listu; zdarzenie po zapisaniu reguły i nie starsze niż 7 dni; przesyłka Sylius w stanie „gotowa”; działający cron. `bin/console polkurier:shipments:sync-statuses --dry-run --channel=KOD` liczy przesyłki do oznaczenia; przyczynę awarii (np. wyjątek listenera sklepu) pokazuje log kanału `polkurier` pod identyfikatorem korelacji |
| Test połączenia zawsze „sukces”, ale nic nie dociera do Polkurier | Transport `mock` (domyślny) — wyniki są symulowane. Ustaw `polkurier_sylius.transport: http` i wyczyść cache |
| Zapis tokenu w panelu kończy się błędem szyfrowania | Brak lub nieczytelny plik klucza (`polkurier_sylius.encryption.key_path`, domyślnie `SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH`) albo brak rozszerzenia `sodium`. Wygeneruj klucz: `bin/console sylius:payment:generate-key`; sprawdź prawa odczytu dla użytkownika aplikacji |
| Zapisane tokeny nie dają się odczytać po zmianie serwera lub klucza | Użyty został inny klucz niż przy zapisie. Przywróć oryginalny plik klucza z kopii zapasowej albo wpisz tokeny ponownie |
| Limit 429 i rozjazd limitów przy kilku serwerach aplikacji | `cache_pool` i `lock_factory` muszą wskazywać magazyn współdzielony; sprawdź `polkurier:diagnose --require-shared-stores` |
| Krok dostawy pokazuje blok punktu odbioru dla każdej metody | Brak zasobów pluginu: `bin/console assets:install` |
| Przy metodach dostawy nie widać logo przewoźnika | Zaznacz **Loga przewoźników w checkoucie** w ustawieniach wysyłki kanału; logo dostają tylko metody zmapowane na usługę znanej marki |
| Przy metodzie dostawy widać zepsutą ikonę zamiast logo przewoźnika | Brak zasobów pluginu po aktualizacji: `bin/console assets:install`; serwer musi wysyłać pliki `.svg` jako `image/svg+xml` |
| Po aktualizacji `symfony/ux-live-component` panel nie reaguje na kliknięcia | Przebuduj frontend sklepu (np. `yarn build`) |

Zgłaszając problem, podaj `correlation_id` błędu i wersję pluginu; nie wklejaj tokenów ani danych odbiorców.

## Rozwój

Plugin jest rozwijany i testowany w prywatnym repozytorium deweloperskim Polkurier. Repozytorium
`Polkurier/polkurier-sylius-plugin` zawiera wyłącznie wydania; zgłoszenia i zmiany nie są w nim wprowadzane
bezpośrednio.

## Licencja

MIT — `LICENSE`. Fragmenty pochodzące z Sylius Plugin Skeleton: copyright Sylius Sp. z o.o. (MIT).

Loga przewoźników (`public/carrier-logos/`) są znakami towarowymi ich właścicieli, dołączonymi za zgodą wyłącznie
do oznaczenia przewoźnika w checkoucie sklepu; nie są objęte licencją MIT (`public/carrier-logos/NOTICE.txt`).

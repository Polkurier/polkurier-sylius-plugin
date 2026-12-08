# Changelog

Wszystkie istotne zmiany pluginu. Format: [Keep a Changelog](https://keepachangelog.com/pl/1.1.0/),
wersjonowanie: [Semantic Versioning](https://semver.org/lang/pl/). Wersja `X.Y.Z` odpowiada tagowi `X.Y.Z`;
wydanie wymaga sekcji `## [X.Y.Z] - RRRR-MM-DD`.

## [Unreleased]

## [0.3.0] - 2026-12-09

### Dodane
- `create_order` wysyła pole `platform` z wartością `pl.polkurier.sylius`, dzięki któremu serwis Polkurier oznacza
  Zlecenie jako utworzone przez wtyczkę Sylius. Wycena go nie wysyła.
- Sprawdzenie `cod.<KANAŁ>` w `polkurier:diagnose` i na karcie stanu integracji: ostrzeżenie, gdy kanał z ustawieniami
  Polkurier nie ma żadnej metody płatności oznaczonej jako pobranie.
- `polkurier:diagnose --fail-on-warning`: kod wyjścia `1` także przy ostrzeżeniach (wynik „nieznany” się nie liczy).
- Blokada optymistyczna ustawień kanału (konto API i środowisko): zapis formularza, który w międzyczasie zmienił inny
  administrator, jest odrzucany zamiast nadpisać zmiany. Nowa migracja (kolumna `version` w `polkurier_channel_settings`).
- Blokada optymistyczna także dla kont bankowych, nadawców, adresów na etykiecie, mapowań metod dostawy, ustawień
  wysyłki i szablonów paczek: zapis formularza, który w międzyczasie zmienił inny administrator (albo zmiana rekordu
  domyślnego kanału), jest odrzucany z komunikatem i formularzem z aktualnymi wartościami. Sfałszowana lub uszkodzona
  wartość wersji to błąd formularza, nie błąd serwera. Nowa migracja `Version20261208140000` (kolumna `version`
  w sześciu tabelach); interfejsy tych modeli rozszerzają `VersionedInterface`.
- `UPGRADE.md`: sekcja „Wycofanie aktualizacji” (kolejność kroków, migracje zgodne ze starszym kodem).
- README (PL i EN) opisuje ekrany **Nadawcy**, **Szablony paczek**, **Konta bankowe**, **Adresy na etykiecie**,
  **Ustawienia wysyłki** i **Zlecenia** oraz kolejność konfiguracji kanału; nazwy przycisków testu połączenia
  i pobierania usług odpowiadają panelowi. Test zgodności README pilnuje także równej liczby podsekcji `###`.
- Usługa dodatkowa „Powiadomienie SMS dla odbiorcy o wydaniu do doręczenia”
  (`SMS_NOTIFICATION_RECIPIENT_ORDER_ISSUED_FOR_DELIVERY`) w szkicu Zlecenia. Lista przewoźników jej nie raportuje,
  więc szkic oferuje ją dla każdej usługi z wyjątkiem krajowych usług UPS i UPS Access Point (patrz „Naprawione”);
  tak jak zwykły SMS wymaga polskiego numeru komórkowego odbiorcy.

### Zmienione
- Blok punktu odbioru w checkoucie zwalnia sesję klienta po sprawdzeniu tokenu, metody i koszyka, a przed wywołaniem
  API Polkurier (token mapy, potwierdzenie punktu); inne żądania klienta nie czekają już na odpowiedź API. Wewnętrzna
  usługa `LiveSessionRelease` przeniesiona do przestrzeni `Polkurier\SyliusPlugin\Sylius\Twig\Component`.
- Zamówienie nieopłacone, którego Zlecenie nie ma pobrania (metoda płatności nieoznaczona jako pobranie albo pobranie
  wyłączone ręcznie), wymaga na stronie potwierdzenia zaznaczenia „Zlecenie bez pobrania”; serwer odrzuca utworzenie
  bez tego potwierdzenia (`unpaid_not_acknowledged`), zanim cokolwiek wyśle. Szkic i karta zamówienia pokazują
  czerwony alert z metodą płatności i odnośnikiem do **Polkurier → Płatności za pobraniem**.
- Strona potwierdzenia utworzenia Zlecenia na koncie sandbox pokazuje ostrzeżenie (zamiast informacji), że środowisko
  testowe korzysta z produkcyjnych kluczy przewoźników. `polkurier:diagnose` przy transporcie `http` z włączonym
  tworzeniem Zleceń mówi wprost, że akcja wysyła prawdziwe Zlecenia.
- **Niekompatybilne:** `polkurier_sylius.order_submission.enabled` ma domyślnie wartość `true`. Na transporcie `http`
  tworzenie Zleceń działa od razu po konfiguracji konta; nadal tylko jawną akcją administratora ze stroną
  potwierdzenia. `false` wyłącza tworzenie w całej instalacji. Kroki: [`UPGRADE.md`](UPGRADE.md).
- **Niekompatybilne:** `polkurier:shipments:sync-statuses` kończy się kodem `3`, gdy przebieg wstrzymał host (429, seria
  błędów) albo profil kanału (błąd uwierzytelnienia); wcześniej `0`. Kroki: [`UPGRADE.md`](UPGRADE.md).
- Komponenty Live panelu wtyczki (`polkurier_sylius_admin:*`) wymagają roli administratora niezależnie od trasy, która
  je obsługuje (wcześniej tylko przez firewall aplikacji); bez roli odpowiedź `403`.
- Tworzenie Zlecenia odświeża blokadę przesyłki po sprawdzeniu okna odbioru, przed zapisem próby i `create_order`;
  utrata blokady kończy się odmową „zajęte” bez wysłania żądania.
- Dziennik zmian ustawień kanału zapisuje wpis dopiero po udanym zapisie (wcześniej także przy zapisie odrzuconym) i
  poprawnie podaje poprzednie środowisko.

### Naprawione
- Oba SMS-y do odbiorcy nie są oferowane dla usług UPS (`UPS`, `UPS_ES`, `UPS_E`, `UPS_EP`, `UPS_AP_*`): serwis
  Polkurier przyjmował flagę, ale SMS-a nie zamawiał. Domyślny SMS kanału jest dla nich pomijany, a SMS zapisany
  wcześniej w szkicu jest błędem `courierservice.<KOD>: not_available`.
- Usługa `WEEK_COLLECTION` ma etykietę „Dostawa weekendowa (Paczkomat InPost)” zamiast „Odbiór na koniec tygodnia”,
  a podpowiedź przy błędzie 23 opisuje okno zamówienia (od czwartku 18:00 do piątku 18:00).

## [0.2.0] - 2026-11-26

### Dodane
- Ustawienia Polkurier per kanał (tabela `polkurier_channel_settings`, migracja pluginu): profile sandbox
  i produkcja (adres API, login, token), jawny przełącznik środowiska, domyślnie sandbox.
- Szyfrowanie tokenów API w bazie kluczem z pliku (`polkurier_sylius.encryption.key_path`, domyślnie klucz
  szyfrowania płatności Sylius).
- Panel administracyjny „Polkurier → Konta API Polkurier”: lista i edycja ustawień kanałów, token tylko do zapisu,
  potwierdzenie przejścia na produkcję, walidacja adresu API względem listy dozwolonych hostów.
- Test połączenia per profil (`heartbeat` i `test_auth_api`, tylko odczyt) z identyfikatorem korelacji błędu.
- Log zmian środowiska i poświadczeń na kanale `polkurier` (bez wartości).
- Lista usług Polkurier per konto (`available_carriers`): pobierana wyłącznie przyciskiem „Pobierz usługi”
  w ustawieniach kanału, dla konta sandbox i produkcyjnego osobno, przechowywana w puli cache
  (`carrier_catalog.cache_pool`, `carrier_catalog.stale_after`); pusta odpowiedź nie zastępuje poprzedniej listy.
- Mapowanie metod dostawy na usługi z punktem odbioru (tabela `polkurier_shipping_method_mapping`, migracja
  pluginu): panel „Polkurier → Mapowanie metod dostawy” z listą, filtrem kanału, statusem usługi per konto
  i oznaczeniami metod wyłączonych, zarchiwizowanych i odpiętych od kanału.
- Tabela usług z punktem odbioru i dostawców mapy punktów; opcja `additional_point_services` dla usług spoza
  wbudowanej tabeli.
- Interaktywny panel (Symfony UX Live Components z buildu panelu Sylius, bez własnego JavaScriptu): ostrzeżenie
  przy wyborze produkcji, test połączenia i pobranie usług bez przeładowania strony, listy formularza mapowania
  zależne od wybranego kanału. Bez JavaScriptu wszystkie akcje działają jako zwykłe formularze.
- Wybór punktu odbioru w checkout dla metod dostawy z mapowaniem: blok punktu w kroku dostawy, mapa punktów
  Polkurier na transporcie `http` (ładowana dopiero po kliknięciu), punkty symulowane na transporcie `mock`;
  serwer potwierdza wybrany punkt w Polkurier (sieć, kraj) przed zapisem.
- Punkt odbioru przy przesyłce (tabela `polkurier_shipment_pickup_point`, migracja pluginu), zamrożony po złożeniu
  zamówienia.
- Walidacja punktu po stronie serwera: krok dostawy, finalizacja zamówienia w sklepie i przez API (odpowiedź 422)
  oraz zabezpieczenie przejścia `complete` (adapter `symfony_workflow`).
- Opcje `points_map` (adresy widżetu mapy per środowisko) i `checkout` (`timeouts`, `cache_pool`, `shop_budget`,
  `cart_attempts`): krótsze limity czasu dla wywołań ze sklepu, budżet wywołań sklepu w ramach limitu instalacji
  i limit akcji punktu na koszyk.
- Pierwszy zasób publiczny pluginu (skrypt checkoutu) — wymaga `assets:install`.
- Podgląd wybranego punktu na podsumowaniu zamówienia w checkout i przy przesyłce na stronie zamówienia w panelu.
- Konfiguracja wysyłki per kanał (migracje pluginu: tabele `polkurier_sender`, `polkurier_parcel_template`,
  `polkurier_cover_address`, `polkurier_bank_account`, `polkurier_cod_payment_method`,
  `polkurier_channel_shipping_defaults`): nadawcy (z punktem nadania potwierdzanym w Polkurier), szablony paczek,
  adresy na etykiecie (`COVER_ADDRESS_SENDER`), konta bankowe i mapowanie metod płatności na pobranie (COD) oraz
  ustawienia domyślne kanału: jednostka wagi, szablon opisu, ubezpieczenie, usługi dodatkowe, termin i sposób zwrotu
  pobrania — w menu „Polkurier”.
- Szkic Zlecenia przy przesyłce zamówienia Sylius (strona „Zlecenie Polkurier”, tabele `polkurier_shipment`
  i `polkurier_shipment_attempt`, migracje pluginu): lokalna walidacja, wycena (`quote`) bez tworzenia Zlecenia
  i edytowalny formularz z przyciskami „Przywróć” per sekcja. Admin zmienia w szkicu dane odbiorcy i ulicę, kilka
  paczek (do 10), usługę Polkurier, nadawcę, adres na etykiecie, pobranie (kwota, rachunek, termin i sposób zwrotu),
  ubezpieczenie, opis, usługi dodatkowe (w tym SMS) i pola przewoźnika oraz punkt odbioru odbiorcy („Przywróć punkt
  klienta”); szkic zabezpiecza token zmiany danych przed równoległym zapisem.
- Porównanie cen wszystkich dostępnych usług na szkicu („Porównaj ceny”, wyspa Live z fallbackiem formularza)
  z wyborem usługi.
- Podjazd kuriera na szkicu: godziny odbioru pobierane z API (`get_courier_pickup_time`, pamięć 30 min, ręczne „Pobierz
  ponownie”), wybór terminu albo „bez kuriera”; opcja `pickup_windows.auto_fetch` (domyślnie włączona).
- Ostrzeżenie o braku danych API Polkurier na stronach metod dostawy w panelu Sylius.
- Tworzenie Zlecenia Polkurier z szkicu (`create_order`): strona potwierdzenia z kontem i środowiskiem, lokalna
  idempotencja i blokada współbieżności, zapis każdej próby w dzienniku. Wynik niejednoznaczny (timeout po wysłaniu) nie
  jest ponawiany automatycznie: stan `unknown` rozlicza admin przez „Sprawdzenie w Polkurier” (`get_orders`) albo ręcznie
  zwalnia przesyłkę. Na transporcie `http` tworzenie działa tylko przy `order_submission.enabled: true`
  (domyślnie `false`); transport `mock` zawsze symuluje.
- Anulowanie Zlecenia (`cancel_order`) z potwierdzeniem i rozstrzygnięciem stanu niejednoznacznego (`cancel_unknown`);
  po anulowaniu przesyłka wraca do szkicu, a Zlecenie trafia do historii.
- Numer listu przewozowego trafia do śledzenia przesyłki Sylius (`sylius_shipment.tracking`) po utworzeniu Zlecenia.
- Etykieta PDF pobierana na żądanie (`get_label`) przyciskiem na stronie Zlecenia i na karcie przesyłki zamówienia;
  bez przechowywania pliku w pluginie, każde pobranie jest zapisywane w dzienniku operacji.
- Ręczne odświeżenie statusu Zlecenia (`get_orders`) przyciskiem w karcie statusu: plakietki statusu, data statusu
  i doręczenia, uzupełnienie listu przewozowego i linku śledzenia.
- Automatyczne sprawdzanie statusów utworzonych Zleceń: polecenie `polkurier:shipments:sync-statuses` (do crona
  co 15 min; opcje `--limit`, `--time-limit`, `--dry-run`, `--channel`, `--environment`) i opcje `status_sync`
  (`enabled`, `requests_per_minute`, `batch_limit`, `time_limit`). Przebieg respektuje limit API (najwyżej połowa
  `rate_limit.limit`), wstrzymuje host po 429 lub serii błędów połączenia i kanał po błędzie uwierzytelnienia;
  nadany później numer listu przewozowego przenosi do śledzenia przesyłki Sylius.
- Historia przebiegów automatycznego sprawdzania statusów (tabela `polkurier_status_sync_run`, migracja pluginu,
  retencja 30 dni); w karcie statusu Zlecenia ostatni przebieg i ostrzeżenie, gdy od 3 godzin żaden się nie zakończył.
  Komenda przy wstrzymanym hoście podaje, do kiedy blokuje go bezpiecznik limitu API.
- Przeniesienie do historii Zlecenia anulowanego po stronie Polkurier (status `A`): przycisk w karcie statusu
  Zlecenia, bez wywołania API; przesyłka wraca do szkicu, numer śledzenia Sylius jest czyszczony jak przy anulowaniu.
  `ShipmentCancellationStore` ma nową metodę `acknowledgeRemoteCancellation()` — własne implementacje portu muszą ją
  dodać.
- R9 (diagnostyka, tłumaczenia, instalacja; wydanie w przygotowaniu):
  - polecenia `polkurier:diagnose [--require-shared-stores]` (kontrola konfiguracji, w tym magazynów lokalnych)
    i `polkurier:connection:test --channel=KOD [--environment=sandbox|production]` oraz strony panelu „Dziennik
    operacji” i „Stan integracji”;
  - strony panelu „Zlecenia” (lista Zleceń tylko do odczytu) oraz zapis ostatniego wyniku testu połączenia
    (tabela `polkurier_connection_check`, migracja pluginu) widoczny w ustawieniach kanału i na stronie „Stan integracji”;
  - przegląd tłumaczeń polskich (PL/EN) wszystkich ekranów pluginu;
  - testy strażnicze tłumaczeń (spójność kluczy PL/EN, klucze osierocone, jednostki) i test dryfu referencji
    konfiguracji w README względem `Configuration.php`;
  - README: wymagane i zalecane rozszerzenia PHP, jednoznaczny krok rejestracji bundla, opcje
    `order_submission.{enabled,application_id}`, sekcje „Diagnostyka” (handler Monolog z rotacją, `correlation_id`),
    „Aktualizacja”, „Odinstalowanie” i „Rozwiązywanie problemów”; lista tabel zastąpiona opisem „tabele z
    prefiksem `polkurier_`”;
  - `UPGRADE.md` ze stałymi krokami po aktualizacji i zmianami niekompatybilnymi.
- R10 (utwardzenie przed 1.0, ADR-0019):
  - polecenie `polkurier:retention:purge [--days=90] [--dry-run]` do crona: w Zleceniach w stanie końcowym zeruje
    zamrożone żądanie i zmiany danych odbiorcy, a z dziennika operacji usuwa próby odczytowe starsze niż okres;
    nigdy nie rusza prób `create_order`/`cancel_order`, szkiców ani Zleceń w stanach niejednoznacznych (DB-01, D7);
  - polecenie `polkurier:encryption:rotate-key --new-key=PATH [--dry-run]`: ponowne szyfrowanie wszystkich tokenów
    API nowym kluczem w jednej transakcji (wszystkie albo żaden); odmawia dla bieżącego klucza, jego kopii,
    nieprawidłowego pliku i nieczytelnych tokenów, wypisuje tylko liczniki i nie zmienia konfiguracji (PROD-04, D8);
  - nowe kontrole `polkurier:diagnose`: `encryption.tokens` (błąd, gdy zapisanego tokenu nie da się odszyfrować;
    pokazuje kanał i środowisko, nigdy wartość) i `checkout.trusted_proxies` (ostrzeżenie przy pustym
    `framework.trusted_proxies`);
  - opcja `checkout.client_lookups.network_limit` (domyślnie 100): limit zbiorczy wyszukiwań z checkoutu per prefiks
    IPv6 /56 obok limitu per /64 (SEC-01);
  - 30-sekundowa przerwa wyszukiwania punktów odbioru danego konta po błędzie sieci lub przekroczeniu czasu
    połączenia z API (PERF-02);
  - narzędzia wydania: `scripts/verify.sh release` (`make release-check`) i `scripts/verify-install.sh
    --from-packagist X.Y.Z`.
- Angielska wersja README (`README.en.md`, dołączana do paczki, z odsyłaczami w obu plikach) oraz test spójności obu
  plików: kluczy konfiguracji, poleceń `polkurier:*` i liczby sekcji drugiego poziomu (R10 S15).
- Kontrakt publiczny API 1.x (ADR-0019 D14): klasy PHP oznaczone `@internal`, porty aplikacyjne
  (`src/Application/Port`) oznaczone `@experimental`; test architektoniczny pilnuje adnotacji (REF-05, R10 S16).

### Zmienione
- **Niekompatybilne dla kodu integratora:** interfejs `ApiHostGuardInspector` i klasa `HostGuardState` przeniesione
  z `Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard` do `Polkurier\SyliusPlugin\Application\Port`; raport
  „Stan integracji” nie zależy już od warstwy infrastruktury (ARCH-06, R10 S12).
- Przestrzeń nazw migracji pluginu: `Polkurier\SyliusPlugin\Migrations`.
- Pozycje menu pluginu przeniesione z sekcji „Konfiguracja” Syliusa do własnej, rozwijanej sekcji „Polkurier” w menu
  bocznym panelu (między „Konfiguracja” a „Oficjalne wsparcie”); zmienione etykiety: „Konta API Polkurier”,
  „Mapowanie metod dostawy”, „Nadawcy”, „Adresy na etykiecie”, „Szablony paczek”, „Konta bankowe”, „Płatności za pobraniem”,
  „Ustawienia wysyłki”, „Stan integracji”, „Zlecenia”, „Dziennik operacji”.
- Mapowanie metod dostawy obejmuje także usługi kurierskie (pod adres odbiorcy); metoda z takim mapowaniem nie
  wymaga punktu odbioru. Nowa kolumna `requires_point` (migracja pluginu; wycofanie migracji usuwa mapowania
  kurierskie). Lista usług pobrana starszą wersją nie zawiera opcji usług — pobierz ją ponownie.
- Listy usług Polkurier w panelu (formularz i tabela mapowań, wybór usługi w szkicu przesyłki, porównanie cen)
  pokazują samą nazwę usługi z API; kod w nawiasie tylko przy nazwie wspólnej dla kilku kodów na tej liście
  (np. „DPD (DPD)”, „DPD (DPD_POINT_COURIER)”). Kolumna usługi w tabeli mapowań sortuje po nazwie.
  `ShippingMethodMappingRepositoryInterface` ma nową metodę `findDistinctServices()` — własne implementacje
  interfejsu muszą ją dodać.
- Bezpieczeństwo zależności: sekcja `conflict` w `composer.json` blokuje `symfony/ux-live-component`
  i `symfony/ux-icons` poniżej 2.36.3 oraz 3.x poniżej 3.8.1 (domyślna trasa `/_components` obsługiwała komponenty
  z własną trasą, w tym komponenty panelu administracyjnego), a także `twig/twig` i `twig/html-extra` poniżej 3.31.1.
  Po aktualizacji sklep musi przebudować zasoby frontendu panelu (`yarn build` lub odpowiednik), bo nowa wersja
  Live Components zmienia skrypt kontrolera.
- Nowa zależność `symfony/polyfill-php84` — plugin używa funkcji PHP 8.4 (`array_all`, `array_any`), a deklaruje
  zgodność z PHP ^8.3.

- Bezpieczeństwo (audyt SEC-2): potwierdzenie utworzenia Zlecenia jest związane z kontem i środowiskiem, dla których
  je wyświetlono; zmiana środowiska, adresu API albo loginu kanału przed wysłaniem formularza kończy się odmową
  „konto zmieniło się” bez wywołania API. Tuż przed zapisem próby wtyczka ponownie sprawdza stan zamówienia
  i przesyłki. Własne szablony potwierdzenia muszą przekazywać nowe ukryte pole `target`.
- Bezpieczeństwo (audyt SEC-3): wywołania API z checkoutu są limitowane per adres IP klienta
  (`checkout.client_lookups`, domyślnie 20 na 600 s) i opcjonalnie per konto (`checkout.account_budget`);
  odpowiedź „punkt nie istnieje” jest zapamiętywana na `checkout.negative_cache_ttl` (120 s). Sklep za proxy
  musi skonfigurować `framework.trusted_proxies`. Zmienione sygnatury: `ShopApiBudget::tryConsume(string $accountScope)`
  oraz konstruktory `PickupPointLookups`, `MapTokens` i `RateLimiterShopApiBudget` — własne implementacje
  i nadpisane definicje usług muszą je uwzględnić.
- Bezpieczeństwo (audyt SEC-4): nagłówek `Retry-After` w odpowiedzi 429 (sekundy lub data HTTP, maks. 3600 s)
  wydłuża blokadę hosta; `ApiHostGuard::settle()` ma nowy, opcjonalny parametr `$retryAfterSeconds`.
- Bezpieczeństwo (audyt SEC-5): każda trasa `polkurier_sylius_admin_*` wymaga roli `ROLE_ADMINISTRATION_ACCESS`
  niezależnie od prefiksu importu tras i wzorca firewalla (listener `AdminRouteAccessListener` na `kernel.request`).
  Testy pilnują, że trasy leżą w obrębie firewalla panelu i odmawiają anonimowi.
- Bezpieczeństwo (audyt SEC-6): pobranie przy zamówieniu z kilkoma przesyłkami bez wpisanej kwoty jest teraz błędem
  blokującym (`COD.codamount: multiple_shipments`), a nie ostrzeżeniem — wcześniej każda paczka mogła pobrać pełną
  wartość zamówienia. Zlecenia nie da się utworzyć, dopóki administrator nie wpisze kwoty tej przesyłki.
- **Zmiana niekompatybilna** (bezpieczeństwo, audyt SEC-7): polityka adresu API porównuje pełny origin (schemat,
  host, port). Adresy z `default_urls` są dozwolone wyłącznie z własnym schematem i portem. Wpis
  w `additional_allowed_hosts` może mieć postać `host` albo `host:port`; bez portu dopuszcza tylko port domyślny
  schematu (443/80). Zwykłe http jest dozwolone tylko dla `additional_allowed_hosts` i tylko z `allow_insecure_http:
  true`, nigdy dla hostów adresów domyślnych. Profil wskazujący inny port dozwolonego hosta albo http na hoście
  domyślnym jest teraz odrzucany — dopisz port do wpisu, np. `localhost:8080`.

- `ShipmentStatusStore::dueForStatusSync()` ma nowe, opcjonalne parametry `$channelCode` i `$environment`,
  a `DueStatusCheck` nowy, ostatni argument konstruktora `$channelCode` — własne implementacje portu muszą je
  uwzględnić. Nowa zależność `symfony/clock` (^7.4).

- R10 (utwardzenie przed 1.0, ADR-0019):
  - **Zmiana niekompatybilna:** wymagane PHP ^8.4 (wcześniej ^8.3).
  - **Zmiana niekompatybilna:** migracje pluginu dziedziczą po `AbstractPluginMigration` i na platformie innej niż
    MySQL/MariaDB przerywają się z komunikatem zamiast cichego pominięcia (D5). `down()` migracji usuwających tabele
    lub kolumny przerywa się, gdy tabela pluginu zawiera dane; obejście `POLKURIER_ALLOW_DESTRUCTIVE_DOWN=1` (D6).
    Migracja `Version20261125120000` używa stałej wartości 45 dni zamiast stałej aplikacji.
  - **Zmiana niekompatybilna:** `checkout.account_budget` bez wpisu wynosi 60 % `checkout.shop_budget` (min. 1);
    wartość `0` wyłącza limit konta, `null` nie oznacza już wyłączenia (D10).
  - Walidacja konfiguracji: `checkout.shop_budget` musi być ściśle mniejszy od `rate_limit.limit`, a
    `rate_limit.limit × 60` nie może przekraczać `500 × rate_limit.interval` (limit API 500 żądań / 60 s; API-02,
    API-03).
  - Bezpieczeństwo (SEC-03): zmiana adresu API (schemat, host lub port) albo loginu profilu wymaga ponownego wpisania
    tokenu w tym samym zapisie; zapisany token nie jest używany z nowym hostem lub loginem.
  - Bezpiecznik hosta API czeka na swoją blokadę najwyżej 3 s zamiast bez limitu; po przekroczeniu odmawia wywołania
    przed wysłaniem żądania („bezpiecznik niedostępny”) i zapisuje w logu tylko klasę wyjątku (API-01).
  - Zakleszczenie lub przekroczenie czasu blokady bazy przy zapisie przesyłki jest zgłaszane jako konflikt
    („spróbuj ponownie”) zamiast błędu 500; nic nie jest ponawiane automatycznie (DB-03).
  - Logi nieudanych wywołań API zawierają klasę wyjątku (`exception_class`, bez treści); nieudany zapis zwolnienia
    Zlecenia jest logowany (QUAL-02, QUAL-04). Rozliczenie (`ReconcileShipment`) korzysta ze wspólnej kontroli
    profilu; przy niezgodności profilu próba zapisuje host próby utworzenia (QUAL-01).
  - Bezpieczeństwo zależności: aktualizacja pakietów `symfony/*` do 7.4.24 (poprawki bezpieczeństwa) i reguła
    `conflict` dla `symfony/http-client` poniżej 7.4.24 (D21).
  - Klucz obcy z `polkurier_shipment` i `polkurier_shipment_attempt` do `sylius_shipment` (`RESTRICT`) zostaje
    świadomie: usunięcie przesyłki Sylius z danymi Polkurier wymaga wcześniejszego usunięcia szkiców (DB-02, ryzyko
    zaakceptowane do wersji po 1.0).

### Usunięte
- Przykładowy kod szkieletu pluginu: trasy sklepu `/static-welcome/{name}` i `/dynamic-welcome/{name}`,
  kontroler `GreetingController`, hooki `app_shop.greeting.*`, ich szablony i skrypt oraz nieużywane szablony
  układu stron. Plik `config/routes/shop.yaml` zostaje bez tras — jego istniejący import nie wymaga zmian.

### Naprawione
- Klucz szyfrowania w złym formacie powodował nieobsłużony wyjątek w formularzu tokenu i przy odczycie profilu API;
  teraz kończy się bezpiecznym błędem „nie można odczytać danych logowania” (R10 S11).
- Formularz ustawień kanału wysłany bez wyboru środowiska kończył się błędem 500; teraz to błąd walidacji pola,
  a zapisane środowisko zostaje bez zmian (R10 S11).
- Czas aktualizacji trackingu jest zapisywany w strefie aplikacji, jak w pozostałych zapisach (DB-06).
- Ścieżka pliku klucza szyfrowania w wyniku kontroli konfiguracji (`polkurier:diagnose`) jest pokazywana w postaci
  kanonicznej (`realpath`), bez segmentów `..` (R10 S12).
- Etykiety typów opakowań zgodne z API: `VP` to ćwierćpaleta 60×40 cm (wcześniej błędnie „Wartościowa”), `EUR2`
  paleta 120×100 cm, `PA15` paleta 150×150 cm; wartości wysyłane do API bez zmian (R10 S17).
- Zapytanie o terminy podjazdu kuriera wysyła kod pocztowy odbiorcy (`shipto`) tylko dla odbiorcy z Polski; zagraniczny
  kod nie jest już formatowany jak polski. Termin wybrany dla odbiorcy zagranicznego trzeba wybrać ponownie (R10 S17).
- Klient HTTP prosi o odpowiedź bez kompresji (`Accept-Encoding: identity`), więc limit rozmiaru odpowiedzi API dotyczy
  faktycznych bajtów (R10 S17).
- Retencja danych: Zlecenie anulowane w Polkurier (status `A`), które czeka na potwierdzenie w panelu, traci tylko
  migawkę żądania — nadpisany adres odbiorcy zostaje na potrzeby ponownej wysyłki. Opis polecenia
  `polkurier:retention:purge` opisuje faktyczny zakres czyszczenia (R10 S17).
- `polkurier:encryption:rotate-key` ostrzega, gdy plik nowego klucza jest czytelny dla grupy lub innych, i po rotacji
  przypomina o zmianie `encryption.key_path`, wyczyszczeniu cache i `polkurier:diagnose` (R10 S17).
- Opis opcji `order_submission.enabled` nie przeczy już liście kontrolnej „Przejście na produkcję” w README (R10 S17).

## [0.1.0] - 2026-11-20

Pierwsze wydanie techniczne (bez panelu administracyjnego i tworzenia przesyłek).

### Dodane
- Porty transportu Polkurier z adapterem SDK + Symfony HttpClient, transport `mock` jako domyślny.
- Taksonomia błędów API z tłumaczeniami PL/EN i sanitacją odpowiedzi (bez danych osobowych i tokenów w logach).
- Ochrona limitu żądań: lokalny budżet żądań na host i blokada po odpowiedzi 429.
- Konfiguracja instalacji `polkurier_sylius` (transport, timeouty, limit, dozwolone hosty API).
- Licencja MIT (Polkurier.pl), z zachowaną notą Sylius dla kodu pochodzącego ze skeletonu.

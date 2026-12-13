# Aktualizacja pluginu

Kroki po zaktualizowaniu pakietu (`composer update polkurier/sylius-plugin`; nie aktualizuj całego projektu).
Zmiany w wersjach: [`CHANGELOG.md`](CHANGELOG.md). Zrób kopię bazy przed migracjami na produkcji.

## Stałe kroki po każdej aktualizacji

Jako użytkownik aplikacji (np. `www-data`), z katalogu sklepu:

1. Migracje bazy danych — każde wydanie może dodać migracje pluginu (przestrzeń nazw
   `Polkurier\SyliusPlugin\Migrations`):

   ```bash
   bin/console doctrine:migrations:migrate --no-interaction
   ```

2. Zasoby publiczne pluginu (skrypt checkoutu, loga przewoźników):

   ```bash
   bin/console assets:install
   ```

3. Cache aplikacji:

   ```bash
   bin/console cache:clear
   ```

   Przy domyślnej puli `cache.app` czyszczenie cache usuwa pobrane listy usług Polkurier — w panelu kliknij
   **Pobierz usługi** ponownie (dla kont sandbox i produkcyjnego). Przy wdrożeniu z `APP_ENV=prod` użyj
   `--env=prod`.

4. Przebudowa frontendu sklepu — **tylko gdy** wydanie zmienia komponenty interaktywne albo zależności UX
   (`symfony/ux-live-component`, `symfony/ux-icons`; wskazuje to `CHANGELOG.md`). Wtedy skrypt przeglądarki musi
   pasować do wersji serwera (np. `yarn install && yarn build`).

5. Sprawdzenie: `bin/console lint:container`, `bin/console polkurier:diagnose` (od wydania z diagnostyką)
   i ręczne **Test połączenia** w panelu na koncie sandbox.

6. Jeśli nowa wersja ma nową konfigurację (`polkurier_sylius.*`), porównaj ją z referencją w sekcji „Ustawienia
   instalacji” README; wszystkie nowe klucze mają wartości domyślne.

## Wycofanie aktualizacji

Gdy nowa wersja nie działa w sklepie, wróć do poprzedniej w tej kolejności. Metody `down()` migracji są w kodzie
**nowej** wersji, więc migracje cofa się przed zmianą pakietu.

1. Wyłącz crony z `polkurier:shipments:sync-statuses` i `polkurier:retention:purge` oraz ewentualne zadanie Schedulera.
   Zrób kopię bazy (niezależnie od kopii sprzed aktualizacji, bo od niej mogły powstać nowe Zlecenia).
2. Ustal migracje pluginu dodane przez nową wersję: `bin/console doctrine:migrations:status` i
   `doctrine:migrations:list` (przestrzeń nazw `Polkurier\SyliusPlugin\Migrations`); nowe są te, których nie było
   w poprzedniej wersji (`CHANGELOG.md` i sekcja „Zmiany niekompatybilne” wymieniają je przy wydaniu).
3. Zdecyduj o każdej z nich:
   - migracje wyłącznie dodające kolumnę z wartością domyślną są zgodne ze starszym kodem i mogą zostać — należą do
     nich kolumny `version` blokady optymistycznej (`Version20261127120000` i `Version20261208140000`): starszy kod
     ich nie czyta, a nowe wiersze dostają `DEFAULT 1`; podobnie kolumna `carrier_logos_enabled`
     (`Version20261209020000`, `DEFAULT 0`);
   - pozostałe cofnij, od najnowszej do najstarszej:

     ```bash
     bin/console doctrine:migrations:execute --down 'Polkurier\SyliusPlugin\Migrations\VersionRRRRMMDDGGMMSS'
     ```

     Cofnięcie migracji usuwającej tabelę lub kolumnę z danymi przerywa się z nazwą tabeli; po kopii bazy uruchom je
     ze zmienną `POLKURIER_ALLOW_DESTRUCTIVE_DOWN=1` (tylko wartość `1`). Dane z tych kolumn i tabel zostaną utracone.
4. Zainstaluj poprzednią wersję pakietu (dokładny numer, np. `composer require polkurier/sylius-plugin:0.2.0`),
   a potem wykonaj stałe kroki 2–5 z tego pliku (bez migracji): `assets:install`, `cache:clear`, ewentualna
   przebudowa frontendu, `lint:container` i `polkurier:diagnose`.
5. Włącz crony z powrotem. Zlecenia utworzone w Polkurier w czasie działania nowej wersji zostają w Polkurier;
   ich powiązania z zamówieniami są w bazie, dopóki nie cofniesz migracji, która je dodała.

Prostszą drogą przy dopuszczalnym przestoju jest przywrócenie kopii bazy sprzed aktualizacji razem z poprzednią
wersją pakietu — kosztem utraty zmian zapisanych od aktualizacji (w tym powiązań nowych Zleceń, które trzeba wtedy
sprawdzić w panelu Polkurier).

## Zmiany niekompatybilne

Każda zmiana niekompatybilna trafia do tego pliku z opisem kroków, a do `CHANGELOG.md` z odnośnikiem.

### Wersja `0.5.0`

1. **Domyślny `status_sync.batch_limit` to 200** (było 100). Przebieg przy domyślnym tempie trwa do ok. 200 s;
   jeśli obniżyłeś `status_sync.time_limit` poniżej ok. 200 s albo `requests_per_minute`, ustaw `batch_limit` jawnie
   (wzór w README, „Pojemność”). Jawnie ustawiona wartość działa bez zmian.
2. **Nowa kontrola `status_sync.backlog`** w `polkurier:diagnose`: monitoring z `--fail-on-warning` dostaje kod `1`,
   gdy Zlecenia czekają na sprawdzenie statusu dłużej niż 3 godziny.
3. **Port `StatusSyncBacklogReader`** jest aliasem usługi `polkurier_sylius.shipment_submission_store` — sklep, który
   podmienia tę usługę własną implementacją, musi zaimplementować także ten port.
4. **`ShipmentStatusStore::dueForStatusSync()` ma nowy, opcjonalny szósty parametr** `array $exceptProfiles = []`
   (pary kod kanału i środowisko, których Zleceń nie zwracać; wykluczone wiersze nie zużywają limitu). Własna
   implementacja portu musi go dopisać; implementacja, która go przyjmie i zignoruje, działa jak dotąd.
5. **Retencja (`polkurier:retention:purge`) obejmuje więcej wierszy.** Szkic niezmieniany od ponad N dni traci
   nadpisany adres odbiorcy i odcisk odbiorcy (strona szkicu wraca do adresu z zamówienia). Utworzone Zlecenie, którego
   status nie był sprawdzany przez cały okres — polling wygasł albo cron statusów nie działa — traci migawkę żądania
   i nadpisany adres jak Zlecenie doręczone. Pierwszy przebieg po aktualizacji obejmie całą zaległość; uruchom wcześniej
   `php bin/console polkurier:retention:purge --dry-run`, żeby zobaczyć liczby. Usługa `PurgeRetainedData`
   (`@internal`) przyjmuje teraz `Symfony\Component\Clock\ClockInterface` zamiast PSR-20.

6. **Sprawdzanie nowszych wydań pluginu (nowa funkcja, domyślnie włączona).** Strona szkicu przesyłki i „Stan
   integracji” pokazują komunikat, gdy Packagist publikuje nowsze wydanie; `polkurier:diagnose` ma nową kontrolę
   `plugin.version` (zawsze OK, nie wpływa na `--fail-on-warning`). Przy transporcie `http` instalacja łączy się
   z nowym hostem **`repo.packagist.org:443`** (HTTPS, najwyżej raz na 12 h, bez danych sklepu) — jeśli serwer ma
   firewall wychodzący albo `NO_PROXY`/proxy, dopuść ten host albo wyłącz funkcję:

   ```yaml
   polkurier_sylius:
       update_check:
           enabled: false
   ```

   Transport `mock` niczego nie wysyła.

7. **Śledzenie przesyłki na koncie klienta (nowa funkcja, domyślnie wyłączona, ADR-0025).** Nowa migracja
   `Version20261212150000` dodaje kolumnę `customer_tracking_enabled` (domyślnie `0`) do ustawień wysyłki kanału —
   uruchom `php bin/console doctrine:migrations:migrate`. Po aktualizacji nic się nie zmienia, dopóki nie zaznaczysz
   **Śledzenia przesyłek na koncie klienta** w ustawieniach wysyłki kanału. Funkcja wymaga crona
   `polkurier:shipments:sync-statuses`, dodaje jedno zapytanie SQL na stronę zamówienia na koncie klienta i ma gotowy
   fragment e-maila `@PolkurierSyliusPlugin/shop/email/_tracking.html.twig` (przepis w README, „Śledzenie na koncie
   klienta”); szablonów e-mail Sylius plugin nie nadpisuje. Motyw nadpisujący kartę przesyłek na koncie klienta bloku
   nie dostanie bez własnego szablonu.

8. **Dodatkowa paczka — kolejne Zlecenie przesyłki (ADR-0024).** Bez migracji. Zmiany do sprawdzenia:
   - **Powrót do starszej wersji.** Wersja pluginu sprzed tej zmiany nie widzi Zleceń odłączonych przez **Nadaj
     dodatkową paczkę**: nie odświeża ich statusu i nie obsługuje ich w panelu (poza listą Zleceń, gdzie są osobnym
     wierszem). Przed wycofaniem anuluj lub rozlicz takie Zlecenia w panelu Polkurier.
   - **Zgodność wsteczna.** Akcja `ConfirmCreateShipmentAction` i akcje POST na Zleceniu (etykieta, status, śledzenie,
     anulowanie, sprawdzenie i rozstrzygnięcie anulowania, potwierdzenie anulowania zdalnego) dostały nowe argumenty
     konstruktora. Ma to znaczenie tylko wtedy, gdy nadpisujesz te serwisy w `services.php` sklepu.
   - **Potwierdzenie tworzenia.** Utworzenie Zlecenia dla przesyłki, która ma już żywe Zlecenie, wymaga teraz zaznaczenia
     potwierdzenia z listą tych Zleceń; własne formularze lub skrypty wysyłające POST utworzenia bez tego pola
     dostaną odmowę (`additional_not_acknowledged`).
   - Szczegóły: README, „Praca z przesyłkami”, krok 11.

9. **Szybka akcja na liście zamówień (ADR-0026).** Bez migracji i bez konfiguracji. Lista zamówień i lista zamówień
   klienta w panelu dostają w kolumnie akcji ikonę przesyłki Polkurier (mutator siatki `sylius_admin_order`) i jedno
   dodatkowe zapytanie SQL na stronę listy. Sklep z własną siatką zamówień, motywem nadpisującym kolumnę akcji albo
   zmienionymi nazwami tabel Sylius może usunąć akcję mutatorem — przepis w README, „Szybka akcja na liście zamówień”.

10. **E-mail do klienta o statusie przesyłki (nowa funkcja, domyślnie wyłączona, ADR-0027).** Nowa migracja
    `Version20261213090000`: kolumny `customer_status_emails` i `customer_status_emails_since` w ustawieniach wysyłki
    kanału, tabela `polkurier_status_email` (dziennik wysyłek bez danych osobowych) i indeks
    `polkurier_shipment_status_changed` — uruchom `php bin/console doctrine:migrations:migrate`. Nic się nie zmienia,
    dopóki nie zaznaczysz statusów w ustawieniach wysyłki kanału. Zmiany do sprawdzenia:
    - **`polkurier:shipments:sync-statuses`** po sprawdzeniu statusów wysyła należne e-maile i wypisuje sekcję
      „Customer e-mails”; kody wyjścia bez zmian. Konstruktor polecenia ma nowy, opcjonalny argument.
    - **`sylius_mailer`** dostaje e-mail `polkurier_shipment_status`; sklep wyłącza go albo podmienia szablon w swojej
      konfiguracji (przepis w README, „E-mail o statusie przesyłki”).
    - **`ChannelShippingDefaultsInterface`** ma nowe metody `getCustomerStatusEmails()`, `setCustomerStatusEmails()` i
      `getCustomerStatusEmailsSince()`; własny szablon `templates/admin/shipping_defaults/form.html.twig` musi
      renderować pole `customerStatusEmails`.
    - Środowiska z kopią bazy produkcyjnej i prawdziwym `MAILER_DSN`: patrz uwaga w README.

11. **Wysyłka masowa (ADR-0028).** Bez migracji. Zmiany do sprawdzenia:
    - **Lista zamówień** i lista zamówień klienta dostają kolumnę pól wyboru i zbiorczą akcję „Polkurier: wyślij
      zaznaczone”, **lista Zleceń** — pola wyboru i akcję „Polkurier: etykiety zaznaczonych”. Szablony akcji są
      rejestrowane w `sylius_grid.templates.bulk_action` (`polkurier_shipments`, `polkurier_label_bundle`) przez
      rozszerzenie pluginu; sklep, który nadpisuje `sylius_grid.templates.bulk_action` w całości, musi te wpisy
      zachować, inaczej lista zwróci błąd 500. Usunięcie akcji — przepis w README, „Wysyłka masowa”.
    - **Nowa konfiguracja** `polkurier_sylius.bulk.max_shipments` (50) i `bulk.time_budget` (30 s). Żądanie
      „Nadaj zaznaczone” trwa do ok. 60 s przy ustawieniach domyślnych — sprawdź timeouty proxy i PHP-FPM (README).
    - **Nowy port `LabelBundleProvider`** (`@experimental`) z aliasem na usługę etykiet transportu; sklep, który
      podmienia `polkurier_sylius.label_provider.*` własną klasą, musi zaimplementować także `fetchMany()`.

12. **Powód odmowy `create_order` (ADR-0029).** Nowa migracja `Version20261213120000` dodaje dwie kolumny
    dopuszczające `NULL`: `polkurier_shipment_attempt.refusal_reason` i `polkurier_shipment.refusal_text`. Bez
    wypełniania wstecz; `down()` odmawia, gdy kolumny mają dane. Zmiany do sprawdzenia:
    - Odmowa „Kod pocztowy … nie występuje w bazie kodów” i „Miejscowość … jest nieprawidłowa dla kodu pocztowego …”
      wraca do szkicu z powodem i wskazaniem pola, zamiast stanu „Wynik nieznany”. Pozostałe odmowy bez kodu nadal
      wymagają uzgodnienia, ale strona przesyłki pokazuje oczyszczony tekst odpowiedzi Polkurier.
    - `refusal_text` zawiera dane z odpowiedzi API (np. kod pocztowy lub miejscowość adresu) i podlega tej samej
      retencji co zamrożone żądanie (`polkurier:retention:purge`).
    - Sklep z własną implementacją `ShipmentSubmissionStore` lub dekoratorem `SdkExceptionMapper` — porównaj z ADR-0029.

13. **Kolejne odmowy `create_order` z powodem (ADR-0029, K4 faza 2).** Bez migracji, bez nowej konfiguracji
    (`refusal_reason` jest kolumną `VARCHAR(64)`, nieznane wartości są ignorowane). Kontrakt jest `assumed`, a kody
    pojawią się dopiero po wydaniu nowej wersji API Polkurier. Zmiany do sprawdzenia:
    - Odmowy `create_order` z kodami 44–48 (brak środków, przewoźnik niedostępny, błąd wyceny, wielokrotny podjazd
      niedostępny, konto tylko na wysyłki za pobraniem) i `FORBIDDEN` 403 (blokada konta) zwracają przesyłkę do szkicu
      z przetłumaczonym powodem zamiast stanu „Wynik nieznany”. Odpowiedź bez kodu nadal oznacza wynik niepewny.
    - Wysyłka masowa odstawia teraz kanał (brak środków, blokada konta) albo usługę w kanale (przewoźnik niedostępny;
      kolejne wiersze tego samego kanału i usługi dostają nowy wynik „Wstrzymane (usługa)”, `service_benched`) zamiast
      zatrzymywać cały bieg. Błędy wyceny, wielokrotnego podjazdu i pobrania nie przerywają biegu.
    - `DefinitiveRefusalException` niesie opcjonalny powód, a `RefusalReason` ma nowe wartości; `RefusalScope`
      zastępuje `RefusalReason::isAccountWide()`. Klasy są wewnętrzne (`@internal`); sklep, który mimo to
      dekoruje `SdkExceptionMapper` albo dopasowuje `DefinitiveRefusalException`, powinien to uwzględnić — porównaj
      z ADR-0029.
14. **Niedostępna dostawa weekendowa jako pewna odmowa (ADR-0029, aneks D8 w ADR-0013).** Bez migracji i nowej
    konfiguracji; działa już na obecnym API Polkurier. Zmiany do sprawdzenia:
    - Odmowa `create_order` z kodem 23 `ADDITIONAL_SERVICE_UNAVAILABLE` zwraca przesyłkę do szkicu z powodem
      „dostawa weekendowa niedostępna” zamiast stanu „Wynik nieznany”; w wysyłce masowej wiersz jest pomijany, a bieg
      trwa. Wcześniejsze próby w stanie „Wynik nieznany” z tym kodem zostają bez zmian: rozstrzygnij je sprawdzeniem
      w Polkurier na stronie przesyłki.
    - Usunięty klucz tłumaczenia `polkurier_sylius.shipment_create.hint.code_23` (domena `flashes`). Sklep, który go
      nadpisywał, przenosi treść do `polkurier_sylius.shipment_create.rejected_reason.additional_service_unavailable.any`
      (`flashes`) i `polkurier_sylius.refusal_reason.additional_service_unavailable` (`messages`).

### Wersja `0.4.0`

1. **Nowa migracja `Version20261209020000`** dodaje kolumnę `carrier_logos_enabled` w
   `polkurier_channel_shipping_defaults`. Istniejące kanały dostają `0`, czyli loga przewoźników w checkoucie są
   wyłączone, dopóki administrator nie zaznaczy ich w ustawieniach wysyłki. Cofnięcie usuwa wybór i wymaga
   `POLKURIER_ALLOW_DESTRUCTIVE_DOWN`, jak pozostałe kolumny ustawień tej tabeli.
2. **Własny szablon `templates/admin/shipping_defaults/form.html.twig`** musi renderować pole
   `form.carrierLogosEnabled`; bez niego opcji nie da się włączyć, a każdy zapis ją wyłącza.
3. **`ChannelShippingDefaultsInterface`** ma nowe metody `isCarrierLogosEnabled()` i `setCarrierLogosEnabled()` —
   dotyczy tylko sklepów z własną implementacją modelu.

### Wersja `0.3.0`

1. **Tworzenie Zleceń na transporcie `http` jest domyślnie włączone** (`order_submission.enabled: true`). Po
   aktualizacji przycisk **Zapisz i utwórz Zlecenie…** pojawia się od razu w sklepach z `transport: http`. Jeśli sklep
   ma na razie tylko czytać z API (statusy, etykiety, wyceny), ustaw jawnie:

   ```yaml
   polkurier_sylius:
       order_submission:
           enabled: false
   ```

2. **Kod wyjścia `3` w `polkurier:shipments:sync-statuses`.** Przebieg, który wstrzymał host (429, seria błędów) albo
   profil kanału (błąd uwierzytelnienia), kończy się kodem `3` zamiast `0`. Cron z `MAILTO` albo monitoring „kod ≠ 0”
   zacznie wtedy alarmować — to zamierzone. Zadanie Symfony Scheduler z `RunCommandMessage` rzuci przy kodzie `3`
   `RunCommandFailedException`; jeśli to niepożądane, utwórz wiadomość z `throwOnFailure: false`.
3. **Nowe migracje** (kolumna `version`, blokada optymistyczna): `Version20261127120000` w
   `polkurier_channel_settings` i `Version20261208140000` w tabelach kont bankowych, nadawców, adresów na etykiecie,
   mapowań metod dostawy, ustawień wysyłki i szablonów paczek. Wykonaj `doctrine:migrations:migrate` ze stałych
   kroków; istniejące wiersze dostają wersję `1`. Cofnięcie usuwa tylko licznik wersji.
4. **Własne szablony formularzy panelu.** Jeśli sklep nadpisuje szablony `templates/admin/<zasób>/form.html.twig`
   pluginu, musi renderować `{{ form_widget(form.version) }}` (motyw panelu Sylius wypisuje w `form_end` tylko token
   CSRF). Bez tego pola każdy zapis ze zmianami jest odrzucany jako nieaktualny.
5. **Interfejsy modeli.** `BankAccountInterface`, `SenderInterface`, `CoverAddressInterface`,
   `ShippingMethodMappingInterface`, `ChannelShippingDefaultsInterface`, `ParcelTemplateInterface` rozszerzają
   `Sylius\Resource\Model\VersionedInterface` — dotyczy tylko sklepów z własną implementacją modelu. Własny kod, który po `makeDefault()` zmienia w tej samej jednostce pracy rekord tracący
   znacznik domyślności, musi go najpierw odświeżyć (`refresh()`), bo jego wersja w bazie wzrosła.

### Wersja `0.2.0` (R10, przed 1.0)

1. **PHP ^8.4.** Plugin nie instaluje się już na PHP 8.3. Zaktualizuj PHP przed aktualizacją pakietu.
2. **Migracje tylko na MySQL/MariaDB.** Migracje pluginu dziedziczą po
   `Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration`. Na innej platformie
   `doctrine:migrations:migrate` kończy się teraz błędem (wcześniej migracje były po cichu pomijane i oznaczane jako
   wykonane, a tabele pluginu nie powstawały). Sklepy na MySQL/MariaDB nie wymagają działań — wersje i SQL migracji
   są bez zmian.
3. **Cofanie migracji z danymi.** `down()` migracji usuwającej tabele lub kolumny pluginu przerywa się, gdy tabela
   `polkurier_*` zawiera wiersze. Po wykonaniu kopii bazy uruchom cofanie ze zmienną
   `POLKURIER_ALLOW_DESTRUCTIVE_DOWN=1` (zdejmuje blokadę tylko wartość `1`).
4. **Limit konta w checkoucie domyślnie włączony.** `checkout.account_budget` bez wpisu wynosi 60 %
   `checkout.shop_budget`. Aby wyłączyć limit konta, ustaw `account_budget: 0` (`null` nie wyłącza go już).
5. **Ostrzejsza walidacja konfiguracji.** Kontener nie zbuduje się, gdy `checkout.shop_budget >= rate_limit.limit`
   albo gdy `rate_limit.limit × 60 > 500 × rate_limit.interval`. Domyślne wartości spełniają oba warunki.
6. **Ponowne wpisanie tokenu.** Zmiana adresu API lub loginu profilu w panelu wymaga wpisania tokenu w tym samym
   zapisie.

Zmiany względem `0.1.0` (pierwsze wydanie techniczne, bez panelu i tworzenia przesyłek) — kroki jednorazowe,
które nie wynikają z zasad R10 powyżej:

7. **Import tras panelu.** `0.1.0` nie miało panelu. Zaimportuj `@PolkurierSyliusPlugin/config/routes/admin.yaml`
   w obrębie firewalla panelu (README, „Instalacja”, krok 3) — bez tego menu „Polkurier” nie działa, a każda trasa
   `polkurier_sylius_admin_*` poza firewallem odpowiada 403.
8. **Klucz szyfrowania tokenów.** Plik wskazany przez `polkurier_sylius.encryption.key_path` (domyślnie
   `SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH`, wygenerowany przez `sylius:payment:generate-key`) musi istnieć i być czytelny
   dla użytkownika aplikacji; bez niego zapis i odczyt tokenu w panelu kończą się błędem. Trzymaj go poza bazą i w tej
   samej kopii zapasowej co baza. Zmiana klucza: `polkurier:encryption:rotate-key` (README, „Klucz szyfrowania
   i rotacja”).
9. **Migracje.** Od `0.1.0` plugin dodaje tabele `polkurier_*` i migracje w przestrzeni
   `Polkurier\SyliusPlugin\Migrations`; uruchom je (krok stały 1) po skopiowaniu kopii bazy. Migracja
   `Version20261124210000` usuwa stare kolumny `parcel_*` i ulicy z `polkurier_shipment`, wcześniej kopiując ich
   wartości do kolumn JSON — wdrażaj kod razem z tą migracją, bo starszy kod czyta usunięte kolumny.
10. **Tworzenie Zleceń na transporcie `http` było w `0.2.0` domyślnie wyłączone.** Wymagało
    `order_submission.enabled: true`; od następnej wersji to wartość domyślna (wyżej).
11. **Crony.** Dodaj `polkurier:shipments:sync-statuses` (co 15 min) i `polkurier:retention:purge` (raz na dobę) —
    README, „Automatyczne sprawdzanie statusów Zleceń” i „Retencja danych”. Bez pierwszego statusy zmieniają się tylko
    po ręcznym odświeżeniu.
12. **Sklep za proxy.** Ustaw `framework.trusted_proxies` (i `trusted_headers`); inaczej wszyscy klienci dzielą adres
    proxy i jego limit wyszukiwań punktów (`polkurier:diagnose` ostrzega).
13. **Adres API na innym porcie.** Wpis w `additional_allowed_hosts` dla hosta z niestandardowym portem musi mieć
    postać `host:port`; http tylko z `allow_insecure_http: true`.
14. **Zależności i frontend.** Plugin wymaga `symfony/clock` ^7.4 i `symfony/polyfill-php84`, a sekcja `conflict`
    blokuje starsze `symfony/ux-live-component`, `symfony/ux-icons`, `twig/twig`, `twig/html-extra`
    i `symfony/http-client`. Po aktualizacji przebuduj frontend panelu (krok stały 4) i uruchom `assets:install`
    (skrypt checkoutu).

Uwaga dla autorów własnych implementacji portów pluginu: od wersji `0.2.0` interfejs
`ShipmentCancellationStore` ma nową metodę `acknowledgeRemoteCancellation()` (przenosi do historii Zlecenie anulowane po stronie Polkurier). Interfejs
`ApiHostGuardInspector` i klasa `HostGuardState` są teraz w przestrzeni `Polkurier\SyliusPlugin\Application\Port`
(wcześniej `Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard`) — popraw importy we własnym kodzie.

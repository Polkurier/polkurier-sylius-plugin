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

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

2. Zasoby publiczne pluginu (skrypt checkoutu):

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

## Zmiany niekompatybilne

Każda zmiana niekompatybilna trafia do tego pliku z opisem kroków, a do `CHANGELOG.md` z odnośnikiem.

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
10. **Tworzenie Zleceń na transporcie `http` jest domyślnie wyłączone.** Ustaw `order_submission.enabled: true`, gdy
    sklep ma tworzyć Zlecenia w prawdziwym API; do tego czasu transport `mock` symuluje, a `http` nie tworzy Zleceń.
11. **Crony.** Dodaj `polkurier:shipments:sync-statuses` (co 15 min) i `polkurier:retention:purge` (raz na dobę) —
    README, „Automatyczne sprawdzanie statusów Zleceń” i „Retencja danych”. Bez pierwszego statusy zmieniają się tylko
    po ręcznym odświeżeniu.
12. **Sklep za proxy.** Ustaw `framework.trusted_proxies` (i `trusted_headers`); inaczej wszyscy klienci dzielą adres
    proxy i jego limit wyszukiwań punktów (`polkurier:diagnose` ostrzega).
13. **Adres API na innym porcie.** Wpis w `additional_allowed_hosts` dla hosta z niestandardowym portem musi mieć
    postać `host:port` (CHANGELOG, SEC-7); http tylko z `allow_insecure_http: true`.
14. **Zależności i frontend.** Plugin wymaga `symfony/clock` ^7.4 i `symfony/polyfill-php84`, a sekcja `conflict`
    blokuje starsze `symfony/ux-live-component`, `symfony/ux-icons`, `twig/twig`, `twig/html-extra`
    i `symfony/http-client`. Po aktualizacji przebuduj frontend panelu (krok stały 4) i uruchom `assets:install`
    (skrypt checkoutu).

Uwaga dla autorów własnych implementacji portów pluginu: od wersji `0.2.0` interfejs
`ShipmentCancellationStore` ma nową metodę `acknowledgeRemoteCancellation()` (szczegóły: `CHANGELOG.md`). Interfejs
`ApiHostGuardInspector` i klasa `HostGuardState` są teraz w przestrzeni `Polkurier\SyliusPlugin\Application\Port`
(wcześniej `Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard`) — popraw importy we własnym kodzie.

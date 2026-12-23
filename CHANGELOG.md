# Changelog

Istotne zmiany pluginu. Format: [Keep a Changelog](https://keepachangelog.com/pl/1.1.0/), wersjonowanie:
[Semantic Versioning](https://semver.org/lang/pl/). Kroki przy zmianach niekompatybilnych: [`UPGRADE.md`](UPGRADE.md).

## [1.2.1] - 2026-12-23

### Zmienione
- Poprawki szkicu Zlecenia i instrukcji aktualizacji (zob. [`UPGRADE.md`](UPGRADE.md)).

## [1.2.0] - 2026-12-23

### Dodane
- Wybór punktu odbioru na mapie w szkicu Zlecenia w panelu (domyślnie wyłączony; włącza `admin_points_map.enabled: true`; zob. [`UPGRADE.md`](UPGRADE.md)).
- Mapa punktu nadania na stronie nadawcy (wymaga `admin_points_map.enabled: true`): wybrany punkt jest od razu sprawdzany w Polkurier i zapisywany z potwierdzeniem (zob. [`UPGRADE.md`](UPGRADE.md)).
- Filtr „Polkurier” na liście zamówień w panelu (do nadania, utworzone, doręczone, wymaga uwagi, bez Zlecenia; zob. [`UPGRADE.md`](UPGRADE.md)).
- `polkurier:diagnose` i „Stan integracji” ostrzegają o zaległym oznaczaniu przesyłek jako wysłane i o zaległych lub porzuconych e-mailach o statusie (zob. [`UPGRADE.md`](UPGRADE.md)).

### Zmienione
- „Dodaj paczkę” i „Usuń” w szkicu działają bez przeładowania strony (zob. [`UPGRADE.md`](UPGRADE.md)).
- Skalarne argumenty usług pluginu deklarowane po nazwie (zob. [`UPGRADE.md`](UPGRADE.md)).
- `polkurier:shipments:sync-statuses` kończy się kodem `3`, gdy faza reguł wysyłki lub e-maili została przerwana (zob. [`UPGRADE.md`](UPGRADE.md)).
- Punkt nadania musi przyjmować nadania, a InPost International nadaje w paczkomatach krajowych, także przy wyłączonej mapie (zob. [`UPGRADE.md`](UPGRADE.md)).
- Ikona przesyłki na liście zamówień wyróżnia zawieszone operacje, problemy z doręczeniem, zwroty i anulowanie przez Polkurier (zob. [`UPGRADE.md`](UPGRADE.md)).
- Wymagane `polkurier/polkurier-sdk` `~2.2.0` (zob. [`UPGRADE.md`](UPGRADE.md)).
- [`UPGRADE.md`](UPGRADE.md): tabela migracji do cofnięcia lub pozostawienia przy powrocie do starszej wersji.

### Naprawione
- Nieudana przesyłka nie blokuje już automatycznego oznaczania pozostałych jako wysłane (nowa migracja; zob. [`UPGRADE.md`](UPGRADE.md)).
- Błąd odczytu trackingu nie zatrzymuje już e-maila do klienta.
- Błąd zwolnienia blokady (np. niedostępny Redis) nie zastępuje już wyniku zakończonej operacji i nie gubi e-maila o wysyłce.
- Nieudany odczyt przebiegów synchronizacji nie wygląda już na „Stanie integracji” i w `polkurier:diagnose` jak działająca synchronizacja.
- Błąd odczytu listy Zleceń do sprawdzenia kończy `polkurier:shipments:sync-statuses` kodem `1` zamiast wyjątkiem.

## [1.1.0] - 2026-12-16

### Dodane
- Punkt odbioru na koncie klienta i we fragmencie e-maila potwierdzenia zamówienia; po wysłaniu Zlecenia — punkt tego Zlecenia z dopiskiem przy zmianie przez sklep.
- Automatyczne oznaczanie przesyłki Sylius jako wysłanej według reguły kanału (domyślnie wyłączone; zob. [`UPGRADE.md`](UPGRADE.md)).

### Zmienione
- Numer listu anulowanego Zlecenia w przesyłce Sylius jest zastępowany numerem nowego Zlecenia (zob. [`UPGRADE.md`](UPGRADE.md)).
- Minimalna wersja `symfony/http-client` to 7.4.27 (poprawki bezpieczeństwa Symfony; zob. [`UPGRADE.md`](UPGRADE.md)).
- Minimalne bezpieczne wersje `symfony/ux-live-component` i `symfony/ux-icons` (poprawki bezpieczeństwa Symfony UX).

## [1.0.0] - 2026-12-15

### Zmienione
- Pierwsze stabilne wydanie, bez zmian działania względem 0.6.0; obowiązuje polityka zgodności z README (zob. [`UPGRADE.md`](UPGRADE.md)).
- Funkcje Twig sklepu, ścieżka szablonu e-maila ze śledzeniem i identyfikatory usług portów oznaczone jako eksperymentalne.

## [0.6.0] - 2026-12-15

### Dodane
- „Wyślij” z pustym polem śledzenia wpisuje numer listu Polkurier, także z formularza otwartego przed utworzeniem Zlecenia.
- Pobieranie protokołu zdawczo-odbiorczego Zlecenia (PDF) obok etykiety.
- Protokół zdawczo-odbiorczy wielu Zleceń naraz na stronie „Wysyłka masowa”, jeden plik na konto Polkurier.

### Zmienione
- Wewnętrzna refaktoryzacja blokad, magazynu prób i szkicu przesyłki bez zmian działania; stałe blokad przeniesione do `ShipmentLocks` (zob. [`UPGRADE.md`](UPGRADE.md)).
- Limit prób PIN i wysyłek SMS weryfikacji rachunku liczony na konto Polkurier (3 PIN-y na 45 min, 7 na dobę); przy niedostępnej pamięci limitu PIN nie jest wysyłany (zob. [`UPGRADE.md`](UPGRADE.md)).
- Funkcja Twig `polkurier_sylius_order_tracking` zwraca dane tylko właścicielowi zamówienia; e-mail korzysta z `polkurier_sylius_order_tracking_for_email` (zob. [`UPGRADE.md`](UPGRADE.md)).
- Wysyłka masowa: wynik ostatniej partii po przerwanym żądaniu, kontrola czasu żądania w diagnostyce, etykiety zbiorcze domyślnie po 20 Zleceń w pliku (`bulk.label_group_size`; zob. [`UPGRADE.md`](UPGRADE.md)).

## [0.5.0] - 2026-12-13

### Dodane
- Logo przewoźnika w podsumowaniu zamówienia w checkoucie (ten sam przełącznik w ustawieniach wysyłki).
- Ostrzeżenie `status_sync.backlog` o zaległości synchronizacji statusów (`polkurier:diagnose`, „Stan integracji”).
- Obsługa odmów API 1.18.0 dotyczących rachunku do zwrotu pobrania (niezweryfikowany lub brak rachunku) z komunikatem, gdzie go zweryfikować.
- Weryfikacja rachunku do zwrotu pobrania ze szkicu przesyłki po odmowie Polkurier: oświadczenie posiadacza i kod SMS.
- Weryfikacja rachunku do zwrotu pobrania przy jego dodaniu i zmianie numeru, widoczna tylko wtedy, gdy Polkurier ją włączy (nowa migracja).
- Informacja o nowej wersji pluginu na formularzu wysyłki i na stronie „Stan integracji”.
- Stan weryfikacji rachunków na liście: zweryfikowany, niezweryfikowany, nieznany (gdy Polkurier ma włączoną weryfikację).
- Zwrot pobrania „Saldo pobrań (skarbonka)”; po odmowie Polkurier link do dodania i weryfikacji rachunku.
- Dodatkowa paczka: kolejne Zlecenie Polkurier dla przesyłki z już utworzonym Zleceniem.
- Śledzenie przesyłki na koncie klienta (status i link przewoźnika, włączane per kanał; nowa migracja).
- Szybka akcja na liście zamówień: ikona przesyłki Polkurier ze stanem, prowadząca do szkicu albo Zlecenia.
- E-mail do klienta o statusie przesyłki (W drodze, Doręczona, Problem, Zwrot; wybór per kanał; nowa migracja).
- Wysyłka masowa: zaznaczenie zamówień na liście, nadanie Zleceń jedną akcją i zbiorcza etykieta PDF (bez migracji).
- Powód odmowy Polkurier widoczny w panelu; zły kod pocztowy lub miejscowość wraca do szkicu zamiast „Wynik nieznany” (nowa migracja).
- Obsługa kodów odmowy `create_order` z nowej wersji API Polkurier: wskazanie błędnego pola adresu, osobne komunikaty i bezpieczniejsze zwalnianie przy błędzie przewoźnika lub nieznanym wyniku (bez migracji).

### Zmienione
- Domyślny `status_sync.batch_limit` 200 zamiast 100.
- Większe loga przewoźników w checkoucie (80×32 zamiast 64×24); loga Pocztex i Geis bez pustych marginesów.
- Retencja zeruje też nadpisany adres szkiców i dane Zleceń, których status nie jest sprawdzany przez cały okres, także bez crona statusów (zob. [`UPGRADE.md`](UPGRADE.md)).
- Niedostępna dostawa weekendowa (kod 23) wraca do szkicu z powodem zamiast „Wynik nieznany”; wysyłka masowa się na niej nie zatrzymuje (bez migracji).

### Naprawione
- Zlecenia kanału z błędnym tokenem albo zablokowanego hosta nie blokują synchronizacji statusów pozostałych kanałów.
- Licznik „Zaległe sprawdzenia statusu” na „Stanie integracji” nie liczy Zleceń drugiego transportu (mock / http).
- Szybki „Dziennik operacji” przy dużej liczbie wierszy (strona i licznik bez sortowania i złączeń całej tabeli).
- Akcje panelu wołające API Polkurier nie blokują innych kart administratora na czas wywołania (sesja zwalniana przed wywołaniem).
- Odpowiedź API ze statusem HTTP innym niż 200 jest błędem także przy kopercie sukcesu (utworzenie i anulowanie Zlecenia kończą się stanem niepewnym).
- Nieoczekiwane błędy przy odczycie okien odbioru i ich pamięci podręcznej trafiają do logu kanału `polkurier`.

## [0.4.0] - 2026-12-09

### Dodane
- Loga przewoźników przy metodach dostawy w checkoucie, włączane per kanał w ustawieniach wysyłki (domyślnie wyłączone; nowa migracja, po aktualizacji uruchom `assets:install`).

## [0.3.0] - 2026-12-09

### Dodane
- Usługa dodatkowa „SMS dla odbiorcy o wydaniu do doręczenia”.
- Odrzucanie równoległych zapisów w panelu (ustawienia kanału, nadawcy, konta bankowe, adresy na etykiecie,
  mapowania, ustawienia wysyłki, szablony paczek). Nowe migracje.
- `polkurier:diagnose --fail-on-warning` i kontrola, czy kanał ma metodę płatności oznaczoną jako pobranie.
- Zlecenia są oznaczane w Polkurier jako utworzone przez wtyczkę Sylius.

### Zmienione
- **Niekompatybilne:** `order_submission.enabled` domyślnie `true` — na transporcie `http` tworzenie Zleceń działa od
  razu po konfiguracji konta.
- **Niekompatybilne:** `polkurier:shipments:sync-statuses` kończy się kodem `3`, gdy przebieg został wstrzymany.
- Utworzenie Zlecenia bez pobrania dla nieopłaconego zamówienia wymaga potwierdzenia.
- Komponenty interaktywne panelu wymagają roli administratora.
- Checkout nie blokuje sesji klienta na czas wywołań API przy wyborze punktu odbioru.

### Naprawione
- SMS-y do odbiorcy nie są oferowane dla usług UPS, które ich nie realizują.
- Poprawna nazwa usługi `WEEK_COLLECTION` („Dostawa weekendowa (Paczkomat InPost)”).

## [0.2.0] - 2026-11-26

### Dodane
- Konta API Polkurier per kanał (sandbox i produkcja) z szyfrowaniem tokenów i testem połączenia.
- Mapowanie metod dostawy na usługi Polkurier (punkty odbioru i kurier).
- Wybór punktu odbioru w checkoucie z mapą Polkurier i walidacją po stronie serwera.
- Konfiguracja wysyłki per kanał: nadawcy, szablony paczek, adresy na etykiecie, konta bankowe, pobranie, ustawienia
  domyślne.
- Szkic Zlecenia przy przesyłce: edycja danych, wycena, porównanie cen, podjazd kuriera.
- Tworzenie i anulowanie Zleceń, etykiety PDF, numer listu przewozowego w śledzeniu Sylius.
- Automatyczne sprawdzanie statusów (`polkurier:shipments:sync-statuses`).
- Diagnostyka i narzędzia: `polkurier:diagnose`, `polkurier:connection:test`, `polkurier:retention:purge`,
  `polkurier:encryption:rotate-key`, dziennik operacji, stan integracji, lista Zleceń.
- Limity wywołań API ze sklepu (per IP i per konto).
- README po angielsku.

### Zmienione
- **Niekompatybilne:** wymagane PHP ^8.4.
- **Niekompatybilne:** migracje działają tylko na MySQL/MariaDB; wycofanie migracji z danymi wymaga
  `POLKURIER_ALLOW_DESTRUCTIVE_DOWN=1`.
- **Niekompatybilne:** adres API jest sprawdzany po pełnym originie (schemat, host, port).
- **Niekompatybilne:** `checkout.account_budget` domyślnie 60 % `checkout.shop_budget`.
- Menu pluginu w osobnej sekcji „Polkurier”.
- Minimalne bezpieczne wersje `symfony/ux-live-component`, `twig/twig` i `symfony/http-client`.

### Usunięte
- Przykładowy kod szkieletu pluginu (trasy i szablony „welcome”).

### Naprawione
- Błędy 500 przy złym kluczu szyfrowania i formularzu ustawień kanału bez środowiska.
- Etykiety typów opakowań zgodne z API (`VP` to ćwierćpaleta).

## [0.1.0] - 2026-11-20

### Dodane
- Pierwsze wydanie techniczne: transport Polkurier (SDK, domyślnie `mock`), obsługa błędów API i limitu żądań,
  konfiguracja instalacji. Licencja MIT.

# Changelog

Istotne zmiany pluginu. Format: [Keep a Changelog](https://keepachangelog.com/pl/1.1.0/), wersjonowanie:
[Semantic Versioning](https://semver.org/lang/pl/). Kroki przy zmianach niekompatybilnych: [`UPGRADE.md`](UPGRADE.md).

## [Unreleased]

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

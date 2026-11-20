# Polkurier Sylius Plugin

Integracja [Polkurier.pl](https://www.polkurier.pl) dla sklepów [Sylius](https://sylius.com): tworzenie przesyłek
z zamówień, mapowanie metod dostawy na usługi przewoźników, etykiety i śledzenie przesyłek.

> **Status: w budowie.** Plugin nie jest jeszcze gotowy do użycia produkcyjnego. Zmiany w kolejnych wersjach:
> `CHANGELOG.md`.

## Wymagania

| Składnik | Wersja |
|---|---|
| PHP | ^8.3 |
| Sylius | ^2.3 |
| Konto Polkurier.pl | aktywne, z tokenem API |

## Instalacja

```bash
composer require polkurier/sylius-plugin
```

Pakiet jest publikowany w [Packagist](https://packagist.org) z repozytorium
[`Polkurier/polkurier-sylius-plugin`](https://github.com/Polkurier/polkurier-sylius-plugin) (wersje to tagi `X.Y.Z`,
zmiany: `CHANGELOG.md`).

## Konfiguracja

Plugin działa domyślnie w trybie `mock`: nie łączy się z Polkurier, a wyniki (np. test połączenia) są oznaczone
jako symulowane. Konto Polkurier (login, token, środowisko) konfiguruje się per kanał w panelu administracyjnym
(w przygotowaniu); poniższe ustawienia dotyczą całej instalacji.

```yaml
# config/packages/polkurier_sylius.yaml
polkurier_sylius:
    transport: mock               # mock (domyślnie) | http — http łączy się z prawdziwym API
    timeouts:
        connect: 5                # s, 0.1–30, nie więcej niż total
        total: 30                 # s, 1–55
    rate_limit:
        limit: 250                # żądań na host w oknie, 1–500 (limit API: 500 / 60 s na adres IP)
        interval: 60              # s, okno przesuwne
        cache_pool: cache.app     # pula PSR-6 na stan blokady po 429
        lock_factory: lock.factory
    default_urls:                 # proponowane URL-e profili; ich hosty są zawsze dozwolone
        sandbox: 'https://api-sandbox.polkurier.pl'
        production: 'https://api.polkurier.pl'
    additional_allowed_hosts: []  # dodatkowe hosty API (bez schematu i portu)
    allow_insecure_http: false    # http:// wyłącznie dla lokalnego serwera deweloperskiego
```

- **Kilka serwerów aplikacji:** `cache_pool` i `lock_factory` muszą wskazywać magazyn współdzielony przez wszystkie
  serwery (np. Redis). Domyślne `cache.app` i `lock.factory` są lokalne — każdy serwer liczyłby limit osobno,
  a blokada po odpowiedzi 429 nie obejmowałaby pozostałych.
- **Po odpowiedzi 429** plugin wstrzymuje ruch do danego hosta API na co najmniej 60 s (dłużej przy kolejnych
  odmowach, do 15 min). Dotyczy to wszystkich kanałów sklepu, bo Polkurier liczy limit na adres IP.
- **Logi** trafiają na kanał Monolog `polkurier` i nie zawierają loginów, tokenów ani danych odbiorców.
  Błąd pokazany w panelu ma identyfikator korelacji, który odnajduje wpis w logu.

## Rozwój

Plugin jest rozwijany i testowany w prywatnym repozytorium deweloperskim Polkurier. Repozytorium
`Polkurier/polkurier-sylius-plugin` zawiera wyłącznie wydania; zgłoszenia i zmiany nie są w nim wprowadzane
bezpośrednio.

## Licencja

MIT — `LICENSE`. Fragmenty pochodzące z Sylius Plugin Skeleton: copyright Sylius Sp. z o.o. (MIT).

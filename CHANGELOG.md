# Changelog

Wszystkie istotne zmiany pluginu. Format: [Keep a Changelog](https://keepachangelog.com/pl/1.1.0/),
wersjonowanie: [Semantic Versioning](https://semver.org/lang/pl/). Wersja `X.Y.Z` odpowiada tagowi `X.Y.Z`;
wydanie wymaga sekcji `## [X.Y.Z] - RRRR-MM-DD`.

## [Unreleased]

## [0.1.0] - 2026-11-20

Pierwsze wydanie techniczne (bez panelu administracyjnego i tworzenia przesyłek).

### Dodane
- Porty transportu Polkurier z adapterem SDK + Symfony HttpClient, transport `mock` jako domyślny.
- Taksonomia błędów API z tłumaczeniami PL/EN i sanitacją odpowiedzi (bez danych osobowych i tokenów w logach).
- Ochrona limitu żądań: lokalny budżet żądań na host i blokada po odpowiedzi 429.
- Konfiguracja instalacji `polkurier_sylius` (transport, timeouty, limit, dozwolone hosty API).
- Licencja MIT (Polkurier.pl), z zachowaną notą Sylius dla kodu pochodzącego ze skeletonu.

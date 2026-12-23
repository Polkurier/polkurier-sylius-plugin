# Aktualizacja pluginu

Kroki po zaktualizowaniu pakietu (`composer update polkurier/sylius-plugin`; nie aktualizuj całego projektu).
Zmiany w wersjach: [`CHANGELOG.md`](CHANGELOG.md). Zrób kopię bazy przed migracjami na produkcji.

**Sprawdź, czy pakiet naprawdę się zaktualizował:** `composer show polkurier/sylius-plugin`. Gdy nowa wersja wymaga
nowszej zależności, niż sklep ma w `composer.lock`, Composer może zostawić starą wersję pluginu bez błędu („Nothing to
modify in lock file”, kod wyjścia `0`). Zaktualizuj wtedy także pakiety wskazane przy danej wersji niżej.

**Przerwa techniczna.** Gdy wydanie ma migracje, od podmiany kodu do końca kroku 1 kod nie pasuje do schematu bazy.
Sklep może wtedy zwracać błędy także poza stronami pluginu, np. przy opróżnianiu koszyka, a
`polkurier:shipments:sync-statuses` kończy się błędem. Na czas podmiany kodu i stałych kroków 1–3 (niżej) włącz
przerwę (odpowiedź 503 na serwerze WWW, load balancerze albo platformie hostingowej), wstrzymaj crony pluginu
i zatrzymaj workery Messengera. Po kroku 3 uruchom workery i crony, a potem wyłącz przerwę.

## Stałe kroki po każdej aktualizacji

Jako użytkownik aplikacji (np. `www-data`), z katalogu sklepu:

1. Migracje bazy danych — każde wydanie może dodać migracje pluginu (przestrzeń nazw
   `Polkurier\SyliusPlugin\Migrations`):

   ```bash
   bin/console doctrine:migrations:migrate --no-interaction
   ```

   Migracje pluginu działają na MySQL/MariaDB, gdzie instrukcje DDL nie są transakcyjne: przerwana migracja
   (zerwane połączenie, brak miejsca, zabity proces) może zostawić schemat w połowie zmiany, a wpis o niej
   w `doctrine_migration_versions` zwykle nie powstaje. Nie uruchamiaj jej ślepo ponownie — część instrukcji mogła się już
   wykonać i powtórka zakończy się błędem. Przywróć kopię bazy sprzed migracji albo porównaj schemat
   (`bin/console doctrine:migrations:status`, `bin/console doctrine:schema:validate`) i dopiero wtedy kontynuuj.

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
2. Ustal migracje pluginu dodane po wersji, do której wracasz: to wiersze tabeli w kroku 5 z wydaniem nowszym od niej
   i wykonane w Twojej bazie (`bin/console doctrine:migrations:list`, przestrzeń nazw
   `Polkurier\SyliusPlugin\Migrations`).
3. Dopóki sklep i panel działają na nowej wersji, wykonaj czynności, które wymagają panelu:
   - z wierszy „zostaje z uwagą” — opisane w kolumnie „Dlaczego”;
   - przy powrocie do wersji starszej niż `0.5.0` — anuluj lub rozlicz Zlecenia odłączone przez **Nadaj dodatkową
     paczkę**; starszy kod ich nie obsługuje (niżej „Wersja `0.5.0`”, pkt 8, „Powrót do starszej wersji”).
4. Włącz przerwę techniczną sklepu i panelu (odpowiedź 503) na serwerze WWW, load balancerze albo platformie
   hostingowej i zatrzymaj workery Messengera. Od cofnięcia pierwszej migracji do zainstalowania starszego pakietu kod nie
   pasuje do schematu bazy i strony kończyłyby się błędem 500. Sylius i Symfony nie mają własnego trybu przerwy; rozwiązanie
   wewnątrz aplikacji nie zadziała, gdy jej kontener się nie buduje. Potem zrób kopię bazy (niezależnie od kopii sprzed
   aktualizacji, bo od niej mogły powstać nowe Zlecenia).
5. Zastosuj decyzję z tabeli:
   - **zostaje** — starszy kod działa z tą zmianą schematu, nic nie rób; przy ponownej aktualizacji dane i ustawienia
     wrócą do użycia;
   - **zostaje z uwagą** — jak wyżej, ale czynność z kolumny „Dlaczego” musi być już wykonana (krok 3; polecenie SQL
     wykonaj teraz);
   - **cofnij** — starszy kod nie utrzymuje tych danych i po ponownej aktualizacji byłyby nieprawdziwe. Cofaj od
     najnowszej do najstarszej:

     ```bash
     bin/console doctrine:migrations:execute --down 'Polkurier\SyliusPlugin\Migrations\VersionRRRRMMDDGGMMSS'
     ```

     Większość metod `down()`, które usuwają tabelę lub kolumnę, przerywa się z nazwą tabeli, gdy tabela ma **jakikolwiek
     wiersz** (nie tylko gdy usuwana kolumna ma dane). Po kopii bazy uruchom taką migrację ze zmienną
     `POLKURIER_ALLOW_DESTRUCTIVE_DOWN=1` (tylko wartość `1`). Dane z usuwanych kolumn i tabel zostaną utracone. Wyjątki
     bez tej osłony usuwają tylko dane techniczne: `Version20261127120000`, `Version20261208140000`,
     `Version20261212120000` i `Version20261222180000`.

   <!-- polkurier-rollback-table:start -->
   | Wydanie | Migracja | Decyzja | Dlaczego |
   |---|---|---|---|
   | 0.3.0 | `Version20261127120000` | zostaje | Kolumna `version` blokady optymistycznej: starszy kod jej nie czyta, nowe wiersze dostają `DEFAULT 1`. |
   | 0.3.0 | `Version20261208140000` | zostaje | Jak wyżej, dla pozostałych zasobów panelu. |
   | 0.4.0 | `Version20261209020000` | zostaje | `carrier_logos_enabled`, `DEFAULT 0`. |
   | 0.5.0 | `Version20261212120000` | cofnij | Znacznik weryfikacji rachunku pobrań. Starszy kod nie kasuje go przy zmianie numeru, więc po ponownej aktualizacji nowy numer wyglądałby na zweryfikowany. Po cofnięciu zweryfikuj rachunki ponownie. |
   | 0.5.0 | `Version20261212150000` | zostaje | `customer_tracking_enabled`, `DEFAULT 0`. |
   | 0.5.0 | `Version20261213090000` | zostaje z uwagą | Przed wycofaniem odznacz w ustawieniach wysyłki każdego kanału statusy e-maili do klientów. Inaczej po ponownej aktualizacji wysyłka ruszy sama, także dla zmian statusu z ostatnich 48 godzin. |
   | 0.5.0 | `Version20261213120000` | zostaje z uwagą | `polkurier_shipment.refusal_text` może zawierać część adresu odbiorcy, a starszy kod nie czyści go przy retencji. Przed zmianą pakietu wykonaj `UPDATE polkurier_shipment SET refusal_text = NULL`. |
   | 1.1.0 | `Version20261215140000` | zostaje z uwagą | Przed wycofaniem ustaw w każdym kanale regułę automatycznego „Wyślij” na „nigdy”. Inaczej po ponownej aktualizacji ruszy sama, także dla zdarzeń z ostatnich 7 dni. |
   | 1.1.0 | `Version20261216090000` | cofnij | `sent_point`, czyli punkt pokazywany klientowi. Starszy kod nie zmienia go przy ponownym nadaniu, więc po ponownej aktualizacji klient mógłby zobaczyć poprzedni punkt. |
   | 1.1.0 | `Version20261216090100` | cofnij | Wypełnia `sent_point`. Sama niczego nie usuwa, ale cofnij ją przed `Version20261216090000`, żeby przy ponownej aktualizacji wykonała się jeszcze raz. |
   | 1.2.0 | `Version20261222180000` | zostaje | `auto_ship_attempted_at` dopuszcza `NULL` i ustala tylko kolejność prób; indeks nie zmienia danych. |
   <!-- polkurier-rollback-table:end -->

   Tabela wynika z analizy schematu i kodu poszczególnych wydań; starszych wersji nie uruchamiano na nowszym schemacie.
   Najpierw sprawdź wycofanie na kopii sklepu. Tabela obejmuje powrót do `0.2.0` lub nowszej.
6. Przed zmianą pakietu usuń ze sklepu to, czego starsza wersja nie zna. Inaczej kontener się nie zbuduje, a skrypty
   Composera (`cache:clear`) zakończą się błędem:
   - klucze `polkurier_sylius.*` z wydań nowszych niż wersja docelowa:

     <!-- polkurier-rollback-config:start -->
     | Wydanie | Klucz |
     |---|---|
     | 0.5.0 | `bulk.max_shipments` |
     | 0.5.0 | `bulk.time_budget` |
     | 0.5.0 | `update_check.enabled` |
     | 0.6.0 | `bulk.label_group_size` |
     | 1.2.0 | `admin_points_map.enabled` |
     <!-- polkurier-rollback-config:end -->

     Gdy usuwasz wszystkie klucze sekcji (np. `admin_points_map`), usuń też jej nagłówek;
   - własny kod, definicje usług i szablony, które używają klas, usług lub funkcji Twig dodanych po wersji docelowej
     (np. mutator siatki z `OrderListShipmentFilterMutator::FILTER`).
7. Zainstaluj poprzednią wersję pakietu (dokładny numer, np. `composer require polkurier/sylius-plugin:0.2.0`),
   a potem wykonaj stałe kroki 2–5 z tego pliku (bez migracji): `assets:install`, `cache:clear`, ewentualna
   przebudowa frontendu, `lint:container` i `polkurier:diagnose`. `lint:container` musi przejść, zanim wyłączysz przerwę.
8. Wyłącz przerwę techniczną, uruchom workery, sprawdź stronę zamówienia na koncie klienta i szkic Zlecenia w panelu,
   a potem włącz crony. Zlecenia utworzone w Polkurier w czasie działania nowej wersji zostają w Polkurier; ich
   powiązania z zamówieniami są w bazie, dopóki nie cofniesz migracji, która je dodała.

Prostszą drogą jest przywrócenie, także w czasie przerwy technicznej, kopii bazy sprzed aktualizacji razem z poprzednią
wersją pakietu (kroki 1, 4 i 6–8) — kosztem utraty zmian zapisanych od aktualizacji (w tym powiązań nowych Zleceń, które
trzeba wtedy sprawdzić w panelu Polkurier).

## Zmiany niekompatybilne

Każda zmiana niekompatybilna trafia do tego pliku z opisem kroków, a do `CHANGELOG.md` z odnośnikiem.

### Wersja `1.2.1`

Aktualizujesz z 1.1.0 lub starszej? Wykonaj też kroki wersji `1.2.0` niżej: zacznij od jej punktu 9 (aktualizacja razem
z SDK) i zaplanuj przerwę techniczną na migrację.

1. **InPost International domyślnie bez kuriera.** Szkic usługi `INPOST_INTERNATIONAL` bez zapisanego wyboru w polu
   **Zamówienie kuriera** nie zamawia już kuriera, tak jak InPost Paczkomat: nadajesz paczkę samodzielnie. Dotąd taki
   szkic był zablokowany do czasu wybrania terminu odbioru. Sprawdź przed tworzeniem zbiorczym: szkice dotąd
   niekompletne z tego powodu są teraz gotowe i zostaną utworzone bez kuriera (widać to w podsumowaniu). Aby zamówić
   kuriera, wybierz w szkicu **Zamów kuriera** i kliknij **Zapisz odbiór**, a potem wybierz termin (jeśli lista się nie
   wczytała: **Pobierz terminy odbioru**) i ponownie kliknij **Zapisz odbiór**. Szkice z zapisanym terminem lub wyborem
   działają bez zmian. Bez migracji.
2. **Etykiety pola „Zamówienie kuriera”** brzmią teraz „Domyślnie: …” zamiast „Domyślnie przewoźnika: …” (klucze
   tłumaczeń `no_courier_default_yes` i `no_courier_default_no` bez zmian). Szkic bez zamawiania kuriera nie pokazuje już
   przycisku **Pobierz terminy odbioru**, a zapis samego **Zamów kuriera** ma własny komunikat (klucz `saved_courier`).
   Własna kopia `admin/shipment_draft/_pickup_card.html.twig` działa jak dotąd.

### Wersja `1.2.0`

Zacznij od punktu 9: samo `composer update polkurier/sylius-plugin` może zostawić sklep na starej wersji. Wydanie ma
migrację (punkt 8), więc zaplanuj przerwę techniczną („Stałe kroki po każdej aktualizacji”). Przebudowa frontendu
(krok stały 4) nie jest potrzebna mimo zmian w komponentach panelu: wymagane wersje pakietów UX są takie same jak
w 1.1.0, wystarczy `assets:install`.

1. **Mapa punktów w szkicu Zlecenia (nowa funkcja, domyślnie wyłączona, ADR-0012).** Po włączeniu
   (`polkurier_sylius.admin_points_map.enabled: true`) przy usłudze punktowej karta punktu odbiorcy ma przycisk
   **Wybierz na mapie** (na transporcie `mock` — listę punktów symulowanych). Bez włączenia zostaje samo wpisanie
   identyfikatora punktu. Zmiany do sprawdzenia:
   - **Bezpieczeństwo i CSP panelu:** włączona mapa ładuje po kliknięciu skrypt widżetu z hosta map Polkurier (bez SRI)
     do sesji administratora; dlatego jest domyślnie wyłączona (README, „Strony panelu”). Strona szkicu ładuje wtedy
     statyczny `bundles/polkuriersyliusplugin/checkout-pickup-point.js` z domeny sklepu, a po kliknięciu mapy
     obowiązuje na niej ta sama tabela CSP co w checkoutcie.
   - **Nadpisane szablony** `admin/shipment_draft/_recipient_point_card.html.twig`,
     `admin/shipment_draft/component/recipient_point.html.twig` i `admin/shipment_draft/show.html.twig` (blok
     `javascripts`) trzeba porównać z nowymi wersjami.
   - **Klasy wewnętrzne** (`@internal`): `PointsMapAssets` przeniesiona do `Polkurier\SyliusPlugin\Sylius\PickupPoint`
     (identyfikator usługi bez zmian), konstruktor `ShipmentDraftRecipientPointComponent` ma cztery nowe argumenty,
     `MapTokens` przyjmuje `null` jako limiter klienta i budżet API.
2. **Wiersze paczek w szkicu bez przeładowania strony (ADR-0014 „Realizacja W7e”).** **Dodaj paczkę** i **Usuń**
   działają przez komponent Live `polkurier_sylius_admin:shipment_draft:parcels`; bez JavaScriptu formularz działa jak
   dotąd. Własny szablon `admin/shipment_draft/_parcels.html.twig` trzeba zaktualizować: wiersze renderuje teraz komponent,
   a ich znaczniki są w `admin/shipment_draft/component/parcels.html.twig`. Nowy plik `public/admin-shipment-draft.js`
   wymaga stałego kroku `assets:install`. Własna kopia `admin/shipment_draft/show.html.twig` potrzebuje bloku `javascripts`
   z tym skryptem także przy wyłączonej mapie; bez niego kursor nie przeskakuje do dodanego wiersza.
3. **Nazwane argumenty usług (REF-06).** Skalarne argumenty konstruktorów usług pluginu, a także część argumentów,
   które są usługami (np. `$logger`), są deklarowane po nazwie (`'$nazwa'`). Własny compiler pass, który wywołuje
   `replaceArgument(<indeks>, …)` na takim argumencie przed
   rozwiązaniem nazw przez Symfony, musi przejść na `replaceArgument('$nazwa', …)`.
4. **Poprawki bezpieczeństwa zależności.** Komunikaty `composer audit` z 16–21 grudnia 2026 dotyczą m.in. `twig/twig`
   (< 3.32.1), `guzzlehttp/guzzle` (< 7.19.1), `sylius/sylius` (< 2.3.5) i `sylius/grid-bundle` (< 1.16.3). Plugin ich
   nie wymusza (nie korzysta z dotkniętych funkcji), ale zaktualizuj je w sklepie: `composer audit`, potem
   `composer update <pakiet> --with-dependencies`.
5. **Mapa punktu nadania na stronie nadawcy (nowa funkcja, domyślnie wyłączona, ADR-0037).** Strona edycji nadawcy ma
   kartę **Punkt nadania** (komponent Live `polkurier_sylius_admin:sender:point`) ze statusem i formularzem
   **Potwierdź punkt**; wybór sieci i przycisk **Wybierz na mapie** pojawiają się po włączeniu tego samego przełącznika
   co w szkicu (`polkurier_sylius.admin_points_map.enabled: true`), a wybrany na mapie punkt jest od razu sprawdzany
   i zapisany z potwierdzeniem. Zmiany do sprawdzenia:
   - **Bezpieczeństwo i CSP panelu:** tylko przy włączonej mapie strona edycji nadawcy ładuje
     `bundles/polkuriersyliusplugin/checkout-pickup-point.js`, a po kliknięciu — skrypt hosta map (README, „Strony panelu”).
   - **Nadpisany szablon** `admin/sender/form.html.twig`: status punktu i formularz **Potwierdź punkt** przeniesiono do
     `admin/sender/component/point.html.twig`. Usuń je z własnej kopii, inaczej karta pojawi się dwa razy.
   - **InPost International:** punkt nadania tej usługi pochodzi teraz z sieci InPost (paczkomaty krajowe,
     `INPOST_PACZKOMAT`), a sieci `INPOST_INTERNATIONAL` nie ma już na liście sieci nadania (jej punkty nie przyjmują
     nadań). Nadawca zapisany z tą siecią: przy edycji formularz zgłosi błąd sieci, a punkt nie trafi do Zlecenia —
     wybierz sieć InPost i punkt ponownie. Sprawdź nadawców od razu po aktualizacji: karta nadal pokazuje taki punkt jako
     potwierdzony, a szkic pomija go bez ostrzeżenia.
   - **Potwierdzenie punktu** (także przyciskiem **Potwierdź punkt**) przechodzi tylko dla punktu, w którym da się nadać
     paczkę (flaga `send`). Punkty potwierdzone wcześniej zostają potwierdzone do zmiany lub ponownego potwierdzenia.
   - **Klasy wewnętrzne** (`@internal`): `RecipientPointMapOpening` i `RecipientPointMapOutcome` przeniesione do
     `Polkurier\SyliusPlugin\Application\PickupPoint` jako `PointsMapOpening` i `PointsMapOutcome`; konstruktor
     `OpenRecipientPointMap` przyjmuje `OpenAdminPointsMap`. `PickupPointLookupResult` (`@experimental`) ma nowe pole
     `acceptsParcels`; `found()` przyjmuje je jako opcjonalny trzeci argument (domyślnie `true`), więc własne adaptery
     działają bez zmian. `SenderRepositoryInterface` ma nową metodę `storeConfirmedPoint()` — własna implementacja
     repozytorium nadawców musi ją dodać.
6. **Filtr „Polkurier” na liście zamówień (nowa funkcja, widoczna od razu, ADR-0038).** Lista zamówień i lista
   zamówień klienta w panelu mają filtr **Polkurier** (`criteria[polkurier]`: `to_send`, `created`, `delivered`,
   `attention`, `none`). Zmiany do sprawdzenia:
   - **Usunięcie filtra:** mutator siatki z ujemnym priorytetem (README, „Filtr „Polkurier” na liście zamówień”).
     Przepis na usunięcie szybkiej akcji ma teraz `priority: -10` — bez niego kolejność względem mutatora wtyczki nie
     jest zagwarantowana.
   - **Ikona ciężarówki:** pokazuje stan efektywny — wysyłanie lub anulowanie zawieszone dłużej niż 2 minuty jest
     pomarańczowe (wynik niepewny), a utworzone Zlecenie ze statusem „anulowane” przez Polkurier — czerwone, z problemem
     z doręczeniem lub zwrotem — pomarańczowe.
   - **Klasy wewnętrzne** (`@internal`): `OrderShipmentState` ma nowe opcjonalne pola na końcu konstruktora,
     `OrderListTarget::of()` przyjmuje opcjonalny czas, konstruktor `OrderListActionRuntime` wymaga zegara
     (`Psr\Clock\ClockInterface`). Port `OrderShipmentStatesReader` (`@experimental`) bez zmian sygnatury; własny
     czytnik może wypełnić nowe pola.
   - Bez migracji i bez wywołań API.
7. **Kod wyjścia `3` także po przerwanej fazie `polkurier:shipments:sync-statuses`** (ADR-0016, ADR-0034, ADR-0027).
   Dotąd fazy reguł stanów zamówienia i e-maili o statusie nie zmieniały kodu wyjścia. Teraz polecenie kończy się `3`
   także wtedy, gdy faza reguł przerwała się (nieodczytana lista przesyłek, zamknięty menedżer encji, 3 porażki z rzędu)
   albo faza e-maili (błąd dziennika wysyłek, 3 porażki z rzędu). Pojedyncze porażki zostają przy `0`, a `2` bez
   zmian; nowe przypadki kodu `1` opisuje punkt 11. Zmiany do sprawdzenia:
   - **Monitoring:** alert na niezerowy kod może odezwać się przy awariach, które dotąd były tylko w logu. Trwale
     nieudane przesyłki, które przerywają fazę reguł, dają `3` w każdym przebiegu nawet przez 7 dni, aż oznaczysz je jako
     wysłane ręcznie albo naprawisz listener sklepu.
   - **Symfony Scheduler:** `RunCommandMessage` domyślnie rzuca `RunCommandFailedException` przy niezerowym kodzie. Jeśli
     niepełny przebieg nie ma kończyć się błędem wiadomości, użyj `throwOnFailure: false`.
8. **Kolejka oznaczania przesyłek jako wysłanych** (ADR-0034). Nowa migracja `Version20261222180000`: kolumna
   `polkurier_shipment.auto_ship_attempted_at` (dopuszcza `NULL`) i indeks na `polkurier_shipment.resolved_at` — uruchom
   `php bin/console doctrine:migrations:migrate`. Bez nowej konfiguracji. Przesyłka, której nie udało się oznaczyć albo
   której Sylius odmówił, trafia na koniec kolejki i nie blokuje pozostałych; nadal jest ponawiana w 7-dniowym oknie.
   Zmiany do sprawdzenia:
   - **Port `AutoShipStore`** (`@experimental`) ma nową metodę `markAttempted()` — własna implementacja musi ją dodać.
   - **Blokady w bazie:** automatyczne „Wyślij” blokuje wiersz przesyłki Sylius, a potem zamówienia, i czyta oba pod
     blokadą; listener sklepu na `ship` działa w tej samej transakcji.
9. **SDK Polkurier `~2.2.0` (ADR-0005, aneks 2026-12-23).** Plugin wymaga teraz `polkurier/polkurier-sdk` w wersji 2.2.x,
   czyli tej, na której jest testowany (dotąd `^2.0.1`). Jeśli sklep ma w `composer.lock` starszą wersję SDK, samo
   `composer update polkurier/sylius-plugin` **nie zgłosi błędu, tylko zostawi plugin w starej wersji** (np. 1.1.0) —
   zaktualizuj oba pakiety naraz i sprawdź wynik:

   ```bash
   composer update polkurier/sylius-plugin polkurier/polkurier-sdk
   composer show polkurier/sylius-plugin
   ```

   Własny kod sklepu, który korzysta z SDK bezpośrednio, musi działać z wersją 2.2.x.
10. **Nowe kontrole `auto_ship.backlog` i `status_email.backlog` (ADR-0018, aneks 2026-12-23).** `polkurier:diagnose`
    i „Stan integracji” ostrzegają, gdy przesyłka czeka na automatyczne oznaczenie jako wysłana albo e-mail o statusie na
    wysłanie dłużej niż 3 godziny, oraz gdy w ciągu 24 godzin przepadły co najmniej 3 e-maile. Bez migracji i konfiguracji.
    - Monitoring z `--fail-on-warning` dostaje wtedy kod `1`. Dotyczy to też sklepu, który celowo blokuje „Wyślij” (np. do
      opłacenia zamówienia): przesyłka ostrzega do oznaczenia, najdłużej 7 dni od zdarzenia.
    - Liczby pochodzą z nowych portów `AutoShipBacklogReader` i `StatusEmailBacklogReader` (`@experimental`), aliasów usług
      `polkurier_sylius.auto_ship_store` i `polkurier_sylius.status_email_store`. Sklep, który podmienia którąś z tych
      usług własną klasą, musi zaimplementować w niej nowy port albo wskazać alias na inną usługę.
11. **Nieodczytane przebiegi synchronizacji i błąd listy Zleceń (ADR-0018 i ADR-0030, aneksy 2026-12-23).**
    - `status_sync.cron` jest błędem (kod `1` także bez `--fail-on-warning`), gdy nie da się odczytać zapisanych
      przebiegów; dotąd dostawał ostrzeżenie o braku crona.
    - `polkurier:shipments:sync-statuses` kończy się kodem `1`, gdy nie da się odczytać listy Zleceń do sprawdzenia
      (przebieg jest wtedy zapisywany) albo gdy magazyn blokad jest niedostępny; dotąd polecenie przerywał wyjątek.
    - Nadpisany szablon `templates/admin/integration_health/show.html.twig` powinien obsłużyć `health.unreadable`
      i `report.recentRunsAvailable`, a `templates/admin/shipment_submission/show.html.twig` pominąć wiersz ostatniego
      przebiegu przy `sync_health.unreadable`; bez tego pokazują stan jak dotąd.
    - Konstruktory klas `@internal` `StatusSyncHealth` i `IntegrationHealthReport` mają nowy parametr.

### Wersja `1.1.0`

1. **Oznaczanie przesyłki Sylius jako wysłanej (nowa funkcja, domyślnie wyłączona, ADR-0034).** Nowa migracja
   `Version20261215140000`: kolumny `auto_ship_rule`, `auto_ship_since` i `auto_ship_email` w ustawieniach wysyłki
   kanału — uruchom `php bin/console doctrine:migrations:migrate`. Nic się nie zmienia, dopóki nie wybierzesz reguły
   w ustawieniach wysyłki kanału. Zmiany do sprawdzenia:
   - **`polkurier:shipments:sync-statuses`** po sprawdzeniu statusów, a przed e-mailami o statusie, wykonuje reguły
     kanałów i wypisuje sekcję „Order state rules”; kody wyjścia bez zmian. Konstruktor polecenia ma nowy, opcjonalny
     argument.
   - **Akcje panelu** „Utwórz Zlecenie”, „Sprawdź w Polkurier” i „Odśwież status” przy włączonej regule mogą oznaczyć
     przesyłkę Sylius jako wysłaną i pokazać dodatkowy komunikat.
   - **`ChannelShippingDefaultsInterface`** ma nowe metody `getAutoShipRule()`, `setAutoShipRule()`,
     `getAutoShipSince()`, `isAutoShipEmail()` i `setAutoShipEmail()`; własny szablon
     `templates/admin/shipping_defaults/form.html.twig` musi renderować pola `autoShipRule` i `autoShipEmail`.
   - **Nowe porty eksperymentalne** `AutoShipStore` i `SyliusShipmentShipper` (z typami `Port\Result\DueAutoShip` i
     `Port\Exception\ShipperUnusable`), aliasy usług `polkurier_sylius.auto_ship_store` i
     `polkurier_sylius.sylius_shipment_shipper`.
   - **Listenery sklepu podpięte pod „Wyślij”** (faktury, ERP) uruchomią się także z crona, bez żądania HTTP i bez
     zalogowanego admina.
   - Środowiska z kopią bazy produkcyjnej, prawdziwym `MAILER_DSN` i włączonym cronem: patrz uwaga w README.

2. **Numer listu anulowanego Zlecenia w przesyłce Sylius jest zastępowany (ADR-0034 S6, ADR-0013 aneks J1–J13).** Bez
   migracji. Przesyłka Sylius, która po anulowaniu Zlecenia zachowała jego numer (bo była już wysłana), dostaje numer
   nowego Zlecenia tej przesyłki przy jego utworzeniu, sprawdzeniu, odświeżeniu statusu, w cronie albo przyciskiem
   **Zastąp numerem z Polkurier**. Zastępowany jest tylko numer identyczny z numerem anulowanego Zlecenia tej przesyłki;
   numer wpisany ręcznie zostaje. Zmiany do sprawdzenia:
   - **Port `ShipmentTrackingWriter`** (`@experimental`) ma nową metodę `replaceIfStale()`; własna implementacja portu
     musi ją dodać.
   - **Usługa `polkurier_sylius.sync_shipment_tracking`** ma nowy, wymagany szósty argument konstruktora
     (`ShipmentCancellationStore`); sklep, który ją przedefiniował, musi go dopisać.
   - Numery sprzed aktualizacji zostają do najbliższej synchronizacji danego Zlecenia albo do kliknięcia przycisku na
     stronie Zlecenia; migracja danych nie jest potrzebna.
   - Zmiana numeru trafia do bazy bez zdarzeń Doctrine; integracje (ERP), które skopiowały numer przy „Wyślij”, widzą ją
     po `updated_at` przesyłki.

3. **Punkt odbioru na koncie klienta (nowa funkcja, widoczna od razu, ADR-0035).** Nowe migracje
   `Version20261216090000` (kolumna `polkurier_shipment.sent_point` — punkt, do którego wysłano Zlecenie) i
   `Version20261216090100` (uzupełnienie tej kolumny dla Zleceń wysłanych wcześniej, tylko w przypadkach pewnych) —
   uruchom `php bin/console doctrine:migrations:migrate`. Bez nowej konfiguracji. Strona zamówienia na koncie klienta
   pokazuje pod listą przesyłek blok „Punkt odbioru” z punktem, do którego jedzie paczka: wybranym w checkoutcie, a po
   wysłaniu Zlecenia — punktem tego Zlecenia (z dopiskiem, gdy sklep go zmienił). Zmiany do sprawdzenia:
   - **Blok jest włączony po aktualizacji** (inaczej niż śledzenie i loga przewoźników). Sklep, który go nie chce,
     wyłącza hookable `polkurier_pickup_point` pod hookiem
     `sylius_shop.account.order.show.content.main.summary.statuses.shipments` (`enabled: false` w swoim
     `sylius_twig_hooks`); motyw nadpisujący kartę przesyłek bloku nie dostanie.
   - **E-mail potwierdzenia zamówienia** nie zmienia się sam: sklep może dołączyć fragment
     `@PolkurierSyliusPlugin/shop/email/_pickup_point.html.twig` według przepisu z README.
   - **Nowy port eksperymentalny** `CustomerPickupPointReader` (z typem `Port\Result\CustomerPickupPoint`), alias
     usługi `polkurier_sylius.customer_pickup_point_reader`; nowe funkcje Twig `polkurier_sylius_customer_pickup_points`,
     `polkurier_sylius_customer_pickup_points_for_email` i `polkurier_sylius_customer_pickup_point_brand`.
   - **Koszt:** jedno dodatkowe, indeksowane zapytanie SQL na stronę zamówienia na koncie klienta.
   - **`SubmissionClaim`** ma nowy, opcjonalny ostatni argument `recipientPoint`; własna implementacja portu
     `ShipmentSubmissionStore` powinna zapisać go w `claim()` i traktować `sent_point` jak pozostałe kolumny zgłoszenia.
   - **Zlecenia wysłane przed aktualizacją**, dla których punkt nie jest pewny (np. Zlecenie odłączone przed aktualizacją
     albo zapisane żądanie usunięte przez retencję przy punkcie admina), nie pokazują klientowi punktu.

4. **Minimalna wersja `symfony/http-client` to 7.4.27.** Sekcja `conflict` blokuje wersje poniżej 7.4.27 (poprawki
   bezpieczeństwa Symfony z 2026-12-16; plugin używa klienta HTTP do wywołań Polkurier). Sklep z niższą wersją
   zaktualizuje ją razem z pluginem: `composer update polkurier/sylius-plugin symfony/http-client --with-dependencies`.
   Pozostałe pakiety Symfony z tymi poprawkami (m.in. `http-foundation`, `http-kernel`, `security-http`) zaktualizuj
   według komunikatów `composer audit` sklepu.

5. **Minimalne wersje `symfony/ux-live-component` i `symfony/ux-icons` to 2.36.5 / 3.9.1.** Sekcja `conflict`
   blokuje starsze wydania (poprawki bezpieczeństwa Symfony UX z 2026-12-16). Sklep z niższą wersją zaktualizuje je
   razem z pluginem: `composer update polkurier/sylius-plugin symfony/ux-live-component symfony/ux-icons symfony/ux-twig-component`,
   a potem przebuduje frontend (krok stały 4).

### Wersja `1.0.0`

Pierwsze stabilne wydanie, bez zmian kodu i działania względem `0.6.0`. Ograniczenie `^0.6` nie obejmuje `1.0.0`:
zmień je poleceniem `composer require polkurier/sylius-plugin:^1.0`, a potem wykonaj stałe kroki (nowych migracji
nie ma). Od tej wersji `^1.0` obejmuje całą linię 1.x, a zakres gwarancji opisuje „Polityka zgodności” w README.

### Wersja `0.6.0`

W wersjach 0.x ograniczenie `^0.5` nie obejmuje `0.6.0`, więc samo `composer update` jej nie zainstaluje: zmień
ograniczenie poleceniem `composer require polkurier/sylius-plugin:^0.6`, a potem wykonaj stałe kroki i punkty niżej.

1. **Stałe blokad przeniesione do `Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks`** (ADR-0030 D1).
   `CreateShipment::LOCK_PREFIX` i `CreateShipment::LOCK_TTL_SECONDS` zastępują `ShipmentLocks::OPERATION_PREFIX`
   i `ShipmentLocks::OPERATION_TTL_SECONDS`, a `FetchLabel::LOCK_PREFIX` i `FetchLabel::LOCK_TTL_SECONDS` —
   `ShipmentLocks::LABEL_PREFIX` i `ShipmentLocks::LABEL_TTL_SECONDS`. Klasy są `@internal`; kod, który z nich
   korzystał (np. własny proces biorący tę samą blokadę), musi zmienić odwołanie. Wartości kluczy i TTL są bez zmian.
2. **Port `BankAccountVerificationStore` jest także aliasem usługi `polkurier_sylius.shipment_submission_store`**
   (uzupełnienie noty o `StatusSyncBacklogReader` z wersji `0.5.0`, punkt 3) — sklep, który podmienia tę usługę
   własną implementacją, musi zaimplementować wszystkie sześć portów: `ShipmentSubmissionStore`,
   `ShipmentCancellationStore`, `ShipmentLabelStore`, `ShipmentStatusStore`, `StatusSyncBacklogReader`
   i `BankAccountVerificationStore`. Podział domyślnej implementacji na części (ADR-0030 D2) niczego tu nie zmienia:
   id usługi, klasa i aliasy zostały te same.
3. **Budżety weryfikacji rachunku liczone na konto Polkurier, PIN odmawiany przy niedostępnym limiterze** (ADR-0021,
   „Poprawka SEC-20”). Porty `VerificationPinBudget` i `VerificationCodeBudget` (`@experimental`) przyjmują klucz konta
   Polkurier (`SubmissionAccountKey`) zamiast odcisku konta i numeru oraz zwracają `VerificationBudgetDecision`
   (`Granted`, `Exhausted`, `Unavailable`) zamiast `bool` — własna implementacja musi to przejąć. Limit PIN-u to teraz
   3 na 45 min i 7 na dobę na konto Polkurier (łącznie dla wszystkich rachunków), wysyłki kodu 8 na 15 min na konto.
   Gdy pula `rate_limit.cache_pool` jest niedostępna, zapis z PIN-em jest odrzucany (dotąd przechodził); zapis bez
   PIN-u i wysyłka kodu działają jak dotąd. Liczniki startują od zera po aktualizacji (bez migracji).
4. **Funkcja Twig `polkurier_sylius_order_tracking(order)` sprawdza właściciela zamówienia** (ADR-0031, ARCH-18).
   Zwraca dane tylko zalogowanemu klientowi sklepu, który jest klientem zamówienia; poza tym (gość, inny klient,
   panel admina, CLI, worker, webhook) zwraca pustą listę. Motyw, który wołał ją poza stroną zamówienia na koncie
   klienta — np. we własnym szablonie e-maila — przechodzi na nową funkcję
   `polkurier_sylius_order_tracking_for_email(order)` (ten sam kształt danych, bez kontroli; tylko w e-mailu do klienta
   zamówienia) albo dołącza fragment `@PolkurierSyliusPlugin/shop/email/_tracking.html.twig`, który działa bez zmian.
   Konstruktor `OrderTrackingRuntime` (`@internal`) przyjmuje dodatkowo `CustomerContextInterface`.
5. **`symfony/polyfill-php84` usunięty z `require`** (ADR-0031, DEP-05) — zbędny przy `php: ^8.4`. Nic do zrobienia;
   sklepy z innymi pakietami, które go wymagają, nadal dostaną go tranzytywnie.
6. **Wiersz wysyłki masowej z nieoczekiwanym wyjątkiem jest niepewny, nie pominięty** (ADR-0028, aneks 2026-12-14).
   Gdy `CreateShipment` rzuci wyjątek, wiersz wyniku ma teraz `BulkRowOutcome::Unknown` („Sprawdź w Polkurier”), a nie
   „pominięty”: Zlecenie mogło powstać (np. awaria po udanym `create_order`). Partia zatrzymuje się jak dotąd. Kod,
   który czytał `BulkCreateReport` i oczekiwał tu `BulkRowOutcome::Skipped`, musi obsłużyć `Unknown`.
7. **Nowa opcja `polkurier_sylius.bulk.label_group_size` (domyślnie 20, zakres 1–200)** — zbiorcza etykieta obejmuje
   teraz domyślnie najwyżej 20 Zleceń w pliku (skuteczna wartość to mniejsza z `label_group_size` i `max_shipments`);
   wcześniej plik mógł objąć do `max_shipments` (domyślnie 50) Zleceń. Większa grupa konta jest dzielona na kilka plików
   z osobnymi przyciskami (50 Zleceń to 3 pliki). Aby zachować dawne zachowanie, ustaw `label_group_size: 50`.
8. **Informacja: nowy wiersz diagnostyki `bulk.request_time` i poprawiony wzór najgorszego czasu żądania.** Najdłuższe
   żądanie wysyłki masowej trwa `bulk.time_budget + 2 × (timeouts.total + 2 × 3 s)` (domyślnie ok. 102 s, wcześniej
   dokumentacja podawała ok. 60 s). Porównaj z tym czasem limity serwera (nginx `fastcgi_read_timeout` lub
   `proxy_read_timeout`, Apache `ProxyTimeout`, PHP-FPM `request_terminate_timeout`, Cloudflare 100 s); wiersz podaje
   policzony czas w `polkurier:diagnose` i w karcie „Stan integracji”. Nic nie wymaga zmiany w kodzie.
9. **Protokół zdawczo-odbiorczy (R7b, ADR-0033).** Nowy port `ProtocolProvider` (`@experimental`) z usługami
   `polkurier_sylius.protocol_provider.http` i `.mock`, nowa trasa `polkurier_sylius_admin_shipment_protocol` (POST)
   i nowa operacja w dzienniku prób `get_protocol` (bez migracji). `LabelFetchAttempt` ma nowe pole `operation`
   (domyślnie `GetLabel`): własna implementacja portu `ShipmentLabelStore` musi zapisywać operację z próby, inaczej
   pobrania protokołu trafią do dziennika jako `get_label`. Teksty wyników w dzienniku operacji są neutralne („Plik
   pobrany”, „Plik niedostępny”). Retencja usuwa stare próby `get_protocol` jak `get_label`.
10. **Protokół zbiorczy z listy masowej (R7b-P2, ADR-0033 P13–P18).** Bez migracji i bez nowej konfiguracji. Nowy port
    `ProtocolBundleProvider` (`@experimental`, aliasy na `polkurier_sylius.protocol_provider.http` i `.mock`): własna
    implementacja `ProtocolProvider` podstawiona pod tę usługę musi teraz implementować także ten port. Nowa trasa
    `polkurier_sylius_admin_bulk_shipments_protocols` (POST) i token CSRF `polkurier_bulk_protocols`. Klasa
    wewnętrzna `DownloadLabelBundleAction` nazywa się teraz `DownloadDocumentBundleAction`, a trasa etykiet zbiorczych
    wskazuje usługę `polkurier_sylius.admin.download_label_bundle`; nadpisanie trasy po nazwie klasy trzeba
    poprawić. `bulk.max_shipments` ogranicza też liczbę Zleceń w jednym protokole.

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
    wypełniania wstecz; `down()` odmawia, gdy któraś z tych tabel ma wiersze. Zmiany do sprawdzenia:
    - Odmowa „Kod pocztowy … nie występuje w bazie kodów” i „Miejscowość … jest nieprawidłowa dla kodu pocztowego …”
      wraca do szkicu z powodem i wskazaniem pola, zamiast stanu „Wynik nieznany”. Pozostałe odmowy bez kodu nadal
      wymagają uzgodnienia, ale strona przesyłki pokazuje oczyszczony tekst odpowiedzi Polkurier.
    - `refusal_text` zawiera dane z odpowiedzi API (np. kod pocztowy lub miejscowość adresu) i podlega tej samej
      retencji co zamrożone żądanie (`polkurier:retention:purge`).
    - Sklep z własną implementacją `ShipmentSubmissionStore` lub dekoratorem `SdkExceptionMapper` — porównaj z ADR-0029.

13. **Kolejne odmowy `create_order` z powodem (ADR-0029, K4 faza 2).** Bez migracji, bez nowej konfiguracji
    (`refusal_reason` jest kolumną `VARCHAR(64)`, nieznane wartości są ignorowane). Kody wysyła API Polkurier od wersji
    1.19.0 (dokumentacja API z 2026-12-13). Na testowym API potwierdzono kod 45; kody 44, 46 i 403 pochodzą z dokumentacji
    i kodu API, a 47 i 48 tylko z dokumentacji (niesprawdzone na żywo, tekst odpowiedzi niepotwierdzony). API, które tych
    kodów nie wysyła, odpowiada jak dotąd tekstem bez kodu — to nadal wynik niepewny. (Poprawione po wydaniu: paczka
    `0.5.0` podawała tu status `assumed`.) Zmiany do sprawdzenia:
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

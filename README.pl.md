# Sylius Tpay Plugin

[![Build](https://github.com/refberg/SyliusTpayPlugin/actions/workflows/build.yaml/badge.svg?branch=main)](https://github.com/refberg/SyliusTpayPlugin/actions/workflows/build.yaml)
[![Quality Gate](https://sonarcloud.io/api/project_badges/measure?project=refberg_SyliusTpayPlugin&metric=alert_status)](https://sonarcloud.io/summary/overall?id=refberg_SyliusTpayPlugin)
[![PHP](https://img.shields.io/badge/PHP-8.2%20%7C%208.3%20%7C%208.4%20%7C%208.5-777bb4)](composer.json)
[![Sylius](https://img.shields.io/badge/Sylius-2.2%20%7C%202.3-1abb9c)](https://sylius.com)
[![Symfony](https://img.shields.io/badge/Symfony-6.4%20%7C%207.4%20%7C%208-000000)](https://symfony.com)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](phpstan.neon)
[![License](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

[English version](README.md)

Bramka płatności Tpay dla Sylius 2, oparta na Payment Requests Syliusa i [Tpay OpenAPI](https://openapi.tpay.com/).
Nie korzysta z Payum.

Wersja 0.9 jest wydaniem wstępnym: ścieżki płatności w obecnym kodzie nie zostały jeszcze uruchomione na sandboxie Tpay,
a część założeń, od których zależy stan płatności, nie jest potwierdzona (zob.
[Założenia niepotwierdzone na sandboxie Tpay](#założenia-niepotwierdzone-na-sandboxie-tpay)).
Wersja 1.0 pojawi się po ich sprawdzeniu.

## Funkcje

- Strona płatności Tpay (przekierowanie) w checkoucie sklepu i w API Syliusa. Klient wybiera kanał płatności
  (przelew, BLIK, karta, ...) na stronie Tpay.
- Stan płatności zmienia tylko podpisana notyfikacja Tpay albo bezpośrednie zapytanie do API Tpay.
  Powrót klienta z Tpay nigdy nie jest dowodem zapłaty.
- Notyfikacje są weryfikowane dwukrotnie (`md5sum` z kodem bezpieczeństwa i nagłówek `X-JWS-Signature`
  z certyfikatem Tpay), potem transakcja jest ponownie odczytywana z API Tpay i porównywana z płatnością Syliusa:
  ID i tytuł transakcji, ID sprzedawcy, `hiddenDescription`, kwota i waluta.
- Zduplikowane i spóźnione notyfikacje nie zmieniają wyniku i nigdy nie opłacają zamówienia dwa razy.
- Zwroty z panelu admina; zwroty zrobione w panelu Tpay są synchronizowane.
- Anulowanie płatności w Syliusie anuluje oczekującą transakcję Tpay.
- Dane dostępowe są przechowywane w postaci zaszyfrowanej przez Syliusa i nie trafiają do logów.

Poza zakresem: z góry wybrany kanał płatności (BLIK Level 0, formularz karty na stronie sklepu), zapisane karty,
płatności cykliczne, marketplace, zwroty częściowe zlecane z Syliusa.

## Wymagania

| Sylius  | PHP     | Symfony                                   |
|---------|---------|-------------------------------------------|
| 2.2.12+ | 8.2–8.4 | 6.4, 7.4                                  |
| 2.3.2+  | 8.3–8.5 | 6.4, 7.4, 8.x (8.x wymaga PHP 8.4+)       |

Plugin wymaga Syliusa 2.2.12+ lub 2.3.2+, bo wcześniejsze wydania mają błędy Syliusa w przepływie płatności: przed
2.2.12 i 2.3.2 ponowna płatność w sklepie tą samą metodą po dwóch nieudanych żądaniach płatności może skończyć się
błędem HTTP 500 (`NonUniqueResultException` w Syliusie); przed 2.2.10 Sylius nie deklaruje konfliktu z `doctrine/orm`
3.7+, z którym anulowanie żądania płatności kończy się błędem; a przed 2.2.9 Shop API przyjmuje akcję `refund` żądania
płatności. Używaj najnowszego wydania 2.2.x lub 2.3.x: starsze wydania mają znane podatności (Composer odmawia ich
instalacji, jeśli nie wyłączysz blokady bezpieczeństwa).

Stan na 2026-12-30: Composer nie wykona też nowej instalacji na Symfony 6.4 bez wyłączenia blokady bezpieczeństwa, bo
wydania API Platform obsługujące Symfony 6.4 mają znane podatności. Używaj Symfony 7.4 lub nowszego.

API Platform 5.1 nie jest jeszcze obsługiwane: z Syliusem 2.3.5 alias API Platform
`ApiPlatform\Metadata\UriVariablesFromIriInterface` wskazuje klasę Syliusa, która nie implementuje tego interfejsu,
a z Syliusem 2.3.6 dzieje się to samo, gdy `api-platform/metadata` 5.1 jest zainstalowane z `api-platform/symfony` 5.0.
Dlatego plugin deklaruje `conflict` z `api-platform/metadata` 5.1+, którego wymaga każdy komponent API Platform 5.1.

Rozszerzenia PHP: `openssl` (podpisy notyfikacji), `json`, `mbstring`.

Sklep Syliusa (`SyliusShopBundle`) i panel admina (`SyliusAdminBundle`) są opcjonalne, więc plugin działa też
w aplikacjach wyłącznie z API.

Maszyna stanów `sylius_payment` musi używać adaptera Symfony Workflow, który jest domyślny w Syliusie.
Plugin wysyła zwroty i anulowania do Tpay z listenerów zdarzeń `workflow.sylius_payment.completed.refund`
i `workflow.sylius_payment.completed.cancel`. Gdy `sylius_payment` używa adaptera winzou
(`winzou_state_machine` w `sylius_state_machine_abstraction.graphs_to_adapters_mapping` albo `default_adapter`),
zwroty i anulowania zrobione w Syliusie nie trafiają do Tpay i trzeba je wykonać w panelu Tpay.

Konto Tpay musi obsługiwać walutę zamówienia. Bez umowy na wiele walut Tpay przyjmuje tylko PLN;
transakcja w innej walucie się nie utworzy i klient nie zapłaci.

## Instalacja

1. Zainstaluj pakiet z repozytorium na GitHubie (nie ma go jeszcze w Packagist):

   ```bash
   composer config repositories.refberg-sylius-tpay-plugin vcs https://github.com/refberg/SyliusTpayPlugin
   composer require refberg/sylius-tpay-plugin:^0.9
   ```

2. Zarejestruj bundle w `config/bundles.php`, jeśli nie zrobił tego Symfony Flex:

   ```php
   Refberg\SyliusTpayPlugin\RefbergSyliusTpayPlugin::class => ['all' => true],
   ```

3. Zaimportuj konfigurację w `config/packages/refberg_sylius_tpay.yaml`:

   ```yaml
   imports:
       - { resource: "@RefbergSyliusTpayPlugin/config/config.yaml" }
   ```

4. Upewnij się, że istnieje klucz szyfrowania konfiguracji bramek Syliusa (Sylius tworzy go przy instalacji):

   ```bash
   bin/console sylius:payment:generate-key
   ```

5. Tylko aplikacje bez sklepu Syliusa: zaimportuj trasę notyfikacji płatności, którą Sylius w innym przypadku importuje
   razem z trasami sklepu, w `config/routes/sylius_payment.yaml`:

   ```yaml
   sylius_payment_notify:
       resource: "@SyliusPaymentBundle/Resources/config/routing/integrations/sylius.yaml"
   ```

   Bez tej trasy żądania capture kończą się błędem, a Tpay nie może dostarczyć notyfikacji. W aplikacji z panelem admina
   nie wyświetli się też strona edycji metody płatności Tpay, bo pokazuje adres notyfikacji.
   Klienci API muszą też wysyłać `continue_url` w payloadzie capture (zobacz [API](#api)).

Migracje bazy nie są potrzebne. Plugin trzyma swoje dane w `sylius_payment.details`.

## Konfiguracja

W panelu sprzedawcy Tpay:

1. **Integracja → API**: utwórz klucz OpenAPI; dostaniesz client ID i client secret.
2. **Ustawienia → Powiadomienia**: skopiuj **kod bezpieczeństwa** i włącz **Zezwalaj na nadpisanie** adresu powiadomień.
   Plugin wysyła swój adres notyfikacji przy każdej transakcji; bez tej opcji Tpay wysyła notyfikacje
   na adres ustawiony w panelu.

W panelu admina Syliusa przejdź do **Konfiguracja → Metody płatności → Utwórz → Tpay** i wypełnij:

| Pole                             | Panel Tpay                                         |
|----------------------------------|----------------------------------------------------|
| Środowisko                       | sandbox (`openapi.sandbox.tpay.com`) albo produkcja (`api.tpay.com`) |
| ID sprzedawcy                    | ID sprzedawcy (cyfry)                              |
| Klucz API (client ID)            | klucz API – client ID                              |
| Hasło klucza API (client secret) | klucz API – secret                                 |
| Kod bezpieczeństwa powiadomień   | Powiadomienia → Bezpieczeństwo → kod bezpieczeństwa |

Client secret i kod bezpieczeństwa nie są pokazywane po zapisaniu.
Zostaw te pola puste, aby zachować zapisane wartości.

Adres notyfikacji to `https://<twój-sklep>/payment-methods/<KOD_METODY_PŁATNOŚCI>`. Pokazuje go strona edycji
metody płatności. Tpay nie podąża za przekierowaniami przy notyfikacjach, więc musi to być końcowy publiczny adres HTTPS.

Tpay ponawia notyfikację, dopóki nie dostanie HTTP 200 z treścią `TRUE`: do 37 razy przez około dwa dni
(najpierw co minutę, potem co 3 i 10 minut, potem co godzinę). HTTP 404 zatrzymuje ponowienia. Tpay nie publikuje
stałej listy adresów IP notyfikacji; notyfikacje są uwierzytelniane podpisami.

Jeśli payment requesty są przetwarzane asynchronicznie (`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_DSN` inny niż `sync://`),
ustaw `framework.router.default_uri` na publiczny adres sklepu, aby adres notyfikacji był poprawny.
Opisane niżej odpowiedzi na notyfikacje też zakładają `sync://` (zobacz [Notyfikacje](#notyfikacje)).

Żądania do Tpay (OAuth, OpenAPI i pobieranie certyfikatów) mają limit bezczynności 15 sekund, ustawiany parametrem
`refberg_tpay.http_timeout`. Aby go zmienić, ustaw parametr w konfiguracji aplikacji:

```yaml
parameters:
    refberg_tpay.http_timeout: 30.0
```

### Tworzenie metody płatności poza panelem admina

Metoda płatności Tpay tworzona w fixturach, migracjach albo w kodzie musi mieć `usePayum` ustawione na `false`.
Sylius domyślnie ustawia `true`; formularz admina sam to wyłącza dla bramek bez fabryki Payum.
Przy `usePayum` równym `true` sklep przekazuje płatność do Payum zamiast do pluginu, więc strona płatności
kończy się błędem (Payum nie ma takiej bramki), a Sylius nie szyfruje konfiguracji bramki.

Fixtura (`sylius_fixtures`):

```yaml
sylius_fixtures:
    suites:
        default:
            fixtures:
                payment_method:
                    options:
                        custom:
                            tpay:
                                code: TPAY
                                name: Tpay
                                gatewayName: tpay
                                gatewayFactory: !php/const Refberg\SyliusTpayPlugin\TpayGateway::FACTORY_NAME
                                gatewayConfig:
                                    !php/const Refberg\SyliusTpayPlugin\TpayGateway::CONFIG_ENVIRONMENT: sandbox
                                    !php/const Refberg\SyliusTpayPlugin\TpayGateway::CONFIG_MERCHANT_ID: '...'
                                    !php/const Refberg\SyliusTpayPlugin\TpayGateway::CONFIG_CLIENT_ID: '...'
                                    !php/const Refberg\SyliusTpayPlugin\TpayGateway::CONFIG_CLIENT_SECRET: '...'
                                    !php/const Refberg\SyliusTpayPlugin\TpayGateway::CONFIG_SECURITY_CODE: '...'
                                usePayum: false
                                enabled: true
                                channels: [FASHION_WEB]
```

Kod, z serwisami `sylius.factory.payment_method` i `sylius.repository.payment_method`:

```php
use Refberg\SyliusTpayPlugin\TpayGateway;

$paymentMethod = $paymentMethodFactory->createWithGateway(TpayGateway::FACTORY_NAME);
$paymentMethod->setCode('TPAY');
$paymentMethod->setName('Tpay');
$paymentMethod->addChannel($channel);

/** @var \Sylius\Bundle\PayumBundle\Model\GatewayConfigInterface $gatewayConfig */
$gatewayConfig = $paymentMethod->getGatewayConfig();
$gatewayConfig->setGatewayName('tpay');
$gatewayConfig->setUsePayum(false);
$gatewayConfig->setConfig([
    TpayGateway::CONFIG_ENVIRONMENT => 'sandbox',
    TpayGateway::CONFIG_MERCHANT_ID => '...',
    TpayGateway::CONFIG_CLIENT_ID => '...',
    TpayGateway::CONFIG_CLIENT_SECRET => '...',
    TpayGateway::CONFIG_SECURITY_CODE => '...',
]);

$paymentMethodRepository->add($paymentMethod);
```

## Jak to działa

### Sklep

1. Klient składa zamówienie i klika **Zapłać**. Powstaje transakcja Tpay
   (`hiddenDescription` = `<numer zamówienia>-<ID płatności>-<12 znaków hasha payment requestu>`),
   a klient trafia na stronę płatności Tpay.
2. Po płatności klient wraca do sklepu (`/order/after-pay/{hash}?tpay_return=success|error`).
   Plugin pyta API Tpay o status transakcji. Gdy transakcja wciąż oczekuje (np. przelew jeszcze niezaksięgowany),
   klient wracający adresem sukcesu widzi stronę podziękowania, a płatność pozostaje nieopłacona;
   wracającemu adresem błędu Sylius proponuje ponowną płatność.
3. Tpay wysyła notyfikację na `/payment-methods/{code}`. Płatność jest kończona albo oznaczana jako nieudana
   na podstawie transakcji odczytanej z API Tpay.

Ponowne otwarcie strony płatności używa transakcji Tpay, która jest w toku, zamiast tworzyć nową.
Gdy notyfikacja albo sprawdzenie statusu wykaże, że ta transakcja Tpay została opłacona (także gdy już ją zwrócono) lub anulowana, jej payment
request capture zostaje zakończony albo oznaczony jako nieudany, więc **Zapłać** tworzy nową transakcję Tpay,
zamiast kierować klienta do zakończonej.

### API

Utwórz payment request dla złożonego zamówienia:

```http
POST /api/v2/shop/orders/{tokenValue}/payment-requests
Content-Type: application/ld+json

{
    "paymentId": 123,
    "paymentMethodCode": "TPAY",
    "payload": {"continue_url": "https://app.example/payment/return"}
}
```

`responseData.redirect_url` zawiera stronę płatności Tpay, `responseData.transaction_id` i `responseData.title`
identyfikują transakcję. `continue_url` służy jako adres powrotu po sukcesie i po błędzie.
Jest opcjonalne, gdy sklep jest zainstalowany; bez niego klient wraca na stronę after-pay sklepu.
Bez sklepu żądanie capture bez `continue_url` kończy się błędem i Tpay nie jest wywoływany.

Gdy klient wróci, zapytaj o status:

```http
POST /api/v2/shop/orders/{tokenValue}/payment-requests
Content-Type: application/ld+json

{"paymentId": 123, "paymentMethodCode": "TPAY", "action": "status"}
```

`responseData.payment_state` zawiera stan płatności Syliusa, a `responseData.tpay_status` status transakcji Tpay.

### Reguły stanu płatności

| Status transakcji Tpay   | Płatność Syliusa                                                                |
|--------------------------|---------------------------------------------------------------------------------|
| `pending`                | bez zmian (`new`)                                                               |
| `paid`, `correct`        | `completed`, jeden raz                                                          |
| `refund` (pełny zwrot)   | `refunded`, gdy to ta transakcja opłaciła płatność                              |
| `canceled`               | `failed`, tylko gdy żadna inna transakcja Tpay tej płatności nie oczekuje, a płatność nadal ma metodę Tpay; nigdy, gdy payment request capture tej transakcji został anulowany (zmiana metody) |

Zakończona płatność nigdy nie wraca do wcześniejszego stanu. Gdy druga transakcja Tpay tej samej płatności zostanie
opłacona (np. po ponownej próbie klienta w innej karcie), zamówienie Syliusa nie jest opłacane drugi raz. Plugin
zapisuje ostrzeżenie w szczegółach płatności (`refberg_tpay.warnings`) i loguje komunikat krytyczny (`critical`)
na kanale `tpay`. Tak samo jest z transakcją Tpay opłaconą po tym, jak płatność w Syliusie stała się nieudana
albo została anulowana (ostrzeżenie `payment_completed_after_failure`). Taką transakcję zwróć ręcznie w panelu Tpay.

Gdy transakcja Tpay opłaci płatność, plugin prosi Tpay o anulowanie pozostałych transakcji Tpay tej płatności ze statusem
`pending` (najwyżej trzech najnowszych) i ponownie odczytuje ich status. Transakcja już opłacona nie jest anulowana:
zostaje zapisana jako `duplicate_payment` i wymaga ręcznego zwrotu. Jeśli kwota lub waluta płatności zmieniła się od
utworzenia tej transakcji albo Tpay zwróci błąd, gdy plugin weryfikuje opłaconą transakcję, powstaje tylko błąd w logu;
taka transakcja też wymaga ręcznego zwrotu. Błąd trafia do logu także wtedy, gdy anulowanie się nie uda, nie zostanie
potwierdzone albo nie było próbowane; plugin go nie powtarza, więc sprawdź te transakcje w panelu Tpay.
Od obu tych zasad jest jeden wyjątek: gdy szyfrowanie danych płatności w Syliusie jest wyłączone, pozostała transakcja
powstała inną metodą płatności, a w szczegółach płatności nadal ma status `pending` (np. nie udało się odczytać jej
statusu albo nie została sprawdzona), przywrócenie opłaconej metody może wysłać żądanie anulowania tej transakcji
(ponownie), nawet jeśli została opłacona.

Gdy klient zmieni metodę płatności, a transakcja Tpay ma jeszcze status `pending`, Sylius anuluje payment request
capture, a plugin prosi Tpay o anulowanie tej transakcji (`POST /transactions/{transactionId}/cancel`). Odpowiedź
trafia tylko do logu: plugin robi to wewnątrz flusha Doctrine zmiany metody i niczego tam nie zapisuje, więc status
transakcji zmienia dopiero notyfikacja, sprawdzenie statusu albo odczyt po opłaceniu płatności inną transakcją Tpay
(patrz wyżej). Transakcja `canceled` nie oznacza jako nieudanej
płatności, która ma już inną metodę, także inną metodę Tpay albo tę samą metodę Tpay po powrocie do niej,
bo payment request capture tej transakcji został anulowany przy zmianie metody.

Tpay ma jeden status, `pending`, dla transakcji dopiero utworzonej i dla takiej, którą klient właśnie opłaca
(np. przelew jeszcze niezaksięgowany), więc plugin nie blokuje zmiany metody. Według
[dokumentacji Tpay](https://docs-api.tpay.com/transaction-cancellation/) anulować można tylko transakcję `pending`,
płatnik nie opłaci anulowanej transakcji, a jeśli płatność mimo to przejdzie, Tpay sam zwraca środki płatnikowi.
Są więc dwa przypadki:

- Płatność jest już zaksięgowana w Tpay: Tpay odmawia anulowania, a płatność kończy notyfikacja.
  Odmowa (HTTP 4xx inny niż 401, 403, 408 i 429; testy zakładają 409) nie dowodzi płatności: transakcja mogła też
  być już anulowana albo wygasła (Tpay anuluje nieopłacone transakcje po 30 dniach), a HTTP 404 może też oznaczać
  transakcję innego konta Tpay. Każda odmowa trafia do logu jako komunikat krytyczny; sprawdź transakcję w panelu Tpay.
- Przelew jest jeszcze w drodze: anulowanie się udaje, a Tpay zwraca środki płatnikowi.

Jeśli klient opłaci i transakcję Tpay, i nową metodę, transakcja Tpay dostaje ostrzeżenie
`payment_completed_after_failure` albo `paid_with_previous_payment_method` (patrz wyżej); nadmiarową płatność trzeba
zwrócić ręcznie.

Gdy klient po przekierowaniu do Tpay zmieni metodę płatności zamówienia, transakcja Tpay utworzona przed zmianą
pozostaje powiązana z płatnością. Można ją opłacić tylko wtedy, gdy nie została anulowana: w chwili zmiany nie miała
lokalnie statusu `pending` (więc plugin nie prosił Tpay o anulowanie) albo Tpay jej nie anulował. Płatność kończy jej notyfikacja albo sprawdzenie statusu
(powrót klienta z Tpay albo payment request `status` przez API), gdy API Tpay potwierdzi zapłatę; plugin przywraca
metodę płatności Tpay, która została opłacona, zapisuje ostrzeżenie `paid_with_previous_payment_method` i loguje
ostrzeżenie. Dzięki temu zwroty tej płatności z Syliusa trafiają do Tpay. Sprawdzenie statusu odczytuje każdą
transakcję Tpay z danymi dostępowymi metody Tpay, która ją utworzyła (zapisywanej w szczegółach płatności).
Transakcje utworzone, zanim plugin zaczął zapisywać tę metodę, i transakcje, których metodę usunięto, są odczytywane
z metodą payment requestu. Transakcja, której metoda nie jest już skonfigurowaną metodą Tpay (niepełne ustawienia
albo inna bramka), jest pomijana z ostrzeżeniem w logu, a pozostałe transakcje są sprawdzane dalej.

Płatność anulowana w Syliusie, zanim stara transakcja Tpay zostanie opłacona, ma nadal nową metodę, więc anulowanie może
nie dotrzeć do tej transakcji:

- Inna metoda Tpay: każda transakcja Tpay jest anulowana z danymi dostępowymi metody Tpay, która ją utworzyła.
  Transakcje utworzone, zanim plugin zaczął zapisywać tę metodę, i transakcje, których metodę usunięto, są anulowane
  z danymi nowej metody; dla transakcji innego sprzedawcy Tpay powinien odmówić. Gdy Tpay odmówi albo metoda, która
  utworzyła transakcję, nie jest już skonfigurowaną metodą Tpay (niepełne ustawienia albo inna bramka), ta transakcja
  nie jest anulowana, a plugin loguje błąd; pozostałe transakcje są anulowane, a payment request kończy się błędem.
- Metoda spoza Tpay: anulowanie nie trafia do Tpay. Stara transakcja dalej oczekuje, chyba że została anulowana
  przy zmianie metody (patrz wyżej); jeśli klient ją opłaci,
  płatność pozostaje anulowana i dostaje ostrzeżenie `payment_completed_after_failure`.

Gdy anulowanie nie dotrze do transakcji, zwróć albo anuluj ją w panelu Tpay.

### Notyfikacje

| Sytuacja                                                                   | Odpowiedź        | Tpay              |
|----------------------------------------------------------------------------|------------------|-------------------|
| Przyjęta (także duplikat, nieaktualny status albo transakcja niepasująca do płatności) | 200 `TRUE` | kończy |
| Brak lub błędny `md5sum` albo podpis JWS, inne ID sprzedawcy                | 400, nie zapisana | ponawia          |
| Nieznana transakcja (`tr_crc` / `tr_id` niepowiązane z płatnością)          | 404, nie zapisana | kończy           |
| Metoda płatności bez danych dostępowych, niedostępny certyfikat Tpay        | 503, nie zapisana | ponawia          |
| API Tpay nieosiągalne, HTTP 5xx/408/429 albo odrzuca dane pluginu (401/403) | 5xx              | ponawia           |
| Inny błąd API Tpay (np. 400, 404) przy odczycie transakcji                  | 200 `TRUE`, payment request z błędem | kończy |

Odpowiedzi 5xx przy błędach przejściowych działają tylko przy transporcie payment requestów `sync://` (domyślnym
w Syliusie): wyjątek handlera dociera wtedy do endpointu notyfikacji. Przy transporcie asynchronicznym endpoint zawsze
odpowiada 200 `TRUE`, a błędy obsługuje strategia ponowień Messengera.

### Zwroty

Kliknij **Zwrot** przy zakończonej płatności Tpay w panelu admina. Plugin najpierw odczytuje z Tpay zwroty transakcji,
bo zwroty częściowe zrobione w panelu Tpay nie wysyłają notyfikacji. Potem:

- brak wcześniejszych zwrotów: zwracana jest cała transakcja (puste body żądania). Tpay ustawia status transakcji
  `refund` i potwierdza to notyfikacją `CHARGEBACK`, a plugin zapisuje statusy zwrotów;
- wcześniejsze zwroty, które nie są anulowane (także te w toku): zwracana jest tylko pozostała kwota;
- wcześniejsze zwroty pokrywające całą płatność: Tpay nie jest wywoływany, a payment request zwrotu się kończy.

Odejmowane są także zwroty z panelu, które są jeszcze w toku. Jeśli Tpay anuluje taki zwrot po zwrocie z Syliusa,
klient dostaje tylko kwotę wysłaną do Tpay (nic, gdy zwroty z panelu pokrywały całą płatność).
Płatność pozostaje `refunded`; gdy plugin odczyta anulowanie z Tpay (przy następnej notyfikacji `CHARGEBACK`),
zapisuje ostrzeżenie `refund_canceled` i loguje błąd. Resztę zwróć ręcznie w panelu Tpay.
To samo dotyczy anulowania przez Tpay zwrotu zleconego z Syliusa.

Sylius od razu oznacza płatność jako zwróconą, zanim Tpay przetworzy zwrot. Jeśli Tpay odrzuci zwrot,
payment request zwrotu kończy się błędem, a plugin loguje błąd. Zwrot trzeba wtedy obsłużyć w panelu Tpay.
Sylius nie ponawia nieudanego żądania automatycznie, także gdy Tpay był niedostępny (timeout, HTTP 5xx).

Tpay nie ma klucza idempotencji dla zwrotów. Żądanie zwrotu jest wysyłane tylko, gdy payment request zwrotu jest `new`,
pod blokadą płatności, a plugin pomija wywołanie, gdy zwrot z Syliusa jest już zapisany. Awaria między odpowiedzią Tpay
a zapisem do bazy może jednak zostawić zwrot, o którym Sylius nie wie; kolejna próba zwrotu odczyta go z Tpay jako zwrot
zrobiony poza Syliusem.

Jeśli notyfikacja Tpay zmieniła stan płatności po jej wczytaniu (np. pełny zwrot zlecony w panelu Tpay), stan zapisany
przez notyfikację zostaje: zwrot albo kończy się bez wywołania Tpay, bo notyfikacja już zapisała zwrot, albo kończy się
wyjątkiem `Doctrine\ORM\OptimisticLockException` (HTTP 409 w API, strona błędu w panelu administracyjnym) bez zapisu
czegokolwiek; odśwież stronę i sprawdź płatność ponownie.

### Anulowanie

Gdy płatność Tpay zostanie anulowana w Syliusie (np. przy anulowaniu zamówienia), plugin anuluje każdą oczekującą
transakcję Tpay tej płatności (`POST /transactions/{transactionId}/cancel`). Jeśli Tpay odmówi, bo transakcja została
już opłacona (HTTP 409), payment request anulowania kończy się błędem, a plugin loguje błąd; późniejsza notyfikacja
jest zapisywana jako ostrzeżenie i płatność nie jest kończona. Sylius nie ponawia nieudanego anulowania automatycznie,
także gdy Tpay był niedostępny (timeout, HTTP 5xx); sprawdź transakcję w panelu Tpay.

Jeśli notyfikacja Tpay zmieniła stan płatności po jej wczytaniu (np. opłacona transakcja), anulowanie kończy się
wyjątkiem `Doctrine\ORM\OptimisticLockException` (HTTP 409 w API, strona błędu w panelu administracyjnym) i nic nie
zostaje zapisane, więc np. opłacona płatność nie zostaje nadpisana jako anulowana; odśwież stronę i zdecyduj ponownie
(np. zwróć płatność). Komenda `sylius:cancel-unpaid-orders` przerywa się na tym wyjątku; część zamówień bieżącej paczki
anulowanych przed nim może być już zapisana, pozostałe (w tym zamówienie z konfliktem) nie, a następne uruchomienie
je dokończy. Przed tym uruchomieniem chroni zamówienie dopiero opłacona płatność: w przeciwnym razie zamówienie
zostaje w `awaiting_payment`, więc następne uruchomienie je anuluje.

### Zwroty zrobione w panelu Tpay

Pełny zwrot zrobiony w panelu Tpay ustawia status transakcji `refund`, a Tpay wysyła notyfikację `CHARGEBACK`.
Plugin zapisuje zwroty odczytane z API Tpay jako zewnętrzne i przenosi płatność do `refunded`;
payment request zwrotu utworzony przez to przejście widzi je i nie zwraca drugi raz.

Zwroty częściowe zrobione w panelu Tpay nie zmieniają statusu transakcji i nie wysyłają notyfikacji, nawet gdy
sumują się do całej kwoty. Pojawiają się w szczegółach płatności przy następnym zwrocie z Syliusa albo notyfikacji
`CHARGEBACK`. Płatność pozostaje `completed`, bo Sylius nie ma stanu dla częściowego zwrotu.

## Bezpieczeństwo

- Sekrety są przechowywane w konfiguracji bramki, którą Sylius szyfruje.
- Podpisy notyfikacji są sprawdzane przez `hash_equals()` (`md5sum`) i `openssl_verify()` (JWS, RS256). Certyfikat JWS
  musi pochodzić z `https://secure.tpay.com/x509/` (sandbox: `https://secure.sandbox.tpay.com/x509/`), być podpisany
  przez główny certyfikat Tpay z tego samego hosta i być ważny w chwili sprawdzenia. Certyfikaty są trzymane przez dobę
  w puli `refberg_tpay.cache` i pobierane ponownie po nieudanym sprawdzeniu.
- Zwroty trafiają do Tpay tylko dla płatności już zwróconej w Syliusie, więc nie da się ich wywołać przez shop API.
- Anulowania trafiają do Tpay tylko wtedy, gdy płatność zostanie anulowana w Syliusie, gdy metoda płatności zmieni się,
  a transakcja Tpay ma jeszcze status `pending`, albo dla pozostałych transakcji Tpay płatności ze statusem `pending`,
  gdy API Tpay potwierdzi opłacenie jednej z jej transakcji.
- Sekrety i tokeny OAuth nigdy nie trafiają do logów ani do danych payment requestów.
  Komunikaty wyjątków zawierają tylko kody HTTP i kody błędów Tpay. Poprzedni wyjątek może dodać
  błąd sieci lub JSON z adresem URL albo kod metody płatności i nazwę brakującego lub błędnego ustawienia.
- Token OAuth jest trzymany w puli `refberg_tpay.cache` (domyślnie `cache.app`) do chwili tuż przed wygaśnięciem.
- Ruch do Tpay przechodzi przez serwis `refberg_tpay.http_client` (alias `http_client`).
  Możesz go nadpisać, np. aby użyć proxy.

## Założenia niepotwierdzone na sandboxie Tpay

Te punkty pochodzą z dokumentacji Tpay i oficjalnego SDK PHP. Pokrywają je testy z `tests/Support/FakeTpay.php`,
który implementuje je zgodnie z opisem. Wiersze oznaczone „Potwierdzone 2026-11-08” sprawdzono na sandboxie Tpay
(`tests/Sandbox` i notyfikacje przez publiczny adres) na wcześniejszym kodzie (commit `727da40`). Od tego czasu zmieniło
się w pluginie sprawdzanie statusu transakcji, anulowanie transakcji, obsługa notyfikacji, ustalanie stanu płatności
oraz zapis anulowania i zwrotu zleconych w Syliusie.
Na aktualnym kodzie niczego nie potwierdzono: 2026-12-21 API sandboxa Tpay (`openapi.sandbox.tpay.com`) odrzucało każde
żądanie z HTTP 403 (blokada Cloudflare). Sprawdź je przed uruchomieniem produkcyjnym: `tests/Sandbox` obejmuje tylko część
wierszy, pozostałe wymagają notyfikacji na publiczny adres i scenariuszy ręcznych z sekcji
[Testy na sandboxie Tpay](#testy-na-sandboxie-tpay).

| Założenie | Sandbox | Gdzie |
|-----------|---------|-------|
| `POST /oauth/auth` przyjmuje body JSON (tak wysyła oficjalne SDK; dokumentacja API podaje multipart form data). | Potwierdzone 2026-11-08 | `AccessTokenProvider` |
| `GET /transactions/{transactionId}` przyjmuje ID transakcji zwrócone przy tworzeniu; notyfikacje wskazują transakcję po tytule (`tr_id`). | Potwierdzone 2026-11-08 | `TpayClient`, `NotifyPaymentRequestHandler` |
| Status zwrotu inny niż `done`, `authorized`, `blik_processed` (zakończony) albo `cancel`, `declined` (anulowany) oznacza zwrot w toku. Zwroty bez statusu (brak konta bankowego, karty) są w toku. | Zwrot z Syliusa potwierdzony 2026-11-08; lista statusów i zwroty bez statusu niepotwierdzone | `TpayRefund`, `TpayClient` |
| `tr_status` to `TRUE` (albo `PAID`) dla płatności i `CHARGEBACK` dla pełnego zwrotu; zwroty częściowe nie wysyłają notyfikacji. | `TRUE` potwierdzone 2026-11-08; `PAID`, `CHARGEBACK` i zwroty częściowe niepotwierdzone | `NotificationParser` |
| Notyfikacje są podpisane `md5sum` (kod bezpieczeństwa) i `X-JWS-Signature` (certyfikat z `secure.sandbox.tpay.com/x509/` albo `secure.tpay.com/x509/`); Tpay przyjmuje odpowiedź HTTP 200 `TRUE`. | Potwierdzone 2026-11-08 (sandbox) | `ChecksumVerifier`, `JwsVerifier`, `NotifyResponseProvider` |
| Tpay ponawia notyfikację, dopóki nie dostanie HTTP 200 `TRUE`, przestaje po HTTP 404 i nie podąża za przekierowaniami. | Niepotwierdzone | `NotifyResponseProvider` |
| `GET /transactions/{transactionId}/refunds` zwraca zwroty zrobione w panelu Tpay, także częściowe, z ich kwotami. Plugin odejmuje je od kwoty, którą zwraca. | Potwierdzona 2026-11-08 tylko pusta lista | `TpayClient`, `PaymentSynchronizer`, `RefundPaymentRequestHandler` |
| `POST /transactions/{transactionId}/refunds` z kwotą zwraca tę kwotę (resztę po zwrotach z panelu Tpay). | Niepotwierdzone (uruchomiono tylko pełny zwrot bez kwoty) | `TpayClient` |
| Opłacona transakcja ma status `paid` albo `correct`; pełny zwrot przenosi ją w status `refund`. Sprawdzanie statusu zwraca płatność w Syliusie przy `refund`. | Odczyt opłaconej transakcji potwierdzony 2026-11-08; status `refund` niepotwierdzony | `TpayTransaction`, `PaymentStateApplier` |
| `POST /transactions/{transactionId}/cancel` anuluje transakcję `pending`. | Potwierdzone 2026-11-08 | `CancelPaymentRequestHandler`, `StatusPaymentRequestHandler`, `NotifyPaymentRequestHandler` |
| Po zmianie metody płatności w Syliusie stara transakcja Tpay nadal przyjmuje wpłatę, chyba że zostanie anulowana. Anulowania opłaconej transakcji Tpay odmawia (testy zakładają HTTP 409). Anulowanej transakcji nie da się opłacić, a płatność, która mimo to przejdzie, Tpay zwraca płatnikowi. | Niepotwierdzone | `ShopPaymentFlowTest`, `CaptureCancelledListener`, `StatusPaymentRequestHandler`, `NotifyPaymentRequestHandler`, `FakeTpay` |
| Tpay odmawia odczytu i anulowania transakcji innego sprzedawcy (HTTP 4xx, np. 404). Plugin przyjmuje transakcję tylko wtedy, gdy odczytał ją danymi dostępowymi sprzedawcy, który ją utworzył, a jej tytuł, `hiddenDescription`, kwota i waluta zgadzają się z płatnością w Syliusie. | Niepotwierdzone | `TpayClient`, `CancelPaymentRequestHandler`, `TpayTransactionValidator` |
| Transakcja w walucie innej niż PLN jest odrzucana bez umowy na wiele walut. | Niepotwierdzone | `FakeTpay` |

## Rozszerzanie

Poniższe serwisy są zarejestrowane pod swoimi interfejsami. Dekoruj albo podmieniaj je po interfejsie:

| ID serwisu                                                              | Odpowiedzialność                                     |
|-------------------------------------------------------------------------|------------------------------------------------------|
| `Refberg\SyliusTpayPlugin\Api\AccessTokenProviderInterface`             | Token OAuth do API Tpay                              |
| `Refberg\SyliusTpayPlugin\Api\TpayClientInterface`                      | Wywołania Tpay OpenAPI                               |
| `Refberg\SyliusTpayPlugin\Config\CredentialsResolverInterface`          | Dane dostępowe Tpay z konfiguracji bramki            |
| `Refberg\SyliusTpayPlugin\Signature\ChecksumVerifierInterface`          | Weryfikacja `md5sum`                                 |
| `Refberg\SyliusTpayPlugin\Signature\JwsVerifierInterface`               | Weryfikacja `X-JWS-Signature`                        |
| `Refberg\SyliusTpayPlugin\Signature\CertificateProviderInterface`       | Pobieranie i cache certyfikatów Tpay                 |
| `Refberg\SyliusTpayPlugin\Notification\NotificationParserInterface`     | Parsowanie podpisanych notyfikacji                   |
| `Refberg\SyliusTpayPlugin\Order\TransactionRequestFactoryInterface`     | Body żądania utworzenia transakcji                   |
| `Refberg\SyliusTpayPlugin\Order\ExtOrderIdGeneratorInterface`           | Wartości `hiddenDescription`                         |
| `Refberg\SyliusTpayPlugin\Order\TpayTransactionValidatorInterface`      | Porównanie transakcji Tpay z płatnością Syliusa      |
| `Refberg\SyliusTpayPlugin\Payment\PaymentLockerInterface`               | Blokada płatności                                    |
| `Refberg\SyliusTpayPlugin\Payment\PaymentStateApplierInterface`         | Zmiany stanu płatności                               |
| `Refberg\SyliusTpayPlugin\Payment\PaymentSynchronizerInterface`         | Odczyt, sprawdzenie i zastosowanie transakcji Tpay i jej zwrotów |

Na przykład, aby zmienić format `hiddenDescription`:

```yaml
services:
    App\Payment\ExtOrderIdGenerator:
        decorates: Refberg\SyliusTpayPlugin\Order\ExtOrderIdGeneratorInterface
        arguments: ['@.inner']
```

`extractPaymentId()` musi odczytać ID płatności z każdej wartości zwróconej przez `generate()`,
bo po nim notyfikacje są dopasowywane do płatności.

Klasy oznaczone `@internal` (handlery komend, `PaymentRequestHandlerTrait`, `Api\Json`) nie są objęte
obietnicą zgodności wstecznej.

## Rozwój

```bash
composer install
vendor/bin/ecs check
vendor/bin/rector process --dry-run
vendor/bin/composer-dependency-analyser
APP_ENV=test vendor/bin/console cache:warmup   # PHPStan czyta skompilowany kontener testowy
vendor/bin/phpstan analyse
vendor/bin/phpunit --testsuite=unit
```

PHPStan działa na poziomie max na całym repozytorium z regułami strict, deprecation, Doctrine, Symfony i PHPUnit.
CI sprawdza też `composer normalize`, `composer audit` i uruchamia testy mutacyjne Infection (`infection.json5`).

Testy integracyjne uruchamiają aplikację testową Syliusa na MySQL:

```bash
docker run -d --name tpay-mysql -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -p 3306:3306 mysql:8.0
APP_ENV=test vendor/bin/console doctrine:database:create
APP_ENV=test vendor/bin/console doctrine:schema:create
vendor/bin/phpunit --testsuite=integration
```

Aplikacja testowa szyfruje konfigurację bramek kluczem `tests/TestApplication/config/encryption/test-only.key`
z repozytorium, przetwarza payment requesty przez `sync://` i nie potrzebuje sieci (ikony Iconify są wyłączone).
Testy nigdy nie wywołują Tpay. Wszystkie żądania trafiają do atrapy sandboxa Tpay w pamięci (`tests/Support/FakeTpay.php`),
która podpisuje notyfikacje własnym testowym CA i odrzuca każdy inny host. Testy obejmują podpisane, zduplikowane,
spóźnione i podrobione notyfikacje. `HeadlessApiPaymentFlowTest` działa bez bundli sklepu, admina i Twig Hooks.

### Testy na sandboxie Tpay

`tests/Sandbox` działa na prawdziwym sandboxie Tpay (konta: [register.sandbox.tpay.com](https://register.sandbox.tpay.com/)).
Nie jest częścią CI i jest pomijany, dopóki go nie włączysz. Dane dostępowe są czytane tylko ze zmiennych środowiskowych.

```bash
TPAY_SANDBOX=1 TPAY_SANDBOX_MERCHANT_ID=... TPAY_SANDBOX_CLIENT_ID=... \
TPAY_SANDBOX_CLIENT_SECRET=... TPAY_SANDBOX_SECURITY_CODE=... \
vendor/bin/phpunit --testsuite=sandbox
```

Bez dodatkowych ustawień tworzy, odczytuje i anuluje transakcje. Z `TPAY_SANDBOX_MANUAL=1` dodatkowo wypisuje strony
płatności sandboxa i czeka do pięciu minut, aż je opłacisz albo odrzucisz, a potem sprawdza stan płatności i zwrot.
Tpay nie może dostarczyć notyfikacji na lokalną maszynę, więc te testy czytają stan płatności z API Tpay.
Aby sprawdzić dostarczanie notyfikacji, uruchom sklep pod publicznym adresem (np. przez tunel).

Scenariusze ręczne przed wydaniem: płatność, odrzucona płatność, zwrot z panelu admina, pełny i częściowy zwrot
w panelu Tpay, anulowanie, zmiana metody płatności po przekierowaniu do Tpay.

## Licencja

MIT, zobacz [LICENSE](LICENSE).

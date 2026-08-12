# SGT Channels States

Skrypty pobierające status kanałów z panelu [monitoring.sgt.net.pl](https://monitoring.sgt.net.pl/monitoring/) – wykrywają niedziałające kanały (oznaczone na czerwono) i zwracają wynik w formacie JSON.

**Uwaga:** Rozwiązanie ma charakter tymczasowy – dopóki SGT nie uruchomi własnego API.

Dostępne implementacje: **Python** i **PHP**.

## Wymagania

- Python 3.7+ lub PHP 7.4+ (z rozszerzeniem cURL)
- Dostęp do monitoring.sgt.net.pl (login i hasło)

## Konfiguracja

1. Skopiuj plik konfiguracyjny:
   ```bash
   cp .env.example .env
   ```

2. Edytuj `.env` i wpisz swoje dane logowania:
   ```
   SGT_USERNAME=twoj_login
   SGT_PASSWORD=twoje_haslo
   ```

### Opcjonalne parametry retry (domyślne wartości działają w większości przypadków)

```
SGT_TIMEOUT=30              # Timeout żądania HTTP w sekundach (domyślnie: 30)
SGT_MAX_RETRIES=3           # Liczba prób przy błędach przejściowych (domyślnie: 3)
SGT_RETRY_BACKOFF=2.0       # Współczynnik wykładniczego backoff (domyślnie: 2.0)
```

**Uwaga:** Plik `.env` zawiera hasła – nie commituj go do repozytorium.

## Użycie

### Python

```bash
cd python
pip install -r requirements.txt
python3 sgt-channels-states.py
```

Opcja `-v` / `--verbose` – wyświetla komunikaty diagnostyczne (logowanie, pobieranie…).

### PHP

```bash
php php/sgt-channels-states.php
```

Opcja `-v` / `--verbose` – wyświetla komunikaty diagnostyczne.

## Przykładowa odpowiedź

```json
{
    "status_polaczenia": "ok",
    "liczba_niedzialajacych": 3,
    "niedzialajace_kanaly": [
        "Daystar HD",
        "Dolce Vita TV HD",
        "JAZZ TV HD"
    ],
    "blad_opis": null
}
```

W przypadku błędu: `status_polaczenia` = `"blad"`, a `blad_opis` zawiera opis problemu (np. błąd logowania, timeout, brak połączenia).

## Odporność na błędy przejściowe

Obie implementacje (Python i PHP) automatycznie ponawiają żądania przy błędach przejściowych:

- **Timeouty połączenia** – automatyczne ponowienie z wykładniczym opóźnieniem (backoff)
- **Błędy sieciowe** – retry przy problemach z DNS, connection refused, connection reset
- **Klasyfikacja błędów** – szczegółowy opis w `blad_opis` (np. "timeout po wszystkich próbach", "nie można rozwiązać nazwy DNS", "połączenie odrzucone")

W trybie verbose (`-v`) wyświetlane są informacje o kolejnych próbach retry:
```
Logowanie…
Próba 1/3 nieudana: Timeout. Ponowienie za 1.0s...
Próba 2/3 nieudana: Timeout. Ponowienie za 2.0s...
Logowanie…
Pobieranie listy kanałów…
```

## Licencja

MIT – zobacz [LICENSE](LICENSE).

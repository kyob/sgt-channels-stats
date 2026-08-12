import argparse
import requests
from bs4 import BeautifulSoup
from dotenv import load_dotenv
import json
import os
import time
from typing import Callable, Any

load_dotenv(os.path.join(os.path.dirname(__file__), "..", ".env"))

# --- KONFIGURACJA ---
USERNAME = os.environ.get("SGT_USERNAME", "")
PASSWORD = os.environ.get("SGT_PASSWORD", "")
REQUEST_TIMEOUT = int(os.environ.get("SGT_TIMEOUT", "30"))
MAX_RETRIES = int(os.environ.get("SGT_MAX_RETRIES", "3"))
RETRY_BACKOFF_FACTOR = float(os.environ.get("SGT_RETRY_BACKOFF", "2.0"))

BASE_URL = "https://monitoring.sgt.net.pl/monitoring/"
LOGIN_URL = BASE_URL + "index.php?action=login"
TARGET_URL = BASE_URL + "index.php?action=channelstates"


def _log(msg: str, verbose: bool) -> None:
    if verbose:
        print(msg, flush=True)


def retry_on_transient_error(max_retries: int, backoff_factor: float, verbose: bool):
    """Decorator that retries a function on transient network errors with exponential backoff."""
    def decorator(func: Callable) -> Callable:
        def wrapper(*args, **kwargs) -> Any:
            last_exception = None
            for attempt in range(max_retries):
                try:
                    return func(*args, **kwargs)
                except (requests.exceptions.Timeout, 
                        requests.exceptions.ConnectionError,
                        requests.exceptions.ChunkedEncodingError) as e:
                    last_exception = e
                    if attempt < max_retries - 1:
                        wait_time = backoff_factor ** attempt
                        _log(f"Próba {attempt + 1}/{max_retries} nieudana: {type(e).__name__}. "
                             f"Ponowienie za {wait_time:.1f}s...", verbose)
                        time.sleep(wait_time)
                    else:
                        _log(f"Próba {attempt + 1}/{max_retries} nieudana. Brak więcej prób.", verbose)
                except Exception as e:
                    raise
            if last_exception:
                raise last_exception
        return wrapper
    return decorator


def pobierz_status_json(verbose: bool = False):
    results = {
        "status_polaczenia": "blad",
        "liczba_niedzialajacych": 0,
        "niedzialajace_kanaly": [],
        "blad_opis": None
    }

    @retry_on_transient_error(MAX_RETRIES, RETRY_BACKOFF_FACTOR, verbose)
    def _do_login(session: requests.Session):
        """Wykonaj logowanie z retry na błędy przejściowe."""
        _log("Logowanie…", verbose)
        login_data = {"user": USERNAME, "pass": PASSWORD}
        response = session.post(LOGIN_URL, data=login_data, timeout=REQUEST_TIMEOUT)
        response.raise_for_status()
        return response

    @retry_on_transient_error(MAX_RETRIES, RETRY_BACKOFF_FACTOR, verbose)
    def _fetch_channels(session: requests.Session):
        """Pobierz stronę z kanałami z retry na błędy przejściowe."""
        _log("Pobieranie listy kanałów…", verbose)
        response = session.get(TARGET_URL, timeout=REQUEST_TIMEOUT)
        response.raise_for_status()
        return response

    with requests.Session() as session:
        try:
            # 1. Logowanie
            response = _do_login(session)

            # Sprawdzenie czy nie wyrzuciło nas z powrotem do logowania (zły login/hasło)
            if 'name="user"' in response.text:
                results["blad_opis"] = "Błąd logowania: niepoprawny login lub hasło."
                return json.dumps(results, indent=4, ensure_ascii=False)

            # 2. Pobranie strony z kanałami
            response = _fetch_channels(session)

            # 3. Parsowanie HTML
            soup = BeautifulSoup(response.text, 'html.parser')
            
            # Szukamy czerwonych pól oznaczających awarię
            red_cells = soup.find_all('td', style=lambda value: value and '#FA2020' in value)
            
            broken_list = []
            for cell in red_cells:
                channel_name_td = cell.find_next_sibling('td')
                if channel_name_td:
                    name = channel_name_td.get_text(strip=True)
                    broken_list.append(name)

            # 4. Budowanie końcowego obiektu
            results["status_polaczenia"] = "ok"
            results["liczba_niedzialajacych"] = len(broken_list)
            results["niedzialajace_kanaly"] = broken_list
            _log("Gotowe.", verbose)

        except requests.exceptions.Timeout:
            results["blad_opis"] = "Przekroczono limit czasu połączenia (timeout po wszystkich próbach)."
        except requests.exceptions.ConnectionError as e:
            error_msg = str(e).lower()
            if "name or service not known" in error_msg or "nodename nor servname provided" in error_msg:
                results["blad_opis"] = "Błąd połączenia: nie można rozwiązać nazwy DNS."
            elif "connection refused" in error_msg:
                results["blad_opis"] = "Błąd połączenia: połączenie odrzucone przez serwer."
            else:
                results["blad_opis"] = f"Błąd połączenia: {e}"
        except requests.exceptions.HTTPError as e:
            results["blad_opis"] = f"Błąd HTTP {e.response.status_code}: {e.response.reason}"
        except requests.exceptions.RequestException as e:
            results["blad_opis"] = f"Błąd żądania HTTP: {e}"
        except Exception as e:
            results["blad_opis"] = f"Nieoczekiwany błąd: {e}"

    return json.dumps(results, indent=4, ensure_ascii=False)


# Uruchomienie i wyświetlenie wyniku
if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--verbose", "-v", action="store_true", help="Wyświetl komunikaty diagnostyczne")
    args = parser.parse_args()
    json_output = pobierz_status_json(verbose=args.verbose)
    print(json_output)
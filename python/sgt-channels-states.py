import argparse
import requests
from bs4 import BeautifulSoup
from dotenv import load_dotenv
import json
import os

load_dotenv(os.path.join(os.path.dirname(__file__), "..", ".env"))

# --- KONFIGURACJA ---
USERNAME = os.environ.get("SGT_USERNAME", "")
PASSWORD = os.environ.get("SGT_PASSWORD", "")
REQUEST_TIMEOUT = 30

BASE_URL = "https://monitoring.sgt.net.pl/monitoring/"
LOGIN_URL = BASE_URL + "index.php?action=login"
TARGET_URL = BASE_URL + "index.php?action=channelstates"


def _log(msg: str, verbose: bool) -> None:
    if verbose:
        print(msg, flush=True)


def pobierz_status_json(verbose: bool = False):
    results = {
        "status_polaczenia": "blad",
        "liczba_niedzialajacych": 0,
        "niedzialajace_kanaly": [],
        "blad_opis": None
    }

    with requests.Session() as session:
        try:
            # 1. Logowanie
            _log("Logowanie…", verbose)
            login_data = {"user": USERNAME, "pass": PASSWORD}
            response = session.post(LOGIN_URL, data=login_data, timeout=REQUEST_TIMEOUT)
            response.raise_for_status()

            # Sprawdzenie czy nie wyrzuciło nas z powrotem do logowania (zły login/hasło)
            if 'name="user"' in response.text:
                results["blad_opis"] = "Błąd logowania: niepoprawny login lub hasło."
                return json.dumps(results, indent=4, ensure_ascii=False)

            # 2. Pobranie strony z kanałami
            _log("Pobieranie listy kanałów…", verbose)
            response = session.get(TARGET_URL, timeout=REQUEST_TIMEOUT)
            response.raise_for_status()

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
            results["blad_opis"] = "Przekroczono limit czasu połączenia."
        except requests.exceptions.ConnectionError:
            results["blad_opis"] = "Błąd połączenia (serwer nieosiągalny?)."
        except Exception as e:
            results["blad_opis"] = str(e)

    return json.dumps(results, indent=4, ensure_ascii=False)


# Uruchomienie i wyświetlenie wyniku
if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--verbose", "-v", action="store_true", help="Wyświetl komunikaty diagnostyczne")
    args = parser.parse_args()
    json_output = pobierz_status_json(verbose=args.verbose)
    print(json_output)
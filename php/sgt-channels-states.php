#!/usr/bin/env php
<?php
/**
 * Skrypt pobierający status kanałów z monitoring.sgt.net.pl
 * Odpowiednik sgt-channels-states.py
 */

// --- Ładowanie .env ---
$envPath = dirname(__DIR__) . '/.env';
if (file_exists($envPath)) {
    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (strpos(trim($line), '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            [$key, $value] = explode('=', $line, 2);
            $_ENV[trim($key)] = trim($value, " \t\n\r\0\x0B\"'");
        }
    }
}

// --- KONFIGURACJA ---
$USERNAME = $_ENV['SGT_USERNAME'] ?? '';
$PASSWORD = $_ENV['SGT_PASSWORD'] ?? '';
$REQUEST_TIMEOUT = 30;

$BASE_URL = 'https://monitoring.sgt.net.pl/monitoring/';
$LOGIN_URL = $BASE_URL . 'index.php?action=login';
$TARGET_URL = $BASE_URL . 'index.php?action=channelstates';

function log_msg(string $msg, bool $verbose): void
{
    if ($verbose) {
        echo $msg . PHP_EOL;
        flush();
    }
}

function pobierz_status_json(bool $verbose = false): string
{
    global $USERNAME, $PASSWORD, $LOGIN_URL, $TARGET_URL, $REQUEST_TIMEOUT;

    $results = [
        'status_polaczenia' => 'blad',
        'liczba_niedzialajacych' => 0,
        'niedzialajace_kanaly' => [],
        'blad_opis' => null,
    ];

    $cookieFile = tempnam(sys_get_temp_dir(), 'sgt_curl_');
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_TIMEOUT => $REQUEST_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);

    try {
        // 1. Logowanie
        log_msg('Logowanie…', $verbose);
        curl_setopt_array($ch, [
            CURLOPT_URL => $LOGIN_URL,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['user' => $USERNAME, 'pass' => $PASSWORD]),
        ]);

        $response = curl_exec($ch);
        if ($response === false) {
            $err = curl_error($ch);
            if (curl_errno($ch) === CURLE_OPERATION_TIMEDOUT) {
                $results['blad_opis'] = 'Przekroczono limit czasu połączenia.';
            } else {
                $results['blad_opis'] = 'Błąd połączenia (serwer nieosiągalny?): ' . $err;
            }
            curl_close($ch);
            @unlink($cookieFile);
            return json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($httpCode >= 400) {
            $results['blad_opis'] = 'Błąd HTTP: ' . $httpCode;
            curl_close($ch);
            @unlink($cookieFile);
            return json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }

        // Sprawdzenie czy nie wyrzuciło nas z powrotem do logowania (zły login/hasło)
        if (strpos($response, 'name="user"') !== false) {
            $results['blad_opis'] = 'Błąd logowania: niepoprawny login lub hasło.';
            curl_close($ch);
            @unlink($cookieFile);
            return json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }

        // 2. Pobranie strony z kanałami
        log_msg('Pobieranie listy kanałów…', $verbose);
        curl_setopt_array($ch, [
            CURLOPT_URL => $TARGET_URL,
            CURLOPT_POST => false,
            CURLOPT_POSTFIELDS => '',
        ]);

        $response = curl_exec($ch);
        if ($response === false) {
            if (curl_errno($ch) === CURLE_OPERATION_TIMEDOUT) {
                $results['blad_opis'] = 'Przekroczono limit czasu połączenia.';
            } else {
                $results['blad_opis'] = 'Błąd połączenia (serwer nieosiągalny?): ' . curl_error($ch);
            }
            curl_close($ch);
            @unlink($cookieFile);
            return json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }

        curl_close($ch);
        @unlink($cookieFile);

        // 3. Parsowanie HTML - szukamy czerwonych pól (#FA2020) i następnego td z nazwą kanału
        $brokenList = [];
        if (preg_match_all(
            '/<td[^>]*style="[^"]*#FA2020[^"]*"[^>]*>\s*<\/td>\s*<td[^>]*>([^<]*)<\/td>/s',
            $response,
            $matches
        )) {
            foreach ($matches[1] as $name) {
                $name = trim($name);
                if ($name !== '') {
                    $brokenList[] = $name;
                }
            }
        }
        // Alternatywny wzorzec - style może być w innej kolejności
        if (empty($brokenList) && preg_match_all(
            '/<td[^>]*#FA2020[^>]*>.*?<\/td>\s*<td[^>]*>([^<]+)<\/td>/s',
            $response,
            $matches
        )) {
            foreach ($matches[1] as $name) {
                $name = trim($name);
                if ($name !== '') {
                    $brokenList[] = $name;
                }
            }
        }

        // 4. Budowanie końcowego obiektu
        $results['status_polaczenia'] = 'ok';
        $results['liczba_niedzialajacych'] = count($brokenList);
        $results['niedzialajace_kanaly'] = $brokenList;
        log_msg('Gotowe.', $verbose);

    } catch (Throwable $e) {
        $results['blad_opis'] = $e->getMessage();
        if (isset($ch)) curl_close($ch);
        if (isset($cookieFile) && file_exists($cookieFile)) @unlink($cookieFile);
    }

    return json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}

// Uruchomienie
$verbose = in_array('-v', $argv ?? [], true) || in_array('--verbose', $argv ?? [], true);
$jsonOutput = pobierz_status_json($verbose);
echo $jsonOutput . PHP_EOL;

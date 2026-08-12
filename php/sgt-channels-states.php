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
$REQUEST_TIMEOUT = (int)($_ENV['SGT_TIMEOUT'] ?? 30);
$MAX_RETRIES = (int)($_ENV['SGT_MAX_RETRIES'] ?? 3);
$RETRY_BACKOFF_FACTOR = (float)($_ENV['SGT_RETRY_BACKOFF'] ?? 2.0);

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

/**
 * Wykonuje operację z retry na błędy przejściowe (timeout, connection error).
 * 
 * @param callable $operation Funkcja do wykonania
 * @param int $maxRetries Maksymalna liczba prób
 * @param float $backoffFactor Współczynnik backoff
 * @param bool $verbose Czy logować próby
 * @return mixed Wynik operacji
 * @throws Exception Gdy wszystkie próby się nie powiodą
 */
function retry_on_transient_error(callable $operation, int $maxRetries, float $backoffFactor, bool $verbose)
{
    $lastException = null;
    
    for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
        try {
            return $operation();
        } catch (Exception $e) {
            $lastException = $e;
            $isTransient = false;
            $errorType = 'Unknown';
            
            // Sprawdź czy to błąd przejściowy
            if (strpos($e->getMessage(), 'timeout') !== false || 
                strpos($e->getMessage(), 'timed out') !== false) {
                $isTransient = true;
                $errorType = 'Timeout';
            } elseif (strpos($e->getMessage(), 'Connection refused') !== false ||
                      strpos($e->getMessage(), 'Could not resolve host') !== false ||
                      strpos($e->getMessage(), 'Failed to connect') !== false ||
                      strpos($e->getMessage(), 'Connection reset') !== false) {
                $isTransient = true;
                $errorType = 'ConnectionError';
            }
            
            if (!$isTransient) {
                throw $e;
            }
            
            if ($attempt < $maxRetries - 1) {
                $waitTime = pow($backoffFactor, $attempt);
                log_msg(sprintf(
                    'Próba %d/%d nieudana: %s. Ponowienie za %.1fs...',
                    $attempt + 1,
                    $maxRetries,
                    $errorType,
                    $waitTime
                ), $verbose);
                usleep((int)($waitTime * 1000000));
            } else {
                log_msg(sprintf('Próba %d/%d nieudana. Brak więcej prób.', $attempt + 1, $maxRetries), $verbose);
            }
        }
    }
    
    if ($lastException !== null) {
        throw $lastException;
    }
}

function pobierz_status_json(bool $verbose = false): string
{
    global $USERNAME, $PASSWORD, $LOGIN_URL, $TARGET_URL, $REQUEST_TIMEOUT, $MAX_RETRIES, $RETRY_BACKOFF_FACTOR;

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

    /**
     * Helper do wykonywania żądania cURL z obsługą błędów.
     */
    $executeCurl = function() use ($ch) {
        $response = curl_exec($ch);
        if ($response === false) {
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new Exception('Przekroczono limit czasu połączenia (timeout).');
            } elseif ($errno === CURLE_COULDNT_RESOLVE_HOST) {
                throw new Exception('Could not resolve host (DNS error).');
            } elseif ($errno === CURLE_COULDNT_CONNECT) {
                throw new Exception('Failed to connect to server.');
            } elseif ($errno === CURLE_RECV_ERROR || $errno === CURLE_SEND_ERROR) {
                throw new Exception('Connection reset or network error.');
            } else {
                throw new Exception('Błąd cURL: ' . $error);
            }
        }
        
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($httpCode >= 400) {
            throw new Exception('Błąd HTTP ' . $httpCode);
        }
        
        return $response;
    };

    try {
        // 1. Logowanie z retry
        log_msg('Logowanie…', $verbose);
        curl_setopt_array($ch, [
            CURLOPT_URL => $LOGIN_URL,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['user' => $USERNAME, 'pass' => $PASSWORD]),
        ]);

        $response = retry_on_transient_error($executeCurl, $MAX_RETRIES, $RETRY_BACKOFF_FACTOR, $verbose);

        // Sprawdzenie czy nie wyrzuciło nas z powrotem do logowania (zły login/hasło)
        if (strpos($response, 'name="user"') !== false) {
            $results['blad_opis'] = 'Błąd logowania: niepoprawny login lub hasło.';
            curl_close($ch);
            @unlink($cookieFile);
            return json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }

        // 2. Pobranie strony z kanałami z retry
        log_msg('Pobieranie listy kanałów…', $verbose);
        curl_setopt_array($ch, [
            CURLOPT_URL => $TARGET_URL,
            CURLOPT_POST => false,
            CURLOPT_POSTFIELDS => '',
        ]);

        $response = retry_on_transient_error($executeCurl, $MAX_RETRIES, $RETRY_BACKOFF_FACTOR, $verbose);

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
        $errorMsg = $e->getMessage();
        
        // Klasyfikacja błędów
        if (strpos($errorMsg, 'timeout') !== false || strpos($errorMsg, 'timed out') !== false) {
            $results['blad_opis'] = 'Przekroczono limit czasu połączenia (timeout po wszystkich próbach).';
        } elseif (strpos($errorMsg, 'Could not resolve host') !== false || strpos($errorMsg, 'DNS error') !== false) {
            $results['blad_opis'] = 'Błąd połączenia: nie można rozwiązać nazwy DNS.';
        } elseif (strpos($errorMsg, 'Failed to connect') !== false || strpos($errorMsg, 'Connection refused') !== false) {
            $results['blad_opis'] = 'Błąd połączenia: połączenie odrzucone przez serwer.';
        } elseif (strpos($errorMsg, 'Connection reset') !== false || strpos($errorMsg, 'network error') !== false) {
            $results['blad_opis'] = 'Błąd połączenia: połączenie zostało przerwane.';
        } elseif (strpos($errorMsg, 'HTTP') !== false) {
            $results['blad_opis'] = $errorMsg;
        } else {
            $results['blad_opis'] = 'Nieoczekiwany błąd: ' . $errorMsg;
        }
        
        if (isset($ch)) curl_close($ch);
        if (isset($cookieFile) && file_exists($cookieFile)) @unlink($cookieFile);
    }

    return json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}

// Uruchomienie
$verbose = in_array('-v', $argv ?? [], true) || in_array('--verbose', $argv ?? [], true);
$jsonOutput = pobierz_status_json($verbose);
echo $jsonOutput . PHP_EOL;

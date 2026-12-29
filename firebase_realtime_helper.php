<?php
function firebaseRealtimeDatabaseUrl(): string
{
    $databaseUrl = trim((string)getenv('AGRIFEEDS_FIREBASE_DATABASE_URL'));
    if ($databaseUrl === '') {
        $databaseUrl = 'https://live-loc-78b67-default-rtdb.firebaseio.com';
    }
    return rtrim($databaseUrl, '/');
}

function firebaseRealtimeConfigured(): bool
{
    return firebaseRealtimeDatabaseUrl() !== '' && (bool)getenv('AGRIFEEDS_FIREBASE_SERVICE_ACCOUNT_FILE');
}

function firebaseRealtimeAccessToken(): ?string
{
    static $cachedToken = null;
    static $cachedUntil = 0;
    if ($cachedToken && $cachedUntil > time() + 60) return $cachedToken;

    if (session_status() === PHP_SESSION_ACTIVE
        && !empty($_SESSION['firebase_access_token'])
        && (int)($_SESSION['firebase_access_token_expires'] ?? 0) > time() + 60) {
        $cachedToken = $_SESSION['firebase_access_token'];
        $cachedUntil = (int)$_SESSION['firebase_access_token_expires'];
        return $cachedToken;
    }

    $credentialsPath = getenv('AGRIFEEDS_FIREBASE_SERVICE_ACCOUNT_FILE');
    $credentialsJson = $credentialsPath ? @file_get_contents($credentialsPath) : false;
    $credentials = $credentialsJson ? json_decode($credentialsJson, true) : null;
    if (!is_array($credentials)
        || empty($credentials['client_email'])
        || empty($credentials['private_key'])
        || empty($credentials['token_uri'])) {
        error_log('Firebase location mirror is not configured with a valid service account file.');
        return null;
    }

    $issuedAt = time();
    $encode = static function (string $value): string {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    };
    $header = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claims = $encode(json_encode([
        'iss' => $credentials['client_email'],
        'scope' => 'https://www.googleapis.com/auth/firebase.database',
        'aud' => $credentials['token_uri'],
        'iat' => $issuedAt,
        'exp' => $issuedAt + 3600,
    ]));
    $unsignedJwt = $header . '.' . $claims;
    $privateKey = openssl_pkey_get_private($credentials['private_key']);
    if (!$privateKey || !openssl_sign($unsignedJwt, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        error_log('Firebase service account private key could not sign an access token.');
        return null;
    }

    $curl = curl_init($credentials['token_uri']);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $unsignedJwt . '.' . $encode($signature),
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $responseBody = curl_exec($curl);
    $httpStatus = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);
    $response = is_string($responseBody) ? json_decode($responseBody, true) : null;
    if ($httpStatus < 200 || $httpStatus >= 300 || empty($response['access_token'])) {
        error_log('Firebase OAuth token request failed: ' . ($curlError ?: 'HTTP ' . $httpStatus));
        return null;
    }

    $cachedToken = $response['access_token'];
    $cachedUntil = $issuedAt + max(60, (int)($response['expires_in'] ?? 3600));
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['firebase_access_token'] = $cachedToken;
        $_SESSION['firebase_access_token_expires'] = $cachedUntil;
    }
    return $cachedToken;
}

function firebaseRealtimeDriverCustomToken(int $driverId): ?string
{
    if ($driverId < 1) return null;

    $credentialsPath = getenv('AGRIFEEDS_FIREBASE_SERVICE_ACCOUNT_FILE');
    $credentialsJson = $credentialsPath ? @file_get_contents($credentialsPath) : false;
    $credentials = $credentialsJson ? json_decode($credentialsJson, true) : null;
    if (!is_array($credentials)
        || empty($credentials['client_email'])
        || empty($credentials['private_key'])) {
        error_log('Firebase driver authentication requires a valid service account file.');
        return null;
    }

    $issuedAt = time();
    $encode = static function (string $value): string {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    };
    $header = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claims = $encode(json_encode([
        'iss' => $credentials['client_email'],
        'sub' => $credentials['client_email'],
        'aud' => 'https://identitytoolkit.googleapis.com/google.identity.identitytoolkit.v1.IdentityToolkit',
        'iat' => $issuedAt,
        'exp' => $issuedAt + 3600,
        'uid' => 'driver_' . $driverId,
        'claims' => [
            'driver_id' => $driverId,
            'role' => 'driver',
        ],
    ]));
    $unsignedJwt = $header . '.' . $claims;
    $privateKey = openssl_pkey_get_private($credentials['private_key']);
    if (!$privateKey || !openssl_sign($unsignedJwt, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        error_log('Firebase service account private key could not sign a driver custom token.');
        return null;
    }

    return $unsignedJwt . '.' . $encode($signature);
}

function firebaseRealtimePublishDeliveryOrder(string $eventKey, array $order): bool
{
    if (!firebaseRealtimeConfigured()) return false;
    $order['event_type'] = 'new_delivery_order';
    $order['published_at'] = (int)round(microtime(true) * 1000);
    return firebaseRealtimeWrite('driver_order_events/' . $eventKey, $order);
}

function firebaseRealtimeWrite(string $path, array $data): bool
{
    $databaseUrl = firebaseRealtimeDatabaseUrl();
    if ($databaseUrl === '' || !getenv('AGRIFEEDS_FIREBASE_SERVICE_ACCOUNT_FILE')) return false;
    $accessToken = firebaseRealtimeAccessToken();
    if (!$accessToken) return false;

    $path = implode('/', array_map('rawurlencode', array_filter(explode('/', trim($path, '/')), 'strlen')));
    $curl = curl_init($databaseUrl . '/' . $path . '.json');
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => 'PUT',
        CURLOPT_POSTFIELDS => json_encode($data),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json',
        ],
    ]);
    $responseBody = curl_exec($curl);
    $httpStatus = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);
    if ($httpStatus < 200 || $httpStatus >= 300) {
        error_log('Firebase location write failed: ' . ($curlError ?: 'HTTP ' . $httpStatus . ' ' . (string)$responseBody));
        return false;
    }
    return true;
}

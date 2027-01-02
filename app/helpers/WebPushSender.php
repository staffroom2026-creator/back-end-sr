<?php

require_once __DIR__ . '/../models/PushSubscription.php';

class WebPushSender
{
    private $subscriptionModel;

    public function __construct()
    {
        $this->subscriptionModel = new PushSubscription();
    }

    public static function decodeBase64Url($value)
    {
        if (!is_string($value) || $value === '' || strlen($value) > 256 || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            return false;
        }

        $base64 = strtr($value, '-_', '+/');
        $base64 .= str_repeat('=', (4 - (strlen($base64) % 4)) % 4);
        return base64_decode($base64, true);
    }

    public static function isSupportedEndpoint($endpoint)
    {
        if (!is_string($endpoint) || strlen($endpoint) > 2048 || !filter_var($endpoint, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($endpoint);
        if (
            !is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && (int)$parts['port'] !== 443)
        ) {
            return false;
        }

        $host = strtolower(rtrim($parts['host'], '.'));
        return $host === 'fcm.googleapis.com'
            || $host === 'web.push.apple.com'
            || preg_match('/(^|\.)push\.services\.mozilla\.com$/D', $host) === 1
            || preg_match('/(^|\.)notify\.windows\.com$/D', $host) === 1;
    }

    public function getPublicKey()
    {
        return $this->loadConfiguration()['public_key'];
    }

    public function sendToUser($userId, array $payload)
    {
        if (!env('WEB_PUSH_PUBLIC_KEY') || !env('WEB_PUSH_PRIVATE_KEY_BASE64')) {
            return;
        }

        $subscriptions = $this->subscriptionModel->getByUser($userId);
        if (!$subscriptions) {
            return;
        }

        try {
            $configuration = $this->loadConfiguration();
            $user = (new User())->findById($userId);
            $dashboardUrl = $this->dashboardUrl($user && isset($user->role) ? $user->role : '');
            $notification = [
                'title' => trim((string)($payload['title'] ?? 'Staffroom')),
                'body' => 'Open Staffroom to view this update.',
                'url' => $dashboardUrl,
                'icon' => '/pwa-192x192.png',
            ];
            $json = json_encode($notification, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                throw new RuntimeException('Unable to encode Web Push notification payload');
            }

            foreach ($subscriptions as $subscription) {
                try {
                    $response = $this->deliver($subscription, $json, $configuration);
                    if ($response['status'] === 404 || $response['status'] === 410) {
                        $this->subscriptionModel->deleteByHash($subscription->endpoint_hash, $userId);
                    } elseif ($response['status'] < 200 || $response['status'] >= 300) {
                        error_log('Web Push delivery returned HTTP ' . $response['status'] . ' for ' . $response['host']);
                    }
                } catch (\Throwable $error) {
                    error_log('Web Push delivery failed: ' . $error->getMessage());
                }
            }
        } catch (\Throwable $error) {
            error_log('Web Push delivery failed: ' . $error->getMessage());
        }
    }

    private function loadConfiguration()
    {
        $publicKey = trim((string)env('WEB_PUSH_PUBLIC_KEY', ''));
        $decodedPublicKey = self::decodeBase64Url($publicKey);
        if (!is_string($decodedPublicKey) || strlen($decodedPublicKey) !== 65 || $decodedPublicKey[0] !== "\x04") {
            throw new RuntimeException('WEB_PUSH_PUBLIC_KEY must be an unpadded base64url P-256 public key');
        }

        $privateKeyBase64 = (string)env('WEB_PUSH_PRIVATE_KEY_BASE64', '');
        $privateKeyPem = base64_decode($privateKeyBase64, true);
        if (!is_string($privateKeyPem) || $privateKeyPem === '') {
            throw new RuntimeException('WEB_PUSH_PRIVATE_KEY_BASE64 must contain a base64-encoded PEM private key');
        }

        if (!function_exists('openssl_pkey_derive') || !function_exists('openssl_encrypt') || !function_exists('openssl_sign')) {
            throw new RuntimeException('The PHP OpenSSL extension is required for Web Push');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The PHP cURL extension is required for Web Push');
        }

        $privateKey = openssl_pkey_get_private($privateKeyPem);
        if ($privateKey === false) {
            throw new RuntimeException('WEB_PUSH_PRIVATE_KEY_BASE64 is not a valid PEM private key');
        }
        $privateKeyDetails = openssl_pkey_get_details($privateKey);
        if (
            !is_array($privateKeyDetails)
            || ($privateKeyDetails['type'] ?? null) !== OPENSSL_KEYTYPE_EC
            || empty($privateKeyDetails['ec']['x'])
            || empty($privateKeyDetails['ec']['y'])
        ) {
            throw new RuntimeException('The Web Push private key must use the P-256 elliptic curve');
        }
        $derivedPublicKey = "\x04" . $privateKeyDetails['ec']['x'] . $privateKeyDetails['ec']['y'];
        if (!hash_equals($decodedPublicKey, $derivedPublicKey)) {
            throw new RuntimeException('WEB_PUSH_PUBLIC_KEY does not match WEB_PUSH_PRIVATE_KEY_BASE64');
        }

        $subject = trim((string)env('WEB_PUSH_SUBJECT', ''));
        if (!preg_match('/^(mailto:[^\s]+|https:\/\/[^\s]+)$/i', $subject)) {
            throw new RuntimeException('WEB_PUSH_SUBJECT must be a mailto: or HTTPS contact URI');
        }

        return [
            'public_key' => $publicKey,
            'public_key_bytes' => $decodedPublicKey,
            'private_key' => $privateKey,
            'subject' => $subject,
        ];
    }

    private function dashboardUrl($role)
    {
        $paths = [
            'teacher' => '/teacher-dashboard',
            'school' => '/school-dashboard',
            'admin' => '/admin-dashboard',
            'police' => '/internal-admin-dashboard',
        ];
        return $paths[strtolower((string)$role)] ?? '/';
    }

    private function deliver($subscription, $json, array $configuration)
    {
        $endpoint = (string)$subscription->endpoint;
        if (!self::isSupportedEndpoint($endpoint)) {
            throw new RuntimeException('A stored push endpoint is not supported');
        }

        $clientPublicKey = self::decodeBase64Url((string)$subscription->p256dh);
        $authSecret = self::decodeBase64Url((string)$subscription->auth);
        if (!is_string($clientPublicKey) || strlen($clientPublicKey) !== 65 || $clientPublicKey[0] !== "\x04" || !is_string($authSecret) || strlen($authSecret) !== 16) {
            throw new RuntimeException('A stored push subscription has invalid encryption keys');
        }

        $clientPublicPem = $this->publicKeyPem($clientPublicKey);
        $clientKey = openssl_pkey_get_public($clientPublicPem);
        $serverKey = $this->createEphemeralKey();
        if ($clientKey === false || $serverKey === false) {
            throw new RuntimeException('Unable to initialize Web Push encryption keys');
        }

        $serverDetails = openssl_pkey_get_details($serverKey);
        $serverPublicKey = "\x04" . $serverDetails['ec']['x'] . $serverDetails['ec']['y'];
        $sharedSecret = openssl_pkey_derive($clientKey, $serverKey, 32);
        if (!is_string($sharedSecret) || strlen($sharedSecret) !== 32) {
            throw new RuntimeException('Unable to derive the Web Push shared secret');
        }

        $authPrk = hash_hmac('sha256', $sharedSecret, $authSecret, true);
        $keyInfo = "WebPush: info\0" . $clientPublicKey . $serverPublicKey;
        $ikm = $this->hkdfExpand($authPrk, $keyInfo, 32);
        $salt = random_bytes(16);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $contentKey = $this->hkdfExpand($prk, "Content-Encoding: aes128gcm\0", 16);
        $nonce = $this->hkdfExpand($prk, "Content-Encoding: nonce\0", 12);
        $tag = '';
        $ciphertext = openssl_encrypt($json . "\x02", 'aes-128-gcm', $contentKey, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            throw new RuntimeException('Unable to encrypt the Web Push payload');
        }

        $record = $salt . pack('N', 4096) . chr(strlen($serverPublicKey)) . $serverPublicKey . $ciphertext . $tag;
        $parts = parse_url($endpoint);
        $audience = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $token = $this->createVapidToken($audience, $configuration);

        $curl = curl_init($endpoint);
        if ($curl === false) {
            throw new RuntimeException('Unable to initialize the Web Push HTTP request');
        }

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $record,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Authorization: vapid t=' . $token . ', k=' . $configuration['public_key'],
                'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream',
                'TTL: 86400',
                'Urgency: normal',
            ],
        ]);
        $body = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($body === false) {
            $host = $parts['host'] ?? 'unknown push service';
            throw new RuntimeException('HTTP request to ' . $host . ' failed: ' . $curlError);
        }

        return [
            'status' => $status,
            'host' => $parts['host'] ?? 'unknown push service',
        ];
    }

    private function publicKeyPem($rawPublicKey)
    {
        $derPrefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        $der = $derPrefix . $rawPublicKey;
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private function createEphemeralKey()
    {
        $options = [
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];
        $configPath = trim((string)env('OPENSSL_CONF', getenv('OPENSSL_CONF') ?: ''));
        $phpDirectory = dirname(PHP_BINARY);
        $configCandidates = [
            $configPath,
            $phpDirectory . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf',
            $phpDirectory . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'openssl' . DIRECTORY_SEPARATOR . 'openssl.cnf',
            $phpDirectory . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'apache' . DIRECTORY_SEPARATOR . 'conf' . DIRECTORY_SEPARATOR . 'openssl.cnf',
        ];
        foreach ($configCandidates as $candidate) {
            if ($candidate !== '' && is_file($candidate)) {
                $options['config'] = $candidate;
                break;
            }
        }

        return openssl_pkey_new($options);
    }

    private function hkdfExpand($prk, $info, $length)
    {
        $output = '';
        $block = '';
        for ($counter = 1; strlen($output) < $length; $counter++) {
            $block = hash_hmac('sha256', $block . $info . chr($counter), $prk, true);
            $output .= $block;
        }
        return substr($output, 0, $length);
    }

    private function createVapidToken($audience, array $configuration)
    {
        $header = $this->base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = $this->base64UrlEncode(json_encode([
            'aud' => $audience,
            'exp' => time() + 43200,
            'sub' => $configuration['subject'],
        ], JSON_UNESCAPED_SLASHES));
        $unsignedToken = $header . '.' . $claims;
        if (!openssl_sign($unsignedToken, $derSignature, $configuration['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Unable to sign the Web Push authorization token');
        }
        return $unsignedToken . '.' . $this->base64UrlEncode($this->derSignatureToRaw($derSignature));
    }

    private function base64UrlEncode($value)
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function derSignatureToRaw($der)
    {
        $offset = 0;
        if (ord($der[$offset++]) !== 0x30) {
            throw new RuntimeException('Invalid ES256 signature');
        }
        $sequenceLength = $this->readDerLength($der, $offset);
        if ($sequenceLength !== strlen($der) - $offset) {
            throw new RuntimeException('Invalid ES256 signature length');
        }
        return $this->readDerInteger($der, $offset) . $this->readDerInteger($der, $offset);
    }

    private function readDerInteger($der, &$offset)
    {
        if (!isset($der[$offset]) || ord($der[$offset++]) !== 0x02) {
            throw new RuntimeException('Invalid ES256 signature integer');
        }
        $length = $this->readDerLength($der, $offset);
        $integer = substr($der, $offset, $length);
        $offset += $length;
        while (strlen($integer) > 32 && $integer[0] === "\x00") {
            $integer = substr($integer, 1);
        }
        if (strlen($integer) > 32 || $integer === '') {
            throw new RuntimeException('Invalid ES256 signature integer size');
        }
        return str_pad($integer, 32, "\x00", STR_PAD_LEFT);
    }

    private function readDerLength($der, &$offset)
    {
        if (!isset($der[$offset])) {
            throw new RuntimeException('Invalid DER length');
        }
        $length = ord($der[$offset++]);
        if (($length & 0x80) === 0) {
            return $length;
        }

        $bytes = $length & 0x7f;
        if ($bytes < 1 || $bytes > 2 || strlen($der) < $offset + $bytes) {
            throw new RuntimeException('Invalid DER length encoding');
        }
        $length = 0;
        for ($index = 0; $index < $bytes; $index++) {
            $length = ($length << 8) | ord($der[$offset++]);
        }
        return $length;
    }
}
?>

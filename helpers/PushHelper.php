<?php

declare(strict_types=1);

/**
 * PushHelper — sends Firebase Cloud Messaging (HTTP v1) notifications using a
 * service-account key. Pure PHP: it signs a JWT with the service account's
 * private key (RS256 via openssl), exchanges it for an OAuth access token, and
 * posts to the FCM v1 endpoint. Everything is best-effort — if the key file is
 * missing or anything fails, it quietly sends nothing (the app still works).
 *
 * The key path comes from Config('fcm.service_account'), defaulting to
 * storage/fcm-service-account.json (kept out of git and out of the web root).
 */
class PushHelper
{
    private static ?array $sa = null;          // [] means "looked, not found"
    private static ?string $accessToken = null;
    private static int $tokenExpiry = 0;

    private static function serviceAccount(): ?array
    {
        if (self::$sa !== null) return self::$sa ?: null;
        $path = (string) Config::get('fcm.service_account', ROOT_PATH . '/storage/fcm-service-account.json');
        if (!is_file($path)) { self::$sa = []; return null; }
        $json = json_decode((string) file_get_contents($path), true);
        self::$sa = (is_array($json) && isset($json['client_email'], $json['private_key'], $json['token_uri'], $json['project_id'])) ? $json : [];
        return self::$sa ?: null;
    }

    private static function b64url(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function accessToken(): ?string
    {
        if (self::$accessToken !== null && time() < self::$tokenExpiry - 60) return self::$accessToken;
        $sa = self::serviceAccount();
        if (!$sa) return null;

        $now    = time();
        $claims = [
            'iss'   => $sa['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud'   => $sa['token_uri'],
            'iat'   => $now,
            'exp'   => $now + 3600,
        ];
        $input = self::b64url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . self::b64url((string) json_encode($claims));
        $sig   = '';
        if (!openssl_sign($input, $sig, $sa['private_key'], OPENSSL_ALGO_SHA256)) return null;
        $jwt = $input . '.' . self::b64url($sig);

        $ch = curl_init($sa['token_uri']);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS     => http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]),
            CURLOPT_TIMEOUT        => 10,
        ]);
        $res  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = json_decode((string) $res, true);
        if ($code !== 200 || !isset($data['access_token'])) return null;

        self::$accessToken = (string) $data['access_token'];
        self::$tokenExpiry = $now + (int) ($data['expires_in'] ?? 3600);
        return self::$accessToken;
    }

    /**
     * Which devices announce a call-in. $rows = [['token'=>…, 'owner_type'=>'doctor'|'staff'], …]
     * for one clinic. Receptionist devices win; a clinic with none falls back to all its
     * devices. The device that pressed "Call in" is deliberately NOT excluded.
     */
    public static function callInTokens(array $rows): array
    {
        $staff = [];
        $all   = [];
        foreach ($rows as $r) {
            $all[] = (string) $r['token'];
            if (($r['owner_type'] ?? '') === 'staff') $staff[] = (string) $r['token'];
        }
        return array_values(array_unique($staff ?: $all));
    }

    /**
     * Send one notification (title/body) plus a data map to each token. Shows a
     * heads-up on the high-importance "call_in" channel. Returns #sent.
     */
    public static function sendToTokens(array $tokens, string $title, string $body, array $data = [], ?string $channel = 'call_in'): int
    {
        // $channel null = the phone's default channel (ordinary notification, no call-in heads-up).
        $note = ['sound' => 'default', 'default_sound' => true] + ($channel !== null ? ['channel_id' => $channel] : []);
        return self::deliver($tokens, static fn (string $t): array => [
            'message' => [
                'token'        => $t,
                'notification' => ['title' => $title, 'body' => $body],
                'data'         => array_map('strval', $data),
                'android'      => ['priority' => $channel !== null ? 'high' : 'normal', 'notification' => $note],
            ],
        ]);
    }

    /**
     * Send a SILENT (data-only) message to each token — no `notification` block,
     * so the OS shows nothing and the app handles it in code (foreground listener
     * or the background isolate). Used for the "force_logout" signal. High
     * priority so it is delivered promptly even when the app is backgrounded.
     * Returns #sent.
     */
    public static function sendDataToTokens(array $tokens, array $data, ?int $ttlSeconds = null): int
    {
        // A stale message is worse than none (e.g. an old "come in" announced minutes late),
        // so callers can cap how long FCM may hold it for an offline phone.
        $android = ['priority' => 'high'];
        if ($ttlSeconds !== null) $android['ttl'] = $ttlSeconds . 's';
        // Web app (m.prescriptionrx.in): the same message reaches a browser's push service, where
        // "Urgency: high" wakes a sleeping phone just like Android's high priority does.
        $webpush = ['headers' => ['Urgency' => 'high'] + ($ttlSeconds !== null ? ['TTL' => (string) $ttlSeconds] : [])];
        return self::deliver($tokens, static fn (string $t): array => [
            'message' => [
                'token'   => $t,
                'data'    => array_map('strval', $data),
                'android' => $android,
                'webpush' => $webpush,
            ],
        ]);
    }

    /**
     * Post one message per token (FCM v1), pruning tokens FCM reports as gone.
     * $build receives a token and returns the full message envelope. Returns #sent.
     */
    private static function deliver(array $tokens, callable $build): int
    {
        $tokens = array_values(array_unique(array_filter(array_map('strval', $tokens))));
        if (!$tokens) return 0;
        $sa     = self::serviceAccount();
        $access = self::accessToken();
        if (!$sa || !$access) return 0;

        $url  = 'https://fcm.googleapis.com/v1/projects/' . $sa['project_id'] . '/messages:send';
        $sent = 0;
        foreach ($tokens as $t) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $access, 'Content-Type: application/json'],
                CURLOPT_POSTFIELDS     => (string) json_encode($build($t)),
                CURLOPT_TIMEOUT        => 10,
            ]);
            $res  = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200) {
                $sent++;
            } elseif ($code === 404 || $code === 400) {
                $err    = json_decode((string) $res, true);
                $status = $err['error']['details'][0]['errorCode'] ?? ($err['error']['status'] ?? '');
                if (in_array($status, ['UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
                    Database::getInstance()->delete('device_tokens', 'token = :t', [':t' => $t]);
                }
            }
        }
        return $sent;
    }
}

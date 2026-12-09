<?php
declare(strict_types=1);

function dh_destination(string $provider, string $type, string $address): array
{
    if (strlen($address) > 20 || preg_match('/^-?[1-9]\d{0,18}$/D', $address) !== 1
        || !in_array($type, ['chat', 'user'], true) || !in_array($provider, ['telegram', 'max'], true)
        || ($provider === 'telegram' && $type !== 'chat') || ($type === 'user' && str_starts_with($address, '-'))) {
        throw new InvalidArgumentException('Укажите числовой ID чата или пользователя для выбранного бота.');
    }
    return [$type === 'user' ? 'user_id' : 'chat_id' => $address];
}

function dh_delivery_decision(int $status, bool $ok, int $retryAfter = 0): array
{
    if ($ok && $status >= 200 && $status < 300) {
        return ['state' => 'sent', 'detail' => 'Принято провайдером', 'delay' => 0];
    }
    $temporary = $status === 0 || $status === 408 || $status === 425 || $status === 429 || $status >= 500;
    return [
        'state' => $temporary ? 'retry' : 'failed',
        'detail' => $status > 0 ? 'Ответ провайдера HTTP ' . $status : 'Провайдер недоступен',
        'delay' => $temporary ? min(86400, max(60, $retryAfter)) : 0,
    ];
}

function dh_bot_token(string $provider, string $token): void
{
    $pattern = $provider === 'telegram' ? '/^\d+:[A-Za-z0-9_-]{20,200}$/D' : '/^[A-Za-z0-9_.:-]{16,350}$/D';
    if (!in_array($provider, ['telegram', 'max'], true) || preg_match($pattern, $token) !== 1) {
        throw new InvalidArgumentException('Формат токена не соответствует выбранному мессенджеру.');
    }
}

function dh_request(string $url, array $headers = [], ?string $body = null, array $options = []): array
{
    $data = (object) ['body' => '', 'retry' => 0];
    $curl = curl_init($url);
    $defaults = [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_USERAGENT => 'DigitalHealth/1 delivery',
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($data): int {
            if (strlen($data->body) + strlen($chunk) > 65536) {
                return 0;
            }
            $data->body .= $chunk;
            return strlen($chunk);
        },
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use ($data): int {
            if (preg_match('/^retry-after:\s*(\d{1,7})/i', $line, $m)) {
                $data->retry = (int) $m[1];
            }
            return strlen($line);
        },
    ];
    if ($body !== null) {
        $defaults[CURLOPT_POST] = true;
        $defaults[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($curl, $options + $defaults);
    $executed = curl_exec($curl);
    $status = $executed === false ? 0 : (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    return ['status' => $status, 'json' => dh_array($data->body), 'retry' => $data->retry];
}

function dh_bot_request(string $provider, string $token, ?array $destination = null, ?string $text = null, ?string $maxCa = null): array
{
    dh_bot_token($provider, $token);
    if ($provider === 'telegram') {
        $endpoint = 'https://api.telegram.org/bot' . $token . '/' . ($destination === null ? 'getMe' : 'sendMessage');
        $result = dh_request($endpoint, ['Content-Type: application/json'], $destination === null ? null
            : dh_json($destination + ['text' => mb_substr((string) $text, 0, 3950), 'link_preview_options' => ['is_disabled' => true]]));
        return dh_delivery_decision($result['status'], ($result['json']['ok'] ?? false) === true, (int) ($result['json']['parameters']['retry_after'] ?? $result['retry']));
    }
    $endpoint = 'https://platform-api2.max.ru/' . ($destination === null ? 'me' : 'messages?' . http_build_query($destination));
    $result = dh_request($endpoint, ['Authorization: ' . $token, 'Content-Type: application/json'], $destination === null ? null
        : dh_json(['text' => mb_substr((string) $text, 0, 3900), 'disable_link_preview' => true]), $maxCa ? [CURLOPT_CAINFO => $maxCa] : []);
    return dh_delivery_decision($result['status'], isset($result['json'][$destination === null ? 'user_id' : 'message']), $result['retry']);
}

function dh_base64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function dh_jwt(array $header, array $claims, string $privateKey): string
{
    $data = dh_base64url(dh_json($header)) . '.' . dh_base64url(dh_json($claims));
    if (!@openssl_sign($data, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Не удалось подписать запрос к push.');
    }
    if ($header['alg'] === 'ES256') {
        $lengthR = ord($signature[3]);
        $offsetS = 4 + $lengthR;
        $lengthS = ord($signature[$offsetS + 1]);
        $signature = str_pad(ltrim(substr($signature, 4, $lengthR), "\0"), 32, "\0", STR_PAD_LEFT) .
            str_pad(ltrim(substr($signature, $offsetS + 2, $lengthS), "\0"), 32, "\0", STR_PAD_LEFT);
    }
    return $data . '.' . dh_base64url($signature);
}

function dh_web_push_target(string $endpoint): array
{
    $target = dh_parse_url($endpoint);
    $host = $target['host'];
    $ok = in_array($host, ['fcm.googleapis.com', 'web.push.apple.com'], true);
    foreach (['.push.services.mozilla.com', '.push.apple.com', '.notify.windows.com'] as $suffix) {
        $ok = $ok || str_ends_with($host, $suffix);
    }
    if (!$ok || $target['scheme'] !== 'https' || $target['port'] !== 443) {
        throw new InvalidArgumentException('Адрес не относится к поддерживаемой службе Web Push.');
    }
    return $target;
}

function dh_push_options(string $platform, array $input): array
{
    if ($platform === 'web') {
        $endpoint = (string) ($input['endpoint'] ?? '');
        dh_web_push_target($endpoint);
        $keys = $input['keys'] ?? [];
        if (!is_array($keys) || preg_match('/^[A-Za-z0-9_-]{87}$/D', $keys['p256dh'] ?? '') !== 1
            || preg_match('/^[A-Za-z0-9_-]{22}$/D', $keys['auth'] ?? '') !== 1) {
            throw new InvalidArgumentException('Подписка Web Push повреждена.');
        }
        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => $keys['p256dh'], 'auth' => $keys['auth']]];
    }
    $token = (string) ($input['token'] ?? '');
    $pattern = match ($platform) {
        'fcm' => '/^[a-zA-Z0-9_.:-]{20,4096}$/D',
        'apns' => '/^(?:[a-fA-F0-9]{2}){16,256}$/D',
        default => '/(?!)^/',
    };
    if (preg_match($pattern, $token) !== 1) {
        throw new InvalidArgumentException('Служба или токен push указаны неверно.');
    }
    return ['token' => $token];
}

function dh_push(string $platform, array $subscription, array $settings, array $event): array
{
    $data = ['title' => 'Digital Health', 'body' => match ($event['category']) {
        'monitor' => 'Обновился статус мониторинга.',
        'payment' => 'Запланировано продление.',
        default => 'Локальное уведомление Digital Health.',
    }, 'event' => (string) $event['event_id']];
    if ($platform === 'web' && !empty($settings['vapid']) && class_exists(Minishlink\WebPush\WebPush::class)) {
        $pins = dh_curl_pins(dh_web_push_target($subscription['endpoint']));
        $client = new Minishlink\WebPush\WebPush(['VAPID' => $settings['vapid']], ['TTL' => 3600], 6, [
            'allow_redirects' => false,
            'connect_timeout' => 3,
            'curl' => [CURLOPT_RESOLVE => $pins, CURLOPT_PROXY => ''],
        ]);
        $report = $client->sendOneNotification(Minishlink\WebPush\Subscription::create($subscription), dh_json($data));
        return dh_delivery_decision($report->getResponse()?->getStatusCode() ?? 0, $report->isSuccess());
    }
    if ($platform === 'fcm' && !empty($settings['fcm'])) {
        $account = $settings['fcm'];
        static $access = [];
        $key = $account['client_email'];
        if (!isset($access[$key])) {
            $jwt = dh_jwt(['alg' => 'RS256', 'typ' => 'JWT'], [
                'iss' => $key, 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => time(), 'exp' => time() + 3300,
            ], $account['private_key']);
            $oauth = dh_request('https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt,
            ]));
            $access[$key] = $oauth['json']['access_token'] ?? null;
            if ($access[$key] === null) {
                return dh_delivery_decision($oauth['status'], false, $oauth['retry']);
            }
        }
        $sent = dh_request('https://fcm.googleapis.com/v1/projects/' . rawurlencode($account['project_id']) . '/messages:send',
            ['Content-Type: application/json', 'Authorization: Bearer ' . $access[$key]],
            dh_json(['message' => ['token' => $subscription['token'], 'notification' => ['title' => $data['title'], 'body' => $data['body']],
                'data' => ['event' => $data['event']], 'android' => ['priority' => 'HIGH', 'ttl' => '3600s']]]));
        return dh_delivery_decision($sent['status'], isset($sent['json']['name']), $sent['retry']);
    }
    if ($platform === 'apns' && !empty($settings['apns'])) {
        $account = $settings['apns'];
        $jwt = dh_jwt(['alg' => 'ES256', 'kid' => $account['key_id']], ['iss' => $account['team_id'], 'iat' => time()], $account['private_key']);
        $origin = empty($account['sandbox']) ? 'https://api.push.apple.com' : 'https://api.sandbox.push.apple.com';
        $sent = dh_request($origin . '/3/device/' . rawurlencode($subscription['token']),
            ['Content-Type: application/json', 'authorization: bearer ' . $jwt, 'apns-topic: ' . $account['bundle_id'],
                'apns-push-type: alert', 'apns-expiration: ' . (time() + 3600)],
            dh_json(['aps' => ['alert' => ['title' => $data['title'], 'body' => $data['body']], 'sound' => 'default'], 'event' => $data['event']]),
            [CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2_0]);
        return dh_delivery_decision($sent['status'], $sent['status'] === 200, $sent['retry']);
    }
    return ['state' => 'failed', 'detail' => 'Канал push не настроен', 'delay' => 0];
}

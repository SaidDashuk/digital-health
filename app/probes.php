<?php
declare(strict_types=1);

function dh_public_ip(string $address): bool
{
    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
        return false;
    }
    $binary = inet_pton($address);
    if (strlen($binary) === 4) {
        $parts = array_values(unpack('C4', $binary));
        return $parts[0] < 224 && !($parts[0] === 100 && $parts[1] >= 64 && $parts[1] < 128);
    }
    $first = unpack('n', $binary)[1];
    return $first >= 0x2000 && $first < 0x4000 && !in_array($first, [0x2002, 0x3fff], true);
}

function dh_hostname(string $host): string
{
    $host = strtolower(rtrim(trim($host, '[]'), '.'));
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        if (!dh_public_ip($host)) {
            throw new InvalidArgumentException('Разрешены только публичные сетевые адреса.');
        }
        return $host;
    }
    if (preg_match('/[^\x00-\x7F]/', $host)) {
        $host = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
    }
    if (!is_string($host) || strlen($host) > 253 || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host) !== 1
        || preg_match('/\.(?:local|localhost|internal|test|invalid|onion|lan|home|arpa)$/D', $host)) {
        throw new InvalidArgumentException('Укажите публичное доменное имя или IP.');
    }
    return $host;
}

function dh_parse_url(string $input): array
{
    if (strlen($input) > 2000 || preg_match('/[\x00-\x20\x7F\\\\]/', $input)) {
        throw new InvalidArgumentException('Проверьте адрес URL.');
    }
    $parts = parse_url($input);
    $scheme = strtolower($parts['scheme'] ?? '');
    if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        throw new InvalidArgumentException('Нужен адрес HTTP или HTTPS без учётных данных.');
    }
    $host = dh_hostname($parts['host']);
    $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    if ($port < 1 || $port > 65535) {
        throw new InvalidArgumentException('Недопустимый номер порта.');
    }
    $authority = str_contains($host, ':') ? '[' . $host . ']' : $host;
    if ($port !== ($scheme === 'https' ? 443 : 80)) {
        $authority .= ':' . $port;
    }
    $path = $parts['path'] ?? '/';
    $url = $scheme . '://' . $authority . ($path !== '' ? $path : '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    return compact('scheme', 'host', 'port', 'authority', 'url');
}

function dh_redirect_url(string $base, string $location): string
{
    $location = trim($location);
    if ($location === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $location)) {
        throw new InvalidArgumentException('Недопустимый адрес перенаправления.');
    }
    $origin = dh_parse_url($base);
    if (str_starts_with($location, '//')) {
        $location = $origin['scheme'] . ':' . $location;
    } elseif (!preg_match('/^[a-z][a-z0-9+.-]*:/i', $location)) {
        $basePath = parse_url($base, PHP_URL_PATH) ?: '/';
        if (str_starts_with($location, '?') || str_starts_with($location, '#')) {
            $location = $basePath . $location;
        } elseif (!str_starts_with($location, '/')) {
            $location = substr($basePath, 0, strrpos($basePath, '/') + 1) . $location;
        }
        $relative = parse_url($location);
        $segments = [];
        foreach (explode('/', substr($relative['path'] ?? '/', 1)) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        $location = $origin['scheme'] . '://' . $origin['authority'] . '/' . implode('/', $segments)
            . (isset($relative['query']) ? '?' . $relative['query'] : '');
    }
    $destination = dh_parse_url($location);
    if ($origin['scheme'] === 'https' && $destination['scheme'] !== 'https') {
        throw new InvalidArgumentException('Переход с HTTPS на HTTP остановлен.');
    }
    return $destination['url'];
}

function dh_resolve(string $host, int $depth = 0): array
{
    if ($depth > 5) {
        throw new RuntimeException('Слишком длинная цепочка DNS.');
    }
    $host = dh_hostname($host);
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return [$host];
    }
    $records = @dns_get_record($host . '.', DNS_A | DNS_AAAA | DNS_CNAME);
    $ips = [];
    $aliases = [];
    foreach ($records ?: [] as $record) {
        $ip = $record['ip'] ?? $record['ipv6'] ?? null;
        if ($ip !== null) {
            if (!dh_public_ip($ip)) {
                throw new RuntimeException('DNS вернул адрес закрытой сети.');
            }
            $ips[] = $ip;
        } elseif (isset($record['target'])) {
            $aliases[] = $record['target'];
        }
    }
    if ($ips === []) {
        foreach (array_slice(array_unique($aliases), 0, 3) as $alias) {
            $ips = array_merge($ips, dh_resolve($alias, $depth + 1));
        }
    }
    if ($ips === []) {
        throw new RuntimeException('DNS не вернул адрес сервиса.');
    }
    return array_values(array_unique($ips));
}

function dh_curl_pins(array $target): array
{
    if (filter_var($target['host'], FILTER_VALIDATE_IP) !== false) {
        return [];
    }
    $ips = array_slice(dh_resolve($target['host']), 0, 8);
    return [$target['host'] . ':' . $target['port'] . ':' . implode(',', array_map(static fn(string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $ips))];
}

function dh_http_round(array $urls, float $deadline): array
{
    $results = [];
    foreach (array_chunk($urls, 10, true) as $batch) {
        if (microtime(true) >= $deadline) {
            break;
        }
        $multi = curl_multi_init();
        $pending = [];
        try {
            foreach ($batch as $key => $url) {
                try {
                    $target = dh_parse_url($url);
                    $pin = dh_curl_pins($target);
                } catch (InvalidArgumentException | RuntimeException $error) {
                    $results[$key] = ['url' => $url, 'error' => $error->getMessage()];
                    continue;
                }
                $milliseconds = (int) min(5000, max(50, ($deadline - microtime(true)) * 1000));
                $data = (object) ['body' => '', 'location' => null, 'truncated' => false];
                $curl = curl_init($target['url']);
                curl_setopt_array($curl, [
                    CURLOPT_RESOLVE => $pin,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_PROXY => '',
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_CONNECTTIMEOUT_MS => min($milliseconds, 3000),
                    CURLOPT_TIMEOUT_MS => $milliseconds,
                    CURLOPT_CERTINFO => $target['scheme'] === 'https',
                    CURLOPT_USERAGENT => 'DigitalHealth/1 monitoring',
                    CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use ($data): int {
                        if (stripos($line, 'location:') === 0 && strlen($line) < 2100) {
                            $data->location = trim(substr($line, 9));
                        }
                        return strlen($line);
                    },
                    CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use ($data): int {
                        $remaining = 524_288 - strlen($data->body);
                        $data->body .= substr($bytes, 0, $remaining);
                        if (strlen($bytes) > $remaining) {
                            $data->truncated = true;
                            return 0;
                        }
                        return strlen($bytes);
                    },
                ]);
                curl_multi_add_handle($multi, $curl);
                $pending[spl_object_id($curl)] = [$curl, $key, $target['url'], $data];
            }
            do {
                $code = curl_multi_exec($multi, $running);
                while ($complete = curl_multi_info_read($multi)) {
                    [$curl, $key, $url, $data] = $pending[spl_object_id($complete['handle'])];
                    $codeHttp = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                    $cert = curl_getinfo($curl, CURLINFO_CERTINFO)[0]['Cert'] ?? null;
                    $expiry = $cert ? (@openssl_x509_parse($cert)['validTo_time_t'] ?? null) : null;
                    $errno = $complete['result'];
                    $results[$key] = [
                        'url' => $url, 'code' => $codeHttp, 'body' => $data->body, 'truncated' => $data->truncated,
                        'location' => $data->location, 'expiry' => $expiry,
                        'ms' => (int) round(curl_getinfo($curl, CURLINFO_TOTAL_TIME) * 1000),
                        'error' => $errno === CURLE_OK || ($data->truncated && $errno === CURLE_WRITE_ERROR && $codeHttp > 0)
                            ? null : match ($errno) {
                                CURLE_OPERATION_TIMEDOUT => 'Истекло время ожидания ответа.',
                                CURLE_PEER_FAILED_VERIFICATION, CURLE_SSL_CONNECT_ERROR => 'Соединение TLS не прошло проверку.',
                                default => 'HTTP-соединение не установлено. Код cURL ' . $errno . '.',
                            },
                    ];
                    curl_multi_remove_handle($multi, $curl);
                    unset($pending[spl_object_id($curl)]);
                }
                if ($running && $code === CURLM_OK && curl_multi_select($multi, 0.25) === -1) {
                    usleep(20_000);
                }
            } while ($running && $code === CURLM_OK);
        } finally {
            foreach ($pending as [$curl]) {
                curl_multi_remove_handle($multi, $curl);
            }
            curl_multi_close($multi);
        }
    }
    return $results;
}

function dh_http_many(array $specs, float $deadline): array
{
    $urls = array_column($specs, 'url', 'id');
    $times = $out = [];
    $follow = array_column($specs, 'follow', 'id');
    for ($hop = 0; $urls && $hop <= 5; $hop++) {
        $next = [];
        foreach (dh_http_round($urls, $deadline) as $id => $result) {
            $times[$id] = ($times[$id] ?? 0) + ($result['ms'] ?? 0);
            $result['ms'] = $times[$id];
            if (($result['error'] ?? null) === null && !empty($follow[$id]) && !empty($result['location'])
                && in_array($result['code'], [301, 302, 303, 307, 308], true)) {
                try {
                    if ($hop === 5) {
                        throw new InvalidArgumentException('Слишком много перенаправлений.');
                    }
                    $next[$id] = dh_redirect_url($result['url'], $result['location']);
                    continue;
                } catch (InvalidArgumentException $error) {
                    $result['error'] = $error->getMessage();
                }
            }
            $out[$id] = $result;
        }
        $urls = $next;
    }
    return $out;
}

function dh_http_checks(array $config, array $result): array
{
    $errors = $warnings = [];
    $unknown = false;
    if (!empty($result['error'])) {
        return ['errors' => [$result['error']], 'warnings' => [], 'unknown' => false];
    }
    if (isset($config['code']) && (int) $result['code'] !== (int) $config['code']) {
        $errors[] = 'HTTP ' . $result['code'] . ' вместо ' . $config['code'] . '.';
    }
    if (!empty($config['latency_ms']) && (int) $result['ms'] > (int) $config['latency_ms']) {
        $errors[] = 'Долгий ответ, ' . $result['ms'] . ' мс.';
    }
    if (!empty($config['final_url']) && $config['final_url'] !== $result['url']) {
        $errors[] = 'Конечный адрес отличается от ожидаемого.';
    }
    if (($config['expect_text'] ?? '') !== '' && !str_contains($result['body'], $config['expect_text'])) {
        if ($result['truncated']) {
            $unknown = true;
        } else {
            $errors[] = 'Ожидаемый текст отсутствует.';
        }
    }
    if (($config['absent_text'] ?? '') !== '') {
        if (str_contains($result['body'], $config['absent_text'])) {
            $errors[] = 'В ответе обнаружен запрещённый текст.';
        } elseif ($result['truncated']) {
            $unknown = true;
        }
    }
    if (($config['json_path'] ?? '') !== '') {
        $data = json_decode($result['body'], true);
        foreach (explode('.', $config['json_path']) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                $data = null;
                $missing = true;
                break;
            }
            $data = $data[$key];
        }
        if ($result['truncated']) {
            $unknown = true;
        } elseif (!empty($missing) || $data !== $config['json_expected']) {
            $errors[] = 'Ответ JSON отличается от ожидаемого.';
        }
    }
    if ($unknown) {
        $warnings[] = 'Тело ответа превышает 512 КиБ. Часть условий проверить не удалось.';
    }
    $days = (int) ($config['tls_days'] ?? 0);
    if ($days > 0) {
        if (empty($result['expiry'])) {
            $warnings[] = 'Срок сертификата определить не удалось.';
            $unknown = true;
        } elseif ((int) $result['expiry'] <= time() + $days * 86400) {
            $warnings[] = 'Сертификат действует до ' . gmdate('Y-m-d', $result['expiry']) . '.';
        }
    }
    return compact('errors', 'warnings', 'unknown');
}

function dh_tcp(string $host, int $port): bool
{
    $ip = dh_resolve($host)[0];
    $address = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    $socket = @stream_socket_client('tcp://' . $address . ':' . $port, $errno, $detail, 2);
    if ($socket === false) {
        return false;
    }
    fclose($socket);
    return true;
}

function dh_dns(string $host, string $type, string $expected): bool
{
    $types = ['A' => DNS_A, 'AAAA' => DNS_AAAA, 'CNAME' => DNS_CNAME, 'MX' => DNS_MX, 'NS' => DNS_NS, 'TXT' => DNS_TXT];
    $records = @dns_get_record(dh_hostname($host) . '.', $types[$type] ?? DNS_A);
    foreach ($records ?: [] as $record) {
        if (($record['type'] ?? '') !== $type) {
            continue;
        }
        $value = $record['ip'] ?? $record['ipv6'] ?? $record['txt'] ?? $record['target'] ?? '';
        if ($expected === '' || ($type === 'TXT' ? $value === $expected : strcasecmp(rtrim($value, '.'), rtrim($expected, '.')) === 0)) {
            return true;
        }
    }
    return false;
}

function dh_domain_expiry(PDO $db, string $domain): ?string
{
    $value = dh_cache_get($db, 'domain:' . hash('sha256', $domain), 21600, static function () use ($db, $domain): array {
        $zone = substr($domain, strrpos($domain, '.') + 1);
        if (in_array($zone, ['ru', 'xn--p1ai'], true)) {
            $ip = dh_resolve('whois.tcinet.ru')[0];
            $host = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            $socket = @stream_socket_client('tcp://' . $host . ':43', $errno, $error, 3);
            if (!$socket) {
                return [];
            }
            try {
                stream_set_timeout($socket, 3);
                fwrite($socket, $domain . "\r\n");
                $text = stream_get_contents($socket, 24576);
            } finally {
                fclose($socket);
            }
            return is_string($text) && preg_match('/^paid-till:\s+(\d{4}-\d{2}-\d{2})/im', $text, $m) ? ['date' => $m[1]] : [];
        }
        $iana = dh_cache_get($db, 'iana:rdap', 86400, static function (): array {
            $result = dh_http_many([['id' => 0, 'url' => 'https://data.iana.org/rdap/dns.json', 'follow' => true]], microtime(true) + 6)[0] ?? [];
            return (($result['code'] ?? 0) === 200 && empty($result['error'])) ? dh_array($result['body']) : [];
        });
        foreach ($iana['services'] ?? [] as [$zones, $urls]) {
            if (!in_array($zone, $zones, true)) {
                continue;
            }
            foreach (array_slice($urls, 0, 2) as $base) {
                if (!str_starts_with($base, 'https://')) {
                    continue;
                }
                $result = dh_http_many([['id' => 0, 'url' => rtrim($base, '/') . '/domain/' . rawurlencode($domain), 'follow' => true]], microtime(true) + 6)[0] ?? [];
                if (($result['code'] ?? 0) !== 200 || !empty($result['error'])) {
                    continue;
                }
                foreach (dh_array($result['body'])['events'] ?? [] as $event) {
                    $date = substr($event['eventDate'] ?? '', 0, 10);
                    if (($event['eventAction'] ?? '') === 'expiration' && dh_valid_date($date)) {
                        return ['date' => $date];
                    }
                }
            }
            break;
        }
        return [];
    });
    return $value['date'] ?? null;
}

function dh_probe(PDO $db, array $service, array $cfg, ?array $http): array
{
    $report = dh_signal_checks($cfg, isset($service['last_signal_at']) ? (int) $service['last_signal_at'] : null, dh_array($service['metrics']), time());
    $merge = static function (array $other) use (&$report): void {
        $report['errors'] = array_merge($report['errors'], $other['errors']);
        $report['warnings'] = array_merge($report['warnings'], $other['warnings']);
        $report['unknown'] = $report['unknown'] || $other['unknown'];
    };
    if ($http !== null) {
        $merge(dh_http_checks($cfg, $http));
        $report['latency_ms'] = !empty($http['code']) ? ($http['ms'] ?? null) : null;
        $report['http_code'] = $http['code'] ?? null;
        if (!empty($cfg['tls_days']) && !empty($http['expiry'])) {
            $report['tls_until'] = (int) $http['expiry'];
        }
    }
    try {
        if (!empty($cfg['dns_name']) && !dh_dns($cfg['dns_name'], $cfg['dns_type'], $cfg['dns_value'])) {
            $report['errors'][] = 'Ожидаемая DNS-запись отсутствует.';
        }
        if (!empty($cfg['tcp_host']) && !dh_tcp($cfg['tcp_host'], $cfg['tcp_port'])) {
            $report['errors'][] = 'Настроенный TCP-порт недоступен.';
        }
    } catch (RuntimeException | InvalidArgumentException $error) {
        $report['errors'][] = $error->getMessage();
    }
    if (!empty($cfg['domain'])) {
        try {
            $expiry = dh_domain_expiry($db, $cfg['domain']);
        } catch (RuntimeException | InvalidArgumentException) {
            $expiry = null;
        }
        if ($expiry === null) {
            $report['warnings'][] = 'У реестра не удалось получить дату продления домена.';
            $report['unknown'] = true;
        } elseif ($expiry <= gmdate('Y-m-d', time() + $cfg['domain_days'] * 86400)) {
            $report['warnings'][] = 'Регистрация домена оплачена до ' . $expiry . '.';
        }
        $report['domain_expiry'] = $expiry;
    }
    $report['verdict'] = $report['errors'] ? 'fail' : ($report['unknown'] ? 'unknown' : 'ok');
    return $report;
}

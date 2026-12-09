<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$path = $argv[1] ?? '';
if ($path === '' || !is_file($path)) {
    fwrite(STDERR, "Usage: php agent.php /path/to/private-agent.json\n");
    exit(1);
}
$raw = file_get_contents($path);
$settings = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($settings)) {
    fwrite(STDERR, "Invalid private settings.\n");
    exit(1);
}
$url = parse_url($settings['server'] ?? '');
$token = getenv('DH_AGENT_TOKEN') ?: ($settings['token'] ?? '');
if (($url['scheme'] ?? '') !== 'https' || empty($url['host']) || isset($url['user'], $url['pass']) || isset($url['user']) ||
    isset($url['query']) || isset($url['fragment']) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
    fwrite(STDERR, "Set the HTTPS installation URL and agent token.\n");
    exit(1);
}
$metrics = ['scope' => 'process'];
$account = $settings['account_memory'] ?? null;
if (is_array($account) && is_string($account['used_bytes_file'] ?? null) && is_string($account['limit_bytes_file'] ?? null)) {
    $used = trim((string) @file_get_contents($account['used_bytes_file'], length: 64));
    $limit = trim((string) @file_get_contents($account['limit_bytes_file'], length: 64));
    if (ctype_digit($used) && ctype_digit($limit) && (float) $limit > 0 && (float) $limit < 1e16) {
        $metrics = ['scope' => 'account', 'memory' => min(100.0, 100.0 * (float) $used / (float) $limit)];
    }
}
if (!isset($metrics['memory'])) {
    $limit = ini_parse_quantity((string) ini_get('memory_limit'));
    if ($limit > 0) {
        $metrics['memory'] = min(100.0, 100.0 * memory_get_peak_usage(true) / $limit);
    }
}
$handle = curl_init(rtrim($settings['server'], '/') . '/index.php?api=v1/signal');
curl_setopt_array($handle, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
    CURLOPT_POSTFIELDS => json_encode(['metrics' => $metrics], JSON_THROW_ON_ERROR),
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT => 6,
]);
curl_exec($handle);
$status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
if ($status !== 200) {
    fwrite(STDERR, 'Signal rejected (HTTP ' . $status . ").\n");
    exit(1);
}
echo "Signal delivered.\n";

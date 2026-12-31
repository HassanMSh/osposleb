<?php

// Optional request probe. It is mounted only for explicit --probe runs.
if (empty($_SERVER['HTTP_X_PERF_ID'])) {
    return;
}

$perf_started = microtime(true);
register_shutdown_function(static function () use ($perf_started): void {
    $record = json_encode([
        'at'         => gmdate('c'),
        'request_id' => $_SERVER['HTTP_X_PERF_ID'] ?? null,
        'path'       => parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH),
        'seconds'    => microtime(true) - $perf_started,
        'peak_bytes' => memory_get_peak_usage(true),
        'status'     => http_response_code(),
    ], JSON_UNESCAPED_SLASHES) . "\n";
    file_put_contents('/tmp/perf-probe.jsonl', $record, FILE_APPEND | LOCK_EX);
});

<?php
declare(strict_types=1);

date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Asia/Jakarta');

function normalize_config_value(mixed $value): ?string
{
    if (!is_scalar($value)) {
        return null;
    }

    $value = trim((string) $value);
    if (strlen($value) >= 2
        && (($value[0] === '"' && $value[-1] === '"') || ($value[0] === "'" && $value[-1] === "'"))
    ) {
        $value = trim(substr($value, 1, -1));
    }

    return $value === '' ? null : $value;
}

function env_value(string $key, mixed $default = null): mixed
{
    $candidates = [
        getenv($key),
        $_ENV[$key] ?? null,
        $_SERVER[$key] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $value = normalize_config_value($candidate);
        if ($value !== null) {
            return $value;
        }
    }

    return $default;
}

function env_source(string $key): string
{
    $dotenvKeys = $GLOBALS['APP_DOTENV_KEYS'] ?? [];
    $candidates = [
        'getenv()' => getenv($key),
        '$_ENV' => $_ENV[$key] ?? null,
        '$_SERVER' => $_SERVER[$key] ?? null,
    ];

    foreach ($candidates as $source => $candidate) {
        if (normalize_config_value($candidate) !== null) {
            return isset($dotenvKeys[$key]) ? '.env' : $source;
        }
    }

    return 'missing';
}

function config_value_is_placeholder(string $value): bool
{
    $value = strtolower(trim($value));
    return $value === ''
        || in_array($value, [
            'your-omniroute-api-key',
            'your-api-key',
            'your-model-id',
            'isi_api_key_dari_dashboard_omniroute',
            'isi_model_id_yang_tersedia_di_akun',
            'placeholder',
            'changeme',
            'change-me',
            'replace-me',
            'dummy',
        ], true)
        || preg_match('/^<[^<>]+>$/', $value) === 1;
}

function ai_config_status(): array
{
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('Status konfigurasi AI hanya tersedia dari CLI.');
    }

    $apiKey = normalize_config_value(env_value('OMNIROUTE_API_KEY'));
    $model = normalize_config_value(env_value('OMNIROUTE_MODEL'));

    return [
        'has_key' => $apiKey !== null && !config_value_is_placeholder($apiKey),
        'key_length' => strlen($apiKey ?? ''),
        'key_source' => env_source('OMNIROUTE_API_KEY'),
        'has_model' => $model !== null && !config_value_is_placeholder($model),
        'model_length' => strlen($model ?? ''),
        'model_source' => env_source('OMNIROUTE_MODEL'),
    ];
}

function load_dotenv(string $path): void
{
    if (!is_file($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = normalize_config_value($value) ?? '';
        if ($key === '' || env_value($key) !== null) {
            continue;
        }
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
        $GLOBALS['APP_DOTENV_KEYS'][$key] = true;
    }
}

load_dotenv(__DIR__ . '/.env');

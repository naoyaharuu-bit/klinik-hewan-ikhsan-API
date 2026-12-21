<?php
declare(strict_types=1);

function json_response(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function read_json_body(): array
{
    $body = file_get_contents('php://input');
    if ($body === false || trim($body) === '') {
        return [];
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new InvalidArgumentException('Format JSON tidak valid.');
    }
    return $data;
}

function require_text(array $data, string $key, int $max = 255): string
{
    $value = trim((string) ($data[$key] ?? ''));
    if ($value === '') {
        throw new InvalidArgumentException("{$key} wajib diisi.");
    }
    if (mb_strlen($value) > $max) {
        throw new InvalidArgumentException("{$key} terlalu panjang.");
    }
    return $value;
}

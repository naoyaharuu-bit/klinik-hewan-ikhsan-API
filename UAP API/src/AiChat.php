<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

final class AiChat
{
    private const DEFAULT_ENDPOINT = 'https://omni.ib-center.com/v1/chat/completions';

    public static function reply(string $message): string
    {
        $apiKey = trim((string) env_value('OMNIROUTE_API_KEY', ''));
        $model = trim((string) env_value('OMNIROUTE_MODEL', ''));
        if (config_value_is_placeholder($apiKey) || config_value_is_placeholder($model)) {
            self::logFailure('configuration_missing');
            return self::fallbackReply($message);
        }

        $configuredUrl = trim((string) env_value('OMNIROUTE_API_URL', ''));
        $endpoint = self::normalizeEndpoint($configuredUrl !== '' ? $configuredUrl : self::DEFAULT_ENDPOINT);
        if ($endpoint === null) {
            self::logFailure('invalid_endpoint');
            return self::fallbackReply($message);
        }
        if (!function_exists('curl_init')) {
            self::logFailure('curl_unavailable');
            return self::fallbackReply($message);
        }

        $payload = [
            'model' => $model,
            'temperature' => 0.4,
            'messages' => [
                [
                    'role' => 'system',
                    'content' => 'Anda adalah Asisten Virtual untuk Sistem Klinik Hewan. Bantu pengguna dengan ramah, singkat, dan jelas dalam Bahasa Indonesia mengenai layanan klinik, jadwal, panduan awal keluhan hewan, serta alur pendaftaran dan antrean. Jangan menjawab topik di luar konteks tersebut; arahkan kembali dengan sopan. Jangan membuat diagnosis medis pasti atau meresepkan obat maupun dosis. Untuk kondisi darurat seperti sesak napas, pendarahan hebat, patah tulang, kejang, atau keracunan, sarankan pengguna segera mendaftarkan pasien dengan urgensi Darurat atau langsung menuju klinik. Batasi jawaban maksimal 3–4 kalimat kecuali pengguna meminta langkah detail. Jangan mengarang jam operasional, biaya, atau kebijakan yang tidak diberikan; arahkan pertanyaan detail tersebut kepada staf. Tegaskan bahwa informasi gejala bukan pengganti pemeriksaan dokter hewan.',
                ],
                ['role' => 'user', 'content' => $message],
            ],
        ];

        try {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            self::logFailure('request_encoding_failed');
            return self::fallbackReply($message);
        }

        $handle = curl_init($endpoint);
        if ($handle === false) {
            self::logFailure('curl_init_failed');
            return self::fallbackReply($message);
        }

        $configuredCaBundle = trim((string) env_value('OMNIROUTE_CA_BUNDLE', ''));
        if ($configuredCaBundle !== '' && (!is_file($configuredCaBundle) || !is_readable($configuredCaBundle))) {
            curl_close($handle);
            self::logFailure('invalid_ca_bundle');
            return self::fallbackReply($message);
        }

        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $apiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($configuredCaBundle !== '') {
            $options[CURLOPT_CAINFO] = $configuredCaBundle;
        }

        if (!curl_setopt_array($handle, $options)) {
            curl_close($handle);
            self::logFailure('curl_setup_failed');
            return self::fallbackReply($message);
        }

        $raw = curl_exec($handle);
        $curlErrno = curl_errno($handle);
        $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if ($curlErrno !== 0 || !is_string($raw) || $httpCode < 200 || $httpCode >= 300) {
            self::logFailure($curlErrno === 28 ? 'request_timeout' : 'upstream_request_failed');
            return self::fallbackReply($message);
        }

        $response = json_decode($raw, true);
        $content = is_array($response)
            ? ($response['choices'][0]['message']['content'] ?? null)
            : null;
        if (is_array($content)) {
            $parts = [];
            foreach ($content as $part) {
                if (is_string($part)) {
                    $parts[] = $part;
                } elseif (is_array($part) && is_string($part['text'] ?? null)) {
                    $parts[] = $part['text'];
                }
            }
            $content = implode("\n", $parts);
        }

        if (!is_string($content) || trim($content) === '') {
            self::logFailure('invalid_response');
            return self::fallbackReply($message);
        }

        $reply = trim($content);
        if (mb_strlen($reply, 'UTF-8') > 1200) {
            $reply = mb_substr($reply, 0, 1200, 'UTF-8');
        }
        return $reply;
    }

    private static function fallbackReply(string $message): string
    {
        $text = mb_strtolower($message, 'UTF-8');

        if (preg_match('/\b(tetabrak|ketabrak|tertabrak|tabrak|patah|luka|pendarahan|berdarah|kejang|sesak|keracunan|pingsan|tidak sadar)\b/u', $text) === 1) {
            return 'Keluhan ini perlu ditangani segera. Buka menu Pendaftaran, daftarkan pasien, lalu pilih urgensi Darurat; jika kondisinya berat, langsung menuju klinik.';
        }

        if (preg_match('/\b(muntah|diare|mencret)\b/u', $text) === 1) {
            return 'Pantau tanda dehidrasi seperti lemas atau gusi kering dan pastikan hewan mendapat air minum. Segera bawa ke klinik jika muntah atau diare berulang maupun disertai darah.';
        }

        if (preg_match('/\b(flu|pilek|bersin|batuk)\b/u', $text) === 1) {
            return 'Flu, pilek, bersin, atau batuk dapat disebabkan infeksi ringan, perubahan cuaca, debu, atau alergi. Jaga hewan tetap hangat dan pastikan minum cukup; periksakan ke dokter hewan jika nafsu makan menurun atau muncul sesak napas.';
        }

        if (preg_match('/\b(demam|lemas|tidak mau makan|nafsu makan menurun)\b/u', $text) === 1) {
            return 'Pantau kondisi dan perilaku hewan, lalu jadwalkan pemeriksaan dokter hewan, terutama jika keluhan menetap atau memburuk. Informasi ini bukan pengganti pemeriksaan dokter.';
        }

        if (preg_match('/\b(daftar|pendaftaran|antrean|antrian|jadwal|jam buka)\b/u', $text) === 1) {
            return 'Untuk mendaftar, buka menu Pendaftaran dan isi data pemilik, hewan, serta keluhannya. Pantau giliran melalui menu Antrean Aktif. Informasi jadwal atau jam buka tidak tercantum di aplikasi ini; silakan tanyakan kepada staf klinik.';
        }

        return 'Maaf, saya hanya dapat membantu seputar kesehatan awal hewan, layanan klinik, dan pendaftaran. Silakan tanyakan keluhan hewan atau alur pendaftaran kepada saya.';
    }

    private static function normalizeEndpoint(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['https', 'http'], true)
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return null;
        }

        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        if ($path === '') {
            $path = '/v1/chat/completions';
        } elseif (preg_match('#/v1$#i', $path) === 1) {
            $path .= '/chat/completions';
        } elseif (preg_match('#/v1/chat/completions$#i', $path) !== 1) {
            return null;
        }

        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        return strtolower((string) $parts['scheme']) . '://' . $host . $port . $path . $query;
    }

    private static function logFailure(string $reason): void
    {
        error_log('[chat-ai] ' . $reason);
    }
}

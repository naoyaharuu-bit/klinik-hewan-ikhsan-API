<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

final class AiTriage
{
    private const DEFAULT_ENDPOINT = 'https://omni.ib-center.com/v1/chat/completions';
    private const MAX_SUMMARY_LENGTH = 500;
    private const FALLBACK_SUMMARY_LENGTH = 240;

    public static function analyze(string $complaint): array
    {
        $normalized = self::normalizeComplaint($complaint);
        $effectiveComplaint = $normalized['normalized_text'] !== '' ? $normalized['normalized_text'] : trim($complaint);

        $apiKey = trim((string) env_value('OMNIROUTE_API_KEY', ''));
        $model = trim((string) env_value('OMNIROUTE_MODEL', ''));
        $configuredUrl = trim((string) env_value('OMNIROUTE_API_URL', ''));
        $apiUrl = $configuredUrl !== '' ? $configuredUrl : self::DEFAULT_ENDPOINT;

        $missing = [];
        if (self::isPlaceholder($apiKey)) {
            $missing[] = 'OMNIROUTE_API_KEY';
        }
        if (self::isPlaceholder($model)) {
            $missing[] = 'OMNIROUTE_MODEL';
        }

        if ($missing !== []) {
            $message = 'Konfigurasi AI belum lengkap. Hasil lokal digunakan; pendaftaran antrean tetap tersedia.';
            $logMessage = 'Konfigurasi AI belum diisi (' . implode(' dan ', $missing) . ' kosong atau masih placeholder).';
            self::logFailure('configuration_missing', $logMessage);
            return self::fallback($complaint, $normalized, 'configuration_missing', $message);
        }

        $endpoint = self::normalizeEndpoint($apiUrl);
        if ($endpoint === null) {
            $message = 'OMNIROUTE_API_URL tidak valid. Gunakan endpoint OpenAI-compatible yang berakhir dengan /v1/chat/completions.';
            self::logFailure('invalid_endpoint', $message);
            return self::fallback($complaint, $normalized, 'invalid_endpoint', $message);
        }

        if (!function_exists('curl_init')) {
            $message = 'Ekstensi cURL PHP belum aktif. Aktifkan extension=curl pada konfigurasi PHP/XAMPP lalu restart Apache.';
            self::logFailure('curl_unavailable', $message);
            return self::fallback($complaint, $normalized, 'curl_unavailable', $message);
        }

        $remote = self::callRemote($endpoint, $apiKey, $model, $complaint, $effectiveComplaint, $normalized);
        if (!$remote['ok']) {
            self::logFailure(
                $remote['reason'],
                $remote['message'],
                $remote['details'],
                $remote['diagnostics'] ?? []
            );
            return self::fallback(
                $complaint,
                $normalized,
                $remote['reason'],
                $remote['message'],
                $remote['details'],
                $remote['diagnostics'] ?? []
            );
        }

        $combined = $complaint . ' ' . $effectiveComplaint;
        $decision = self::resolveUrgency($combined, $remote['triage']['urgency'], false);
        $finalUrgency = $decision['urgency'];
        $cdss = self::buildCdssMeta(
            $combined,
            $finalUrgency,
            $normalized,
            $decision['rationale'],
            $decision
        );

        return [
            'summary' => $remote['triage']['summary'],
            'urgency' => $finalUrgency,
            'source' => 'ai',
            'fallback' => false,
            'reason' => null,
            'message' => 'Ringkasan dan urgensi merupakan usulan pendukung keputusan klinis (CDSS), bukan diagnosis final.',
            'details' => null,
            'diagnostics' => array_merge($remote['diagnostics'], [
                'urgency_source' => $decision['urgency_source'],
                'matched_triggers' => $decision['matched_triggers'],
                'missing_info' => $decision['missing_info'],
                'cdss' => $cdss,
            ]),
        ];
    }

    private static function callRemote(
        string $apiUrl,
        string $apiKey,
        string $model,
        string $rawComplaint,
        string $normalizedComplaint,
        array $normalizedMeta
    ): array {
        $caBundle = trim((string) env_value('OMNIROUTE_CA_BUNDLE', ''));
        if ($caBundle !== '' && (!is_file($caBundle) || !is_readable($caBundle))) {
            return self::remoteFailure(
                'invalid_ca_bundle',
                'OMNIROUTE_CA_BUNDLE tidak menunjuk ke berkas sertifikat CA yang dapat dibaca.'
            );
        }

        $systemPrompt = implode(' ', [
            'Anda adalah konsultan pendukung keputusan klinis (CDSS) kedokteran hewan berstandar praktik global.',
            'Tangkap maksud klinis walau input multibahasa, code-switching, typo, singkatan, atau sangat rancu, tanpa mengada-ada.',
            'Terapkan urutan berpikir dokter hewan senior: ABCDE/red flags -> signalment (umur tahun/bulan, spesies) -> DDx per sistem organ -> zoonosis/isolasi -> workup awal.',
            'Nilai kejadian mekanis/fisik secara umum berdasarkan tanda klinis, energi yang benar-benar disebut, dan kelengkapan informasi; kata kerja benturan/jatuh saja maupun nama benda saja tidak menentukan urgensi.',
            'Darurat hanya bila ada red flags objektif (gangguan napas, perdarahan aktif, penurunan kesadaran, kejang, tidak mampu menumpu, nyeri hebat, sianosis/gusi pucat, darah pada muntah/feses, deformitas/fraktur terbuka) atau mekanisme berenergi tinggi yang jelas dari keterangan eksplisit. Jangan menyimpulkan energi tinggi dari benda/jenis kontak yang tidak menjelaskan kekuatan atau kecepatan.',
            'Sedang bila ada gangguan fungsi atau keluhan ringan-menengah, atau risiko tersembunyi yang relevan belum dapat dinilai dari keterangan yang kurang lengkap. Gunakan observasi dan klarifikasi anamnesis terjadwal; sebutkan singkat informasi yang belum diketahui.',
            'Rendah bila tidak ada tanda bahaya atau keluhan yang dilaporkan dan informasi yang ada tidak menunjukkan mekanisme berenergi tinggi. Arahkan pada observasi rutin, kenyamanan/aktivitas dasar, dan pemantauan perubahan; jangan menaikkan urgensi hanya karena kata kerja fisik.',
            'Ringkas hanya fakta yang ada dalam input. Jangan mengarang benda, cedera, kecepatan, ketinggian, atau keadaan normal. Bila informasi kurang, tanyakan kesadaran, napas, perdarahan, kemampuan bergerak, dan waktu mulai.',
            'Jika usia atau spesies rentan disebutkan, tambahkan catatan kehati-hatian tanpa membuat diagnosis.',
            'Jangan membuat klaim diagnosis final dan beri label bahwa ini usulan CDSS.',
            'Jawab HANYA JSON valid dengan properti summary dan urgency. Nilai urgency harus salah satu dari rendah, sedang, darurat.',
        ]);

        $userPrompt = "Input asli: {$rawComplaint}\nInput ternormalisasi: {$normalizedComplaint}\nSinyal numerik: "
            . json_encode($normalizedMeta['extracted_numbers'], JSON_UNESCAPED_UNICODE);

        $payload = [
            'model' => $model,
            'temperature' => 0,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];

        try {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return self::remoteFailure('request_encoding_failed', 'Permintaan AI tidak dapat diserialisasi sebagai JSON.');
        }

        $handle = curl_init($apiUrl);
        if ($handle === false) {
            return self::remoteFailure('curl_init_failed', 'PHP cURL tidak dapat memulai permintaan ke OmniRoute.');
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
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($caBundle !== '') {
            $options[CURLOPT_CAINFO] = $caBundle;
        }

        if (!curl_setopt_array($handle, $options)) {
            curl_close($handle);
            return self::remoteFailure('curl_setup_failed', 'Opsi koneksi cURL tidak dapat diterapkan.');
        }

        $raw = curl_exec($handle);
        $curlErrno = curl_errno($handle);
        $curlError = curl_error($handle);
        $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if ($curlErrno !== 0 || !is_string($raw)) {
            $safeError = self::sanitizeDetail($curlError, $apiKey);
            $isCertificateError = $curlErrno === 60
                || stripos($curlError, 'SSL certificate') !== false
                || stripos($curlError, 'certificate verify') !== false;
            if ($isCertificateError) {
                return self::remoteFailure(
                    'ssl_certificate_error',
                    'Verifikasi sertifikat SSL gagal. Perbarui CA bundle PHP/cURL atau atur OMNIROUTE_CA_BUNDLE; verifikasi SSL tidak dimatikan.',
                    $safeError,
                    ['curl_errno' => $curlErrno, 'curl_error' => $safeError, 'http_status' => $httpCode ?: null]
                );
            }

            return self::remoteFailure(
                $curlErrno === 28 ? 'request_timeout' : 'curl_error',
                $curlErrno === 28
                    ? 'Permintaan ke OmniRoute timeout setelah 15 detik.'
                    : 'Koneksi cURL ke OmniRoute gagal (cURL error ' . $curlErrno . ').',
                $safeError,
                ['curl_errno' => $curlErrno, 'curl_error' => $safeError, 'http_status' => $httpCode ?: null]
            );
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $bodyDetail = self::sanitizeDetail($raw, $apiKey);
            return self::remoteFailure(
                'http_error',
                self::httpErrorMessage($httpCode),
                'HTTP ' . $httpCode . ($bodyDetail !== null ? ': ' . $bodyDetail : ''),
                ['http_status' => $httpCode]
            );
        }

        $response = json_decode($raw, true);
        if (!is_array($response)) {
            return self::remoteFailure(
                'invalid_response_json',
                'OmniRoute mengembalikan respons sukses dengan format JSON yang tidak valid.',
                self::sanitizeDetail($raw, $apiKey),
                ['http_status' => $httpCode]
            );
        }

        if (isset($response['error'])) {
            $upstreamError = self::extractErrorMessage($response) ?? 'OmniRoute mengembalikan objek error.';
            return self::remoteFailure(
                'upstream_error',
                'OmniRoute mengembalikan error meskipun status HTTP sukses.',
                self::sanitizeDetail($upstreamError, $apiKey),
                ['http_status' => $httpCode]
            );
        }

        $content = $response['choices'][0]['message']['content'] ?? $response['output_text'] ?? null;
        if (is_array($content)) {
            $content = self::joinContentParts($content);
        }
        if (!is_string($content) || trim($content) === '') {
            return self::remoteFailure(
                'missing_response_content',
                'Respons OmniRoute tidak berisi choices[0].message.content yang dapat dibaca.',
                self::sanitizeDetail($raw, $apiKey),
                ['http_status' => $httpCode]
            );
        }

        $parsed = self::parseJsonObject($content);
        if ($parsed === null) {
            return self::remoteFailure(
                'invalid_triage_json',
                'Isi jawaban AI tidak berisi JSON triage yang valid.',
                self::sanitizeDetail($content, $apiKey),
                ['http_status' => $httpCode]
            );
        }

        $summary = self::cleanSummary($parsed['summary'] ?? null, self::MAX_SUMMARY_LENGTH);
        $urgency = self::normalizeUrgency($parsed['urgency'] ?? null);
        if ($summary === '' || $urgency === null) {
            return self::remoteFailure(
                'invalid_triage_fields',
                'JSON AI harus memuat summary yang tidak kosong dan urgency rendah, sedang, atau darurat.',
                self::sanitizeDetail($content, $apiKey),
                ['http_status' => $httpCode]
            );
        }

        return [
            'ok' => true,
            'triage' => ['summary' => $summary, 'urgency' => $urgency],
            'diagnostics' => ['http_status' => $httpCode, 'curl_errno' => 0, 'curl_error' => null],
        ];
    }

    private static function normalizeComplaint(string $complaint): array
    {
        $raw = trim($complaint);
        $text = mb_strtolower($raw, 'UTF-8');

        $extractedNumbers = [];
        if (preg_match_all('/\b\d+(?:[.,]\d+)?\s*(?:th|tahun|yrs?|years?|bln|bulan|mos?|months?|hari|days?|jam|hrs?|hours?|m|meter|lantai|floor|kg)\b/iu', $text, $m)) {
            $extractedNumbers = array_values(array_unique($m[0]));
        }

        $text = preg_replace('/[^\p{L}\p{N}\s.,\/-]/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);

        $map = [
            '/\b(kcg|kucingnya|meong|cat)\b/u' => 'kucing',
            '/\b(ajg|anjingnya|dog|puppy)\b/u' => 'anjing',
            '/\b(sy|saya|gw|gue|aku|aq)\b/u' => 'saya',
            '/\b(bgt|bngt|parah\s*bgt)\b/u' => 'sangat',
            '/\b(trs|trus|terus|abis\s*itu)\b/u' => 'lalu',
            '/\b(td|tadi|mlm|malem)\b/u' => 'tadi malam',
            '/\b(muntah2|muntahin|vomit|vomiting|puking|enek)\b/u' => 'muntah',
            '/\b(mencret|diare|pup\s*cair|berak\s*air|diarrhea|scours)\b/u' => 'diare',
            '/\b(tetabrak|ketabrak|tertabrak|ketabrak\s*mobil|hit\s*by\s*car|hbc)\b/u' => 'tertabrak',
            '/\b(ayan|kejang2|kejang|seizure|convulsion|fit)\b/u' => 'kejang',
            '/\b(ngos-?ngosan|sesak|dyspnea|panting\s*berat|susah\s*napas|sulit\s*bernapas)\b/u' => 'sesak napas',
            '/\b(fell\s*off|fell\s*from|jatuh\s*dari|terjun)\b/u' => 'jatuh dari',
            '/\b(bleeding|berdarah|darah\s*keluar|pendarahan)\b/u' => 'perdarahan',
            '/\b(poison|racun|keracunan|toxic|toxin)\b/u' => 'keracunan',
            '/\b(lethargic|lemes|lemas|lemah|lesu|drop)\b/u' => 'lemas',
            '/\b(fever|panas|demam)\b/u' => 'demam',
            '/\b(cough|batuk|pilek|sneezing)\b/u' => 'batuk pilek',
        ];

        $normalized = preg_replace(array_keys($map), array_values($map), $text) ?? $text;
        $normalized = preg_replace('/\s+/u', ' ', trim($normalized)) ?? trim($normalized);

        return [
            'normalized_text' => $normalized,
            'extracted_numbers' => $extractedNumbers,
            'changed' => $normalized !== mb_strtolower($raw, 'UTF-8'),
        ];
    }

    private static function buildCdssMeta(
        string $text,
        string $urgency,
        array $normalizedMeta,
        string $urgencyRationale,
        array $audit = []
    ): array
    {
        $t = mb_strtolower($text, 'UTF-8');
        $systems = [];
        if (preg_match('/(jatuh|tertabrak|patah|lumpuh|trauma|lantai|balkon|floor|hit)/u', $t)) {
            $systems[] = 'Muskuloskeletal & Trauma';
        }
        if (preg_match('/(muntah|diare|mencret|perut|kembung|vomit)/u', $t)) {
            $systems[] = 'Gastrointestinal';
        }
        if (preg_match('/(sesak|napas|batuk|pilek|dyspnea|cough)/u', $t)) {
            $systems[] = 'Kardiopulmoner';
        }
        if (preg_match('/(kejang|pingsan|tidak sadar|seizure|kepala)/u', $t)) {
            $systems[] = 'Neurologis';
        }
        if (preg_match('/(racun|keracunan|toksin|overdosis|poison)/u', $t)) {
            $systems[] = 'Toksikologi';
        }
        if ($systems === []) {
            $systems[] = 'Evaluasi Umum / Anamnesis Lanjutan';
        }

        $zoonosisRisk = preg_match('/(gigit|rabies|cakar|jamur|ringworm|kutuan|kutu|feses\s*berdarah|leptospira)/u', $t) === 1;

        return [
            'abcde_priority' => $urgency === 'darurat' ? 'Stabilisasi segera (Airway/Breathing/Circulation)' : 'Observasi terarah',
            'organ_systems' => $systems,
            'zoonosis_flag' => $zoonosisRisk,
            'extracted_numbers' => $normalizedMeta['extracted_numbers'] ?? [],
            'interpretation_changed' => (bool) ($normalizedMeta['changed'] ?? false),
            'urgency_rationale' => self::addVulnerabilityCaution($text, $urgency, $urgencyRationale),
            'urgency_source' => $audit['urgency_source'] ?? 'fallback_rule',
            'matched_triggers' => $audit['matched_triggers'] ?? [],
            'missing_info' => $audit['missing_info'] ?? [],
            'disclaimer' => 'CDSS pendukung keputusan klinis; bukan diagnosis final.',
        ];
    }

    private static function addVulnerabilityCaution(string $text, string $urgency, string $rationale): string
    {
        if ($urgency !== 'rendah' || !self::evaluateMechanicalUrgency($text)['mechanical']) {
            return $rationale;
        }

        if (preg_match('/\b(anak|muda|lansia|senior|geriatri|usia\s+lanjut|eksotis|rentan|young|elderly|vulnerable)\b/iu', $text) === 1) {
            return $rationale . ' Usia atau spesies rentan disebutkan; tetap waspada dan pertimbangkan evaluasi dokter hewan.';
        }

        return $rationale;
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

    private static function isPlaceholder(string $value): bool
    {
        return config_value_is_placeholder($value);
    }

    private static function parseJsonObject(string $content): ?array
    {
        $text = trim($content);
        $fenced = preg_replace('/```(?:json)?\s*([\s\S]*?)```/i', '$1', $text);
        if (is_string($fenced)) {
            $text = trim($fenced);
        }

        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $start = strpos($text, '{');
        if ($start === false) {
            return null;
        }

        $depth = 0;
        $inString = false;
        $escaped = false;
        $length = strlen($text);
        for ($index = $start; $index < $length; $index++) {
            $character = $text[$index];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($character === '"') {
                $inString = true;
            } elseif ($character === '{') {
                $depth++;
            } elseif ($character === '}') {
                $depth--;
                if ($depth === 0) {
                    $candidate = json_decode(substr($text, $start, $index - $start + 1), true);
                    return is_array($candidate) ? $candidate : null;
                }
            }
        }

        return null;
    }

    private static function joinContentParts(array $parts): string
    {
        $text = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $text[] = $part;
            } elseif (is_array($part) && is_string($part['text'] ?? null)) {
                $text[] = $part['text'];
            }
        }
        return implode("\n", $text);
    }

    private static function normalizeUrgency(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = mb_strtolower(trim($value), 'UTF-8');
        if (preg_match('/(darurat|emergency|urgent|critical|kritis|high)/u', $value) === 1) {
            return 'darurat';
        }
        if (preg_match('/(sedang|medium|moderate|menengah)/u', $value) === 1) {
            return 'sedang';
        }
        if (preg_match('/(rendah|low|ringan)/u', $value) === 1) {
            return 'rendah';
        }
        return null;
    }

    private static function prioritizeEmergencyUrgency(string $complaint, string $proposedUrgency): string
    {
        return self::resolveUrgency($complaint, $proposedUrgency, false)['urgency'];
    }

    private static function isEmergencyComplaint(string $complaint): bool
    {
        $assessment = self::evaluateMechanicalUrgency($complaint);
        return $assessment['emergency'] || self::hasNonMechanicalEmergencySigns($complaint);
    }

    private static function hasNonMechanicalEmergencySigns(string $complaint): bool
    {
        $norm = self::normalizeComplaint($complaint)['normalized_text'];
        $text = mb_strtolower(trim($complaint . ' ' . $norm), 'UTF-8');
        return self::findClinicalRedFlag($text) !== null;
    }

    private static function resolveUrgency(string $complaint, string $proposedUrgency, bool $fallback): array
    {
        $assessment = self::evaluateMechanicalUrgency($complaint);
        $norm = self::normalizeComplaint($complaint)['normalized_text'];
        $text = mb_strtolower(trim($complaint . ' ' . $norm), 'UTF-8');
        $redFlag = self::findClinicalRedFlag($text);
        $urgency = $proposedUrgency;
        $source = $fallback ? 'fallback_rule' : 'ai';
        $matchedTriggers = $assessment['matched_triggers'];

        if ($redFlag !== null) {
            $urgency = 'darurat';
            $source = 'red_flag_override';
            $matchedTriggers[] = 'red_flag:' . $redFlag;
        } elseif ($assessment['emergency']) {
            $urgency = 'darurat';
            $source = 'fallback_rule';
        } elseif ($assessment['mechanical']) {
            $urgency = $assessment['urgency'];
            if (!$fallback && $proposedUrgency === $urgency) {
                $source = 'ai';
            } else {
                $source = 'fallback_rule';
            }
            if (!$fallback && $proposedUrgency !== $urgency) {
                $matchedTriggers[] = 'ai_proposed_urgency:' . $proposedUrgency;
            }
        } elseif ($fallback && $urgency !== 'darurat') {
            foreach ([
                'demam', 'fever', 'muntah', 'vomit', 'diare', 'mencret', 'diarrhea',
                'tidak mau makan', 'lemas', 'lemes', 'lethargic', 'luka', 'infeksi',
                'bengkak', 'batuk', 'pilek', 'cough', 'mata merah',
            ] as $term) {
                if (self::hasUnnegatedPhrase($text, $term)) {
                    $urgency = 'sedang';
                    $matchedTriggers[] = 'moderate_symptom:' . $term;
                }
            }
        }

        if (!$fallback && !$assessment['mechanical'] && $redFlag === null) {
            $matchedTriggers[] = 'ai_urgency:' . $urgency;
        }

        $missingInfo = $assessment['missing_info'];
        if (!$assessment['mechanical']) {
            $missingInfo = self::findMissingClinicalInfo($text, false);
        }
        $rationale = $assessment['rationale'];
        if ($assessment['mechanical'] && $missingInfo !== [] && $urgency !== 'darurat') {
            $rationale .= ' Belum ada informasi: ' . implode(', ', $missingInfo) . '.';
        }

        return [
            'urgency' => $urgency,
            'urgency_source' => $source,
            'matched_triggers' => array_values(array_unique($matchedTriggers)),
            'missing_info' => $missingInfo,
            'rationale' => $rationale,
        ];
    }

    private static function evaluateMechanicalUrgency(string $complaint): array
    {
        $norm = self::normalizeComplaint($complaint)['normalized_text'];
        $text = mb_strtolower(trim($complaint . ' ' . $norm), 'UTF-8');
        preg_match_all(
            '/\b(jatuh|terjatuh|tertabrak|ketabrak|tetabrak|tabrak|terlempar|terlemparkan|melompat|lompat|tersenggol|terbentur|benturan|terjepit|terpental|fell|hit\s+by|collision)\b/u',
            $text,
            $mechanismMatches
        );
        $mechanismTerms = array_values(array_unique($mechanismMatches[0] ?? []));
        $mechanical = $mechanismTerms !== [];
        $matchedTriggers = array_map(
            static fn (string $term): string => 'mechanism:' . $term,
            $mechanismTerms
        );
        $missingInfo = self::findMissingClinicalInfo($text, $mechanical);
        $neutral = [
            'mechanical' => $mechanical,
            'emergency' => false,
            'urgency' => 'rendah',
            'rationale' => 'Tidak ada kejadian mekanis yang teridentifikasi; urgensi mengikuti gejala klinis lainnya.',
            'matched_triggers' => $matchedTriggers,
            'missing_info' => $missingInfo,
        ];
        if (!$mechanical) {
            return $neutral;
        }

        $redFlag = self::findClinicalRedFlag($text);
        if ($redFlag !== null) {
            $matchedTriggers[] = 'red_flag:' . $redFlag;
            return [
                'mechanical' => true,
                'emergency' => true,
                'urgency' => 'darurat',
                'rationale' => 'Tanda bahaya yang disebutkan setelah kejadian: ' . $redFlag . '.',
                'matched_triggers' => array_values(array_unique($matchedTriggers)),
                'missing_info' => $missingInfo,
            ];
        }

        $severeMechanism = preg_match(
            '/\b(?:energi\s+tinggi|high.energy|kecepatan\s+tinggi|high.speed|benturan\s+(?:sangat\s+)?keras|tabrakan\s+(?:sangat\s+)?keras|terlempar\s+(?:sangat\s+)?keras|terpental\s+(?:sangat\s+)?keras|terjepit\s+(?:kuat|keras|berat))\b/u',
            $text,
            $severeMatch
        ) === 1;
        $significantHeight = preg_match(
            '/\b(?:jatuh|terjatuh|terjun|fell)\b[\s\S]{0,80}\b(?:ketinggian\s+signifikan|significant\s+height|>=?\s*[23]\s*(?:meter|metre|m)|[23](?:[,.]\d+)?\s*(?:meter|metre|m)|[1-9]\s*(?:lantai|floors?)|lantai\s+[1-9])\b/u',
            $text,
            $heightContext
        ) === 1 && self::hasUnnegatedPhrase($text, $heightContext[0]);
        $explicitHeight = preg_match(
            '/\b(?:jatuh|terjatuh|terjun|fell)\b[\s\S]{0,100}\b\d+(?:[,.]\d+)?\s*(?:meter|metre|m)\b/u',
            $text,
            $heightMatch
        ) === 1;
        $explicitHeight = $explicitHeight
            && self::hasUnnegatedPhrase($text, $heightMatch[0]);
        if ($explicitHeight && preg_match('/\d+(?:[,.]\d+)?/u', $heightMatch[0], $numberMatch) === 1) {
            $height = (float) str_replace(',', '.', $numberMatch[0]);
            $significantHeight = $significantHeight || $height >= 2.0;
        }
        $severeMechanism = $severeMechanism
            && self::hasUnnegatedPhrase($text, $severeMatch[0]);
        if ($severeMechanism || $significantHeight) {
            $matchedTriggers[] = $severeMechanism
                ? 'high_energy:' . trim($severeMatch[0])
                : 'high_fall:' . trim($heightContext[0] ?? $heightMatch[0] ?? 'ketinggian signifikan');
            return [
                'mechanical' => true,
                'emergency' => true,
                'urgency' => 'darurat',
                'rationale' => $severeMechanism
                    ? 'Mekanisme energi tinggi disebutkan secara eksplisit; cedera internal belum dapat disingkirkan.'
                    : 'Jatuh dari ketinggian signifikan disebutkan secara eksplisit.',
                'matched_triggers' => array_values(array_unique($matchedTriggers)),
                'missing_info' => $missingInfo,
            ];
        }

        $lowEnergy = preg_match('/\b(energi\s+rendah|low.energy|berenergi\s+rendah|benturan\s+ringan|kontak\s+ringan|tersenggol\s+pelan|kecepatan\s+rendah|sangat\s+pelan|sangat\s+ringan|tidak\s+keras)\b/u', $text, $lowEnergyMatch) === 1;
        if ($lowEnergy) {
            $matchedTriggers[] = 'low_energy:' . $lowEnergyMatch[0];
        }
        $normalConsciousness = self::hasUnnegatedPhrase($text, 'sadar')
            || self::hasUnnegatedPhrase($text, 'aktif')
            || self::hasUnnegatedPhrase($text, 'lincah')
            || self::hasUnnegatedPhrase($text, 'responsif')
            || self::hasUnnegatedPhrase($text, 'lari');
        $normalBreathing = preg_match('/\b(napas normal|bernapas normal|pernapasan normal)\b/u', $text) === 1;
        $normalMovement = preg_match('/\b(bergerak normal|gerak normal|berjalan normal|jalan normal|berjalan seperti biasa|lari biasa|lari normal|lincah|aktif dan lincah|running normally|ran normally)\b/u', $text) === 1;
        $noWound = preg_match('/\b(tanpa luka|tidak ada luka|tidak ditemukan luka|tidak tampak luka|kulit utuh)\b/u', $text) === 1;
        $noPain = preg_match('/\b(tanpa nyeri|tidak nyeri|tidak tampak nyeri|tidak menunjukkan nyeri|tidak kesakitan)\b/u', $text) === 1;
        if ($normalConsciousness) {
            $matchedTriggers[] = 'status:consciousness_reported';
        }
        if ($normalBreathing) {
            $matchedTriggers[] = 'status:breathing_normal';
        }
        if ($normalMovement) {
            $matchedTriggers[] = 'status:movement_normal';
        }
        if ($noWound) {
            $matchedTriggers[] = 'status:no_wound_reported';
        }
        if ($noPain) {
            $matchedTriggers[] = 'status:no_pain_reported';
        }
        $mildSymptoms = [];
        foreach ([
            'pincang', 'ketimpangan gerak', 'bengkak', 'memar', 'lecet', 'luka robek ringan',
            'nyeri saat disentuh', 'sakit saat disentuh', 'lemas', 'lemas ringan', 'nafsu makan turun',
            'muntah', 'diare',
        ] as $symptom) {
            if (self::hasUnnegatedPhrase($text, $symptom)) {
                $mildSymptoms[] = $symptom;
                $matchedTriggers[] = 'symptom:' . $symptom;
            }
        }

        $fallWithoutHeight = preg_match('/\b(jatuh|terjatuh|terjun|fell)\b/u', $text) === 1
            && in_array('ketinggian jatuh', $missingInfo, true);
        if ($mildSymptoms !== []) {
            $urgency = 'sedang';
            $rationale = 'Keluhan setelah kejadian yang disebutkan: ' . implode(', ', array_unique($mildSymptoms)) . '; nilai perubahan dan keluhan lain.';
        } elseif ($fallWithoutHeight) {
            $urgency = 'sedang';
            $rationale = 'Ketinggian jatuh belum dijelaskan; konfirmasi kondisi dan tanda klinis sebelum menilai risikonya.';
        } else {
            $urgency = 'rendah';
            $rationale = 'Tidak ada tanda bahaya atau keluhan cedera yang disebutkan; pantau kondisi dan klarifikasi informasi yang belum tersedia.';
        }
        if ($urgency === 'rendah') {
            return [
                'mechanical' => true,
                'emergency' => false,
                'urgency' => $urgency,
                'rationale' => $rationale,
                'matched_triggers' => array_values(array_unique($matchedTriggers)),
                'missing_info' => $missingInfo,
            ];
        }
        return [
            'mechanical' => true,
            'emergency' => false,
            'urgency' => $urgency,
            'rationale' => $rationale,
            'matched_triggers' => array_values(array_unique($matchedTriggers)),
            'missing_info' => $missingInfo,
        ];
    }

    private static function findMissingClinicalInfo(string $text, bool $mechanical): array
    {
        $missing = [];
        if ($mechanical && preg_match('/\b(jatuh|terjatuh|terjun|fell)\b/u', $text) === 1
            && preg_match('/\b\d+(?:[,.]\d+)?\s*(?:meter|metre|m|lantai|floor)|ketinggian\s+(?:rendah|signifikan)|height\b/u', $text) !== 1
        ) {
            $missing[] = 'ketinggian jatuh';
        }
        $collision = preg_match('/\b(tabrak|tertabrak|ketabrak|tersenggol|terbentur|benturan)\b/u', $text) === 1;
        $knownHighEnergyVehicle = preg_match('/\b(mobil|truk|bus)\b/u', $text) === 1
            || preg_match('/\bmotor\b[\s\S]{0,24}\b(kencang|ngebut|kecepatan\s+tinggi|berkecepatan\s+tinggi)\b/u', $text) === 1;
        if ($mechanical && $collision && !$knownHighEnergyVehicle
            && preg_match('/\b(kencang|ngebut|kecepatan\s+tinggi|pelan|ringan|keras|berkecepatan)\b/u', $text) !== 1
        ) {
            $missing[] = 'kecepatan/kerasnya benturan';
        }
        if (preg_match('/\b(sadar|tidak sadar|pingsan|stupor|koma|responsif|unconscious|unresponsive|lari)\b/u', $text) !== 1) {
            $missing[] = 'kesadaran/responsivitas';
        }
        if (preg_match('/\b(napas|pernapasan|bernapas|bernafas|sesak|dispnea|dyspnea|breathing)\b/u', $text) !== 1) {
            $missing[] = 'status napas';
        }
        if (preg_match('/\b(perdarahan|pendarahan|berdarah|darah|luka|lecet|robek|bleeding|wound)\b/u', $text) !== 1) {
            $missing[] = 'perdarahan/luka';
        }
        if (preg_match('/\b(nyeri|sakit|kesakitan|pain)\b/u', $text) !== 1) {
            $missing[] = 'nyeri';
        }
        if (preg_match('/\b(jalan|berjalan|menapak|pincang|bergerak|gerak|lari|lumpuh|mobility|walk)\b/u', $text) !== 1) {
            $missing[] = 'kemampuan berjalan/bergerak';
        }
        if (preg_match('/\b(tadi|kemarin|hari ini|jam|menit|sejak|mulai|pagi|siang|malam|yesterday|today|hours?|minutes?|since|started)\b/u', $text) !== 1) {
            $missing[] = 'waktu mulai kejadian';
        }
        return $missing;
    }

    private static function findClinicalRedFlag(string $text): ?string
    {
        $redFlags = [
            'gangguan napas', 'sesak napas', 'sulit bernapas', 'susah bernapas',
            'tidak bisa bernapas', 'tidak bisa bernafas', 'sulit bernafas', 'susah bernafas',
            'dispnea', 'dyspnea', 'ngos-ngosan', 'respiratory distress',
            'perdarahan aktif', 'perdarahan signifikan', 'perdarahan banyak',
            'pendarahan aktif', 'pendarahan signifikan', 'pendarahan banyak',
            'berdarah banyak', 'darah mengucur', 'active bleeding', 'significant bleeding', 'bleeding heavily',
            'pingsan', 'stupor', 'koma', 'tidak sadar', 'tidak responsif', 'unconscious', 'unresponsive',
            'kejang', 'seizure', 'gusi pucat', 'gusi sianosis', 'gusi biru', 'gusi membiru',
            'sianosis',
            'gusi dingin', 'nyeri akut berat', 'nyeri berat', 'nyeri hebat', 'sakit sekali',
            'severe acute pain', 'muntah darah', 'hematemesis', 'diare darah', 'darah pada tinja',
            'bloody vomit', 'bloody diarrhea', 'deformitas', 'deformity', 'open fracture',
            'fraktur terbuka', 'patah tulang terbuka', 'tulang terlihat', 'tidak mampu menumpu',
            'tidak bisa menapak', 'tidak mampu berdiri', 'unable to bear weight',
        ];
        foreach ($redFlags as $flag) {
            if (self::hasUnnegatedPhrase($text, $flag)) {
                return $flag;
            }
        }
        return null;
    }

    private static function hasUnnegatedPhrase(string $text, string $phrase): bool
    {
        $offset = 0;
        while (($position = mb_strpos($text, $phrase, $offset, 'UTF-8')) !== false) {
            $prefix = mb_substr($text, max(0, $position - 32), min(32, $position), 'UTF-8');
            $directNegation = preg_match('/(?:tidak\s+ada|tanpa|tidak\s+mengalami|tidak\s+terlihat|tidak\s+ditemukan|bukan|tidak|tak|no|without|not|never)\s*$/u', $prefix) === 1;
            $conjoinedNegation = preg_match(
                '/(?:tanpa|tidak\s+ada|tidak\s+mengalami)\s+(?:nyeri|luka|pincang|bengkak|memar)\s+(?:dan|atau)\s*$/u',
                $prefix
            ) === 1;
            if (!$directNegation && !$conjoinedNegation) {
                return true;
            }
            $offset = $position + mb_strlen($phrase, 'UTF-8');
        }
        return false;
    }

    private static function fallback(
        string $complaint,
        array $normalizedMeta,
        string $reason,
        string $message,
        ?string $details = null,
        array $diagnostics = []
    ): array {
        $combined = $complaint . ' ' . ($normalizedMeta['normalized_text'] ?? '');
        $decision = self::resolveUrgency($combined, 'rendah', true);
        $urgency = $decision['urgency'];

        $summarySource = $normalizedMeta['changed'] ? $normalizedMeta['normalized_text'] : $complaint;
        $cdss = self::buildCdssMeta(
            $combined,
            $urgency,
            $normalizedMeta,
            $decision['rationale'],
            $decision
        );

        return [
            'summary' => self::cleanSummary($summarySource, self::FALLBACK_SUMMARY_LENGTH),
            'urgency' => $urgency,
            'source' => 'fallback',
            'fallback' => true,
            'reason' => $reason,
            'message' => $message,
            'details' => $details,
            'diagnostics' => [
                'http_status' => $diagnostics['http_status'] ?? null,
                'curl_errno' => $diagnostics['curl_errno'] ?? null,
                'curl_error' => $diagnostics['curl_error'] ?? null,
                'urgency_source' => $decision['urgency_source'],
                'matched_triggers' => $decision['matched_triggers'],
                'missing_info' => $decision['missing_info'],
                'cdss' => $cdss,
            ],
        ];
    }

    private static function cleanSummary(mixed $value, int $maxLength): string
    {
        if (!is_string($value)) {
            return '';
        }

        $summary = preg_replace('/\s+/u', ' ', trim($value));
        if (!is_string($summary) || $summary === '') {
            return '';
        }

        $sentences = preg_split('/(?<=[.!?])\s+/u', $summary, 3);
        if (is_array($sentences) && count($sentences) > 2) {
            $summary = $sentences[0] . ' ' . $sentences[1];
        }
        if (mb_strlen($summary, 'UTF-8') > $maxLength) {
            $summary = mb_substr($summary, 0, $maxLength - 1, 'UTF-8');
            $lastSpace = mb_strrpos($summary, ' ', 0, 'UTF-8');
            if (is_int($lastSpace) && $lastSpace > (int) ($maxLength * 0.6)) {
                $summary = mb_substr($summary, 0, $lastSpace, 'UTF-8');
            }
            $summary = rtrim($summary, " \t\n\r\0\x0B,;:-") . '…';
        }

        $first = mb_substr($summary, 0, 1, 'UTF-8');
        $summary = mb_strtoupper($first, 'UTF-8') . mb_substr($summary, 1, null, 'UTF-8');
        if (preg_match('/[.!?…]$/u', $summary) !== 1) {
            $summary .= '.';
        }
        return $summary;
    }

    private static function remoteFailure(
        string $reason,
        string $message,
        ?string $details = null,
        array $diagnostics = []
    ): array {
        return [
            'ok' => false,
            'reason' => $reason,
            'message' => $message,
            'details' => $details,
            'diagnostics' => [
                'http_status' => $diagnostics['http_status'] ?? null,
                'curl_errno' => $diagnostics['curl_errno'] ?? null,
                'curl_error' => $diagnostics['curl_error'] ?? null,
            ],
        ];
    }

    private static function httpErrorMessage(int $status): string
    {
        $reason = match ($status) {
            401 => 'API key ditolak atau tidak valid.',
            403 => 'Akses ditolak; periksa izin akun atau model OmniRoute.',
            404 => 'Endpoint atau model OmniRoute tidak ditemukan.',
            429 => 'Batas penggunaan atau kuota OmniRoute terlampaui.',
            500, 502, 503, 504 => 'Layanan OmniRoute atau gateway sedang mengalami gangguan.',
            default => 'OmniRoute mengembalikan respons error.',
        };
        return 'HTTP ' . $status . ': ' . $reason;
    }

    private static function extractErrorMessage(mixed $response): ?string
    {
        if (!is_array($response)) {
            return null;
        }
        $error = $response['error'] ?? null;
        $message = is_array($error)
            ? ($error['message'] ?? null)
            : (is_string($error) ? $error : ($response['message'] ?? null));
        return is_string($message) ? $message : null;
    }

    private static function sanitizeDetail(string $detail, string $apiKey): ?string
    {
        if ($apiKey !== '') {
            $detail = str_replace($apiKey, '[REDACTED]', $detail);
        }
        $detail = preg_replace('/(authorization\s*:\s*bearer\s+)[^\s,;]+/i', '$1[REDACTED]', $detail) ?? $detail;
        $detail = preg_replace('/([?&](?:api[_-]?key|access[_-]?token|token)=)[^&\s]+/i', '$1[REDACTED]', $detail) ?? $detail;
        $detail = strip_tags($detail);
        $detail = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $detail) ?? $detail;
        $detail = preg_replace('/\s+/u', ' ', trim($detail)) ?? trim($detail);
        if ($detail === '') {
            return null;
        }
        return mb_substr($detail, 0, 400, 'UTF-8');
    }

    private static function logFailure(
        string $reason,
        string $message,
        ?string $details = null,
        array $diagnostics = []
    ): void {
        $entry = '[triage-ai] ' . $reason . ': ' . $message;
        if (isset($diagnostics['http_status'])) {
            $entry .= ' | HTTP ' . (int) $diagnostics['http_status'];
        }
        if (isset($diagnostics['curl_errno'])) {
            $entry .= ' | curl_errno=' . (int) $diagnostics['curl_errno'];
        }
        if (isset($diagnostics['curl_error'])) {
            $entry .= ' | curl_error=' . $diagnostics['curl_error'];
        }
        if ($details !== null && $details !== '') {
            $entry .= ' | ' . $details;
        }
        error_log($entry);
    }
}

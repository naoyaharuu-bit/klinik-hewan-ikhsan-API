<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Helpers.php';
require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/AiTriage.php';
require_once __DIR__ . '/../src/AiChat.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = preg_replace('#^/api/?#', '/', $requestUri);
$path = rtrim($path, '/') ?: '/';

$pdo = Database::connection();

try {
    if ($method === 'POST' && $path === '/auth/login') {
        $data = read_json_body();
        $username = strtolower(trim((string) ($data['username'] ?? '')));
        $password = (string) ($data['password'] ?? '');
        if ($username === '' || $password === '') {
            throw new InvalidArgumentException('Username dan password wajib diisi.');
        }
        json_response(['success' => true, 'staff' => Auth::login($username, $password)]);
    }

    if ($method === 'POST' && $path === '/auth/logout') {
        Auth::requireStaff();
        Auth::logout();
        json_response(['success' => true]);
    }

    if ($method === 'GET' && $path === '/auth/me') {
        json_response(['success' => true, 'staff' => Auth::staff()]);
    }

    $staff = Auth::requireStaff();

    if ($method === 'POST' && $path === '/ai/analyze') {
        $data = read_json_body();
        $complaint = require_text($data, 'complaint', 2000);
        json_response(['success' => true, 'data' => AiTriage::analyze($complaint)]);
    }

    if ($method === 'POST' && $path === '/chat') {
        $data = read_json_body();
        $message = require_text($data, 'message', 2000);
        json_response(['reply' => AiChat::reply($message)]);
    }

    if ($method === 'POST' && $path === '/patients/register') {
        $data = read_json_body();
        $ownerName = require_text($data, 'owner_name', 100);
        $phone = require_text($data, 'owner_phone', 30);
        $petName = require_text($data, 'pet_name', 100);
        $species = require_text($data, 'species', 50);
        $breed = trim((string) ($data['breed'] ?? ''));
        $ageValue = $data['age_value'] !== '' && $data['age_value'] !== null
            ? filter_var($data['age_value'], FILTER_VALIDATE_FLOAT)
            : null;
        $ageUnit = (string) ($data['age_unit'] ?? '');
        if ($ageUnit !== '' && !in_array($ageUnit, ['hari', 'bulan', 'tahun'], true)) {
            throw new InvalidArgumentException('Satuan umur tidak valid.');
        }
        if ($ageValue !== null && ($ageValue < 0 || $ageValue > 999999)) {
            throw new InvalidArgumentException('Umur hewan tidak valid.');
        }
        $complaint = require_text($data, 'complaint', 2000);
        $urgency = (string) ($data['urgency'] ?? 'rendah');
        $urgencySource = (string) ($data['urgency_source'] ?? 'manual');

        if (!in_array($urgency, ['rendah', 'sedang', 'darurat'], true)) {
            throw new InvalidArgumentException('Urgensi tidak valid.');
        }
        if (!in_array($urgencySource, ['ai', 'manual', 'fallback'], true)) {
            $urgencySource = 'manual';
        }

        $pdo->beginTransaction();
        $ownerStmt = $pdo->prepare(
            'INSERT INTO owners (full_name, phone)
             VALUES (:name, :phone)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), updated_at = CURRENT_TIMESTAMP'
        );
        $ownerStmt->execute(['name' => $ownerName, 'phone' => $phone]);
        $ownerId = (int) $pdo->lastInsertId();

        $existingPetId = isset($data['pet_id']) ? (int) $data['pet_id'] : 0;
        if ($existingPetId > 0) {
            $petCheck = $pdo->prepare('SELECT id FROM pets WHERE id = :id AND owner_id = :owner_id');
            $petCheck->execute(['id' => $existingPetId, 'owner_id' => $ownerId]);
            if (!$petCheck->fetch()) {
                throw new InvalidArgumentException('Hewan tidak ditemukan pada pemilik tersebut.');
            }
            $petId = $existingPetId;
            $petUpdate = $pdo->prepare(
                'UPDATE pets SET name = :name, species = :species, breed = :breed,
                                 age_value = :age_value, age_unit = :age_unit
                 WHERE id = :id'
            );
            $petUpdate->execute([
                'name' => $petName,
                'species' => $species,
                'breed' => $breed ?: null,
                'age_value' => $ageValue,
                'age_unit' => $ageUnit ?: null,
                'id' => $petId,
            ]);
        } else {
            $petStmt = $pdo->prepare(
                'INSERT INTO pets (owner_id, name, species, breed, age_value, age_unit)
                 VALUES (:owner_id, :name, :species, :breed, :age_value, :age_unit)'
            );
            $petStmt->execute([
                'owner_id' => $ownerId,
                'name' => $petName,
                'species' => $species,
                'breed' => $breed ?: null,
                'age_value' => $ageValue,
                'age_unit' => $ageUnit ?: null,
            ]);
            $petId = (int) $pdo->lastInsertId();
        }

        $queueStmt = $pdo->prepare(
            'SELECT COALESCE(MAX(queue_number), 0) + 1
             FROM visits
             WHERE status IN (\'menunggu\', \'diperiksa\')'
        );
        $queueStmt->execute();
        $queueNumber = (int) $queueStmt->fetchColumn();

        $visitStmt = $pdo->prepare(
            'INSERT INTO visits
             (pet_id, complaint, ai_summary, urgency, urgency_source, status, queue_number, visit_date, created_by, updated_by)
             VALUES
             (:pet_id, :complaint, :summary, :urgency, :source, \'menunggu\', :queue_number, NOW(), :created_by, :updated_by)'
        );
        $visitStmt->execute([
            'pet_id' => $petId,
            'complaint' => $complaint,
            'summary' => trim((string) ($data['summary'] ?? '')) ?: null,
            'urgency' => $urgency,
            'source' => $urgencySource,
            'queue_number' => $queueNumber,
            'created_by' => $staff['id'],
            'updated_by' => $staff['id'],
        ]);
        $visitId = (int) $pdo->lastInsertId();
        $pdo->commit();

        json_response(['success' => true, 'data' => ['visit_id' => $visitId, 'queue_number' => $queueNumber]], 201);
    }

    if ($method === 'GET' && $path === '/queue') {
        $stmt = $pdo->query(
            "SELECT v.id, v.queue_number, v.complaint, v.ai_summary, v.urgency, v.urgency_source,
                    v.status, v.visit_date, p.name AS pet_name, p.species, p.breed, p.age_value, p.age_unit,
                    o.full_name AS owner_name, o.phone AS owner_phone
             FROM visits v
             JOIN pets p ON p.id = v.pet_id
             JOIN owners o ON o.id = p.owner_id
             WHERE v.status IN ('menunggu', 'diperiksa')
             ORDER BY CASE v.urgency WHEN 'darurat' THEN 0 ELSE 1 END,
                      CASE v.urgency WHEN 'darurat' THEN v.visit_date END ASC,
                      v.visit_date ASC"
        );
        json_response(['success' => true, 'data' => $stmt->fetchAll()]);
    }

    if (preg_match('#^/visits/(\d+)/(status|cancel)$#', $path, $matches)) {
        $visitId = (int) $matches[1];
        $action = $matches[2];
        $data = read_json_body();

        if ($action === 'cancel') {
            if ($method !== 'POST') {
                json_response(['success' => false, 'error' => 'Metode tidak didukung.'], 405);
            }
            $reason = trim((string) ($data['reason'] ?? ''));
            $stmt = $pdo->prepare(
                'UPDATE visits SET status = \'batal\', cancel_reason = :reason, updated_by = :staff_id
                 WHERE id = :id AND status NOT IN (\'selesai\', \'batal\')'
            );
            $stmt->execute(['reason' => $reason ?: null, 'staff_id' => $staff['id'], 'id' => $visitId]);
        } else {
            if ($method !== 'PATCH') {
                json_response(['success' => false, 'error' => 'Metode tidak didukung.'], 405);
            }
            $status = (string) ($data['status'] ?? '');
            if (!in_array($status, ['menunggu', 'diperiksa', 'selesai'], true)) {
                throw new InvalidArgumentException('Status kunjungan tidak valid.');
            }
            $stmt = $pdo->prepare(
                'UPDATE visits SET status = :status, queue_number = CASE WHEN :status_check = \'selesai\' THEN NULL ELSE queue_number END, updated_by = :staff_id
                 WHERE id = :id AND status != \'batal\''
            );
            $stmt->execute(['status' => $status, 'status_check' => $status, 'staff_id' => $staff['id'], 'id' => $visitId]);
        }

        json_response(['success' => true]);
    }

    if ($method === 'GET' && $path === '/search') {
        $query = trim((string) ($_GET['q'] ?? ''));
        if (mb_strlen($query) < 2) {
            throw new InvalidArgumentException('Kata kunci pencarian minimal 2 karakter.');
        }

        $stmt = $pdo->prepare(
            "SELECT v.id, v.visit_date, v.complaint, v.ai_summary, v.urgency, v.status,
                    p.id AS pet_id, p.name AS pet_name, p.species, p.breed, p.age_value, p.age_unit,
                    o.full_name AS owner_name, o.phone AS owner_phone
             FROM visits v
             JOIN pets p ON p.id = v.pet_id
             JOIN owners o ON o.id = p.owner_id
             WHERE p.name LIKE :pet_query OR o.phone LIKE :phone_query
             ORDER BY o.full_name, p.name, v.visit_date DESC"
        );
        $like = '%' . $query . '%';
        $stmt->execute(['pet_query' => $like, 'phone_query' => $like]);
        $rows = $stmt->fetchAll();

        $grouped = [];
        foreach ($rows as $row) {
            $key = (string) $row['pet_id'];
            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'pet_id' => $row['pet_id'],
                    'pet_name' => $row['pet_name'],
                    'species' => $row['species'],
                    'breed' => $row['breed'],
                    'age_value' => $row['age_value'],
                    'age_unit' => $row['age_unit'],
                    'owner_name' => $row['owner_name'],
                    'owner_phone' => $row['owner_phone'],
                    'visits' => [],
                ];
            }
            $grouped[$key]['visits'][] = [
                'id' => $row['id'],
                'visit_date' => $row['visit_date'],
                'complaint' => $row['complaint'],
                'summary' => $row['ai_summary'],
                'urgency' => $row['urgency'],
                'status' => $row['status'],
            ];
        }
        json_response(['success' => true, 'data' => array_values($grouped)]);
    }

    json_response(['success' => false, 'error' => 'Endpoint tidak ditemukan.'], 404);
} catch (InvalidArgumentException $e) {
    json_response(['success' => false, 'error' => $e->getMessage()], 422);
} catch (RuntimeException $e) {
    json_response(['success' => false, 'error' => $e->getMessage()], (int) ($e->getCode() ?: 500));
} catch (Throwable $e) {
    error_log($e->getMessage());
    json_response(['success' => false, 'error' => 'Terjadi kesalahan server.'], 500);
}

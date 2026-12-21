<?php
declare(strict_types=1);

require_once __DIR__ . '/src/Auth.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Seed hanya boleh dijalankan melalui CLI.');
}

$pdo = Database::connection();
$username = 'admin';
$password = 'Admin123!';
$fullName = 'Administrator Klinik';

$stmt = $pdo->prepare('SELECT id FROM staff WHERE username = :username');
$stmt->execute(['username' => $username]);
if (!$stmt->fetch()) {
    $insert = $pdo->prepare(
        'INSERT INTO staff (username, password_hash, full_name, role)
         VALUES (:username, :password_hash, :full_name, \'admin\')'
    );
    $insert->execute([
        'username' => $username,
        'password_hash' => Auth::createPasswordHash($password),
        'full_name' => $fullName,
    ]);
    echo "Staff admin dibuat: {$username} / {$password}\n";
} else {
    echo "Staff admin sudah tersedia: {$username}\n";
}

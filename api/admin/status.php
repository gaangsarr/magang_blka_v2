<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Auth;

$root = dirname(__DIR__, 2);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Jika sesi saat ini masih berstatus mahasiswa, periksa apakah akunnya telah didaftarkan sebagai Admin
if (!Auth::isLoggedInAdmin() && Auth::isLoggedInMahasiswa()) {
    $mahasiswa = Auth::getMahasiswa();
    $mid = Auth::getMahasiswaId();
    $pdo = App\Database::getInstance();
    $stmtCheckAdmin = $pdo->prepare(
        "SELECT id, nama, email, username, role, entitas_id, jurusan_id, force_password_change, aktif 
         FROM admin 
         WHERE (LOWER(TRIM(email)) = :email OR (mahasiswa_id IS NOT NULL AND mahasiswa_id = :mid)) 
           AND aktif = 1 
         LIMIT 1"
    );
    $stmtCheckAdmin->execute([
        ':email' => strtolower(trim($mahasiswa['email'] ?? '')),
        ':mid'   => $mid
    ]);
    $adminFound = $stmtCheckAdmin->fetch(PDO::FETCH_ASSOC);
    if ($adminFound) {
        Auth::setAdminSession(
            (int)$adminFound['id'],
            $adminFound['nama'] ?: ($mahasiswa['nama'] ?? 'Admin'),
            $adminFound['role'] ?? 'admin_blka',
            !empty($adminFound['entitas_id']) ? (int)$adminFound['entitas_id'] : null,
            (bool)($adminFound['force_password_change'] ?? false),
            !empty($adminFound['jurusan_id']) ? (int)$adminFound['jurusan_id'] : null
        );
    }
}

$csrfToken = Auth::generateCsrfToken();

if (Auth::isLoggedInAdmin()) {
    $admin = Auth::getAdmin();
    $role = $admin['role'] ?? ($_SESSION['admin_role'] ?? 'admin_blka');
    $isSuper = ($role === 'super_admin' || $role === 'superadmin');
    echo json_encode([
        'authenticated' => true,
        'admin'         => $admin,
        'role'          => $role,
        'admin_role'    => $role,
        'is_super'      => $isSuper,
        'csrf_token'    => $csrfToken
    ]);
} else {
    echo json_encode([
        'authenticated' => false,
        'csrf_token' => $csrfToken
    ]);
}

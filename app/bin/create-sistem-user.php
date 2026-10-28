<?php
/*
 * Kontrol Merkezi — Yönetici Hesap Oluþturma ve Þifre Sýfýrlama Aracý
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Bu araç yalnýzca komut satýrýndan (CLI) çalýþtýrýlabilir.\n");
}

require dirname(__DIR__) . '/bootstrap.php';

use M2\Db;
use M2\Users;

$username = $argv[1] ?? 'cyclonies';
$password = $argv[2] ?? null;

echo "====================================================\n";
echo "   Kontrol Merkezi — Yönetici Hesabý Oluþturucu     \n";
echo "====================================================\n\n";

if ($username === '--list') {
    try {
        $users = Db::all('SELECT id, username, display_name, role, is_active FROM users ORDER BY id');
        echo "Mevcut Kullanýcýlar (" . count($users) . "):\n";
        foreach ($users as $u) {
            $status = $u['is_active'] ? 'Aktif' : 'Pasif';
            echo " - ID: {$u['id']} | Kullanýcý: {$u['username']} ({$u['display_name']}) | Rol: {$u['role']} | Durum: {$status}\n";
        }
    } catch (\Throwable $e) {
        echo "Veritabaný hatasý: " . $e->getMessage() . "\n";
    }
    exit(0);
}

if (!$password) {
    echo "Kullanýcý Adý: {$username}\n";
    echo "Belirlemek istediðiniz þifreyi yazýp Enter'a basýn: ";
    $password = trim((string) fgets(STDIN));
}

if (strlen($password) < 8) {
    echo "\nHata: Þifre güvenlik gereði en az 8 karakter olmalýdýr.\n";
    exit(1);
}

try {
    $existing = Db::one('SELECT id, username, role FROM users WHERE username = ?', [$username]);
    $hash = Users::hashPassword($password);
    $now = time();

    if ($existing) {
        Db::exec('UPDATE users SET role = "admin", password_hash = ?, is_active = 1, locked_until = NULL, failed_logins = 0, updated_at = ? WHERE id = ?', [
            $hash,
            $now,
            $existing['id'],
        ]);
        echo "\n[BAÞARILI] '{$username}' kullanýcýsýnýn þifresi güncellendi (Rol: admin - Tam Yetkili Yönetici).\n";
    } else {
        Db::insert('users', [
            'username' => $username,
            'display_name' => 'Sistem Yöneticisi',
            'email' => $username . '@local.panel',
            'password_hash' => $hash,
            'role' => 'admin',
            'is_active' => 1,
            'must_change_password' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        echo "\n[BAÞARILI] '{$username}' hesabý baþarýyla oluþturuldu (Rol: admin - Tam Yetkili Yönetici).\n";
    }

    echo "\n----------------------------------------------------\n";
    echo "Panel Giriþ Bilgileriniz Hazýr:\n";
    echo "  URL:           http://localhost:8000\n";
    echo "  Kullanýcý Adý: {$username}\n";
    echo "  Rol Yetkisi:   Yönetici (admin - Tam Yetki)\n";
    echo "  Þifre:         {$password}\n";
    echo "----------------------------------------------------\n";
} catch (\Throwable $e) {
    echo "\nVeritabaný Hatasý: " . $e->getMessage() . "\n";
    exit(1);
}

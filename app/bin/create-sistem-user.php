<?php
/*
 * Kontrol Merkezi - Sistem Yoneticisi Hesap Olusturma Araci
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Bu arac yalnizca komut satirindan (CLI) calistirilabilir.\n");
}

require dirname(__DIR__) . '/bootstrap.php';

use M2\Db;
use M2\Users;

$username = $argv[1] ?? null;
$password = $argv[2] ?? null;

echo "====================================================\n";
echo "   Kontrol Merkezi - Sistem Yoneticisi Olusturucu   \n";
echo "====================================================\n\n";

if ($username === '--list') {
    try {
        $users = Db::all('SELECT id, username, display_name, role, is_active FROM users ORDER BY id');
        echo "Mevcut Kullanicilar (" . count($users) . "):\n";
        foreach ($users as $u) {
            $status = $u['is_active'] ? 'Aktif' : 'Pasif';
            echo " - ID: {$u['id']} | Kullanici: {$u['username']} ({$u['display_name']}) | Rol: {$u['role']} | Durum: {$status}\n";
        }
    } catch (\Throwable $e) {
        echo "Veritabani hatasi: " . $e->getMessage() . "\n";
    }
    exit(0);
}

if (!$username) {
    echo "Hata: Kullanici adi belirtilmelidir.\n";
    echo "Kullanim: php create-sistem-user.php <kullanici_adi> [<sifre>]\n";
    echo "Ornek:    php create-sistem-user.php sysadmin\n";
    exit(1);
}

if (!$password) {
    echo "Kullanici Adi: {$username}\n";
    echo "Belirlemek istediginiz sifreyi yazip Enter'a basin: ";
    $password = trim((string) fgets(STDIN));
}

if (strlen($password) < 8) {
    echo "\nHata: Sifre guvenlik geregi en az 8 karakter olmalidir.\n";
    exit(1);
}

try {
    $existing = Db::one('SELECT id, username, role FROM users WHERE username = ?', [$username]);
    $hash = Users::hashPassword($password);
    $now = time();

    if ($existing) {
        Db::exec('UPDATE users SET role = "sistem", password_hash = ?, is_active = 1, locked_until = NULL, failed_logins = 0, updated_at = ? WHERE id = ?', [
            $hash,
            $now,
            $existing['id'],
        ]);
        echo "\n[BASARILI] '{$username}' kullanicisi sistem yoneticisi (sistem) olarak guncellendi.\n";
    } else {
        Db::insert('users', [
            'username' => $username,
            'display_name' => 'Sistem Yoneticisi',
            'email' => $username . '@local.panel',
            'password_hash' => $hash,
            'role' => 'sistem',
            'is_active' => 1,
            'must_change_password' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        echo "\n[BASARILI] '{$username}' hesabi sistem yoneticisi (sistem) olarak olusturuldu.\n";
    }

    echo "\n----------------------------------------------------\n";
    echo "Panel Giris Bilgileriniz Hazir:\n";
    echo "  Kullanici Adi: {$username}\n";
    echo "  Rol Yetkisi:   Sistem Yoneticisi (sistem)\n";
    echo "  Sifre:         [GUVENLIK GEREGI GIZLENDI]\n";
    echo "----------------------------------------------------\n";
} catch (\Throwable $e) {
    echo "\nVeritabani Hatasi: " . $e->getMessage() . "\n";
    exit(1);
}

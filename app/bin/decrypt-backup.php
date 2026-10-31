<?php
/**
 * Kontrol Merkezi - Cevrimdisi Guvenli Yedek Cozucu (Standalone CLI Decryptor)
 * Panelle veya veritabaniyla baglantisi yoktur; yalnizca PHP libsodium gerektirir.
 *
 * Kullanim:
 *   php decrypt-backup.php --key=<anahtar_dosyasi_veya_base64> <girdi_dosyasi.enc> <cikti_dosyasi.json>
 *   php decrypt-backup.php --password=<parola> <girdi_dosyasi.enc> <cikti_dosyasi.json>
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Bu arac yalnizca komut satirindan calistirilabilir.\n");
}

if (!extension_loaded('sodium')) {
    fwrite(STDERR, "Hata: PHP sodium eklentisi yuklu degil.\n");
    exit(1);
}

$keyArg = null;
$passArg = null;
$positional = [];

for ($i = 1; $i < $argc; $i++) {
    $arg = $argv[$i];
    if (str_starts_with($arg, '--key=')) {
        $keyArg = substr($arg, 6);
    } elseif ($arg === '--key' || $arg === '-k') {
        $keyArg = $argv[++$i] ?? null;
    } elseif (str_starts_with($arg, '--password=')) {
        $passArg = substr($arg, 11);
    } elseif ($arg === '--password' || $arg === '-p') {
        $passArg = $argv[++$i] ?? null;
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Kullanim:\n";
        echo "  php decrypt-backup.php --key=<dosya_veya_base64> <girdi.enc> <cikti.json>\n";
        echo "  php decrypt-backup.php --password=<parola> <girdi.enc> <cikti.json>\n";
        exit(0);
    } else {
        $positional[] = $arg;
    }
}

if (count($positional) < 2) {
    fwrite(STDERR, "Hata: Girdi ve cikti dosya yollari belirtilmelidir.\n");
    fwrite(STDERR, "Kullanim: php decrypt-backup.php --key=<anahtar> <girdi.enc> <cikti.json>\n");
    exit(1);
}

$inputFile = $positional[0];
$outputFile = $positional[1];

if (!is_file($inputFile) || !is_readable($inputFile)) {
    fwrite(STDERR, "Hata: Girdi dosyasi bulunamadi veya okunamiyor: {$inputFile}\n");
    exit(1);
}

$rawContainer = file_get_contents($inputFile);
if (!$rawContainer) {
    fwrite(STDERR, "Hata: Girdi dosyasi bos.\n");
    exit(1);
}

$container = json_decode($rawContainer, true);
if (!is_array($container)) {
    fwrite(STDERR, "Hata: Girdi dosyasi gecerli bir JSON yedek kapsayicisi degil.\n");
    exit(1);
}

$mode = $container['mode'] ?? 'legacy';
$header = base64_decode((string) ($container['header'] ?? ''), true);
$chunks = $container['chunks'] ?? [];

$streamKey = null;

if ($mode === 'x25519_seal') {
    if (!$keyArg) {
        fwrite(STDERR, "Hata: Bu yedek X25519 acik anahtariyla muhurlenmis. Cozmek icin --key=<ozel_anahtar> gereklidir.\n");
        exit(1);
    }

    $privKeyRaw = is_file($keyArg) ? trim((string) file_get_contents($keyArg)) : trim($keyArg);
    $privKeyBin = base64_decode($privKeyRaw, true);
    if ($privKeyBin === false || strlen($privKeyBin) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
        if (strlen($privKeyRaw) === SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
            $privKeyBin = $privKeyRaw;
        } else {
            fwrite(STDERR, "Hata: Gecersiz X25519 ozel anahtari (32 bayt olmalidir).\n");
            exit(1);
        }
    }

    $sealedKey = base64_decode((string) ($container['sealed_key'] ?? ''), true);
    if ($sealedKey === false) {
        fwrite(STDERR, "Hata: Kapsayici icindeki muhurlenmis anahtar verisi bozuk.\n");
        exit(1);
    }

    try {
        $pubKey = sodium_crypto_box_publickey_from_secretkey($privKeyBin);
        $keypair = sodium_crypto_box_keypair_from_secretkey_and_publickey($privKeyBin, $pubKey);
        $streamKey = sodium_crypto_box_seal_open($sealedKey, $keypair);
    } catch (\Throwable $e) {
        $streamKey = false;
    }

    if ($streamKey === false) {
        fwrite(STDERR, "Hata: Ozel anahtar bu yedegi cozmek icin uygun degil veya veri bozulmus.\n");
        exit(1);
    }
} elseif ($mode === 'argon2id_passphrase') {
    if (!$passArg && $keyArg) {
        $passArg = $keyArg; // allow passing passphrase via --key
    }
    if (!$passArg) {
        fwrite(STDERR, "Hata: Bu yedek parola ile sifrelenmis. Cozmek icin --password=<parola> gereklidir.\n");
        exit(1);
    }

    $salt = base64_decode((string) ($container['salt'] ?? ''), true);
    if ($salt === false || strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES) {
        fwrite(STDERR, "Hata: Kapsayici icindeki tuz (salt) verisi bozuk.\n");
        exit(1);
    }

    $streamKey = sodium_crypto_pwhash(
        SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,
        $passArg,
        $salt,
        SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
        SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
        SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
    );
} else {
    fwrite(STDERR, "Hata: Desteklenmeyen veya taninmayan sifreleme modu: {$mode}\n");
    exit(1);
}

if (!$header || strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
    fwrite(STDERR, "Hata: Akis basligi (header) bozuk veya eksik.\n");
    exit(1);
}

try {
    $pullState = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $streamKey);
} catch (\Throwable $e) {
    fwrite(STDERR, "Hata: Akis baslatilamadi: " . $e->getMessage() . "\n");
    exit(1);
}

$plaintext = '';
$chunkIndex = 0;
foreach ($chunks as $chunkB64) {
    $chunkIndex++;
    $chunkCipher = base64_decode((string) $chunkB64, true);
    if ($chunkCipher === false) {
        fwrite(STDERR, "Hata: {$chunkIndex}. parca base64 formati bozuk.\n");
        exit(1);
    }

    $res = sodium_crypto_secretstream_xchacha20poly1305_pull($pullState, $chunkCipher);
    if ($res === false) {
        fwrite(STDERR, "Hata: {$chunkIndex}. parca cozulemedi: Parca bozuk veya anahtar hatali.\n");
        exit(1);
    }
    [$msg, $tag] = $res;
    $plaintext .= $msg;
}

$package = json_decode($plaintext, true);
if (!is_array($package) || empty($package['manifest']) || !isset($package['payload'])) {
    fwrite(STDERR, "Hata: Cozulmus veri paket manifestosu icermiyor.\n");
    exit(1);
}

$manifest = $package['manifest'];
$payload = $package['payload'];

$calcChecksum = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
if ($calcChecksum !== ($manifest['payload_checksum'] ?? '')) {
    fwrite(STDERR, "Hata: Veri saglama toplami (checksum) uyusmuyor. Paket hasar gormus olabilir.\n");
    exit(1);
}

if (file_put_contents($outputFile, json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
    fwrite(STDERR, "Hata: Cikti dosyasina yazilamadi: {$outputFile}\n");
    exit(1);
}

echo "[BASARILI] Yedek basariyla cozuldu ve dogrulandi: {$outputFile}\n";
echo "  Sema Surumu:  " . ($manifest['schema_version'] ?? 'N/A') . "\n";
echo "  Yedek Zamani: " . date('Y-m-d H:i:s', (int) ($manifest['exported_at'] ?? time())) . "\n";
echo "  Checksum:     " . substr($calcChecksum, 0, 16) . "...\n";
exit(0);

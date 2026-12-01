<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use Throwable;

/**
 * Server DevOps & Troubleshooting:
 * - Syserr radar & multi-core log inspection
 * - GDB core dump (crash) detector and backtrace analysis
 * - Single-file quest compiler (qc)
 * - Backup vault (list, create, download)
 * - Watchdog (auto-restart self-healing)
 */
final class Operations
{
    /* =====================================================================
       1. Syserr Radar & Inspection
       ===================================================================== */

    /**
     * Inspects syserr across all configured cores in a single roundtrip.
     * Returns file size, modification time, and tail lines.
     */
    public static function syserrOverview(Ssh $ssh): array
    {
        $p = Servers::profile($ssh->server);
        $cores = Profile::cores($p);
        $paths = [];
        foreach ($cores as $c) {
            $paths[$c['name']] = $c['path'];
        }

        if (empty($paths)) {
            return ['cores' => [], 'total_errors' => 0, 'error_cores_count' => 0];
        }

        $lines = [];
        foreach ($paths as $name => $path) {
            $qPath = Ssh::q($path . '/syserr');
            $qName = Ssh::q($name);
            $lines[] = 'if [ -f ' . $qPath . ' ]; then '
                . 'sz=$(stat -f %z ' . $qPath . ' 2>/dev/null || stat -c %s ' . $qPath . ' 2>/dev/null || echo 0); '
                . 'mt=$(stat -f %m ' . $qPath . ' 2>/dev/null || stat -c %Y ' . $qPath . ' 2>/dev/null || echo 0); '
                . 'tl=$(tail -n 8 ' . $qPath . ' 2>/dev/null | tr "\n" "\t"); '
                . 'printf "%s\t%s\t%s\t%s\n" ' . $qName . ' "$sz" "$mt" "$tl"; '
                . 'else printf "%s\t0\t0\t\n" ' . $qName . '; fi';
        }

        $cmd = implode("\n", $lines);
        $res = $ssh->run($cmd, 25);
        $out = trim($res['out']);

        $coresData = [];
        $totalErrors = 0;
        $errorCoresCount = 0;

        foreach (preg_split('/\R/', $out) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            $cols = explode("\t", $line);
            $name = $cols[0] ?? '';
            $size = isset($cols[1]) && ctype_digit(trim($cols[1])) ? (int) trim($cols[1]) : 0;
            $mtime = isset($cols[2]) && ctype_digit(trim($cols[2])) ? (int) trim($cols[2]) : 0;
            $tail = array_slice($cols, 3);
            $preview = array_values(array_filter(array_map('trim', $tail)));

            // Sadece gercek hatalari say (acilis sirasindaki zararsiz heart_idle loglarini haric tut)
            $realErrors = array_values(array_filter($preview, fn($l) => !preg_match('/heart_idle:\s*losing\s+\d+\s+seconds/i', $l)));
            $hasReal = ($size > 0 && !empty($realErrors));

            if ($hasReal) {
                $totalErrors += $size;
                $errorCoresCount++;
            }

            $coresData[$name] = [
                'name' => $name,
                'path' => $paths[$name] ?? '',
                'size' => $hasReal ? $size : 0,
                'size_fmt' => self::formatBytes($hasReal ? $size : 0),
                'mtime' => $mtime,
                'has_error' => $hasReal,
                'preview' => $realErrors,
            ];
        }

        return [
            'cores' => $coresData,
            'total_size' => $totalErrors,
            'total_size_fmt' => self::formatBytes($totalErrors),
            'error_cores_count' => $errorCoresCount,
            'checked_at' => time(),
        ];
    }

    /** Clears syserr files across all cores in a single command. */
    public static function clearAllSyserr(Ssh $ssh, array $actor): array
    {
        $p = Servers::profile($ssh->server);
        $cores = Profile::cores($p);
        $cmds = [];
        foreach ($cores as $c) {
            $cmds[] = ': > ' . Ssh::q($c['path'] . '/syserr') . ' 2>/dev/null';
        }
        if ($cmds) {
            $ssh->run(implode('; ', $cmds), 20);
        }
        Audit::log('syserr.clear_all', $actor, null, ['count' => count($cores)]);
        return self::syserrOverview($ssh);
    }

    /* =====================================================================
       2. GDB Core Dump (Crash) Detection & Backtrace
       ===================================================================== */

    /** Scans the server root and core folders for .core dump files. */
    public static function crashList(object $ssh): array
    {
        $p = Servers::profile($ssh->server);
        $root = Profile::get('root', $p);
        $srv = Profile::get('srv', $p);
        $shareBin = Profile::get('share', $p) . '/bin';

        // Find core files in root and srv and resolve existing binary candidates directly on remote host
        $cmd = 'find ' . Ssh::q($srv) . ' ' . Ssh::q($root) . ' -maxdepth 5 -type f \( -name "*.core" -o -name "core" \) 2>/dev/null | head -n 30 | while IFS= read -r f; do '
            . 'd=$(dirname "$f"); '
            . 'b=""; '
            . 'for c in "$d/game" "$d/db" "$d/srv1-game" "$d/srv1-db" ' . Ssh::q($shareBin . '/game') . ' ' . Ssh::q($shareBin . '/db') . '; do '
            . '  if [ -f "$c" ] || [ -L "$c" ]; then b="$c"; break; fi; '
            . 'done; '
            . 'printf "%s\t%s\t%s\t%s\n" "$f" "$(stat -f %z "$f" 2>/dev/null || stat -c %s "$f" 2>/dev/null || echo 0)" "$(stat -f %m "$f" 2>/dev/null || stat -c %Y "$f" 2>/dev/null || echo 0)" "$b"; '
            . 'done';

        $res = $ssh->run($cmd, 25);
        $cores = [];
        foreach (preg_split('/\R/', trim($res['out'])) ?: [] as $l) {
            if ($l === '') {
                continue;
            }
            $cols = explode("\t", $l);
            if (count($cols) >= 3) {
                $path = $cols[0];
                $size = (int) $cols[1];
                $mtime = (int) $cols[2];
                $dir = dirname($path);

                // Guess matching binary (remote probe result or directory convention)
                $bin = !empty($cols[3]) ? trim($cols[3]) : self::guessBinaryForCore($dir, $p);

                $cores[] = [
                    'path' => $path,
                    'name' => basename($path),
                    'dir' => $dir,
                    'size' => $size,
                    'size_fmt' => self::formatBytes($size),
                    'mtime' => $mtime,
                    'time_fmt' => date('Y-m-d H:i:s', $mtime),
                    'bin' => $bin,
                ];
            }
        }

        // Check if GDB is installed
        $hasGdb = trim($ssh->run('which gdb 2>/dev/null || echo ""', 5)['out']) !== '';

        return [
            'has_gdb' => $hasGdb,
            'cores' => $cores,
            'count' => count($cores),
        ];
    }

    /** Runs GDB batch backtrace on a selected core file. */
    public static function crashAnalyze(object $ssh, string $coreFile): array
    {
        $p = Servers::profile($ssh->server);
        $root = Profile::get('root', $p);
        $coreFile = trim($coreFile);

        if (!str_starts_with($coreFile, '/') || str_contains($coreFile, '..') || !str_starts_with($coreFile, rtrim($root, '/') . '/')) {
            throw ApiError::validation('file', 'Geçersiz core dump yolu.');
        }

        $dir = dirname($coreFile);
        $bin = self::guessBinaryForCore($dir, $p, $ssh);
        if ($bin === null) {
            throw new ApiError('Bu core dump için çalıştırılabilir ikili (game/db binary) bulunamadı.', 404, 'bin_missing');
        }

        // Run gdb batch bt
        $gdbCmd = 'gdb -batch -ex "bt" -ex "bt full" ' . Ssh::q($bin) . ' ' . Ssh::q($coreFile) . ' 2>&1 | head -n 150';
        $res = $ssh->run($gdbCmd, 35);
        $raw = trim($res['out']);

        // Extract signal and top crashing frame
        $signal = 'Bilinmeyen Hata';
        if (preg_match('/Program terminated with signal (SIG\w+,\s*[^\n.]+)/i', $raw, $m)) {
            $signal = trim($m[1]);
        } elseif (preg_match('/(SIGSEGV|SIGABRT|SIGBUS|SIGFPE)/i', $raw, $m)) {
            $signal = $m[1];
        }

        $topFrame = '';
        if (preg_match('/#0\s+(?:0x[0-9a-fA-F]+\s+in\s+)?([^\n]+)/', $raw, $m)) {
            $topFrame = trim($m[1]);
        }

        return [
            'file' => $coreFile,
            'bin' => $bin,
            'signal' => $signal,
            'top_frame' => $topFrame,
            'output' => $raw,
            'analyzed_at' => time(),
        ];
    }

    /**
     * Runs GDB backtrace analysis and triggers structured AI crash diagnosis.
     */
    public static function crashAiDiagnose(Ssh $ssh, string $coreFile, array $actor): array
    {
        $analysis = self::crashAnalyze($ssh, $coreFile);
        $diagnosis = Ai::diagnoseCrash($analysis);
        Audit::log('crash.ai_diagnose', $actor, $coreFile);
        return [
            'analysis' => $analysis,
            'diagnosis' => $diagnosis,
        ];
    }

    /** Deletes a core dump file after inspection to save disk space. */
    public static function crashDelete(Ssh $ssh, string $coreFile, array $actor): void
    {
        $p = Servers::profile($ssh->server);
        $root = Profile::get('root', $p);
        $coreFile = trim($coreFile);

        if (!str_starts_with($coreFile, '/') || str_contains($coreFile, '..') || !str_starts_with($coreFile, rtrim($root, '/') . '/') || (!str_ends_with($coreFile, '.core') && basename($coreFile) !== 'core')) {
            throw ApiError::validation('file', 'Geçersiz core dump yolu.');
        }

        $ssh->run('rm -f ' . Ssh::q($coreFile), 10);
        Audit::log('crash.delete', $actor, $coreFile);
    }

    /**
     * GDB veya LLDB çıktısından ilk 5 çerçeveyi ayrıştırır, adres ve argümanları normalize ederek imza (hash) üretir (pure).
     */
    public static function crashSignature(string $rawBt): array
    {
        $lines = preg_split('/\R/', $rawBt) ?: [];
        $frames = [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;

            if (preg_match('/^(?:\*?\s*frame\s+)?#(\d+)[:\s]+(?:0x[0-9a-fA-F]+\s+(?:in\s+)?)?(?:[A-Za-z0-9_.-]+`\s*)?([^\n]+)/', $line, $m)) {
                $idx = (int) $m[1];
                if ($idx > 4) {
                    continue; // yalnızca ilk 5 çerçeve (0-4)
                }

                $frameContent = trim($m[2]);

                // 1. Parametre içeriğini parantez içine indirge: (...) -> ()
                $normalized = preg_replace('/\([^)]*\)/', '()', $frameContent);
                // 2. Kalan hex adresleri normalize et: 0x123 -> 0x...
                $normalized = preg_replace('/0x[0-9a-fA-F]+/', '0x...', $normalized);
                // 3. Satır numaralarını normalize et: :123 -> :#
                $normalized = preg_replace('/:\d+\b/', ':#', $normalized);
                // 4. Fazla boşlukları temizle
                $normalized = preg_replace('/\s+/', ' ', trim($normalized));

                $frames[$idx] = $normalized;
            }
        }

        ksort($frames);
        $topFrame = $frames[0] ?? 'unknown_frame';

        if (empty($frames)) {
            if (preg_match('/(SIG[A-Z0-9_]+)/i', $rawBt, $sm)) {
                $topFrame = $sm[1];
            } else {
                $topFrame = 'generic_crash';
            }
            $frames[] = $topFrame;
        }

        $canonical = implode('|', array_slice($frames, 0, 5));
        $signature = hash('sha256', $canonical);

        return [
            'signature' => $signature,
            'top_frame' => $topFrame,
            'frames' => array_values($frames),
            'canonical' => $canonical,
        ];
    }

    /**
     * Dizin yolundan servis adını (core adını) tahmin eder.
     */
    public static function guessServiceForCore(string $dir, array $p): string
    {
        $srv = Profile::get('srv', $p);
        $root = Profile::get('root', $p);

        $cleanDir = str_replace(['\\', '//'], '/', $dir);
        $cleanSrv = str_replace(['\\', '//'], '/', $srv);
        $cleanRoot = str_replace(['\\', '//'], '/', $root);

        $rel = ltrim(str_replace([$cleanSrv, $cleanRoot], '', $cleanDir), '/');
        $base = basename($rel);

        if ($base === 'db') return 'db';
        if ($base === 'auth') return 'auth';

        return str_replace('/', '_', $rel) ?: 'game';
    }

    /**
     * Yeni bir çökme olayını DB'ye işler ve ilgili grubu günceller.
     */
    public static function recordCrashEvent(
        string $signature,
        string $corePath,
        string $service,
        int $crashedAt,
        string $topFrame,
        string $signalName,
        string $rawOutput
    ): array {
        if (!Db::configured()) {
            return ['recorded' => false];
        }

        $now = time();

        // Son deploy / güncelleme zamanı
        $lastDeploy = 0;
        try {
            $lastRow = Db::one("SELECT MAX(installed_at) as last_deploy FROM update_history WHERE status = 'installed'");
            $lastDeploy = (int) ($lastRow['last_deploy'] ?? 0);
        } catch (\Throwable) {}

        $isAfterDeploy = ($crashedAt >= $lastDeploy) ? 1 : 0;

        // Grup var mı?
        $group = Db::one('SELECT * FROM crash_groups WHERE signature = ?', [$signature]);
        if ($group) {
            $groupId = (int) $group['id'];
            $newCount = ((int) $group['count']) + 1;
            Db::exec(
                'UPDATE crash_groups SET count = count + 1, last_seen = ?, updated_at = ? WHERE id = ?',
                [max((int) $group['last_seen'], $crashedAt), $now, $groupId]
            );
        } else {
            Db::insert('crash_groups', [
                'signature' => $signature,
                'first_seen' => $crashedAt,
                'last_seen' => $crashedAt,
                'count' => 1,
                'service' => $service,
                'status' => 'open',
                'top_frame' => mb_substr($topFrame, 0, 255),
                'signal_name' => mb_substr($signalName, 0, 64),
                'sample_output' => mb_substr($rawOutput, 0, 8000),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $group = Db::one('SELECT * FROM crash_groups WHERE signature = ?', [$signature]);
            $groupId = (int) ($group['id'] ?? 1);
            $newCount = 1;
        }

        // Event kaydı
        Db::insert('crash_events', [
            'group_id' => $groupId,
            'core_path' => $corePath,
            'service' => $service,
            'crashed_at' => $crashedAt,
            'is_after_deploy' => $isAfterDeploy,
            'created_at' => $now,
        ]);

        // Tekrar eden çökme eşiği kontrolü
        $threshold = (int) (Settings::get('crash_repeat_threshold') ?: 3);
        if ($newCount >= $threshold) {
            Events::record(
                Events::TYPE_SERVICE_DOWN,
                Events::SEV_CRITICAL,
                "crash:group:{$signature}",
                "Tekrarlayan çökme tespit edildi ({$newCount} kez): {$service} - {$topFrame}",
                'stable',
                'crashing',
                ['signature' => $signature, 'count' => $newCount, 'service' => $service, 'top_frame' => $topFrame]
            );
        }

        return [
            'group_id' => $groupId,
            'signature' => $signature,
            'count' => $newCount,
            'is_after_deploy' => $isAfterDeploy,
        ];
    }

    /**
     * Gruplanmış çökme listesini, günlük trendi ve temizlik öneri metinlerini döner.
     */
    public static function listCrashGroups(array $filters = []): array
    {
        if (!Db::configured()) {
            return ['groups' => [], 'trend' => [], 'total_crashes' => 0];
        }

        $where = [];
        $params = [];

        if (!empty($filters['status'])) {
            $where[] = 'status = ?';
            $params[] = $filters['status'];
        }
        if (!empty($filters['service'])) {
            $where[] = 'service = ?';
            $params[] = $filters['service'];
        }

        $sql = 'SELECT * FROM crash_groups';
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY last_seen DESC LIMIT 100';

        $groups = Db::all($sql, $params);

        // Günlük trend hesapla (son 7 gün)
        $sevenDaysAgo = time() - (7 * 86400);
        $events = Db::all('SELECT crashed_at FROM crash_events WHERE crashed_at >= ?', [$sevenDaysAgo]);
        $trend = [];
        for ($i = 6; $i >= 0; $i--) {
            $dayKey = date('Y-m-d', time() - ($i * 86400));
            $trend[$dayKey] = 0;
        }
        foreach ($events as $ev) {
            $dk = date('Y-m-d', (int) $ev['crashed_at']);
            if (isset($trend[$dk])) {
                $trend[$dk]++;
            }
        }

        // Temizlik için kopyalanabilir öneri metni üret (panel kendiliğinden silmez)
        foreach ($groups as &$g) {
            $g['id'] = (int) $g['id'];
            $g['count'] = (int) $g['count'];
            $g['first_seen'] = (int) $g['first_seen'];
            $g['last_seen'] = (int) $g['last_seen'];
            $sampleEvent = Db::one('SELECT core_path FROM crash_events WHERE group_id = ? ORDER BY crashed_at DESC LIMIT 1', [$g['id']]);
            if (!empty($sampleEvent['core_path'])) {
                $dir = rtrim(dirname((string) $sampleEvent['core_path']), '/');
                $g['cleanup_suggestion'] = "rm -f {$dir}/*.core";
            } else {
                $g['cleanup_suggestion'] = "rm -f /usr/game/cores/{$g['service']}/*.core";
            }
        }
        unset($g);

        return [
            'groups' => $groups,
            'trend' => $trend,
            'total_crashes' => count($events),
        ];
    }

    /**
     * Çökme grubunun durumunu (open, incelendi, kabul) günceller.
     */
    public static function updateCrashGroupStatus(string $signature, string $status, array $actor): array
    {
        if (!in_array($status, ['open', 'incelendi', 'kabul'], true)) {
            throw ApiError::validation('status', 'Geçersiz çökme durumu. (open, incelendi, kabul)');
        }

        $group = Db::one('SELECT * FROM crash_groups WHERE signature = ?', [$signature]);
        if (!$group) {
            throw ApiError::notFound('Çökme grubu bulunamadı.');
        }

        Db::exec('UPDATE crash_groups SET status = ?, updated_at = ? WHERE signature = ?', [$status, time(), $signature]);
        Audit::log('crash.status_update', $actor, $signature, ['status' => $status]);

        return ['signature' => $signature, 'status' => $status];
    }

    /**
     * Bir çökme grubunu ve bağlı geçmiş kayıtlarını veritabanından temizler.
     */
    public static function deleteCrashGroup(string $signature, array $actor): array
    {
        $group = Db::one('SELECT id, service FROM crash_groups WHERE signature = ?', [$signature]);
        if (!$group) {
            throw ApiError::notFound('Çökme grubu bulunamadı.');
        }

        $gid = (int) $group['id'];
        Db::exec('DELETE FROM crash_events WHERE group_id = ?', [$gid]);
        Db::exec('DELETE FROM crash_groups WHERE id = ?', [$gid]);
        Audit::log('crash.group_delete', $actor, $signature, ['service' => (string) ($group['service'] ?? '')]);

        return ['deleted' => true, 'signature' => $signature];
    }

    /**
     * Sunucudaki core dosyalarını okur, imzalarını çıkarır ve gruplar (core dosyalarını ASLA SİLMEZ/TAŞIMAZ).
     */
    public static function scanAndGroupCrashes(object $ssh): array
    {
        $p = Servers::profile($ssh->server);
        $list = self::crashList($ssh);
        $cores = $list['cores'] ?? [];
        $processed = [];

        foreach ($cores as $c) {
            $path = (string) $c['path'];
            $mtime = (int) $c['mtime'];

            // Daha önce bu zaman damgasıyla işlendi mi?
            if (Db::configured()) {
                $exists = Db::one('SELECT id FROM crash_events WHERE core_path = ? AND crashed_at = ?', [$path, $mtime]);
                if ($exists) {
                    continue;
                }
            }

            try {
                $analysis = self::crashAnalyze($ssh, $path);
                $sig = self::crashSignature($analysis['output']);
                $svc = self::guessServiceForCore(dirname($path), $p);

                $rec = self::recordCrashEvent(
                    $sig['signature'],
                    $path,
                    $svc,
                    $mtime,
                    $sig['top_frame'],
                    $analysis['signal'],
                    $analysis['output']
                );
                $processed[] = $rec;
            } catch (\Throwable) {
                // Analiz hatası olursa diğer çekirdeklere devam et
            }
        }

        return [
            'ok' => true,
            'processed' => $processed,
            'scanned_count' => count($cores),
            'grouped_count' => count($processed),
        ];
    }

    /* =====================================================================
       3. Single-File Quest Compiler (Fast QC)
       ===================================================================== */

    /** Compiles a single .quest / .lua file inside the quest directory using qc. */
    public static function questCompile(Ssh $ssh, string $questFile, array $actor): array
    {
        $p = Servers::profile($ssh->server);
        $questDir = Profile::get('quest', $p);
        $questFile = trim(ltrim($questFile, '/'));

        if ($questFile === '' || str_contains($questFile, '..') || preg_match('/[\x00-\x1F\x7F]/', $questFile)) {
            throw ApiError::validation('file', 'Geçersiz quest dosya adı.');
        }

        $qDir = Ssh::q($questDir);
        $qFile = Ssh::q($questFile);

        // Run qc in the quest dir (supports local ./qc or system qc)
        $cmd = 'cd ' . $qDir . ' && if [ -f ./qc ]; then chmod u+x ./qc 2>/dev/null; QC="./qc"; else QC="qc"; fi && $QC ' . $qFile . ' 2>&1';
        $res = $ssh->run($cmd, 30);
        $out = trim($res['out']);

        $hasError = preg_match('/(error|assertion failure|cannot open|syntax error|fail)/i', $out)
            || str_contains($out, 'Error') || $res['code'] !== 0;

        Audit::log('quest.compile', $actor, $questFile, ['success' => !$hasError]);

        return [
            'file' => $questFile,
            'success' => !$hasError,
            'output' => $out,
            'code' => $res['code'],
        ];
    }

    /* =====================================================================
       4. Backup Vault (List, Create, Download, Restore)
       ===================================================================== */

    /** Lists existing database and file backups. */
    public static function backupsList(Ssh $ssh): array
    {
        $p = Servers::profile($ssh->server);
        $root = Profile::get('root', $p);
        $dirs = [
            $root . '/backup',
            dirname($root) . '/baks',
            '/var/backups',
        ];

        $qDirs = implode(' ', array_map([Ssh::class, 'q'], $dirs));
        $cmd = 'find ' . $qDirs . ' -maxdepth 2 -type f \( -name "*.tar.gz" -o -name "*.tgz" -o -name "*.sql" -o -name "*.sql.gz" \) 2>/dev/null | head -n 50 | while IFS= read -r f; do '
            . 'printf "%s\t%s\t%s\n" "$f" "$(stat -f %z "$f" 2>/dev/null || stat -c %s "$f" 2>/dev/null || echo 0)" "$(stat -f %m "$f" 2>/dev/null || stat -c %Y "$f" 2>/dev/null || echo 0)"; '
            . 'done';

        $res = $ssh->run($cmd, 25);
        $backups = [];
        foreach (preg_split('/\R/', trim($res['out'])) ?: [] as $l) {
            if ($l === '') {
                continue;
            }
            $cols = explode("\t", $l);
            if (count($cols) >= 3) {
                $path = $cols[0];
                $size = (int) $cols[1];
                $mtime = (int) $cols[2];
                $name = basename($path);

                $kind = str_contains($name, 'db') || str_ends_with($name, '.sql') || str_ends_with($name, '.sql.gz')
                    ? 'database'
                    : (str_contains($name, 'panel') ? 'panel' : 'files');

                $backups[] = [
                    'path' => $path,
                    'name' => $name,
                    'size' => $size,
                    'size_fmt' => self::formatBytes($size),
                    'mtime' => $mtime,
                    'time_fmt' => date('Y-m-d H:i:s', $mtime),
                    'kind' => $kind,
                ];
            }
        }

        // Sort newest first
        usort($backups, static fn($a, $b) => $b['mtime'] <=> $a['mtime']);

        return [
            'backups' => $backups,
            'count' => count($backups),
        ];
    }

    /** Creates a backup using server's backup tools or mysqldump with SHA-256 manifest. */
    public static function backupCreate(Ssh $ssh, string $type, array $actor): array
    {
        $p = Servers::profile($ssh->server);
        $root = Profile::get('root', $p);
        $date = date('Y-m-d_Hi');
        $outDir = $root . '/backup';
        $targetFile = null;

        if ($type === 'db') {
            $targetFile = $outDir . "/db_$date.sql.gz";
            $adminPanel = $root . '/main/admin_panel.py';
            $hasAdminPanel = trim($ssh->run('test -f ' . Ssh::q($adminPanel) . ' && echo "1"', 5)['out']) === '1';
            if ($hasAdminPanel) {
                $cmd = 'mkdir -p ' . Ssh::q($outDir) . ' && cd ' . Ssh::q($root . '/main') . ' && python3 admin_panel.py bak1';
                $res = $ssh->run($cmd, 90);
            } else {
                $mysql = Mysql::prepare($ssh, $actor);
                $cnfFile = Ssh::q($mysql['file']);
                $cmd = 'mkdir -p ' . Ssh::q($outDir) . ' && mysqldump --defaults-file=' . $cnfFile . ' --all-databases 2>&1 | gzip > ' . Ssh::q($targetFile);
                $res = $ssh->run($cmd, 90);
            }
        } elseif ($type === 'files') {
            $targetFile = $outDir . "/files_$date.tar.gz";
            $cmd = 'mkdir -p ' . Ssh::q($outDir) . ' && '
                . 'if [ -f ' . Ssh::q($root . '/main/admin_panel.py') . ' ]; then '
                . 'cd ' . Ssh::q($root . '/main') . ' && python3 admin_panel.py bak2; '
                . 'else tar -czf ' . Ssh::q($targetFile) . ' -C ' . Ssh::q($root) . ' --exclude="*.core" --exclude="syslog" --exclude="syserr" main; fi';
            $res = $ssh->run($cmd, 180);
        } else {
            // Full panel backup
            [$script] = System::backupScript($ssh, $actor);
            $res = $ssh->run($script, 240);
        }

        // SHA-256 Manifest üretimi
        if ($res['code'] === 0 && $targetFile !== null) {
            $shaCmd = 'test -f ' . Ssh::q($targetFile) . ' && (sha256 -q ' . Ssh::q($targetFile) . ' 2>/dev/null || sha256sum ' . Ssh::q($targetFile) . ' | awk "{print \$1}")';
            $shaRes = $ssh->run($shaCmd, 20);
            $sha = trim($shaRes['out']);
            if ($sha !== '' && preg_match('/^[a-fA-F0-9]{64}$/', $sha)) {
                $ssh->run('printf "%s  %s\n" ' . Ssh::q($sha) . ' ' . Ssh::q(basename($targetFile)) . ' > ' . Ssh::q($targetFile . '.sha256'), 5);
            }
        } elseif ($res['code'] !== 0) {
            Events::record(
                Events::TYPE_BACKUP_FAILED,
                Events::SEV_CRITICAL,
                "backup:{$type}",
                "Yedekleme işlemi başarısız oldu (çıkış kodu {$res['code']}): " . trim($res['out']),
                'success',
                'failed',
                ['type' => $type, 'code' => $res['code']]
            );
        }

        $retention = (int) Settings::get('backup_retention_days', 0);
        $maxCount = (int) Settings::get('backup_max_count', 0);
        if ($retention > 0 || $maxCount > 0) {
            self::applyRetention($ssh, $outDir, $retention, $maxCount);
        }

        Audit::log('backup.create', $actor, null, ['type' => $type, 'code' => $res['code']]);

        return [
            'success' => $res['code'] === 0,
            'output' => trim($res['out']),
            'list' => self::backupsList($ssh),
        ];
    }

    /**
     * Güvenli klasör kontrolü: Temizlik YALNIZCA profile backup klasörü veya /var/backups/m2panel-* altında çalışır.
     */
    public static function isAllowedRetentionDirectory(string $path, string $profileBackupDir): bool
    {
        $p1 = rtrim(str_replace('\\', '/', $profileBackupDir), '/');
        $dir = rtrim(str_replace('\\', '/', $path), '/');

        if ($dir === '' || $dir === '/' || $dir === '/var' || $dir === '/usr' || $dir === '/root' || $dir === '/etc') {
            return false;
        }

        $isProfileBackup = ($dir === $p1 || str_starts_with($dir, $p1 . '/'));
        $isVarM2Panel = str_starts_with($dir, '/var/backups/m2panel-');

        return $isProfileBackup || $isVarM2Panel;
    }

    /**
     * Yalnızca izinli klasörlerde gün ve azami sayı politikasına göre eski yedekleri siler.
     */
    public static function applyRetention(Ssh $ssh, string $backupDir, int $days, int $maxCount = 0): array
    {
        $p = Servers::profile($ssh->server);
        $profileBackup = Profile::get('backup', $p);

        if (!self::isAllowedRetentionDirectory($backupDir, $profileBackup)) {
            return []; // İzin verilmeyen klasörde temizlik çalıştırılamaz
        }

        $deleted = [];

        // 1. Gün bazlı temizlik
        if ($days > 0) {
            $cmd = 'find ' . Ssh::q($backupDir) . ' -maxdepth 1 -type f \( -name "*.tar.gz" -o -name "*.tgz" -o -name "*.sql" -o -name "*.sql.gz" \) -mtime +' . (int) $days . ' 2>/dev/null';
            $res = $ssh->run($cmd, 15);
            foreach (preg_split('/\R/', trim($res['out'])) ?: [] as $file) {
                $file = trim($file);
                if ($file !== '') {
                    $ssh->run('rm -f ' . Ssh::q($file) . ' ' . Ssh::q($file . '.sha256'), 5);
                    $deleted[] = $file;
                }
            }
        }

        // 2. Maksimum adet bazlı temizlik
        if ($maxCount > 0) {
            $cmd = 'ls -1t ' . Ssh::q($backupDir) . ' 2>/dev/null | grep -E "\.(tar\.gz|tgz|sql|sql\.gz)$"';
            $res = $ssh->run($cmd, 15);
            $files = array_filter(preg_split('/\R/', trim($res['out'])) ?: []);
            if (count($files) > $maxCount) {
                $toDelete = array_slice($files, $maxCount);
                foreach ($toDelete as $oldFile) {
                    $oldPath = rtrim($backupDir, '/') . '/' . trim($oldFile);
                    $ssh->run('rm -f ' . Ssh::q($oldPath) . ' ' . Ssh::q($oldPath . '.sha256'), 5);
                    $deleted[] = $oldPath;
                }
            }
        }

        return $deleted;
    }

    /** Deletes an existing backup file and its sha256 manifest. */
    public static function backupDelete(Ssh $ssh, string $path, array $actor): void
    {
        $real = self::verifyBackupPath($ssh, $path);
        $ssh->run('rm -f ' . Ssh::q($real) . ' ' . Ssh::q($real . '.sha256'), 15);
        Audit::log('backup.delete', $actor, $real);
    }

    /* =====================================================================
       5. Watchdog Auto-Restart (Self-Healing)
       ===================================================================== */

    /**
     * Read-only status inspection for Watchdog (side-effect free).
     */
    public static function watchdogStatus(Ssh $ssh): array
    {
        $enabled = (bool) Settings::get('watchdog_enabled');
        if (!$enabled) {
            return ['enabled' => false, 'restarted' => []];
        }

        $status = Status::collect($ssh);
        $summary = $status['summary'];
        $trackerFile = Config::storage('tmp/watchdog_restarts.json');
        $tracker = is_file($trackerFile) ? (json_decode((string) file_get_contents($trackerFile), true) ?: []) : [];

        $now = time();
        $recent = [];
        foreach ($tracker as $name => $times) {
            if (array_filter((array) $times, static fn($t) => $t > $now - 900)) {
                $recent[] = $name;
            }
        }

        return [
            'enabled' => true,
            'summary' => $summary,
            'restarted' => $recent,
            'checked_at' => $now,
        ];
    }

    /**
     * Checks service health and recovers any stopped cores if Watchdog is enabled.
     * Prevents restart loops via time-stamped tracker.
     */
    public static function watchdogTick(Ssh $ssh, array $actor): array
    {
        /*
         * Kanal durumu zorlaması watchdog'dan BAĞIMSIZ çalışır: operatörün kapattığı bir kanal,
         * sunucunun kendi başlatma betiği onu geri açtıysa tekrar kapatılır. Watchdog kapalıyken
         * de çalışması gerekir, bu yüzden enabled kontrolünden önce.
         */
        $channelState = Control::reconcileChannels($ssh, $actor);

        $enabled = (bool) Settings::get('watchdog_enabled');
        if (!$enabled) {
            return ['enabled' => false, 'restarted' => [], 'channels_reconciled' => $channelState['stopped']];
        }

        $status = Status::collect($ssh);
        $services = $status['services'];
        $summary = $status['summary'];

        // If whole server is stopped deliberately, do not force-start
        if ($summary['state'] === 'stopped') {
            return ['enabled' => true, 'state' => 'stopped', 'restarted' => [], 'channels_reconciled' => $channelState['stopped']];
        }

        $restarted = [];
        $trackerFile = Config::storage('tmp/watchdog_restarts.json');
        $tracker = is_file($trackerFile) ? (json_decode((string) file_get_contents($trackerFile), true) ?: []) : [];
        $now = time();

        // Prune entries older than 15 minutes
        foreach ($tracker as $name => $times) {
            $tracker[$name] = array_values(array_filter($times, static fn($t) => $t > $now - 900));
        }

        foreach ($services as $s) {
            if ($s['status'] === 'stopped') {
                $name = $s['name'];
                // Kanallara (CH) asla otomatik müdahale etme; CH'ler yalnızca operatör tarafından manuel yönetilir
                if (str_contains($name, 'channel') || str_contains($name, 'core') || ($s['kind'] ?? '') === 'game') {
                    continue;
                }
                if (Control::isManuallyStopped($name)) {
                    Audit::log('watchdog.skip', $actor, $name, ['reason' => 'Servis bilerek kapatildi (manual stop), atlandi']);
                    continue;
                }
                $attempts = $tracker[$name] ?? [];

                // Max 3 automatic restarts per 15 min per service to prevent endless flapping
                if (count($attempts) < 3) {
                    $tracker[$name][] = $now;
                    Control::service($ssh, $name, 'start', $actor);
                    $restarted[] = $name;
                    Audit::log('watchdog.recovered', $actor, $name, ['reason' => 'Service was stopped unexpectedly']);
                }
            }
        }

        file_put_contents($trackerFile, json_encode($tracker));

        return [
            'enabled' => true,
            'summary' => $summary,
            'restarted' => $restarted,
            'channels_reconciled' => $channelState['stopped'],
            'checked_at' => $now,
        ];
    }

    /** Compatibility alias for watchdogStatus */
    public static function watchdogInspect(Ssh $ssh, array $actor): array
    {
        return self::watchdogStatus($ssh);
    }

    /* =====================================================================
       6. Additional Quest, Diff & Performance Tools
       ===================================================================== */

    /** Lists all quest (.quest, .lua) files in the quest directory. */
    public static function questList(Ssh $ssh): array
    {
        $p = Servers::profile($ssh->server);
        $questDir = Profile::get('quest', $p);
        $qDir = Ssh::q($questDir);
        $cmd = 'find ' . $qDir . ' -maxdepth 3 -type f \( -name "*.quest" -o -name "*.lua" \) 2>/dev/null | sort | while IFS= read -r f; do '
            . 'rel="${f#' . $questDir . '/}"; '
            . 'sz=$(stat -f %z "$f" 2>/dev/null || stat -c %s "$f" 2>/dev/null || echo 0); '
            . 'mt=$(stat -f %m "$f" 2>/dev/null || stat -c %Y "$f" 2>/dev/null || echo 0); '
            . 'printf "%s\t%s\t%s\n" "$rel" "$sz" "$mt"; done';
        $res = $ssh->run($cmd, 20);
        $files = [];
        foreach (preg_split('/\R/', trim($res['out'])) ?: [] as $line) {
            if ($line === '') continue;
            [$rel, $sz, $mt] = array_pad(explode("\t", $line, 3), 3, '0');
            $files[] = [
                'file' => $rel,
                'name' => basename($rel),
                'dir' => dirname($rel) === '.' ? '' : dirname($rel),
                'size' => (int) $sz,
                'size_fmt' => self::formatBytes((int) $sz),
                'mtime' => (int) $mt,
            ];
        }
        return ['dir' => $questDir, 'files' => $files, 'count' => count($files)];
    }

    /** Reads content of a quest file for inspection and fast edit (UTF-8 Turkish charset preservation). */
    public static function questRead(Ssh $ssh, string $file, ?array $actor = null): array
    {
        if ($actor !== null && ($actor['role'] ?? '') === 'viewer' && Files::isSensitive($file)) {
            throw new ApiError('İzleyici rolü hassas dosyaları görüntüleyemez.', 403, 'sensitive_file_restricted');
        }
        $p = Servers::profile($ssh->server);
        $questDir = Profile::get('quest', $p);
        $file = trim(ltrim($file, '/'));
        if ($file === '' || str_contains($file, '..')) {
            throw ApiError::validation('file', 'Geçersiz dosya.');
        }
        $full = $questDir . '/' . $file;
        $res = $ssh->run('cat ' . Ssh::q($full), 15);
        if ($res['code'] !== 0) {
            throw ApiError::notFound("Dosya okunamadı: $file");
        }
        $t = Text::toUtf8($res['out']);
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        return [
            'file' => $file,
            'content' => $t['text'],
            'encoding' => $t['encoding'],
            'bom' => $t['bom'],
            'lang' => ($ext === 'lua' ? 'lua' : 'quest'),
            'path' => $full,
        ];
    }

    /** Saves content of a quest file ensuring UTF-8 encoding with Turkish character preservation. */
    public static function questSave(Ssh $ssh, string $file, string $content, array $actor): array
    {
        $p = Servers::profile($ssh->server);
        $questDir = Profile::get('quest', $p);
        $file = trim(ltrim($file, '/'));
        if ($file === '' || str_contains($file, '..')) {
            throw ApiError::validation('file', 'Geçersiz dosya.');
        }
        $full = $questDir . '/' . $file;
        // Strip UTF-8 BOM if present (BOM causes Metin2 qc compiler to fail on line 1)
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        // Normalize line endings to Unix LF (\n). CRLF causes syntax errors in Metin2's qc lexer.
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        // Backup old version as .m2panel.bak before overwrite
        $ssh->run('cp -p ' . Ssh::q($full) . ' ' . Ssh::q($full . '.m2panel.bak') . ' 2>/dev/null', 10);
        // Clean UTF-8 string write (Turkish character support)
        $ok = $ssh->putAtomic($full, $content);
        if (!$ok) {
            throw new ApiError('Quest dosyası kaydedilemedi.', 500);
        }
        Audit::log('quest.save', $actor, $file);
        return ['saved' => true, 'file' => $file];
    }

    /** Compares two files on the server (or file vs backup) using diff -u. */
    public static function fileDiff(Ssh $ssh, string $file1, ?string $file2, ?array $actor = null): array
    {
        $p = Servers::profile($ssh->server);
        $root = Profile::get('root', $p);

        $norm1 = self::normalizeDiffPath($file1, $root);
        self::verifyDiffPathInsideRoot($ssh, $norm1, $root);

        if ($file2 === null || trim($file2) === '') {
            $norm2 = $norm1 . '.m2panel.bak';
        } else {
            $norm2 = self::normalizeDiffPath($file2, $root);
            self::verifyDiffPathInsideRoot($ssh, $norm2, $root);
        }

        if ($actor !== null && ($actor['role'] ?? '') === 'viewer') {
            if (Files::isSensitive($norm1) || Files::isSensitive($norm2)) {
                throw new ApiError('İzleyici rolü hassas dosyaları karşılaştıramaz.', 403, 'sensitive_file_restricted');
            }
        }

        $cmd = 'diff -u ' . Ssh::q($norm2) . ' ' . Ssh::q($norm1);
        $res = $ssh->run($cmd, 15);
        $raw = $res['out'];

        $lines = [];
        $added = 0;
        $removed = 0;
        foreach (preg_split('/\R/', $raw) ?: [] as $l) {
            if (str_starts_with($l, '---') || str_starts_with($l, '+++')) {
                $lines[] = ['type' => 'header', 'text' => $l];
            } elseif (str_starts_with($l, '@@')) {
                $lines[] = ['type' => 'hunk', 'text' => $l];
            } elseif (str_starts_with($l, '+')) {
                $added++;
                $lines[] = ['type' => 'add', 'text' => substr($l, 1)];
            } elseif (str_starts_with($l, '-')) {
                $removed++;
                $lines[] = ['type' => 'del', 'text' => substr($l, 1)];
            } else {
                $lines[] = ['type' => 'ctx', 'text' => str_starts_with($l, ' ') ? substr($l, 1) : $l];
            }
        }

        return [
            'file1' => $norm1,
            'file2' => $norm2,
            'has_diff' => !empty($lines),
            'added' => $added,
            'removed' => $removed,
            'lines' => $lines,
            'raw' => $raw,
        ];
    }

    public static function normalizeDiffPath(string $path, string $root): string
    {
        $path = trim($path);
        if ($path === '' || preg_match('/[\x00-\x1F\x7F]/', $path) || strlen($path) > 4096) {
            throw ApiError::validation('path', 'Geçersiz dosya yolu.');
        }
        if ($path[0] !== '/') {
            $path = $root . '/' . $path;
        }
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        $norm = '/' . implode('/', $parts);
        $rootClean = rtrim($root, '/');
        if ($norm !== $rootClean && !str_starts_with($norm, $rootClean . '/')) {
            throw new ApiError('Dosya yolu oyun kök dizininin (' . $root . ') dışında olamaz.', 403, 'outside_root');
        }
        return $norm;
    }

    public static function verifyDiffPathInsideRoot(Ssh $ssh, string $path, string $root): void
    {
        $sftp = $ssh->c;
        if ($sftp instanceof \phpseclib3\Net\SFTP) {
            $target = $sftp->file_exists($path) ? $path : dirname($path);
            $real = $sftp->realpath($target);
            if ($real !== false) {
                $rootReal = $sftp->realpath($root) ?: $root;
                $r1 = rtrim($rootReal, '/');
                $r2 = rtrim($root, '/');
                $in = ($real === $r1 || str_starts_with($real, $r1 . '/') || $real === $r2 || str_starts_with($real, $r2 . '/'));
                if (!$in) {
                    throw new ApiError('Bu konum symlink üzerinden oyun kök dizininin dışına çıkıyor.', 403, 'outside_root');
                }
            }
        }
    }

    public static function verifyBackupPath(Ssh $ssh, string $path): string
    {
        $p = Servers::profile($ssh->server);
        $backupDir = Profile::get('backup', $p);
        $path = trim($path);

        if ($path === '' || !str_starts_with($path, '/') || str_contains($path, '..') || preg_match('/[\x00-\x1F\x7F]/', $path)) {
            throw ApiError::validation('path', 'Geçersiz yedek yolu.');
        }

        $sftp = $ssh->c;
        $real = null;
        if ($sftp instanceof \phpseclib3\Net\SFTP) {
            $r = $sftp->realpath($path);
            if ($r !== false) {
                $real = $r;
            }
        }
        if ($real === null) {
            $cmdRes = $ssh->run('realpath ' . Ssh::q($path) . ' 2>/dev/null', 5);
            $out = trim($cmdRes['out']);
            if ($cmdRes['code'] === 0 && str_starts_with($out, '/')) {
                $real = $out;
            } else {
                $real = $path;
            }
        }

        $bReal = null;
        if ($sftp instanceof \phpseclib3\Net\SFTP) {
            $bReal = $sftp->realpath($backupDir) ?: $backupDir;
        } else {
            $bReal = $backupDir;
        }

        $b1 = rtrim($bReal, '/');
        $b2 = rtrim($backupDir, '/');

        $isUnderBackup = ($real === $b1 || str_starts_with($real, $b1 . '/') || $real === $b2 || str_starts_with($real, $b2 . '/'));
        $isUnderVarBackups = str_starts_with($real, '/var/backups/m2panel-');

        if (!$isUnderBackup && !$isUnderVarBackups) {
            throw new ApiError('Yedek dosyası yalnızca Profile backup klasörü veya /var/backups/m2panel-* altında olmalıdır.', 403, 'backup_path_invalid');
        }

        return $real;
    }

    /**
     * Güvenli izole test veritabanı adı kontrolü.
     * YALNIZCA m2restore_test_ önekiyle başlayan veritabanları üzerinde işlem yapılabilir.
     */
    public static function isSafeRestoreDatabaseName(string $dbName): bool
    {
        return (bool) preg_match('/^m2restore_test_[a-zA-Z0-9_]{1,40}$/', $dbName);
    }

    /**
     * Yeterli boş disk alanı kontrolü (Varsayılan olarak en az yedek boyutunun 3 katı).
     */
    public static function checkDiskSpaceSufficient(int $availableBytes, int $backupSizeBytes, int $multiplier = 3): bool
    {
        if ($backupSizeBytes <= 0) {
            return true;
        }
        return $availableBytes >= ($backupSizeBytes * $multiplier);
    }

    /**
     * Arşiv dosya listesini doğrular (Saf fonksiyon, fixture testlerine uygun).
     *
     * @param string[] $expectedFiles
     * @return array{valid: bool, error: ?string, files_count: int, missing: string[]}
     */
    public static function validateArchiveListing(string $tarOutput, array $expectedFiles = []): array
    {
        $lines = array_filter(preg_split('/\R/', $tarOutput) ?: []);
        if (empty($lines)) {
            return ['valid' => false, 'error' => 'Arşiv boş veya okunamadı.', 'files_count' => 0, 'missing' => $expectedFiles];
        }

        $filesCount = count($lines);
        $foundFiles = [];
        foreach ($lines as $line) {
            $clean = trim($line);
            foreach ($expectedFiles as $exp) {
                if (str_contains($clean, $exp)) {
                    $foundFiles[$exp] = true;
                }
            }
        }

        $missing = [];
        foreach ($expectedFiles as $exp) {
            if (!isset($foundFiles[$exp])) {
                $missing[] = $exp;
            }
        }

        if (!empty($missing)) {
            return [
                'valid' => false,
                'error' => 'Arşivde beklenen zorunlu bileşenler eksik: ' . implode(', ', $missing),
                'files_count' => $filesCount,
                'missing' => $missing,
            ];
        }

        return [
            'valid' => true,
            'error' => null,
            'files_count' => $filesCount,
            'missing' => [],
        ];
    }

    /**
     * SQL döküm içeriğini doğrular (Saf fonksiyon, fixture testlerine uygun).
     *
     * @param string[] $requiredPatterns
     * @return array{valid: bool, error: ?string, tables: string[], missing: string[]}
     */
    public static function validateSqlDumpContent(string $sqlSnippet, array $requiredPatterns = []): array
    {
        if (trim($sqlSnippet) === '') {
            return ['valid' => false, 'error' => 'SQL içeriği boş veya okunamadı.', 'tables' => [], 'missing' => $requiredPatterns];
        }

        if (empty($requiredPatterns)) {
            $requiredPatterns = ['CREATE TABLE', 'INSERT INTO'];
        }

        $foundPatterns = [];
        foreach ($requiredPatterns as $pat) {
            if (stripos($sqlSnippet, $pat) !== false) {
                $foundPatterns[$pat] = true;
            }
        }

        $missing = [];
        foreach ($requiredPatterns as $pat) {
            if (!isset($foundPatterns[$pat])) {
                $missing[] = $pat;
            }
        }

        preg_match_all('/CREATE TABLE\s+(?:IF NOT EXISTS\s+)?(?:`?[\w-]+`?\.)?`?([\w-]+)`?/i', $sqlSnippet, $m);
        $tables = array_values(array_unique($m[1] ?? []));

        if (!empty($missing)) {
            return [
                'valid' => false,
                'error' => 'SQL dosyasında beklenen yapılar eksik: ' . implode(', ', $missing),
                'tables' => $tables,
                'missing' => $missing,
            ];
        }

        return [
            'valid' => true,
            'error' => null,
            'tables' => $tables,
            'missing' => [],
        ];
    }

    /**
     * Yedeğin SHA-256 bütünlüğünü doğrular.
     */
    public static function backupVerifySha256(Ssh $ssh, string $path): array
    {
        $real = self::verifyBackupPath($ssh, $path);
        $manifestPath = $real . '.sha256';

        $hasManifest = trim($ssh->run('test -f ' . Ssh::q($manifestPath) . ' && echo "1"', 5)['out']) === '1';
        if (!$hasManifest) {
            // Manifest henüz yoksa hesapla ve kaydet
            $calcRes = $ssh->run('sha256 -q ' . Ssh::q($real) . ' 2>/dev/null || sha256sum ' . Ssh::q($real) . ' | awk "{print \$1}"', 30);
            $calcHash = trim($calcRes['out']);
            if ($calcHash !== '' && preg_match('/^[a-fA-F0-9]{64}$/', $calcHash)) {
                $ssh->run('printf "%s  %s\n" ' . Ssh::q($calcHash) . ' ' . Ssh::q(basename($real)) . ' > ' . Ssh::q($manifestPath), 5);
                return ['valid' => true, 'sha256' => strtolower($calcHash), 'created_manifest' => true];
            }
            return ['valid' => false, 'error' => 'SHA-256 manifesti bulunamadı ve hesaplanamadı.'];
        }

        $readManifest = trim($ssh->run('cat ' . Ssh::q($manifestPath), 5)['out']);
        preg_match('/([a-fA-F0-9]{64})/', $readManifest, $m);
        $expectedHash = strtolower($m[1] ?? '');

        $calcRes = $ssh->run('sha256 -q ' . Ssh::q($real) . ' 2>/dev/null || sha256sum ' . Ssh::q($real) . ' | awk "{print \$1}"', 30);
        $actualHash = strtolower(trim($calcRes['out']));

        $valid = ($expectedHash !== '' && $expectedHash === $actualHash);
        return [
            'valid' => $valid,
            'expected_sha256' => $expectedHash,
            'actual_sha256' => $actualHash,
            'error' => $valid ? null : 'SHA-256 sağlama toplamı eşleşmiyor! Yedek dosyası bozulmuş veya değiştirilmiş olabilir.',
        ];
    }

    /** Panel sunucusunda yedeklerin tutulduğu klasör (oyun sunucusundan bağımsız). */
    public const OFFSITE_DIR = 'backups-offsite';

    /** Panel tarafında tutulan azami yedek sayısı ve toplam boyut. */
    public const OFFSITE_KEEP = 10;
    public const OFFSITE_MAX_BYTES = 53687091200; // 50 GB

    /**
     * Bir yedeği oyun sunucusundan panel sunucusuna indirir.
     *
     * Aynı makinede duran yedek, yedek değildir: disk ölürse ikisi birlikte gider. Panel ayrı
     * bir makinede (Plesk web sunucusu) çalıştığı için yedeği oraya çekmek gerçek bir kopya
     * sağlar ve yeni bir kimlik bilgisi gerektirmez; var olan SSH bağlantısı kullanılır.
     *
     * İndirme sonrası SHA-256 karşılaştırılır: yarım inen bir dosya sessizce "yedek" sayılmaz.
     */
    public static function backupPull(Ssh $ssh, string $path, array $actor): array
    {
        $real = self::verifyBackupPath($ssh, $path);
        $name = basename($real);

        $sizeRes = $ssh->run('stat -f %z ' . Ssh::q($real) . ' 2>/dev/null || stat -c %s ' . Ssh::q($real) . ' 2>/dev/null || echo 0', 10);
        $remoteSize = (int) trim($sizeRes['out']);
        if ($remoteSize <= 0) {
            throw new ApiError('Yedek dosyası okunamadı veya boş.', 409, 'backup_unreadable');
        }

        $dir = Config::storage(self::OFFSITE_DIR);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $free = @disk_free_space($dir);
        if ($free !== false && $free < $remoteSize * 1.05) {
            throw new ApiError(sprintf(
                'Panel sunucusunda yeterli alan yok: %s gerekiyor, %s boş.',
                self::formatBytesLocal($remoteSize),
                self::formatBytesLocal((int) $free)
            ), 409, 'disk_space_insufficient');
        }

        // Uzak taraftaki özeti önce al: indirme sonrası karşılaştırılacak.
        $hashRes = $ssh->run('sha256 -q ' . Ssh::q($real) . ' 2>/dev/null || sha256sum ' . Ssh::q($real) . ' 2>/dev/null | awk "{print \$1}"', 600);
        $remoteHash = strtolower(trim($hashRes['out']));
        if (!preg_match('/^[a-f0-9]{64}$/', $remoteHash)) {
            $remoteHash = '';
        }

        $target = $dir . '/' . date('Ymd-His') . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
        $tmp = $target . '.part';

        @ignore_user_abort(true);
        @set_time_limit(0);

        // SFTP doğrudan dosyaya yazar: içerik belleğe alınmaz, gigabaytlık yedekler de iner.
        $ok = $ssh->c instanceof \phpseclib3\Net\SFTP ? $ssh->c->get($real, $tmp) : false;
        if ($ok === false || !is_file($tmp)) {
            @unlink($tmp);
            throw new ApiError('Yedek indirilemedi (SFTP).', 502, 'backup_pull_failed');
        }

        $localSize = (int) filesize($tmp);
        if ($localSize !== $remoteSize) {
            @unlink($tmp);
            throw new ApiError(sprintf(
                'İndirme yarım kaldı: %d bayt beklenirken %d bayt indi.',
                $remoteSize,
                $localSize
            ), 502, 'backup_pull_truncated');
        }

        if ($remoteHash !== '') {
            $localHash = strtolower((string) hash_file('sha256', $tmp));
            if ($localHash !== $remoteHash) {
                @unlink($tmp);
                throw new ApiError('İndirilen yedeğin SHA-256 özeti sunucudakiyle uyuşmuyor; kopya bozuk.', 502, 'backup_pull_mismatch');
            }
        }

        @rename($tmp, $target);
        @chmod($target, 0600);
        @file_put_contents($target . '.meta.json', json_encode([
            'source' => $real,
            'server' => (string) ($ssh->server['host'] ?? ''),
            'size' => $localSize,
            'sha256' => $remoteHash,
            'pulled_at' => time(),
            'by' => (string) ($actor['username'] ?? 'sistem'),
        ], JSON_UNESCAPED_SLASHES));

        $pruned = self::offsitePrune();

        Audit::log('backup.pull', $actor, $real, [
            'local' => basename($target),
            'size' => $localSize,
            'sha256_verified' => $remoteHash !== '',
            'pruned' => $pruned,
        ]);

        return [
            'ok' => true,
            'source' => $real,
            'local' => basename($target),
            'size' => $localSize,
            'size_fmt' => self::formatBytesLocal($localSize),
            'sha256_verified' => $remoteHash !== '',
            'pruned' => $pruned,
            'message' => $remoteHash !== ''
                ? "Yedek panel sunucusuna kopyalandı ve SHA-256 ile doğrulandı ({$name})."
                : "Yedek panel sunucusuna kopyalandı ({$name}). Sunucuda SHA-256 hesaplanamadı, boyut doğrulandı.",
        ];
    }

    /**
     * Panel sunucusundaki yedek kopyalarını listeler.
     */
    public static function offsiteList(): array
    {
        $dir = Config::storage(self::OFFSITE_DIR);
        $items = [];
        $total = 0;

        foreach (glob($dir . '/*') ?: [] as $f) {
            if (!is_file($f) || str_ends_with($f, '.meta.json') || str_ends_with($f, '.part')) {
                continue;
            }
            $meta = is_file($f . '.meta.json')
                ? json_decode((string) file_get_contents($f . '.meta.json'), true)
                : null;
            $size = (int) filesize($f);
            $total += $size;
            $items[] = [
                'name' => basename($f),
                'size' => $size,
                'size_fmt' => self::formatBytesLocal($size),
                'mtime' => (int) filemtime($f),
                'source' => is_array($meta) ? (string) ($meta['source'] ?? '') : '',
                'server' => is_array($meta) ? (string) ($meta['server'] ?? '') : '',
                'sha256' => is_array($meta) ? (string) ($meta['sha256'] ?? '') : '',
                'by' => is_array($meta) ? (string) ($meta['by'] ?? '') : '',
            ];
        }

        usort($items, static fn($a, $b) => $b['mtime'] <=> $a['mtime']);

        return [
            'items' => $items,
            'total_bytes' => $total,
            'total_size_fmt' => self::formatBytesLocal($total),
            'dir' => $dir,
            'keep' => self::OFFSITE_KEEP,
        ];
    }

    /**
     * Panel sunucusundaki bir yedek kopyasını siler.
     */
    public static function offsiteDelete(string $name, array $actor): array
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,200}$/', $name) || str_contains($name, '..')) {
            throw ApiError::validation('name', 'Geçersiz dosya adı.');
        }

        $file = Config::storage(self::OFFSITE_DIR) . '/' . $name;
        if (!is_file($file)) {
            throw ApiError::notFound('Kopya bulunamadı.');
        }

        @unlink($file);
        @unlink($file . '.meta.json');
        Audit::log('backup.offsite_delete', $actor, $name);

        return ['ok' => true, 'deleted' => $name];
    }

    /**
     * Sayı ve boyut sınırını aşan eski kopyaları siler.
     *
     * @return array<int,string> silinen dosya adları
     */
    private static function offsitePrune(): array
    {
        $list = self::offsiteList();
        $items = $list['items'];
        $deleted = [];
        $total = $list['total_bytes'];

        foreach ($items as $i => $it) {
            $overCount = $i >= self::OFFSITE_KEEP;
            $overSize = $total > self::OFFSITE_MAX_BYTES && $i > 0;
            if (!$overCount && !$overSize) {
                continue;
            }
            $f = Config::storage(self::OFFSITE_DIR) . '/' . $it['name'];
            @unlink($f);
            @unlink($f . '.meta.json');
            $total -= $it['size'];
            $deleted[] = $it['name'];
        }

        return $deleted;
    }

    private static function formatBytesLocal(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $v = (float) $bytes;
        while ($v >= 1024 && $i < count($units) - 1) {
            $v /= 1024;
            $i++;
        }
        return round($v, $i === 0 ? 0 : 2) . ' ' . $units[$i];
    }

    /**
     * İzole restore testi (Dry-run / Sandbox): Üretim ortamına dokunmadan izole geçici DB/tar testi yapar.
     */
    public static function backupTestRestore(Ssh $ssh, string $path, array $actor): array
    {
        $real = self::verifyBackupPath($ssh, $path);

        // 1. Dosya boyutu ve disk alanı ön kontrolü
        $sizeRes = $ssh->run('stat -f %z ' . Ssh::q($real) . ' 2>/dev/null || stat -c %s ' . Ssh::q($real) . ' 2>/dev/null || echo 0', 5);
        $sizeBytes = (int) trim($sizeRes['out']);

        $dfRes = $ssh->run('df -k ' . Ssh::q($real) . ' | tail -n 1', 5);
        $df = Status::parseDf($dfRes['out'] ?? '');
        $availBytes = $df ? ($df['free'] ?? 0) : 0;

        if (!self::checkDiskSpaceSufficient($availBytes, $sizeBytes, 3)) {
            throw new ApiError('Yedek test geri yüklemesi için yeterli boş disk alanı yok (En az yedek boyutunun 3 katı gereklidir).', 409, 'disk_space_insufficient', [
                'available_bytes' => $availBytes,
                'required_bytes' => $sizeBytes * 3,
            ]);
        }

        // 2. SHA-256 Bütünlük doğrulaması
        $shaCheck = self::backupVerifySha256($ssh, $real);

        $isSql = str_ends_with($real, '.sql') || str_ends_with($real, '.sql.gz');
        $details = [
            'sha256' => $shaCheck,
            'is_sql' => $isSql,
            'file_size' => $sizeBytes,
        ];

        if ($isSql) {
            // YALNIZCA m2restore_test_ önekli izole test veritabanı
            $testDb = 'm2restore_test_' . time() . '_' . mt_rand(100, 999);
            if (!self::isSafeRestoreDatabaseName($testDb)) {
                throw new \RuntimeException('Geçersiz izole test veritabanı adı.');
            }

            $mysql = Mysql::prepare($ssh, $actor);
            $cnf = Ssh::q($mysql['file']);

            try {
                // Test veritabanını oluştur
                $ssh->run('mysql --defaults-file=' . $cnf . ' -e "CREATE DATABASE IF NOT EXISTS \`' . $testDb . '\`" 2>&1', 15);

                // Yedeği test veritabanına aktar (hızlı doğrulama)
                $catCmd = str_ends_with($real, '.gz') ? 'zcat ' . Ssh::q($real) : 'cat ' . Ssh::q($real);
                $cmd = $catCmd . ' | head -c 10485760 | mysql --defaults-file=' . $cnf . ' ' . $testDb . ' 2>&1';
                $loadRes = $ssh->run($cmd, 60);

                // Tablo sayısını denetle
                $countRes = $ssh->run('mysql --defaults-file=' . $cnf . ' -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = \'' . $testDb . '\'" 2>&1', 10);
                $tableCount = (int) trim($countRes['out']);

                $details['tables_count'] = $tableCount;
                $details['sql_output'] = trim($loadRes['out']);
                $details['test_db'] = $testDb;
            } finally {
                // KESİNLİKLE YALNIZCA m2restore_test_ önekli test veritabanı temizlenir
                if (self::isSafeRestoreDatabaseName($testDb)) {
                    $ssh->run('mysql --defaults-file=' . $cnf . ' -e "DROP DATABASE IF EXISTS \`' . $testDb . '\`" 2>&1', 15);
                }
            }
        } else {
            // Arşiv bütünlüğü kontrolü (tar -tzf)
            $tarRes = $ssh->run('tar -tzf ' . Ssh::q($real) . ' 2>&1 | head -n 50', 30);
            $archiveValid = self::validateArchiveListing($tarRes['out'] ?? '');
            $details['archive'] = $archiveValid;
        }

        Audit::log('backup.test_restore', $actor, $real, ['is_sql' => $isSql]);

        return [
            'success' => true,
            'path' => $real,
            'details' => $details,
        ];
    }

    /** Restores an existing backup file (tar.gz archive or sql) with explicit confirmation and safety backup. */
    public static function backupRestore(Ssh $ssh, string $path, array $actor, bool $confirm = false): array
    {
        if (!$confirm) {
            throw new ApiError('Geri yükleme işlemi mevcut sunucu verilerini değiştirecektir. Devam etmek için onay vermelisiniz.', 422, 'confirmation_required');
        }

        $p = Servers::profile($ssh->server);
        $root = Profile::get('root', $p);
        $real = self::verifyBackupPath($ssh, $path);

        $isSql = str_ends_with($real, '.sql') || str_ends_with($real, '.sql.gz');

        // Geri yükleme öncesinde otomatik güvenlik yedeği al
        try {
            self::backupCreate($ssh, $isSql ? 'db' : 'files', $actor);
        } catch (Throwable) {
            // Güvenlik yedeği başarısız olsa da logla
        }

        if ($isSql) {
            $mysql = Mysql::prepare($ssh, $actor);
            $cnfFile = Ssh::q($mysql['file']);
            $catCmd = str_ends_with($real, '.gz') ? 'zcat ' . Ssh::q($real) : 'cat ' . Ssh::q($real);
            $cmd = $catCmd . ' | mysql --defaults-file=' . $cnfFile . ' 2>&1';
            $res = $ssh->run($cmd, 300);
        } else {
            // tar.gz backup
            $cmd = 'tar -xzf ' . Ssh::q($real) . ' -C ' . Ssh::q(dirname($root)) . ' 2>&1';
            $res = $ssh->run($cmd, 300);
        }

        if ($res['code'] !== 0) {
            Events::record(
                Events::TYPE_BACKUP_FAILED,
                Events::SEV_CRITICAL,
                'restore:' . basename($real),
                'Geri yükleme başarısız oldu: ' . trim($res['out']),
                'success',
                'failed',
                ['path' => $real, 'code' => $res['code']]
            );
        }

        Audit::log('backup.restore', $actor, $real, ['code' => $res['code']]);
        return [
            'success' => $res['code'] === 0,
            'output' => trim($res['out']),
            'path' => $real,
        ];
    }

    /** Detailed per-core memory and performance inspection. */
    public static function performanceStats(Ssh $ssh): array
    {
        $st = Status::cached($ssh);
        $services = $st['services'] ?? [];
        $metrics = $st['metrics'] ?? [];

        $coresPerf = [];
        $totalCoreMem = 0;
        foreach ($services as $s) {
            $mem = (float) ($s['mem_mb'] ?? 0);
            $totalCoreMem += $mem;
            $coresPerf[] = [
                'name' => $s['name'],
                'path' => $s['path'],
                'status' => $s['status'],
                'pid' => $s['pid'],
                'cpu' => $s['cpu'],
                'mem_mb' => $mem,
                'uptime' => $s['uptime'],
                'port' => $s['port'],
                'leak_suspect' => $mem > 1200,
            ];
        }

        return [
            'system' => $metrics['system'] ?? 'FreeBSD',
            'cpu_pct' => $metrics['cpu_pct'] ?? null,
            'ncpu' => $metrics['ncpu'] ?? null,
            'load' => $metrics['load'] ?? null,
            'mem_total' => $metrics['mem_total'] ?? null,
            'mem_used' => $metrics['mem_used'] ?? null,
            'disk' => $metrics['disk'] ?? null,
            'swap' => $metrics['swap'] ?? null,
            'network' => $metrics['network'] ?? [],
            'uptime_sec' => $metrics['uptime_sec'] ?? null,
            'connections' => $metrics['connections'] ?? null,
            'cores' => $coresPerf,
            'total_core_mem_mb' => round($totalCoreMem, 1),
            'checked_at' => $st['checked_at'] ?? time(),
            'stale' => $st['stale'] ?? false,
            'stale_reason' => $st['stale_reason'] ?? null,
            'age_seconds' => $st['age_seconds'] ?? 0,
            'events_summary' => Events::summary(),
        ];
    }

    /* =====================================================================
       Helpers
       ===================================================================== */

    private static function guessBinaryForCore(string $dir, array $p, ?object $ssh = null): ?string
    {
        $base = basename($dir);
        $shareBin = Profile::get('share', $p) . '/bin';
        $root = Profile::get('root', $p);

        // Check for direct symlink or binary in the core directory
        $checks = [
            $dir . '/' . ($base === 'db' ? 'db' : 'game'),
            $dir . '/' . ($base === 'db' ? 'srv1-db' : 'srv1-' . $base),
            $shareBin . '/' . ($base === 'db' ? 'db' : 'game'),
            $root . '/main/srv1/share/bin/' . ($base === 'db' ? 'db' : 'game'),
            $shareBin . '/game',
            $shareBin . '/db',
        ];

        if ($ssh !== null) {
            $testCmd = '';
            foreach ($checks as $bin) {
                $testCmd .= '[ -f ' . Ssh::q($bin) . ' -o -L ' . Ssh::q($bin) . ' ] && { echo ' . Ssh::q($bin) . '; exit 0; }; ';
            }
            try {
                $res = trim($ssh->run($testCmd, 5)['out'] ?? '');
                if ($res !== '') {
                    return $res;
                }
            } catch (\Throwable) {
                // fall through to convention
            }
        }

        return ($base === 'db' || str_contains($dir, '/db')) ? ($shareBin . '/db') : ($shareBin . '/game');
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 2) . ' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 0) . ' KB';
        }
        return $bytes . ' B';
    }
}

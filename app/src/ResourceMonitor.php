<?php
declare(strict_types=1);

namespace M2;

final class ResourceMonitor
{
    /**
     * ps çıktısını ayrıştırarak süreç listesi döner (Saf fonksiyon).
     * Desteklenen format: pid, rss, vsz, etime, command
     */
    public static function parseProcessListing(string $raw): array
    {
        $processes = [];
        $lines = preg_split('/\R/', trim($raw)) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^PID\s+/i', $line)) {
                continue;
            }

            // Örnek: 1234  245760  524288  01:45:10  /usr/game/cores/channel1/core1/game
            if (preg_match('/^(\d+)\s+(\d+)\s+(\d+)\s+(\S+)\s+(.+)$/', $line, $m)) {
                $pid = (int) $m[1];
                $rssKb = (int) $m[2];
                $vszKb = (int) $m[3];
                $etimeSec = Status::etime($m[4]) ?? 0;
                $comm = trim($m[5]);

                $processes[$pid] = [
                    'pid' => $pid,
                    'rss_kb' => $rssKb,
                    'vsz_kb' => $vszKb,
                    'etime_sec' => $etimeSec,
                    'comm' => $comm,
                ];
            }
        }

        return $processes;
    }

    /**
     * Profile çekirdekleri için süreç başına kaynak örneklemesi yapar ve DB'ye kaydeder.
     * Salt okunur allowlisted komut kullanır.
     */
    public static function sampleProcesses(object $ssh): array
    {
        if (!Db::configured()) {
            return [];
        }

        $p = Servers::profile($ssh->server);
        $cores = Profile::cores($p);
        if (empty($cores)) {
            return [];
        }

        // Salt okunur ps sorgusu
        $res = $ssh->run('ps -axo pid,rss,vsz,etime,command 2>/dev/null || ps -eo pid,rss,vsz,etime,cmd 2>/dev/null', 15);
        $procList = self::parseProcessListing($res['out'] ?? '');

        $now = time();
        $sampled = [];

        foreach ($cores as $c) {
            $coreName = (string) $c['name'];
            $rel = (string) ($c['rel'] ?? $coreName);
            $bin = (string) ($c['bin'] ?? 'game');

            // Çekirdeğe ait süreci bul
            $matchedProc = null;
            foreach ($procList as $proc) {
                $comm = $proc['comm'];
                // Dizin yolu veya çekirdek adı eşleşmesi
                if (str_contains($comm, $rel) || (str_contains($comm, $coreName) && str_contains($comm, $bin))) {
                    $matchedProc = $proc;
                    break;
                }
            }

            // Alternatif eşleşme: sadece binary adı (eğer tek process ise)
            if (!$matchedProc) {
                foreach ($procList as $proc) {
                    if (basename(explode(' ', $proc['comm'])[0]) === $bin && str_contains($proc['comm'], $coreName)) {
                        $matchedProc = $proc;
                        break;
                    }
                }
            }

            if ($matchedProc) {
                Db::insert('process_samples', [
                    'core' => $coreName,
                    'recorded_at' => $now,
                    'rss_kb' => (int) $matchedProc['rss_kb'],
                    'vsz_kb' => (int) $matchedProc['vsz_kb'],
                    'cpu_pct' => 0.0,
                    'etime_sec' => (int) $matchedProc['etime_sec'],
                ]);

                $sampled[$coreName] = [
                    'core' => $coreName,
                    'rss_kb' => (int) $matchedProc['rss_kb'],
                    'vsz_kb' => (int) $matchedProc['vsz_kb'],
                    'etime_sec' => (int) $matchedProc['etime_sec'],
                    'recorded_at' => $now,
                ];
            }
        }

        return $sampled;
    }

    /**
     * Eski örnekleri temizler (Temizlik YALNIZCA process_samples tablosunda yapılır).
     */
    public static function cleanupSamples(?int $retentionDays = null): int
    {
        if (!Db::configured()) {
            return 0;
        }

        $days = $retentionDays ?? (int) (Settings::get('process_sample_retention_days') ?: 7);
        $cutoff = time() - (max(1, $days) * 86400);

        return Db::exec('DELETE FROM process_samples WHERE recorded_at < ?', [$cutoff]);
    }

    /**
     * 6/24 saatlik pencerede RSS doğrusal eğilimini (slope) ve bellek sızıntısını analiz eder (Saf fonksiyon).
     * Yeniden başlatmada (etime sıfırlanması) pencereyi böler.
     * Güncelleme/deploy öncesi ve sonrası ortalama RSS farkını hesaplar.
     */
    public static function analyzeMemoryTrends(
        array $samples,
        int $windowSeconds = 86400,
        array $deployTimestamps = [],
        ?float $slopeThresholdMb = null,
        int $minSamples = 6
    ): array {
        $threshold = $slopeThresholdMb ?? (float) (Settings::get('leak_slope_threshold_mb_per_hour') ?: 50.0);

        // Çekirdeklere göre grupla
        $byCore = [];
        foreach ($samples as $s) {
            $core = (string) ($s['core'] ?? 'default');
            $byCore[$core][] = $s;
        }

        $trends = [];

        foreach ($byCore as $core => $coreSamples) {
            // Zamana göre sırala
            usort($coreSamples, static fn($a, $b) => ($a['recorded_at'] ?? 0) <=> ($b['recorded_at'] ?? 0));

            // Yeniden başlatma tespiti (etime_sec düşüşü) ve segmentlere ayırma
            $segments = [];
            $currentSegment = [];

            foreach ($coreSamples as $i => $sample) {
                if ($i > 0) {
                    $prevEtime = (int) ($coreSamples[$i - 1]['etime_sec'] ?? 0);
                    $currEtime = (int) ($sample['etime_sec'] ?? 0);

                    // etime_sec belirgin şekilde düşmüşse çekirdek yeniden başlamıştır
                    if ($currEtime < ($prevEtime - 10)) {
                        if (!empty($currentSegment)) {
                            $segments[] = $currentSegment;
                        }
                        $currentSegment = [];
                    }
                }
                $currentSegment[] = $sample;
            }
            if (!empty($currentSegment)) {
                $segments[] = $currentSegment;
            }

            // En son continuous çalışma segmentini analiz et
            $latestSegment = !empty($segments) ? end($segments) : [];
            $n = count($latestSegment);

            $slopeMbPerHour = 0.0;
            $totalGrowthMb = 0.0;
            $hasLeak = false;

            if ($n >= 2) {
                $t0 = (int) $latestSegment[0]['recorded_at'];
                $sumT = 0.0;
                $sumRss = 0.0;
                $sumTRss = 0.0;
                $sumT2 = 0.0;

                foreach ($latestSegment as $pt) {
                    $tHours = ((int) $pt['recorded_at'] - $t0) / 3600.0;
                    $rssMb = (float) $pt['rss_kb'] / 1024.0;

                    $sumT += $tHours;
                    $sumRss += $rssMb;
                    $sumTRss += ($tHours * $rssMb);
                    $sumT2 += ($tHours * $tHours);
                }

                $denom = ($n * $sumT2) - ($sumT * $sumT);
                if (abs($denom) > 1e-9) {
                    $slopeMbPerHour = (($n * $sumTRss) - ($sumT * $sumRss)) / $denom;
                }

                $rssStart = (float) $latestSegment[0]['rss_kb'] / 1024.0;
                $rssEnd = (float) $latestSegment[$n - 1]['rss_kb'] / 1024.0;
                $totalGrowthMb = $rssEnd - $rssStart;

                // Eşik kontrolleri: minimum örnek sayısı, pozitif eğim eşiği ve toplam büyüme
                if ($n >= $minSamples && $slopeMbPerHour >= $threshold && $totalGrowthMb >= 50.0) {
                    $hasLeak = true;
                }
            }

            // Deploy öncesi / sonrası ortalama RSS farkı
            $deployComparison = null;
            if (!empty($deployTimestamps)) {
                rsort($deployTimestamps);
                $latestDeploy = (int) $deployTimestamps[0];

                $preRss = [];
                $postRss = [];
                foreach ($coreSamples as $pt) {
                    $time = (int) $pt['recorded_at'];
                    $rssMb = (float) $pt['rss_kb'] / 1024.0;
                    if ($time < $latestDeploy) {
                        $preRss[] = $rssMb;
                    } else {
                        $postRss[] = $rssMb;
                    }
                }

                if (!empty($preRss) && !empty($postRss)) {
                    $avgPre = array_sum($preRss) / count($preRss);
                    $avgPost = array_sum($postRss) / count($postRss);
                    $deployComparison = [
                        'deploy_timestamp' => $latestDeploy,
                        'avg_pre_mb' => round($avgPre, 2),
                        'avg_post_mb' => round($avgPost, 2),
                        'diff_mb' => round($avgPost - $avgPre, 2),
                    ];
                }
            }

            $currentRssMb = !empty($coreSamples) ? round((float) end($coreSamples)['rss_kb'] / 1024.0, 2) : 0.0;

            $trends[$core] = [
                'core' => $core,
                'sample_count' => count($coreSamples),
                'active_segment_samples' => $n,
                'restarts_detected' => max(0, count($segments) - 1),
                'current_rss_mb' => $currentRssMb,
                'slope_mb_per_hour' => round($slopeMbPerHour, 2),
                'total_growth_mb' => round($totalGrowthMb, 2),
                'has_leak' => $hasLeak,
                'badge' => $hasLeak ? 'Şüpheli Büyüme (Olası Sızıntı)' : 'Normal',
                'deploy_comparison' => $deployComparison,
                'points' => array_map(static fn($p) => [
                    't' => (int) ($p['recorded_at'] ?? 0),
                    'rss_mb' => round((float) ($p['rss_kb'] ?? 0) / 1024.0, 2),
                    'vsz_mb' => round((float) ($p['vsz_kb'] ?? 0) / 1024.0, 2),
                    'etime' => (int) ($p['etime_sec'] ?? 0),
                ], array_slice($coreSamples, -100)),
            ];
        }

        return $trends;
    }

    /**
     * DB'den çekirdeklere ait son örnekleri çeker ve eğilim analizini döner.
     */
    public static function getTrends(int $windowSeconds = 86400): array
    {
        if (!Db::configured()) {
            return [];
        }

        $since = time() - $windowSeconds;
        $samples = Db::all('SELECT * FROM process_samples WHERE recorded_at >= ? ORDER BY recorded_at ASC', [$since]);

        // Deploy zamanlarını al
        $deploys = [];
        try {
            $rows = Db::all("SELECT installed_at FROM update_history WHERE status = 'installed' ORDER BY installed_at DESC LIMIT 5");
            $deploys = array_map(static fn($r) => (int) $r['installed_at'], $rows);
        } catch (\Throwable) {}

        return self::analyzeMemoryTrends($samples, $windowSeconds, $deploys);
    }

    /**
     * Sızıntı tespit edilen çekirdekler için alarmları Events tablosuna yazar.
     */
    public static function checkAndAlertLeaks(array $trends): array
    {
        $alerted = [];
        foreach ($trends as $core => $t) {
            if (!empty($t['has_leak'])) {
                $slope = $t['slope_mb_per_hour'];
                $growth = $t['total_growth_mb'];
                Events::record(
                    Events::TYPE_RAM_THRESHOLD,
                    Events::SEV_WARNING,
                    "leak:core:{$core}",
                    "Bellek sızıntısı şüphesi ({$core}): Saatte +{$slope} MB artış tespit edildi (Toplam artış: +{$growth} MB).",
                    (string) (Settings::get('leak_slope_threshold_mb_per_hour') ?: 50),
                    (string) $slope,
                    ['core' => $core, 'slope' => $slope, 'growth' => $growth]
                );
                $alerted[] = $core;
            }
        }
        return $alerted;
    }
}

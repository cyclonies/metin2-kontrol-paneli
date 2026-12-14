<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/**
 * item_proto / mob_proto teknik denetimi: db çekirdeğini açılışta düşüren ya da satırı sessizce
 * atlatan yapı hatalarını bulur ve tek alanı güvenli şekilde düzeltir. Oyun dengesi ACP'nin işi.
 * Dosya bayt bayt işlenir (sekme ve satır sonu ASCII): kodlama hiç dönüştürülmeden korunur.
 */
final class Proto
{
    public const KINDS = [
        'item' => ['proto' => 'item_proto.txt', 'names' => 'item_names.txt'],
        'mob' => ['proto' => 'mob_proto.txt', 'names' => 'mob_names.txt'],
    ];
    private const MAX_ISSUES = 300;
    private const VNUM_RE = '/^(\d+)(?:~(\d+))?$/';

    /* ---------------- saf (SSH'sız) kısım ---------------- */

    /** @return array{header: ?list<string>, rows: list<array{line:int, f:list<string>}>} */
    public static function parse(string $data): array
    {
        if (str_starts_with($data, "\xEF\xBB\xBF")) {
            $data = substr($data, 3);
        }
        $header = null;
        $rows = [];
        foreach (explode("\n", $data) as $i => $line) {
            $line = rtrim($line, "\r");
            if (trim($line) === '') continue;
            $f = explode("\t", $line);
            if ($header === null && $rows === [] && !preg_match(self::VNUM_RE, trim($f[0]))) {
                $header = $f;
                continue;
            }
            $rows[] = ['line' => $i + 1, 'f' => $f];
        }
        return ['header' => $header, 'rows' => $rows];
    }

    /**
     * @return array{rows:int, columns:int, counts: array<string,int>, issues: list<array{line:int, type:string, vnum:string, msg:string}>, truncated: bool}
     */
    public static function check(string $proto, ?string $names): array
    {
        $p = self::parse($proto);
        $cols = $p['header'] !== null ? count($p['header']) : count($p['rows'][0]['f'] ?? []);
        $issues = [];
        $counts = [];
        $add = static function (int $line, string $type, string $vnum, string $msg) use (&$issues, &$counts): void {
            $counts[$type] = ($counts[$type] ?? 0) + 1;
            if (count($issues) < self::MAX_ISSUES) {
                $issues[] = ['line' => $line, 'type' => $type, 'vnum' => $vnum, 'msg' => $msg];
            }
        };

        $singles = [];   // vnum => satır
        $ranges = [];    // [lo, hi, satır]
        foreach ($p['rows'] as $r) {
            $v = trim($r['f'][0]);
            if (count($r['f']) !== $cols) {
                $add($r['line'], 'columns', $v, count($r['f']) . " sütun var, başlıkta $cols. Eksik/fazla sekme satırı kaydırır.");
            }
            if (!preg_match(self::VNUM_RE, $v, $m)) {
                $add($r['line'], 'vnum', $v, "Geçersiz vnum: \"$v\"");
                continue;
            }
            $lo = (int) $m[1];
            $hi = isset($m[2]) ? (int) $m[2] : $lo;
            if ($hi < $lo) {
                $add($r['line'], 'vnum', $v, 'Aralığın sonu başından küçük.');
                continue;
            }
            if ($lo === $hi) {
                if (isset($singles[$lo])) {
                    $add($r['line'], 'duplicate', $v, "vnum $lo zaten {$singles[$lo]}. satırda var.");
                }
                $singles[$lo] ??= $r['line'];
            }
            foreach ($ranges as [$a, $b, $l]) {
                if ($lo <= $b && $hi >= $a) {
                    $add($r['line'], 'duplicate', $v, "{$l}. satırdaki $a~$b aralığıyla çakışıyor.");
                    break;
                }
            }
            if ($lo !== $hi) {
                foreach ($singles as $s => $l) {
                    if ($s >= $lo && $s <= $hi && $l !== $r['line']) {
                        $add($r['line'], 'duplicate', $v, "Aralık, {$l}. satırdaki vnum $s ile çakışıyor.");
                        break;
                    }
                }
                $ranges[] = [$lo, $hi, $r['line']];
            }
        }

        if ($names !== null) {
            $named = [];
            foreach (self::parse($names)['rows'] as $r) {
                $v = trim($r['f'][0]);
                if (!ctype_digit($v)) continue;
                $named[(int) $v] = true;
                $inRange = false;
                foreach ($ranges as [$a, $b]) {
                    if ((int) $v >= $a && (int) $v <= $b) { $inRange = true; break; }
                }
                if (!isset($singles[(int) $v]) && !$inRange) {
                    $add($r['line'], 'orphan_name', $v, "İsim dosyasında var, proto'da yok.");
                }
            }
            foreach ($singles as $v => $l) {
                if (!isset($named[$v])) $add($l, 'missing_name', (string) $v, 'İsim dosyasında karşılığı yok.');
            }
        }

        usort($issues, static fn($a, $b) => $a['line'] <=> $b['line']);
        return ['rows' => count($p['rows']), 'columns' => $cols, 'counts' => $counts, 'issues' => $issues, 'truncated' => array_sum($counts) > count($issues)];
    }

    /** vnum (tam eşleşme) ya da ikinci sütundaki ada göre en fazla $limit satır. */
    public static function find(string $proto, string $q, int $limit = 50): array
    {
        $p = self::parse($proto);
        $q = trim($q);
        $out = [];
        foreach ($p['rows'] as $r) {
            $hit = ctype_digit($q) ? trim($r['f'][0]) === $q : stripos($r['f'][1] ?? '', $q) !== false;
            if ($hit) {
                $out[] = $r;
                if (count($out) >= $limit) break;
            }
        }
        return ['header' => $p['header'], 'rows' => $out];
    }

    /** vnum satırının $col alanını $old → $new yapar; başka hiçbir bayta dokunmaz. */
    public static function setField(string $proto, string $vnum, int $col, string $old, string $new): string
    {
        if ($col < 1) {
            throw ApiError::validation('col', 'vnum sütunu buradan değiştirilemez.');
        }
        if (trim($new) === '') {
            throw ApiError::validation('value', 'Değer boş olamaz (db boş alanı 0 sayar ya da satırı atlar).');
        }
        if (preg_match('/[\t\r\n]/', $new)) {
            throw ApiError::validation('value', 'Değer sekme veya satır sonu içeremez (sütunları kaydırır).');
        }
        $lines = explode("\n", $proto);
        foreach ($lines as $i => $line) {
            $cr = str_ends_with($line, "\r");
            $f = explode("\t", $cr ? substr($line, 0, -1) : $line);
            if (trim(preg_replace('/^\xEF\xBB\xBF/', '', $f[0])) !== $vnum) continue;
            if (!array_key_exists($col, $f)) {
                throw ApiError::validation('col', 'Bu satırda o sütun yok.');
            }
            if ($f[$col] !== $old) {
                throw new ApiError('Alan siz görüntüledikten sonra değişmiş. Satırı yeniden yükleyin.', 409, 'conflict');
            }
            $f[$col] = $new;
            $lines[$i] = implode("\t", $f) . ($cr ? "\r" : '');
            return implode("\n", $lines);
        }
        throw ApiError::notFound("vnum $vnum bulunamadı.");
    }

    /* ---------------- sunucu kısmı ---------------- */

    /** @return array{0: string, 1: string} [proto yolu, isim yolu] */
    private static function paths(Ssh $ssh, string $kind): array
    {
        $conf = Profile::get('conf', Servers::profile($ssh->server));
        return [$conf . '/' . self::KINDS[$kind]['proto'], $conf . '/' . self::KINDS[$kind]['names']];
    }

    private static function read(Files $files, Ssh $ssh, string $path, bool $required = true): ?string
    {
        try {
            $path = $files->guard($path);
        } catch (ApiError $e) {
            if ($required) throw $e;
            return null;
        }
        $data = $ssh->c->get($path);
        if (!is_string($data)) {
            if ($required) throw new ApiError("Okunamadı: $path", 500);
            return null;
        }
        return $data;
    }

    public static function inspect(Ssh $ssh, array $actor, string $kind): array
    {
        $files = new Files($ssh, $actor);
        [$pp, $np] = self::paths($ssh, $kind);
        $names = self::read($files, $ssh, $np, false);
        $r = self::check(self::read($files, $ssh, $pp), $names);
        // Sorunlu satırlar UTF-8'e çevrilip gönderilir (vnum/mesaj zaten ASCII).
        return ['kind' => $kind, 'path' => $pp, 'names_path' => $names === null ? null : $np] + $r;
    }

    public static function search(Ssh $ssh, array $actor, string $kind, string $q): array
    {
        $files = new Files($ssh, $actor);
        [$pp] = self::paths($ssh, $kind);
        $raw = self::read($files, $ssh, $pp);
        $enc = Text::toUtf8($raw)['encoding'];
        $r = self::find($raw, $q);
        $u = static fn(array $f) => array_map(static fn($s) => Text::toUtf8($s, $enc)['text'], $f);
        return [
            'kind' => $kind,
            'path' => $pp,
            'encoding' => $enc,
            'header' => $r['header'] === null ? null : $u($r['header']),
            'rows' => array_map(static fn($row) => ['line' => $row['line'], 'f' => $u($row['f'])], $r['rows']),
        ];
    }

    public static function save(Ssh $ssh, array $actor, string $kind, string $vnum, int $col, string $old, string $new): array
    {
        $files = new Files($ssh, $actor);
        [$pp] = self::paths($ssh, $kind);
        $raw = self::read($files, $ssh, $pp);
        $enc = Text::toUtf8($raw)['encoding'];
        $out = self::setField($raw, $vnum, $col, Text::fromUtf8($old, $enc), Text::fromUtf8($new, $enc));
        // FileHistory 1 MB üstünü saklamıyor, proto genelde büyük: Quest'teki gibi yanına .m2panel.bak
        // bırakılır, Dosya Diff ekranı onunla karşılaştırır.
        $ssh->run('cp -p ' . Ssh::q($pp) . ' ' . Ssh::q($pp . '.m2panel.bak'), 15);
        $r = $files->restoreBytes($pp, $out, $actor);
        Audit::log('proto.save', $actor, $pp, ['vnum' => $vnum, 'col' => $col, 'old' => $old, 'new' => $new]);
        return $r + ['saved' => true, 'backup' => $pp . '.m2panel.bak'];
    }
}

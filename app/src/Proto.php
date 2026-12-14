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

    /* ---------------- satır bazında düzeltme (saf) ---------------- */

    public const FIX_OPS = [
        'proto' => ['drop_col', 'insert_col', 'set_vnum', 'delete_line', 'clone_row'],
        'names' => ['delete_line', 'append_name'],
    ];
    private const MAX_SIMILAR = 500;

    /** Satırın kimliği: siz görüntüledikten sonra değişmişse düzeltme reddedilir. */
    public static function lineHash(string $line): string
    {
        return substr(sha1(rtrim($line, "\r")), 0, 16);
    }

    /** @return list<string> */
    private static function fields(string $line): array
    {
        $line = rtrim($line, "\r");
        if (str_starts_with($line, "\xEF\xBB\xBF")) $line = substr($line, 3);
        return explode("\t", $line);
    }

    /** @return ?array{0:int,1:int} */
    private static function span(string $vnum): ?array
    {
        if (!preg_match(self::VNUM_RE, trim($vnum), $m)) return null;
        $lo = (int) $m[1];
        $hi = isset($m[2]) ? (int) $m[2] : $lo;
        return $hi < $lo ? null : [$lo, $hi];
    }

    private static function shape(string $s): string
    {
        $t = trim($s);
        if ($t === '') return 'e';
        if (is_numeric($t)) return 'n';
        if (preg_match('/^[A-Z0-9_|]+$/', $t)) return 't';
        return 'x';
    }

    /** Satırın ne kadar "örnek satıra benzediği": aynı değer 2, aynı türde değer 1 puan. */
    private static function likeness(array $f, array $ref): int
    {
        $s = 0;
        foreach ($f as $i => $v) {
            if (!array_key_exists($i, $ref)) continue;
            if ($v === $ref[$i]) $s += 2;
            elseif (self::shape($v) === self::shape($ref[$i])) $s += 1;
        }
        return $s;
    }

    /**
     * Fazla/eksik tek sütun için olası düzeltmeler, örnek satıra benzerliğe göre puanlanır.
     * En yüksek puan tek başına değilse best null döner: hangi sütun olduğuna kullanıcı karar verir.
     * @return array{candidates: list<array{col:int, score:int}>, best: ?int}
     */
    public static function columnCandidates(array $f, array $ref, int $cols): array
    {
        $out = [];
        $result = [];
        $n = count($f);
        if ($n === $cols + 1) {
            for ($c = 1; $c < $n; $c++) {
                $g = $f;
                array_splice($g, $c, 1);
                $out[] = ['col' => $c, 'score' => self::likeness($g, $ref)];
                $result[$c] = $g;
            }
        } elseif ($n === $cols - 1) {
            for ($c = 1; $c <= $n; $c++) {
                $g = $f;
                array_splice($g, $c, 0, [$ref[$c] ?? '0']);
                $out[] = ['col' => $c, 'score' => self::likeness($g, $ref) - 2];
                $result[$c] = $f;
                array_splice($result[$c], $c, 0, ["\0"]);   // eklenen yer, değerden bağımsız
            }
        }
        usort($out, static fn($a, $b) => $b['score'] <=> $a['score'] ?: $a['col'] <=> $b['col']);
        // Eşit puanlılar aynı satırı üretiyorsa (ör. yan yana iki "100" alanından biri fazla) seçim
        // aslında tek: belirsiz sayılmaz. Farklı satır üretiyorlarsa karar kullanıcıya kalır.
        $best = null;
        if ($out !== []) {
            $top = array_filter($out, static fn($c) => $c['score'] === $out[0]['score']);
            $same = count(array_unique(array_map(static fn($c) => serialize($result[$c['col']]), $top))) === 1;
            if ($same) $best = $out[0]['col'];
        }
        return ['candidates' => $out, 'best' => $best];
    }

    /** Aralıklar ve tekil vnum'lar dışında kalan, $from'dan büyük ilk boş vnum. */
    private static function freeVnum(array $rows, int $from): int
    {
        $spans = [];
        foreach ($rows as $r) {
            if ($s = self::span($r['f'][0])) $spans[] = $s;
        }
        $v = $from + 1;
        do {
            $taken = false;
            foreach ($spans as [$a, $b]) {
                if ($v >= $a && $v <= $b) { $taken = true; $v = $b + 1; break; }
            }
        } while ($taken);
        return $v;
    }

    private static function rowAt(array $rows, int $line): ?array
    {
        foreach ($rows as $r) {
            if ($r['line'] === $line) return $r;
        }
        return null;
    }

    /**
     * Denetimdeki bir sorun için düzeltme planı: ilgili satırlar (alanları ve kimlikleriyle) ve öneriler.
     * Hiçbir şeyi değiştirmez; karar ve önizleme arayüzde.
     */
    public static function plan(string $proto, ?string $names, int $line, string $type): array
    {
        $p = self::parse($proto);
        $cols = $p['header'] !== null ? count($p['header']) : count($p['rows'][0]['f'] ?? []);
        $raw = explode("\n", $proto);
        $row = static fn(array $r, string $file, array $src) => [
            'file' => $file, 'line' => $r['line'], 'f' => $r['f'], 'hash' => self::lineHash($src[$r['line'] - 1]),
        ];
        $out = ['type' => $type, 'line' => $line, 'header' => $p['header'], 'cols' => $cols];

        if ($type === 'orphan_name') {
            if ($names === null) throw ApiError::notFound('İsim dosyası bulunamadı.');
            $np = self::parse($names);
            $r = self::rowAt($np['rows'], $line) ?? throw ApiError::notFound("İsim dosyasında $line. satır yok.");
            $v = (int) trim($r['f'][0]);
            $tpl = null;
            foreach ($p['rows'] as $pr) {
                $s = self::span($pr['f'][0]);
                if ($s && $s[0] === $s[1] && $s[0] < $v && count($pr['f']) === $cols && ($tpl === null || $s[0] > (int) $tpl['f'][0])) {
                    $tpl = $pr;
                }
            }
            return $out + [
                'rows' => [$row($r, 'names', explode("\n", $names))],
                'template' => $tpl === null ? null : $row($tpl, 'proto', $raw),
            ];
        }

        $r = self::rowAt($p['rows'], $line) ?? throw ApiError::notFound("Proto'da $line. satır yok (dosya değişmiş olabilir, yeniden denetleyin).");

        if ($type === 'columns') {
            // Örnek satır: en yakın (önce yukarı) sağlam satır.
            $byLine = array_column($p['rows'], null, 'line');
            $ref = null;
            for ($d = 1; $d <= 2000 && $ref === null; $d++) {
                foreach ([$line - $d, $line + $d] as $l) {
                    $c = $byLine[$l] ?? null;
                    if ($c && count($c['f']) === $cols && self::span($c['f'][0])) { $ref = $c; break; }
                }
            }
            $refF = $ref['f'] ?? ($p['header'] ?? []);
            $similar = [];
            foreach ($p['rows'] as $o) {
                if ($o['line'] !== $line && count($o['f']) === count($r['f']) && count($similar) < self::MAX_SIMILAR) {
                    $similar[] = $row($o, 'proto', $raw) + ['best' => self::columnCandidates($o['f'], $refF, $cols)['best']];
                }
            }
            return $out + [
                'rows' => [$row($r, 'proto', $raw)],
                'reference' => $ref === null ? null : $row($ref, 'proto', $raw),
                'similar' => $similar,
            ] + self::columnCandidates($r['f'], $refF, $cols);
        }

        if ($type === 'duplicate') {
            $s = self::span($r['f'][0]) ?? throw ApiError::validation('line', 'Satırın vnum alanı geçersiz.');
            $rows = [];
            foreach ($p['rows'] as $o) {
                $t = self::span($o['f'][0]);
                if ($t && $t[0] <= $s[1] && $t[1] >= $s[0]) $rows[] = $row($o, 'proto', $raw);
            }
            return $out + ['rows' => $rows, 'free_vnum' => self::freeVnum($p['rows'], $s[1])];
        }

        if ($type === 'vnum') {
            $prev = 0;
            foreach ($p['rows'] as $o) {
                if ($o['line'] >= $line) break;
                if ($t = self::span($o['f'][0])) $prev = $t[1];
            }
            return $out + ['rows' => [$row($r, 'proto', $raw)], 'free_vnum' => self::freeVnum($p['rows'], $prev)];
        }

        if ($type === 'missing_name') {
            if ($names === null) throw ApiError::notFound('İsim dosyası bulunamadı.');
            return $out + ['rows' => [$row($r, 'proto', $raw)], 'name' => $r['f'][1] ?? ''];
        }

        throw ApiError::validation('type', 'Bu sorun türü için düzeltme yok.');
    }

    private static function cleanValue(mixed $v, string $what): string
    {
        $v = is_string($v) ? $v : '';
        if (trim($v) === '') throw ApiError::validation('value', "$what boş olamaz.");
        if (preg_match('/[\t\r\n]/', $v)) throw ApiError::validation('value', "$what sekme veya satır sonu içeremez.");
        return $v;
    }

    /**
     * Düzeltmeleri dosyaya uygular. Her işlem satır numarası + kimliğiyle gelir; kimlik tutmazsa
     * (dosya arada değişmişse) hiçbiri uygulanmaz. Dokunulmayan baytlar aynen kalır.
     * @param list<array<string,mixed>> $ops
     * @return array{data: string, changes: list<array{line:int, op:string, before:?string, after:?string}>}
     */
    public static function applyOps(string $data, string $file, array $ops): array
    {
        if (!isset(self::FIX_OPS[$file])) throw ApiError::validation('file', 'Geçersiz dosya.');
        if ($ops === []) throw ApiError::validation('ops', 'Uygulanacak düzeltme yok.');
        $lines = explode("\n", $data);
        $cr = str_contains($data, "\r\n") ? "\r" : '';
        $headerIdx = null;
        foreach ($lines as $i => $l) {
            if (trim($l) === '') continue;
            if (!self::span(self::fields($l)[0])) $headerIdx = $i;
            break;
        }
        $repl = [];      // idx => ?string (null: silinir)
        $after = [];     // idx => list<string>  (-1: en başa)
        $changes = [];
        $claimed = [];   // yeni vnum => [lo, hi]

        $target = static function (array $op) use ($lines, $headerIdx, &$repl): int {
            $idx = (int) ($op['line'] ?? 0) - 1;
            if ($idx < 0 || !isset($lines[$idx]) || trim($lines[$idx]) === '' || $idx === $headerIdx) {
                throw ApiError::validation('line', 'Satır bulunamadı: ' . ($idx + 1));
            }
            if (($op['hash'] ?? '') !== self::lineHash($lines[$idx])) {
                throw new ApiError(($idx + 1) . '. satır siz görüntüledikten sonra değişmiş. Yeniden denetleyin.', 409, 'conflict');
            }
            if (array_key_exists($idx, $repl)) {
                throw ApiError::validation('ops', ($idx + 1) . '. satıra birden fazla düzeltme gönderildi.');
            }
            return $idx;
        };
        $join = static function (array $f, string $orig): string {
            $bom = str_starts_with($orig, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
            return $bom . implode("\t", $f) . (str_ends_with($orig, "\r") ? "\r" : '');
        };

        foreach ($ops as $op) {
            $name = (string) ($op['op'] ?? '');
            if (!in_array($name, self::FIX_OPS[$file], true)) {
                throw ApiError::validation('op', "Bu dosyada \"$name\" düzeltmesi yapılamaz.");
            }

            if ($name === 'append_name') {
                $v = trim((string) ($op['vnum'] ?? ''));
                if (!ctype_digit($v)) throw ApiError::validation('vnum', 'Geçersiz vnum.');
                $text = self::cleanValue($op['value'] ?? '', 'İsim');
                $pos = $headerIdx ?? -1;
                foreach ($lines as $i => $l) {
                    if (trim($l) === '' || $i === $headerIdx) continue;
                    $lv = trim(self::fields($l)[0]);
                    if ($lv === $v) throw new ApiError("vnum $v isim dosyasında zaten var.", 409, 'conflict');
                    if (ctype_digit($lv) && (int) $lv < (int) $v) $pos = $i;
                }
                $new = $v . "\t" . $text . $cr;
                $after[$pos][] = $new;
                $changes[] = ['line' => $pos + 2, 'op' => $name, 'before' => null, 'after' => rtrim($new, "\r")];
                continue;
            }

            $idx = $target($op);
            $orig = $lines[$idx];
            $f = self::fields($orig);
            switch ($name) {
                case 'delete_line':
                    $repl[$idx] = null;
                    $changes[] = ['line' => $idx + 1, 'op' => $name, 'before' => rtrim($orig, "\r"), 'after' => null];
                    continue 2;
                case 'drop_col':
                    $c = (int) ($op['col'] ?? -1);
                    if ($c < 1 || $c >= count($f)) throw ApiError::validation('col', 'Silinecek sütun bu satırda yok.');
                    array_splice($f, $c, 1);
                    break;
                case 'insert_col':
                    $c = (int) ($op['col'] ?? -1);
                    if ($c < 1 || $c > count($f)) throw ApiError::validation('col', 'Sütun bu konuma eklenemez.');
                    array_splice($f, $c, 0, [self::cleanValue($op['value'] ?? '', 'Eklenecek değer')]);
                    break;
                case 'set_vnum':
                    $v = trim(self::cleanValue($op['value'] ?? '', 'vnum'));
                    $s = self::span($v) ?? throw ApiError::validation('value', "Geçersiz vnum: \"$v\"");
                    $f[0] = $v;
                    $claimed[$v] = $s;
                    break;
                case 'clone_row':
                    $v = trim(self::cleanValue($op['vnum'] ?? '', 'vnum'));
                    $s = self::span($v) ?? throw ApiError::validation('vnum', "Geçersiz vnum: \"$v\"");
                    $f[0] = $v;
                    if (isset($op['value']) && $op['value'] !== '' && isset($f[1])) $f[1] = self::cleanValue($op['value'], 'İsim');
                    $claimed[$v] = $s;
                    $new = implode("\t", $f) . (str_ends_with($orig, "\r") ? "\r" : $cr);
                    $after[$idx][] = $new;
                    $repl[$idx] = $orig;   // şablon satırına başka düzeltme gelmesin
                    $changes[] = ['line' => $idx + 2, 'op' => $name, 'before' => null, 'after' => rtrim($new, "\r")];
                    continue 2;
            }
            if (!self::span($f[0])) throw ApiError::validation('col', ($idx + 1) . '. satırda vnum alanı bozulur.');
            $repl[$idx] = $join($f, $orig);
            $changes[] = ['line' => $idx + 1, 'op' => $name, 'before' => rtrim($orig, "\r"), 'after' => implode("\t", $f)];
        }

        $out = [];
        foreach ($after[-1] ?? [] as $n) $out[] = $n;
        foreach ($lines as $i => $l) {
            if (array_key_exists($i, $repl)) {
                if ($repl[$i] !== null) $out[] = $repl[$i];
            } else {
                $out[] = $l;
            }
            foreach ($after[$i] ?? [] as $n) $out[] = $n;
        }
        $result = implode("\n", $out);

        if ($claimed !== []) {
            $spans = [];
            foreach (self::parse($result)['rows'] as $r) {
                if ($s = self::span($r['f'][0])) $spans[] = $s;
            }
            foreach ($claimed as $v => [$lo, $hi]) {
                $hits = count(array_filter($spans, static fn($s) => $s[0] <= $hi && $s[1] >= $lo));
                if ($hits > 1) throw new ApiError("vnum $v dosyada zaten kullanılıyor; boş bir vnum seçin.", 409, 'conflict');
            }
        }
        usort($changes, static fn($a, $b) => $a['line'] <=> $b['line']);
        return ['data' => $result, 'changes' => $changes];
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
        $src = explode("\n", $raw);
        $u = static fn(array $f) => array_map(static fn($s) => Text::toUtf8($s, $enc)['text'], $f);
        return [
            'kind' => $kind,
            'path' => $pp,
            'encoding' => $enc,
            'header' => $r['header'] === null ? null : $u($r['header']),
            'rows' => array_map(static fn($row) => ['line' => $row['line'], 'f' => $u($row['f']), 'hash' => self::lineHash($src[$row['line'] - 1])], $r['rows']),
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

    /** Denetimdeki bir sorunun düzeltme planı; alanlar UTF-8'e çevrilir, kimlikler ham baytlardan. */
    public static function fixPlan(Ssh $ssh, array $actor, string $kind, int $line, string $type): array
    {
        $files = new Files($ssh, $actor);
        [$pp, $np] = self::paths($ssh, $kind);
        $raw = self::read($files, $ssh, $pp);
        $names = self::read($files, $ssh, $np, false);
        $enc = ['proto' => Text::toUtf8($raw)['encoding'], 'names' => $names === null ? 'utf-8' : Text::toUtf8($names)['encoding']];
        $plan = self::plan($raw, $names, $line, $type);
        $u = static fn(array $f, string $file) => array_map(static fn($s) => Text::toUtf8($s, $enc[$file])['text'], $f);
        $conv = static fn(?array $r) => $r === null ? null : ['f' => $u($r['f'], $r['file'])] + $r;
        $plan['header'] = $plan['header'] === null ? null : $u($plan['header'], 'proto');
        $plan['rows'] = array_map($conv, $plan['rows']);
        foreach (['reference', 'template'] as $k) {
            if (array_key_exists($k, $plan)) $plan[$k] = $conv($plan[$k]);
        }
        if (isset($plan['similar'])) $plan['similar'] = array_map($conv, $plan['similar']);
        if (isset($plan['name'])) $plan['name'] = Text::toUtf8($plan['name'], $enc['proto'])['text'];
        return ['kind' => $kind, 'path' => $pp, 'names_path' => $names === null ? null : $np, 'encoding' => $enc] + $plan;
    }

    /**
     * Satır düzeltmelerini uygular ($dryRun: yalnızca önce/sonra önizlemesi döner). Kayıttan önce
     * dosyanın yanına .m2panel.bak bırakılır ve işlem denetim kaydına yazılır.
     * @param list<array<string,mixed>> $ops  (value/name alanları UTF-8)
     */
    public static function fix(Ssh $ssh, array $actor, string $kind, string $file, array $ops, bool $dryRun): array
    {
        $files = new Files($ssh, $actor);
        [$pp, $np] = self::paths($ssh, $kind);
        $path = $file === 'names' ? $np : $pp;
        $raw = self::read($files, $ssh, $path);
        $enc = Text::toUtf8($raw)['encoding'];
        foreach ($ops as &$op) {
            foreach (['value', 'vnum'] as $k) {
                if (isset($op[$k]) && is_string($op[$k])) $op[$k] = Text::fromUtf8($op[$k], $enc);
            }
        }
        unset($op);
        $r = self::applyOps($raw, $file, $ops);
        $u = static fn(?string $s) => $s === null ? null : explode("\t", Text::toUtf8($s, $enc)['text']);
        $changes = array_map(static fn($c) => ['line' => $c['line'], 'op' => $c['op'], 'before' => $u($c['before']), 'after' => $u($c['after'])], $r['changes']);
        $out = ['kind' => $kind, 'file' => $file, 'path' => $path, 'changes' => $changes];
        if ($dryRun) return $out + ['saved' => false];

        $ssh->run('cp -p ' . Ssh::q($path) . ' ' . Ssh::q($path . '.m2panel.bak'), 15);
        $w = $files->restoreBytes($path, $r['data'], $actor);
        Audit::log('proto.fix', $actor, $path, [
            'ops' => array_map(static fn($c) => $c['op'] . '@' . $c['line'], $r['changes']),
        ]);
        return $out + $w + ['saved' => true, 'backup' => $path . '.m2panel.bak'];
    }
}

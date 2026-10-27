<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/**
 * Package / security-tool / build-dependency catalog.
 *
 * Three layers, later ones win:
 *   1. built-in   — the constants shipped with the panel (always works, also offline)
 *   2. remote     — the central catalog (self-hosted API or local catalog.json),
 *                   cached in storage/cache, refreshed every few hours with ETag
 *   3. custom     — the panel owner's own packages and tools (settings; never overwritten)
 *
 * Remote data is untrusted input: every field is validated (names, port origins, regexes,
 * service names, file paths, URLs, lengths). Invalid entries are dropped, a broken document is
 * rejected as a whole and the previous copy stays in use. Nothing from the catalog is executed
 * on its own: commands are only typed into the terminal when the admin clicks.
 */
final class Catalog
{
    public const DEFAULT_URL = '';
    public const SCHEMA = 1;
    private const TTL = 6 * 3600;           // refresh after
    private const RETRY = 10 * 60;          // after a failed fetch, wait before trying again
    private const NAME_RE = '/^[A-Za-z0-9][A-Za-z0-9._+-]{0,79}$/';
    private const ORIGIN_RE = '#^[a-z0-9_-]+/[A-Za-z0-9._+-]{1,79}$#';
    private const KEY_RE = '/^[a-z0-9][a-z0-9_-]{0,39}$/';
    private const SPECIAL = ['pf', 'fail2ban', 'sshguard', 'blacklistd', 'logcheck'];
    /** scans implemented by Security::scan() — a catalog cannot add new scan scripts */
    public const SCANS = ['pkgaudit', 'lynis', 'rkhunter', 'chkrootkit', 'clamav', 'aide', 'nmap', 'ssh-audit'];

    private static ?array $merged = null;

    /* ================================================================== public view */

    public static function packages(): array
    {
        return self::merged()['packages'];
    }

    public static function security(): array
    {
        return self::merged()['security'];
    }

    public static function build(): array
    {
        return self::merged()['build'];
    }

    public static function url(): string
    {
        $u = trim((string) Settings::get('catalog_url'));
        return $u !== '' ? rtrim($u, '/') : rtrim((string) Config::get('catalog.url', self::DEFAULT_URL), '/');
    }

    public static function enabled(): bool
    {
        return (bool) Settings::get('catalog_enabled');
    }

    /** Where the catalog came from, for the UI. */
    public static function status(): array
    {
        $c = self::readCache();
        $m = self::merged();
        $custom = self::custom();
        return [
            'enabled' => self::enabled(),
            'url' => self::url() ?: 'Yerel katalog (app/catalog.json)',
            'source' => $m['meta']['source'],
            'version' => $m['meta']['version'],
            'name' => $m['meta']['name'],
            'fetched_at' => $c['fetched_at'] ?? null,
            'checked_at' => $c['checked_at'] ?? null,
            'error' => $c['error'] ?? null,
            'skipped' => $c['skipped'] ?? 0,
            'counts' => [
                'packages' => array_sum(array_map(static fn($x) => count($x[1]), $m['packages']['catalog'])),
                'families' => count($m['packages']['families']),
                'tools' => count($m['security']['tools']),
            ],
            'custom' => ['packages' => count($custom['packages']), 'tools' => count($custom['tools'])],
        ];
    }

    /**
     * Fetches the remote catalog when it is due (or $force). Never throws for network trouble:
     * the error is recorded and the cached / built-in copy stays in use.
     */
    public static function refresh(bool $force = false): array
    {
        if (!self::enabled()) {
            return self::status();
        }
        $c = self::readCache();
        $now = time();
        if (!$force) {
            $fresh = isset($c['fetched_at']) && $now - (int) ($c['checked_at'] ?? $c['fetched_at']) < self::TTL;
            $waiting = isset($c['error']) && $now - (int) ($c['checked_at'] ?? 0) < self::RETRY;
            if ($fresh || $waiting) {
                return self::status();
            }
        }
        $url = self::url();
        $localCatalog = dirname(__DIR__) . '/catalog.json';
        if ($url === '' || str_contains($url, 'localhost') || str_contains($url, '127.0.0.1')) {
            if (is_file($localCatalog)) {
                $doc = json_decode((string) file_get_contents($localCatalog), true);
                if (is_array($doc)) {
                    try {
                        [$data, $skipped] = self::validate($doc);
                        self::writeCache(['data' => $data, 'etag' => md5_file($localCatalog), 'fetched_at' => $now, 'checked_at' => $now, 'error' => null, 'skipped' => $skipped, 'url' => $url]);
                        self::$merged = null;
                        return self::status();
                    } catch (\Throwable $e) {
                        self::writeCache(['error' => 'Yerel katalog okunamadı: ' . $e->getMessage(), 'checked_at' => $now] + $c);
                        return self::status();
                    }
                }
            }
        }
        if (!preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#', $url)) {
            self::writeCache(['error' => 'Katalog adresi geçersiz veya https:// kullanmıyor.', 'checked_at' => $now] + $c);
            return self::status();
        }
        $fetchUrl = str_ends_with($url, '/catalog') ? $url : $url . '/catalog';
        try {
            self::assertSafePublicUrl($fetchUrl);
        } catch (\Throwable $e) {
            self::writeCache(['error' => $e->getMessage(), 'checked_at' => $now] + $c);
            return self::status();
        }
        [$code, $body, $etag, $err] = self::http($fetchUrl, $force ? null : ($c['etag'] ?? null));
        if ($code === 304 && isset($c['data'])) {
            self::writeCache(['checked_at' => $now, 'error' => null] + $c);
        } elseif ($code === 200) {
            $doc = json_decode((string) $body, true);
            try {
                [$data, $skipped] = self::validate(is_array($doc) ? $doc : throw new \RuntimeException('JSON okunamadı'), true);
                self::writeCache(['data' => $data, 'etag' => $etag, 'fetched_at' => $now, 'checked_at' => $now, 'error' => null, 'skipped' => $skipped, 'url' => $url]);
            } catch (\Throwable $e) {
                self::writeCache(['error' => 'Katalog reddedildi: ' . mb_substr($e->getMessage(), 0, 200), 'checked_at' => $now] + $c);
            }
        } else {
            $host = (string) parse_url($url, PHP_URL_HOST);
            $msg = $err ?: match (true) {
                $code === 404 => "$host katalog yayınlamıyor (HTTP 404) — api klasörü henüz yüklenmemiş olabilir.",
                $code === 401 => "$host erişim anahtarı istiyor (HTTP 401).",
                $code === 429 => "$host çok fazla istek nedeniyle bekletiyor (HTTP 429).",
                $code >= 500 => "$host katalog sunucusunda hata (HTTP $code).",
                default => "Katalog sunucusu yanıt vermedi (HTTP $code).",
            };
            self::writeCache(['error' => $msg, 'checked_at' => $now] + $c);
        }
        self::$merged = null;
        return self::status();
    }

    /* ================================================================== custom entries */

    public static function custom(): array
    {
        $c = Settings::get('custom_catalog');
        $c = is_array($c) ? $c : [];
        return ['packages' => array_values((array) ($c['packages'] ?? [])), 'tools' => array_values((array) ($c['tools'] ?? []))];
    }

    public static function saveCustomPackage(array $in, array $actor): array
    {
        $p = [
            'name' => trim((string) ($in['name'] ?? '')),
            'origin' => trim((string) ($in['origin'] ?? '')),
            'title' => self::text($in['title'] ?? '', 80),
            'desc' => self::text($in['desc'] ?? '', 400),
            'cat' => trim((string) ($in['cat'] ?? 'custom')),
        ];
        if (!preg_match(self::NAME_RE, $p['name'])) {
            throw ApiError::validation('name', 'Paket adı yalnızca harf, rakam, nokta, tire, artı ve alt çizgi içerebilir (ör. htop, py311-pip).');
        }
        if (!preg_match(self::ORIGIN_RE, $p['origin'])) {
            throw ApiError::validation('origin', 'Port yolu “kategori/ad” biçiminde olmalı (ör. sysutils/htop).');
        }
        if (!preg_match(self::KEY_RE, $p['cat'])) {
            $p['cat'] = 'custom';
        }
        $p['title'] = $p['title'] !== '' ? $p['title'] : $p['name'];
        $c = self::custom();
        $c['packages'] = array_values(array_filter($c['packages'], static fn($x) => ($x['name'] ?? '') !== $p['name']));
        if (count($c['packages']) >= 200) {
            throw ApiError::validation('name', 'En fazla 200 özel paket eklenebilir.');
        }
        $c['packages'][] = $p;
        Settings::set(['custom_catalog' => $c]);
        self::$merged = null;
        Audit::log('catalog.custom_package', $actor, $p['name'], ['origin' => $p['origin']]);
        return $p;
    }

    public static function saveCustomTool(array $in, array $actor): array
    {
        $name = self::text($in['name'] ?? '', 60);
        if ($name === '') {
            throw ApiError::validation('name', 'Araç adı gerekli.');
        }
        $key = trim((string) ($in['key'] ?? ''));
        if ($key === '') {
            $ascii = strtr(mb_strtolower($name), ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u', 'â' => 'a', 'î' => 'i', 'û' => 'u']);
            $key = 'c-' . substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', $ascii), '-'), 0, 36);
        }
        $t = self::cleanTool(['key' => $key, 'name' => $name, 'cat' => $in['cat'] ?? 'brute', 'kind' => $in['kind'] ?? 'pkg',
            'origin' => ($in['kind'] ?? 'pkg') === 'base' ? null : trim((string) ($in['origin'] ?? '')),
            'desc' => $in['desc'] ?? '', 'docs' => trim((string) ($in['docs'] ?? '')), 'service' => trim((string) ($in['service'] ?? '')) ?: null,
            'config' => self::lines($in['config'] ?? ''), 'cmds' => array_map(static fn($l) => array_map('trim', array_pad(explode('|', $l, 2), 2, '')), self::lines($in['cmds'] ?? '')),
            'note' => $in['note'] ?? null], self::merged()['security']['categories'], true);
        if (in_array($t['key'], array_keys(self::builtinSecurity()['tools']), true) && empty($in['override'])) {
            throw ApiError::validation('name', 'Bu adda yerleşik bir araç var; farklı bir ad verin.');
        }
        $c = self::custom();
        $c['tools'] = array_values(array_filter($c['tools'], static fn($x) => ($x['key'] ?? '') !== $t['key']));
        if (count($c['tools']) >= 100) {
            throw ApiError::validation('name', 'En fazla 100 özel araç eklenebilir.');
        }
        $c['tools'][] = $t;
        Settings::set(['custom_catalog' => $c]);
        self::$merged = null;
        Audit::log('catalog.custom_tool', $actor, $t['key'], ['origin' => $t['origin'], 'service' => $t['service']]);
        return $t;
    }

    public static function deleteCustom(string $type, string $id, array $actor): void
    {
        $c = self::custom();
        if ($type === 'package') {
            $c['packages'] = array_values(array_filter($c['packages'], static fn($x) => ($x['name'] ?? '') !== $id));
        } else {
            $c['tools'] = array_values(array_filter($c['tools'], static fn($x) => ($x['key'] ?? '') !== $id));
        }
        Settings::set(['custom_catalog' => $c]);
        self::$merged = null;
        Audit::log('catalog.custom_delete', $actor, "$type:$id");
    }

    /* ================================================================== merge */

    private static function merged(): array
    {
        if (self::$merged !== null) {
            return self::$merged;
        }
        $builtin = self::builtin();
        $cache = self::enabled() ? self::readCache() : [];
        $remote = $cache['data'] ?? null;
        $data = $builtin;
        $meta = ['source' => 'builtin', 'version' => 'yerleşik', 'name' => 'Panelin yerleşik kataloğu'];
        if (is_array($remote)) {
            // a section the remote catalog provides replaces the built-in one (so removals work)
            foreach (['packages', 'security', 'build'] as $sec) {
                if (!empty($remote[$sec])) {
                    $data[$sec] = $remote[$sec];
                }
            }
            $meta = ['source' => 'remote', 'version' => $remote['version'] ?? '?', 'name' => $remote['name'] ?? self::url()];
        }
        // custom entries on top
        $custom = self::custom();
        foreach ($custom['packages'] as $p) {
            $cat = isset($data['packages']['catalog'][$p['cat']]) ? $p['cat'] : 'custom';
            if (!isset($data['packages']['catalog'][$cat])) {
                $data['packages']['catalog'][$cat] = ['Benim paketlerim', []];
                $data['packages']['order'][] = $cat;
            }
            $data['packages']['catalog'][$cat][1] = array_values(array_filter($data['packages']['catalog'][$cat][1], static fn($i) => $i[0] !== $p['name']));
            $data['packages']['catalog'][$cat][1][] = [$p['name'], $p['origin'], $p['title'], $p['desc'], false, true];
        }
        foreach ($custom['tools'] as $t) {
            if (!isset($data['security']['categories'][$t['cat']])) {
                $t['cat'] = 'custom';
                $data['security']['categories']['custom'] ??= 'Benim araçlarım';
            }
            $data['security']['tools'][$t['key']] = $t + ['custom' => true];
        }
        $data['meta'] = $meta;
        return self::$merged = $data;
    }

    /** The panel's own catalog, in the same shape the merge uses. */
    public static function builtin(): array
    {
        $catalog = [];
        foreach (Packages::CATALOG as $k => [$label, $items]) {
            $catalog[$k] = [$label, array_map(static fn($i) => [$i[0], $i[1], $i[2], $i[3], $i[4]], $items)];
        }
        return [
            'packages' => ['catalog' => $catalog, 'order' => Packages::CATEGORY_ORDER, 'families' => Packages::FAMILIES],
            'security' => self::builtinSecurity(),
            'build' => Build::builtinMaps(),
        ];
    }

    private static function builtinSecurity(): array
    {
        $tools = [];
        foreach (SecurityTools::TOOLS as $k => $t) {
            $tools[$k] = $t + ['key' => $k];
        }
        return ['categories' => SecurityTools::CATEGORIES, 'tools' => $tools];
    }

    /** Built-in catalog in the published (remote) JSON format — used to create the server files. */
    public static function export(): array
    {
        $b = self::builtin();
        $cats = [];
        foreach ($b['packages']['order'] as $k) {
            [$label, $items] = $b['packages']['catalog'][$k];
            $cats[] = ['key' => $k, 'label' => $label, 'items' => array_map(static fn($i) => ['name' => $i[0], 'origin' => $i[1], 'title' => $i[2], 'desc' => $i[3], 'm2' => $i[4]], $items)];
        }
        $fams = [];
        foreach ($b['packages']['families'] as $k => $f) {
            $fams[] = ['key' => $k] + $f + ['m2' => false];
        }
        $tools = [];
        foreach ($b['security']['tools'] as $k => $t) {
            $tools[] = ['key' => $k] + array_diff_key($t, ['key' => 1]);
        }
        return [
            'packages' => ['categories' => $cats, 'families' => $fams],
            'security' => ['categories' => $b['security']['categories'], 'tools' => $tools],
            'build' => $b['build'],
        ];
    }

    /* ================================================================== validation */

    /** @return array{0: array, 1: int} sanitized catalog and the number of dropped entries */
    public static function validate(array $doc, bool $isRemote = false): array
    {
        if ((int) ($doc['schema'] ?? 0) !== self::SCHEMA) {
            throw new \RuntimeException('desteklenmeyen şema sürümü (' . ($doc['schema'] ?? '?') . ')');
        }
        $skipped = 0;
        $out = ['version' => self::text($doc['version'] ?? '?', 40), 'name' => self::text($doc['name'] ?? '', 80)];

        if (isset($doc['packages'])) {
            $catalog = [];
            $order = [];
            foreach (array_slice((array) ($doc['packages']['categories'] ?? []), 0, 50) as $c) {
                $k = (string) ($c['key'] ?? '');
                if (!preg_match(self::KEY_RE, $k)) {
                    $skipped++;
                    continue;
                }
                $items = [];
                foreach (array_slice((array) ($c['items'] ?? []), 0, 300) as $i) {
                    $n = (string) ($i['name'] ?? '');
                    $o = (string) ($i['origin'] ?? '');
                    if (!preg_match(self::NAME_RE, $n) || !preg_match(self::ORIGIN_RE, $o)) {
                        $skipped++;
                        continue;
                    }
                    $items[] = [$n, $o, self::text($i['title'] ?? $n, 80) ?: $n, self::text($i['desc'] ?? '', 400), !empty($i['m2'])];
                }
                $catalog[$k] = [self::text($c['label'] ?? $k, 60) ?: $k, $items];
                $order[] = $k;
            }
            $families = [];
            foreach (array_slice((array) ($doc['packages']['families'] ?? []), 0, 100) as $f) {
                $k = (string) ($f['key'] ?? '');
                $rx = (string) ($f['pkg'] ?? '');
                $glob = (string) ($f['ports'] ?? '');
                if (!preg_match(self::KEY_RE, $k) || !isset($catalog[$f['cat'] ?? ''])
                    || !preg_match('/^\^?[A-Za-z0-9.\[\]()|+?*\\\\-]{1,80}\$?$/', $rx) || @preg_match('/' . $rx . '/', '') === false
                    || !preg_match('#^[a-z0-9_-]+/[A-Za-z0-9._+\[\]*-]{1,60}$#', $glob)) {
                    $skipped++;
                    continue;
                }
                $families[$k] = ['cat' => $f['cat'], 'title' => self::text($f['title'] ?? $k, 60), 'desc' => self::text($f['desc'] ?? '', 400), 'pkg' => $rx, 'ports' => $glob, 'm2' => !empty($f['m2'])];
            }
            if ($catalog) {
                $out['packages'] = ['catalog' => $catalog, 'order' => $order, 'families' => $families];
            }
        }

        if (isset($doc['security'])) {
            $cats = [];
            foreach (array_slice((array) ($doc['security']['categories'] ?? []), 0, 30, true) as $k => $label) {
                if (preg_match(self::KEY_RE, (string) $k)) {
                    $cats[(string) $k] = self::text($label, 60) ?: (string) $k;
                }
            }
            $tools = [];
            foreach (array_slice((array) ($doc['security']['tools'] ?? []), 0, 200) as $t) {
                try {
                    $clean = self::cleanTool((array) $t, $cats, false, $isRemote);
                    $tools[$clean['key']] = $clean;
                } catch (\Throwable) {
                    $skipped++;
                }
            }
            if ($cats && $tools) {
                $out['security'] = ['categories' => $cats, 'tools' => $tools];
            }
        }

        if (isset($doc['build'])) {
            $maps = [];
            foreach (['lib_pkgs', 'inc_pkgs', 'tool_pkgs'] as $m) {
                $maps[$m] = [];
                foreach (array_slice((array) ($doc['build'][$m] ?? []), 0, 500, true) as $k => $v) {
                    if (preg_match('/^[A-Za-z0-9_.+-]{1,60}$/', (string) $k) && is_string($v) && ($v === '@mysql' || preg_match(self::NAME_RE, $v))) {
                        $maps[$m][(string) $k] = $v;
                    } else {
                        $skipped++;
                    }
                }
            }
            if (array_filter($maps)) {
                $out['build'] = $maps;
            }
        }
        if (!isset($out['packages']) && !isset($out['security']) && !isset($out['build'])) {
            throw new \RuntimeException('geçerli içerik yok');
        }
        return [$out, $skipped];
    }

    /** One tool, validated. Custom tools may not claim the dedicated windows or scan scripts. Remote tools never receive executable cmds. */
    private static function cleanTool(array $t, array $cats, bool $custom, bool $isRemote = false): array
    {
        $key = (string) ($t['key'] ?? '');
        $kind = ($t['kind'] ?? 'pkg') === 'base' ? 'base' : 'pkg';
        $origin = $t['origin'] ?? null;
        $origin = $origin === null || $origin === '' ? null : (string) $origin;
        $service = $t['service'] ?? null;
        $service = $service === null || $service === '' ? null : (string) $service;
        $docs = trim((string) ($t['docs'] ?? ''));
        if (!preg_match(self::KEY_RE, $key)) {
            throw ApiError::validation('name', 'Geçersiz araç anahtarı.');
        }
        if ($kind === 'pkg' && ($origin === null || !preg_match(self::ORIGIN_RE, $origin))) {
            throw ApiError::validation('origin', 'Paket olarak kurulan araç için port yolu gerekli (ör. security/sshguard).');
        }
        if ($service !== null && !preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $service)) {
            throw ApiError::validation('service', 'Servis adı yalnızca küçük harf, rakam, tire ve alt çizgi olabilir (rc.d adı, ör. sshguard).');
        }
        if ($docs !== '' && !preg_match('#^https?://[^\s<>"\']{3,300}$#', $docs)) {
            throw ApiError::validation('docs', 'Belge bağlantısı http(s):// ile başlamalı.');
        }
        $config = [];
        foreach (array_slice((array) ($t['config'] ?? []), 0, 8) as $f) {
            if (is_string($f) && preg_match('#^/[A-Za-z0-9._/+-]{1,200}$#', $f) && !str_contains($f, '..')) {
                $config[] = $f;
            } elseif ($custom) {
                throw ApiError::validation('config', 'Ayar dosyası tam yol olmalı (ör. /usr/local/etc/araç.conf): ' . (is_string($f) ? $f : '?'));
            }
        }
        $cmds = [];
        if (!$isRemote) {
            foreach (array_slice((array) ($t['cmds'] ?? []), 0, 15) as $c) {
                [$label, $cmd] = array_pad(array_values((array) $c), 2, '');
                $label = self::text($label, 60);
                $cmd = trim((string) $cmd);
                if ($cmd === '' || mb_strlen($cmd) > 300 || preg_match('/[\x00-\x1F\x7F]/', $cmd)) {
                    if ($custom && $cmd !== '') {
                        throw ApiError::validation('cmds', 'Komut tek satır ve en fazla 300 karakter olmalı.');
                    }
                    continue;
                }
                $cmds[] = [$label !== '' ? $label : $cmd, $cmd];
            }
        }
        $cat = (string) ($t['cat'] ?? '');
        return [
            'key' => $key,
            'name' => self::text($t['name'] ?? $key, 60) ?: $key,
            'cat' => isset($cats[$cat]) ? $cat : (array_key_first($cats) ?? 'custom'),
            'kind' => $kind,
            'origin' => $kind === 'pkg' ? $origin : null,
            'desc' => self::text($t['desc'] ?? '', 500),
            'docs' => $docs !== '' ? $docs : ($origin ? 'https://www.freshports.org/' . $origin . '/' : 'https://docs.freebsd.org/'),
            'm2' => !$custom && !empty($t['m2']),
            'service' => $service,
            'config' => $config,
            'cmds' => $cmds,
            'scan' => !$custom && !empty($t['scan']) && in_array($key, self::SCANS, true),
            'special' => !$custom && in_array($key, self::SPECIAL, true) ? $key : null,
            'heavy' => !empty($t['heavy']),
            'note' => isset($t['note']) && $t['note'] !== null ? (self::text($t['note'], 300) ?: null) : null,
        ];
    }

    /* ================================================================== io */

    public static function assertSafePublicUrl(string $url): void
    {
        $parsed = parse_url($url);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if ($scheme !== 'https') {
            throw new \RuntimeException('Uzak katalog adresi yalnızca https:// protokolünü kullanabilir.');
        }
        $host = (string) ($parsed['host'] ?? '');
        if ($host === '') {
            throw new \RuntimeException('Geçersiz katalog adresi.');
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $records = @dns_get_record($host, DNS_A + DNS_AAAA);
            if (!empty($records)) {
                foreach ($records as $r) {
                    if (isset($r['ip'])) {
                        $ips[] = $r['ip'];
                    } elseif (isset($r['ipv6'])) {
                        $ips[] = $r['ipv6'];
                    }
                }
            }
            if (empty($ips)) {
                $v4 = @gethostbynamel($host);
                if (is_array($v4)) {
                    $ips = array_merge($ips, $v4);
                }
            }
        }

        if (empty($ips)) {
            throw new \RuntimeException("Katalog sunucusu için DNS kaydı çözümlenemedi: $host");
        }

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \RuntimeException("Güvenlik engeli: Özel veya yerel ağ adreslerine ($ip) katalog isteği yapılamaz.");
            }
            if ($ip === '127.0.0.1' || $ip === '::1' || str_starts_with($ip, '127.') || str_starts_with($ip, '169.254.') || str_starts_with(strtolower($ip), 'fe80:')) {
                throw new \RuntimeException("Güvenlik engeli: Yerel veya link-local IP ($ip) engellendi.");
            }
        }
    }

    private static function http(string $url, ?string $etag): array
    {
        $headers = ['Accept: application/json', 'User-Agent: KontrolMerkezi/' . Brand::VERSION, 'X-M2Panel-Schema: ' . self::SCHEMA];
        if ($etag) {
            $headers[] = 'If-None-Match: ' . $etag;
        }

        $curUrl = $url;
        $hops = 0;
        $maxHops = 3;

        while ($hops <= $maxHops) {
            try {
                self::assertSafePublicUrl($curUrl);
            } catch (\Throwable $e) {
                return [0, null, null, $e->getMessage()];
            }

            if (function_exists('curl_init')) {
                $ch = curl_init($curUrl);
                $respHeaders = [];
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_TIMEOUT => 8,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$respHeaders) {
                        if (preg_match('/^ETag:\s*(.+)$/i', trim($line), $m)) {
                            $respHeaders['etag'] = trim($m[1]);
                        } elseif (preg_match('/^Location:\s*(.+)$/i', trim($line), $m)) {
                            $respHeaders['location'] = trim($m[1]);
                        }
                        return strlen($line);
                    },
                ]);
                $body = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = curl_error($ch);
                curl_close($ch);

                if (in_array($code, [301, 302, 303, 307, 308], true) && !empty($respHeaders['location'])) {
                    $nextLoc = $respHeaders['location'];
                    if (str_starts_with($nextLoc, '/')) {
                        $p = parse_url($curUrl);
                        $curUrl = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') . $nextLoc;
                    } else {
                        $curUrl = $nextLoc;
                    }
                    $hops++;
                    continue;
                }

                if (is_string($body) && strlen($body) > 2 * 1024 * 1024) {
                    return [0, null, null, 'Katalog çok büyük (2 MB sınırı).'];
                }
                return [$code, is_string($body) ? $body : null, $respHeaders['etag'] ?? null, $err ? 'Katalog sunucusuna ulaşılamadı: ' . $err : null];
            }

            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => implode("\r\n", $headers),
                    'timeout' => 8,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $body = @file_get_contents($curUrl, false, $ctx, 0, 2 * 1024 * 1024);
            $code = 0;
            $tag = null;
            $loc = null;
            foreach ($http_response_header ?? [] as $h) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                    $code = (int) $m[1];
                } elseif (preg_match('/^ETag:\s*(.+)$/i', $h, $m)) {
                    $tag = trim($m[1]);
                } elseif (preg_match('/^Location:\s*(.+)$/i', $h, $m)) {
                    $loc = trim($m[1]);
                }
            }
            if (in_array($code, [301, 302, 303, 307, 308], true) && $loc !== null) {
                if (str_starts_with($loc, '/')) {
                    $p = parse_url($curUrl);
                    $curUrl = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') . $loc;
                } else {
                    $curUrl = $loc;
                }
                $hops++;
                continue;
            }
            return [$code, $body === false ? null : $body, $tag, $body === false ? 'Katalog sunucusuna ulaşılamadı.' : null];
        }

        return [0, null, null, 'Çok fazla yönlendirme (redirect limit aşıldı).'];
    }

    private static function cacheFile(): string
    {
        return Config::storage('cache/catalog.json');
    }

    public static function readCache(): array
    {
        $f = self::cacheFile();
        $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        if (!is_array($j)) {
            return [];
        }
        // the cache belongs to one catalog address; a changed address starts fresh
        $expectedUrl = self::url();
        $cachedUrl = (string) ($j['url'] ?? '');
        if ($cachedUrl !== $expectedUrl && !($expectedUrl === '' && ($cachedUrl === '' || str_contains($cachedUrl, 'Yerel')))) {
            return [];
        }
        return $j;
    }

    private static function writeCache(array $c): void
    {
        $f = self::cacheFile();
        $tmp = $f . '.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        rename($tmp, $f);
    }

    private static function text(mixed $v, int $max): string
    {
        $s = is_scalar($v) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $v) ?? '') : '';
        return mb_substr($s, 0, $max);
    }

    private static function lines(mixed $v): array
    {
        $list = is_array($v) ? $v : (preg_split('/\R/', (string) $v) ?: []);
        return array_values(array_filter(array_map(static fn($l) => trim((string) $l), $list), static fn($l) => $l !== ''));
    }
}

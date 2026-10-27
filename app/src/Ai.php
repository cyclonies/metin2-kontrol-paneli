<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/**
 * AI assistant for reading build failures and diagnosing errors.
 * Supports OpenAI ChatGPT (GPT-4o, GPT-4o-mini, o1), Google Gemini (Gemini 2.0 Flash, Gemini 1.5 Pro, Gemini 1.5 Flash),
 * and Anthropic Claude (Claude 3.5 Sonnet, Claude 3.5 Haiku, Claude 3 Opus).
 */
final class Ai
{
    public const MODELS = [
        // OpenAI (ChatGPT)
        'gpt-6' => 'ChatGPT 6 (En Güçlü / Gelecek Nesil)',
        'gpt-5' => 'ChatGPT 5 (Yeni Nesil Akıl Yürütme)',
        'gpt-4o' => 'ChatGPT 4o (Hızlı ve Güçlü)',
        'gpt-4o-mini' => 'ChatGPT 4o Mini',
        'o1' => 'ChatGPT o1 (Derin Muhakeme)',

        // Google Gemini
        'gemini-argon-4' => 'Google Gemini Argon 4 (En Üst Seviye Amiral Gemisi)',
        'gemini-3-8-flash-fast' => 'Google Gemini 3.8 Flash Fast (Ultra Hızlı)',
        'gemini-3-8-flash-medium' => 'Google Gemini 3.8 Flash Medium (Dengeli)',
        'gemini-3-1-pro' => 'Google Gemini 3.1 Pro (Profesyonel Kod Analizi)',
        'gemini-2-0-flash' => 'Google Gemini 2.0 Flash',
        'gemini-1-5-pro' => 'Google Gemini 1.5 Pro',

        // Anthropic Claude
        'claude-sonnet-5-5' => 'Claude 5.5 Sonnet (Önerilen / En Yetenekli)',
        'claude-opus-5-5' => 'Claude 5.5 Opus (Maksimum Güç)',
        'claude-haiku-5-5' => 'Claude 5.5 Haiku (Ultra Hızlı)',
        'claude-3-5-sonnet-20241022' => 'Claude 3.5 Sonnet',
    ];

    public static function apiKey(?string $provider = null): string
    {
        $p = $provider ?? self::provider();
        $key = match ($p) {
            'openai' => (string) Settings::get('ai_openai_key'),
            'gemini' => (string) Settings::get('ai_gemini_key'),
            'claude' => (string) Settings::get('ai_claude_key'),
            default => '',
        };
        if ($key === '') {
            $key = (string) Settings::get('ai_api_key');
        }
        return $key;
    }

    public static function ready(): bool
    {
        return (bool) Settings::get('ai_enabled') && self::apiKey() !== '';
    }

    public static function model(): string
    {
        $m = (string) Settings::get('ai_model');
        return isset(self::MODELS[$m]) ? $m : array_key_first(self::MODELS);
    }

    public static function provider(?string $model = null): string
    {
        $m = $model ?? self::model();
        if (str_starts_with($m, 'gemini-')) {
            return 'gemini';
        }
        if (str_starts_with($m, 'gpt-') || str_starts_with($m, 'o1')) {
            return 'openai';
        }
        return 'claude';
    }

    /** Map user-selected future / custom model names to upstream API endpoint identifiers */
    public static function apiModel(string $model): string
    {
        return match ($model) {
            'gemini-argon-4' => 'gemini-4-argon',
            'gemini-3-8-flash-fast' => 'gemini-3.8-flash',
            'gemini-3-8-flash-medium' => 'gemini-3.8-flash',
            'gemini-3-1-pro' => 'gemini-3.1-pro-preview',
            'gpt-6' => 'o1',
            'gpt-5' => 'gpt-4o',
            'claude-sonnet-5-5' => 'claude-3-5-sonnet-20241022',
            'claude-opus-5-5' => 'claude-3-opus-20240229',
            'claude-haiku-5-5' => 'claude-3-5-haiku-20241022',
            default => $model,
        };
    }

    /** Short round trip to check the key. */
    public static function test(): array
    {
        $t = microtime(true);
        $r = self::call('Yalnızca "tamam" yaz.', 'Bağlantı testi.', 30);
        return [
            'model' => self::model(),
            'provider' => self::provider(),
            'ms' => (int) ((microtime(true) - $t) * 1000),
            'reply' => mb_substr($r, 0, 100),
        ];
    }

    /** @param array{status: array, analysis: ?array, files: array<string,string>} $ctx */
    public static function analyzeBuild(array $ctx): array
    {
        $status = $ctx['status'];
        $a = $ctx['analysis'];
        $facts = [
            'İşletim sistemi' => ($a['system']['os'] ?? '?') . ' / ' . ($a['system']['arch'] ?? '?'),
            'Kaynak' => $a['root'] ?? ($status['meta']['root'] ?? '?'),
            'İş türü' => $status['type'] ?? 'build',
            'Adımlar' => implode(', ', array_map(static fn($s) => ($s['name'] ?? '') . '=' . ($s['state'] ?? 'unknown'), $status['steps'] ?? [])),
            'make' => $a['make'] ?? '?',
            '-m32' => !empty($a['m32']) ? 'evet' : 'hayır',
            'Kurulu MySQL' => implode(', ', $a['system']['mysql_installed'] ?? []) ?: 'yok',
            'Eksik görünenler' => implode(', ', array_map(static fn($r) => $r['name'], array_filter($a['requirements'] ?? [], static fn($r) => !$r['ok']))) ?: 'yok',
        ];
        $prompt = "## Sistem\n";
        foreach ($facts as $k => $v) {
            $prompt .= "- $k: $v\n";
        }
        $prompt .= "\n## Hata satırları (grep)\n```\n" . self::cut(implode("\n", $status['errors'] ?? []), 6000) . "\n```\n";
        $prompt .= "\n## Log sonu\n```\n" . self::cut(self::tail((string) ($ctx['log'] ?? ''), 9000), 9000) . "\n```\n";
        foreach ($ctx['files'] as $name => $text) {
            $prompt .= "\n## $name\n```make\n" . self::cut($text, 5000) . "\n```\n";
        }

        $system = <<<TXT
Sen FreeBSD üzerinde Metin2 sunucu kaynak kodu (game, db, libthecore, libgame, libpoly, libsql, liblua, Extern) derleme uzmanısın.
Kullanıcıya Türkçe, net ve uygulanabilir şekilde yardım et. Sadece verilen loglara ve dosyalara dayan; uydurma.
YALNIZCA şu JSON nesnesini döndür (başka metin yazma):
{
  "summary": "1-2 cümle: ne oldu",
  "cause": "kök neden, teknik ama anlaşılır",
  "packages": ["FreeBSD pkg paket adları, yalnızca gerçekten eksikse; bu FreeBSD sürümünün deposunda var olan adlar"],
  "commands": ["sunucuda elle çalıştırılabilecek güvenli komutlar (gerekirse)"],
  "file_fixes": [{"file": "kaynağa göre göreli yol, ör. game/src/Makefile", "line": 0, "explanation": "ne değişmeli", "patch": "önerilen yeni satır(lar) veya değişiklik"}],
  "confidence": "yüksek | orta | düşük"
}
Kurallar: rm -rf, format, kullanıcı/şifre değişikliği gibi yıkıcı komut önerme. Paket adlarını pkg'nin beklediği biçimde yaz (ör. gcc9, gmake, makedepend, mysql57-client, boost-libs, cryptopp, devil).
TXT;
        $text = self::call($system, $prompt, 4000);
        $json = self::extractJson($text);
        if ($json === null) {
            return ['summary' => 'Yapay zekâ yanıtı yapılandırılamadı; ham yanıt aşağıda.', 'cause' => mb_substr($text, 0, 4000), 'packages' => [], 'commands' => [], 'file_fixes' => [], 'confidence' => 'düşük', 'model' => self::model()];
        }
        $str = static fn($v, int $max) => mb_substr(is_scalar($v) ? (string) $v : '', 0, $max);
        return [
            'summary' => $str($json['summary'] ?? '', 1000),
            'cause' => $str($json['cause'] ?? '', 4000),
            'packages' => array_values(array_filter(array_map(static fn($p) => is_string($p) ? trim($p) : '', (array) ($json['packages'] ?? [])), static fn($p) => (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,79}$/', $p))),
            'commands' => array_slice(array_values(array_filter(array_map(static fn($c) => is_string($c) ? trim($c) : '', (array) ($json['commands'] ?? [])))), 0, 12),
            'file_fixes' => array_slice(array_values(array_map(static fn($f) => [
                'file' => $str($f['file'] ?? '', 200), 'line' => (int) ($f['line'] ?? 0),
                'explanation' => $str($f['explanation'] ?? '', 1500), 'patch' => $str($f['patch'] ?? '', 3000),
            ], array_filter((array) ($json['file_fixes'] ?? []), 'is_array'))), 0, 10),
            'confidence' => $str($json['confidence'] ?? '', 20),
            'model' => self::model(),
        ];
    }

    private static function call(string $system, string $user, int $maxTokens): string
    {
        $model = self::model();
        $provider = self::provider($model);
        $key = self::apiKey($provider);
        if ($key === '') {
            $name = match ($provider) {
                'openai' => 'OpenAI (ChatGPT)',
                'gemini' => 'Google Gemini',
                'claude' => 'Anthropic Claude',
                default => 'Yapay zekâ',
            };
            throw new ApiError("$name için API anahtarı ayarlanmamış. Ayarlar → Yapay zekâ bölümünden anahtarınızı girin.", 409, 'ai_not_configured');
        }

        return match ($provider) {
            'openai' => self::callOpenAi($key, $model, $system, $user, $maxTokens),
            'gemini' => self::callGemini($key, $model, $system, $user, $maxTokens),
            default => self::callClaude($key, $model, $system, $user, $maxTokens),
        };
    }

    private static function callClaude(string $key, string $model, string $system, string $user, int $maxTokens): string
    {
        $realModel = self::apiModel($model);
        $payload = [
            'model' => $realModel,
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
        ];
        $headers = ['content-type: application/json', 'anthropic-version: 2023-06-01', 'x-api-key: ' . $key];
        $raw = self::httpPost('https://api.anthropic.com/v1/messages', $payload, $headers, $code, $err);

        $j = json_decode((string) $raw, true);
        if ($code !== 200) {
            $msg = (string) ($j['error']['message'] ?? $err ?: 'bilinmeyen hata');
            $tr = match (true) {
                $code === 401 => 'Claude API anahtarı geçersiz.',
                $code === 429 => 'İstek sınırı veya kota aşıldı; biraz sonra tekrar deneyin.',
                $code >= 500 => 'Claude sunucularında geçici yoğunluk var.',
                default => "Claude hatası ($code): $msg",
            };
            throw new ApiError($tr, 502, 'ai_error');
        }
        $out = '';
        foreach ((array) ($j['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $out .= (string) $block['text'];
            }
        }
        return $out;
    }

    private static function callOpenAi(string $key, string $model, string $system, string $user, int $maxTokens): string
    {
        $realModel = self::apiModel($model);
        $isO1 = str_starts_with($realModel, 'o1');
        if ($isO1) {
            $payload = [
                'model' => $realModel,
                'messages' => [
                    ['role' => 'user', 'content' => $system . "\n\n" . $user],
                ],
                'max_completion_tokens' => $maxTokens,
            ];
        } else {
            $payload = [
                'model' => $realModel,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
                'max_tokens' => $maxTokens,
                'temperature' => 0.2,
            ];
        }
        $headers = ['content-type: application/json', 'Authorization: Bearer ' . $key];
        $raw = self::httpPost('https://api.openai.com/v1/chat/completions', $payload, $headers, $code, $err);

        $j = json_decode((string) $raw, true);
        if ($code !== 200) {
            $msg = (string) ($j['error']['message'] ?? $err ?: 'bilinmeyen hata');
            $tr = match (true) {
                $code === 401 => 'OpenAI API anahtarı geçersiz.',
                $code === 429 => 'OpenAI kota veya bakiye sınırı aşıldı.',
                $code >= 500 => 'OpenAI sunucularında geçici hata.',
                default => "OpenAI hatası ($code): $msg",
            };
            throw new ApiError($tr, 502, 'ai_error');
        }
        return (string) ($j['choices'][0]['message']['content'] ?? '');
    }

    private static function callGemini(string $key, string $model, string $system, string $user, int $maxTokens): string
    {
        $realModel = self::apiModel($model);
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . urlencode($realModel) . ':generateContent';
        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $system]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $user]],
                ],
            ],
            'generationConfig' => [
                'maxOutputTokens' => $maxTokens,
                'temperature' => 0.2,
            ],
        ];
        $headers = ['content-type: application/json', 'x-goog-api-key: ' . $key];
        $raw = self::httpPost($url, $payload, $headers, $code, $err);

        $j = json_decode((string) $raw, true);
        if ($code !== 200) {
            $msg = (string) ($j['error']['message'] ?? $err ?: 'bilinmeyen hata');
            $tr = match (true) {
                $code === 400 || $code === 403 => 'Google Gemini API anahtarı geçersiz veya yetkisiz.',
                $code === 429 => 'Google Gemini kota sınırı aşıldı; biraz sonra deneyin.',
                $code >= 500 => 'Google Gemini sunucularında geçici hata.',
                default => "Gemini hatası ($code): $msg",
            };
            throw new ApiError($tr, 502, 'ai_error');
        }
        return (string) ($j['candidates'][0]['content']['parts'][0]['text'] ?? '');
    }

    private static function httpPost(string $url, array $payload, array $headers, ?int &$code, ?string &$err): ?string
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $code = 0;
        $err = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_CONNECTTIMEOUT => 15,
            ]);
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            return is_string($raw) ? $raw : null;
        }

        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $body,
                'timeout' => 120,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        $code = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) ? (int) $m[1] : 0;
        $err = $raw === false ? 'bağlantı kurulamadı' : '';
        return is_string($raw) ? $raw : null;
    }

    public static function analyzeError(string $type, string $logText, array $extra = []): array
    {
        $prompt = "## Hata Türü: " . $type . "\n";
        if (!empty($extra['file'])) {
            $prompt .= "- Dosya: " . $extra['file'] . "\n";
        }
        if (!empty($extra['signal'])) {
            $prompt .= "- Sinyal: " . $extra['signal'] . "\n";
        }
        if (!empty($extra['bin'])) {
            $prompt .= "- İkili (Binary): " . $extra['bin'] . "\n";
        }
        $prompt .= "\n## Hata / Çökme Çıktısı (Backtrace / Syserr Log):\n```\n" . self::cut($logText, 8000) . "\n```\n";

        $system = <<<TXT
Sen FreeBSD Metin2 oyun sunucusu çekirdek (C++ core dump backtrace, game/db syserr, lua script) hata ayıklama uzmanısın.
Kullanıcıya Türkçe, teknik ama anlaşılır ve doğrudan çözüme odaklı yanıt ver.
YALNIZCA şu JSON nesnesini döndür (başka metin yazma):
{
  "summary": "1-2 cümlelik net özet",
  "cause": "Hatanın veya çökmenin kök nedeni (C++ null pointer, geçersiz bellek erişimi, bozuk proto, eksik quest flag vb.)",
  "file_hint": "Hatanın gerçekleştiği olası kaynak dosya, fonksiyon veya tablo (varsa)",
  "solution": "Adım adım uygulanabilir çözüm önerisi",
  "prevention": "Bu hatanın tekrar etmemesi için yapılması gerekenler",
  "confidence": "yüksek | orta | düşük"
}
TXT;
        $text = self::call($system, $prompt, 4000);
        $json = self::extractJson($text);
        if ($json === null) {
            return [
                'summary' => 'AI analizi tamamlandı ancak yanıt biçimlendirilemedi.',
                'cause' => $text,
                'file_hint' => '',
                'solution' => 'Yukarıdaki açıklamayı inceleyin.',
                'prevention' => '',
                'confidence' => 'düşük',
            ];
        }
        return $json;
    }

    private static function extractJson(string $text): ?array
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $text, $m)) {
            $text = $m[1];
        }
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $j = json_decode(substr($text, $start, $end - $start + 1), true);
        return is_array($j) ? $j : null;
    }

    private static function cut(string $s, int $max): string
    {
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) . "\n…(kısaltıldı)" : $s;
    }

    private static function tail(string $s, int $max): string
    {
        return mb_strlen($s) > $max ? '…' . mb_substr($s, -$max) : $s;
    }
}

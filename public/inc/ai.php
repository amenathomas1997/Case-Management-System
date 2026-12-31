<?php
declare(strict_types=1);
// Optional AI drafting assistant. Provider-agnostic: supports Anthropic, OpenAI,
// Google Gemini, xAI, Mistral, DeepSeek, Groq, and any OpenAI-compatible endpoint.
// Every call is initiated by a staff member, produces a DRAFT the staff edits
// before saving or sending, and is logged by the caller. The API key lives in
// the settings table (never in code, and left out of database backups), entered by
// an admin on ai.php.

/** Known providers: type drives the request format; endpoint/default_model are hints. */
function ai_providers(): array {
    return [
        'anthropic' => ['label' => 'Anthropic (Claude)', 'type' => 'anthropic',
            'endpoint' => 'https://api.anthropic.com/v1/messages', 'default_model' => 'claude-sonnet-5'],
        'openai' => ['label' => 'OpenAI (GPT)', 'type' => 'openai',
            'endpoint' => 'https://api.openai.com/v1/chat/completions', 'default_model' => 'gpt-4o'],
        'google' => ['label' => 'Google (Gemini)', 'type' => 'google',
            'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/models', 'default_model' => 'gemini-1.5-pro'],
        'xai' => ['label' => 'xAI (Grok)', 'type' => 'openai',
            'endpoint' => 'https://api.x.ai/v1/chat/completions', 'default_model' => 'grok-2-latest'],
        'mistral' => ['label' => 'Mistral', 'type' => 'openai',
            'endpoint' => 'https://api.mistral.ai/v1/chat/completions', 'default_model' => 'mistral-large-latest'],
        'deepseek' => ['label' => 'DeepSeek', 'type' => 'openai',
            'endpoint' => 'https://api.deepseek.com/v1/chat/completions', 'default_model' => 'deepseek-chat'],
        'groq' => ['label' => 'Groq', 'type' => 'openai',
            'endpoint' => 'https://api.groq.com/openai/v1/chat/completions', 'default_model' => 'llama-3.3-70b-versatile'],
        'custom' => ['label' => 'Custom (OpenAI-compatible)', 'type' => 'openai',
            'endpoint' => '', 'default_model' => ''],
    ];
}

/** Config from settings; returns null when not fully enabled/configured. */
function ai_cfg(): ?array {
    static $cfg = null; static $done = false;
    if ($done) return $cfg;
    $done = true;
    if ((setting('ai_enabled') ?? '') !== '1') return $cfg = null;
    $key = trim((string)(setting('ai_api_key') ?? ''));
    if ($key === '') return $cfg = null;
    $providers = ai_providers();
    $pid = (string)(setting('ai_provider') ?? 'anthropic');
    if (!isset($providers[$pid])) $pid = 'anthropic';
    $p = $providers[$pid];
    $endpoint = trim((string)(setting('ai_base_url') ?? '')) ?: $p['endpoint'];
    if ($endpoint === '') return $cfg = null;   // custom provider needs a base URL
    return $cfg = [
        'provider' => $pid,
        'type' => $p['type'],
        'endpoint' => $endpoint,
        'key' => $key,
        'model' => trim((string)(setting('ai_model') ?? '')) ?: $p['default_model'],
    ];
}

function ai_enabled(): bool { return ai_cfg() !== null; }

// Address ranges that are not on the public internet but that FILTER_FLAG_NO_PRIV_RANGE
// and FILTER_FLAG_NO_RES_RANGE let through on PHP 8.1 (FILTER_FLAG_GLOBAL_RANGE only
// exists from 8.2, and even it accepts NAT64): shared address space (carrier NAT and
// some hosts' internal networks, e.g. the 100.100.100.200 metadata address), IETF
// protocol assignments, benchmarking and documentation ranges, and the IPv6 forms
// that carry an IPv4 address inside them (NAT64, 6to4, Teredo). Refused on every version.
const AI_ENDPOINT_BLOCKED = ['100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15', '192.0.2.0/24', '198.51.100.0/24',
    '203.0.113.0/24', '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16', '2001::/32', '2001:db8::/32', '100::/64'];

/** Whether an IP address (v4 or v6) lies in a CIDR range of the same family. */
function ai_ip_in_cidr(string $ip, string $cidr): bool {
    [$net, $bits] = explode('/', $cidr, 2);
    $a = @inet_pton($ip); $b = @inet_pton($net);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
    $bytes = intdiv((int)$bits, 8); $rest = (int)$bits % 8;
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
    if ($rest === 0) return true;
    $mask = (0xFF << (8 - $rest)) & 0xFF;
    return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
}

/**
 * The addresses an AI endpoint's host resolves to, or null when it does not
 * resolve or any address is loopback, private, link-local, reserved or in
 * AI_ENDPOINT_BLOCKED. The API key is POSTed from inside the hosting network, so
 * the configured address must never reach an internal service (ai.php refuses
 * such an address when saved).
 */
function ai_endpoint_ips(string $url): ?array {
    if (!preg_match('#^https://#i', $url)) return null;
    $host = trim((string)(parse_url($url, PHP_URL_HOST) ?? ''), '[]');
    if ($host === '') return null;
    if (filter_var($host, FILTER_VALIDATE_IP)) $ips = [$host];
    else {
        $ips = gethostbynamel($host) ?: [];
        if (!$ips) foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $rec) if (!empty($rec['ipv6'])) $ips[] = (string)$rec['ipv6'];
    }
    if (!$ips) return null;
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | (defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : 0);
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, $flags)) return null;
        foreach (AI_ENDPOINT_BLOCKED as $cidr) if (ai_ip_in_cidr($ip, $cidr)) return null;
    }
    return $ips;
}

/** cURL options that keep an AI request on https and on the address just checked,
 * so neither a redirect nor a DNS change can move it to an internal host. Null
 * when the endpoint is refused (ai_endpoint_ips). */
function ai_curl_guard(string $url): ?array {
    $ips = ai_endpoint_ips($url);
    if ($ips === null) return null;
    $opts = [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false];
    $host = trim((string)(parse_url($url, PHP_URL_HOST) ?? ''), '[]');
    if (!filter_var($host, FILTER_VALIDATE_IP)) {
        $ip = $ips[0];
        $opts[CURLOPT_RESOLVE] = [$host . ':' . (int)(parse_url($url, PHP_URL_PORT) ?: 443) . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)];
    }
    return $opts;
}

/** Low-level HTTP POST returning [httpStatus, decodedBody|null, curlError]. */
function ai_http(string $url, array $headers, string $body): array {
    // A refused address is reported like an unreachable one (status 0).
    $guard = ai_curl_guard($url);
    if ($guard === null) return [0, null, 'endpoint refused'];
    $ch = curl_init($url);
    curl_setopt_array($ch, $guard + [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $resp = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) return [0, null, $err];
    return [$status, json_decode((string)$resp, true), ''];
}

/**
 * Send a system + user prompt to the configured provider and return the text.
 * @return array{ok:bool, text:string, error:string}
 */
function ai_generate(string $system, string $prompt, int $maxTokens = 1500): array {
    $cfg = ai_cfg();
    if (!$cfg) return ['ok' => false, 'text' => '', 'error' => 'The AI assistant is not configured. An administrator can set it up under AI assistant settings.'];
    $maxTokens = max(256, min(4096, $maxTokens));
    $enc = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    if ($cfg['type'] === 'anthropic') {
        [$status, $data, $err] = ai_http($cfg['endpoint'],
            ['content-type: application/json', 'anthropic-version: 2023-06-01', 'x-api-key: ' . $cfg['key']],
            (string)json_encode(ai_anthropic_request($cfg['model'], $system, $prompt, $maxTokens), $enc));
        if ($status !== 200) return ai_err($status, $data, $err);
        $text = '';
        foreach ($data['content'] ?? [] as $b) if (($b['type'] ?? '') === 'text') $text .= $b['text'];
        return ai_done($text, ($data['stop_reason'] ?? '') === 'max_tokens');
    }

    if ($cfg['type'] === 'google') {
        // Endpoint is the models base; append /{model}:generateContent?key=
        $url = rtrim($cfg['endpoint'], '/') . '/' . rawurlencode($cfg['model']) . ':generateContent?key=' . rawurlencode($cfg['key']);
        [$status, $data, $err] = ai_http($url, ['content-type: application/json'],
            (string)json_encode([
                'system_instruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                'generationConfig' => ['maxOutputTokens' => $maxTokens],
            ], $enc));
        if ($status !== 200) return ai_err($status, $data, $err);
        $text = '';
        foreach ($data['candidates'][0]['content']['parts'] ?? [] as $p) $text .= $p['text'] ?? '';
        return ai_done($text, ($data['candidates'][0]['finishReason'] ?? '') === 'MAX_TOKENS');
    }

    // OpenAI-compatible (OpenAI, xAI, Mistral, DeepSeek, Groq, custom)
    [$status, $data, $err] = ai_http($cfg['endpoint'],
        ['content-type: application/json', 'authorization: Bearer ' . $cfg['key']],
        (string)json_encode(['model' => $cfg['model'], 'max_tokens' => $maxTokens,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $prompt]]], $enc));
    if ($status !== 200) return ai_err($status, $data, $err);
    // Some providers and gateways return the content as a list of parts
    // ([{"type":"text","text":...}, {"type":"thinking",...}]): only the text parts
    // are kept, and nothing that is not text is ever cast to the word "Array".
    $content = $data['choices'][0]['message']['content'] ?? '';
    $text = '';
    if (is_string($content)) $text = $content;
    elseif (is_array($content)) {
        foreach ($content as $part) {
            if (is_array($part) && ($part['type'] ?? 'text') === 'text' && is_string($part['text'] ?? null)) $text .= $part['text'];
        }
    }
    return ai_done($text, ($data['choices'][0]['finish_reason'] ?? '') === 'length');
}

// Claude 5 models reason before they answer, and the reasoning counts against max_tokens. A budget
// sized for the answer alone could be spent before a word of it was written: an empty or cut-off
// reply. With this much on top, the largest request (4,096 + 4,000) still fits ai_http()'s 90 seconds.
const AI_REASONING_TOKENS = 4000;

/** The Messages API request. $maxTokens is the room for the answer; a model that reasons first gets
 * room for that too, and is asked to keep it short. Older models reject "effort" and are sent neither. */
function ai_anthropic_request(string $model, string $system, string $prompt, int $maxTokens): array {
    $request = ['model' => $model, 'max_tokens' => $maxTokens, 'system' => $system,
        'messages' => [['role' => 'user', 'content' => $prompt]]];
    if (preg_match('/claude-(?:fable|mythos|opus|sonnet|haiku)-5(?!\d)/i', $model)) {
        $request['max_tokens'] += AI_REASONING_TOKENS;
        $request['output_config'] = ['effort' => 'low'];
    }
    return $request;
}

/** A failed provider call, as a fixed sentence for whoever clicked: provider and
 * cURL error text can carry endpoint details or a masked fragment of the API key,
 * so it is never shown or logged (only the HTTP status is logged). The two opening
 * phrases are what api_ai_error() and voice_ai_error() recognise. */
function ai_err(int $status, $data, string $curlErr): array {
    if ($status === 0) {
        error_log('AI provider unreachable (connection failed)');
        return ['ok' => false, 'text' => '', 'error' => 'Could not reach the AI service. Please try again later.'];
    }
    error_log('AI provider returned HTTP ' . $status);
    $msg = match (true) {
        $status === 401 || $status === 403 => 'The AI service returned an error: it did not accept the API key. An administrator should check AI assistant settings.',
        $status === 429 => 'The AI service returned an error: too many requests, or the account\'s usage limit is reached. Please try again later.',
        default => 'The AI service returned an error (HTTP ' . $status . '). Please try again later.',
    };
    return ['ok' => false, 'text' => '', 'error' => $msg];
}
/** 'truncated' is true when the provider stopped at the output-token limit, so
 * the text ends early (callers must say so rather than present it as complete). */
function ai_done(string $text, bool $truncated = false): array {
    $text = trim($text);
    if ($text === '' && $truncated) {
        error_log('AI provider reached the output limit before any text');
        return ['ok' => false, 'text' => '', 'error' => 'The AI service ran out of room before it wrote an answer. Please try again.', 'truncated' => false];
    }
    return $text === ''
        ? ['ok' => false, 'text' => '', 'error' => 'The AI service returned an empty response.', 'truncated' => false]
        : ['ok' => true, 'text' => $text, 'error' => '', 'truncated' => $truncated];
}

/** Output-token budget for rewriting or translating $content: its input tokens
 * (about 4 characters each) times $factor, within the 4,096-token ceiling that
 * ai_generate() allows for every provider. */
function ai_output_tokens(string $content, float $factor = 1.3): int {
    return (int)max(1000, min(4096, ceil(mb_strlen($content) / 4 * $factor) + 200));
}

// Translation targets' BCP-47 codes (translate.php and the API), so the result is
// marked with its language (screen readers switch voice) and direction. Keys are
// lower-case; typed "Other" names are looked up through translate_lang_code(),
// which also finds regional variants ("Portuguese (Brazil)", "Moroccan Arabic").
const TRANSLATE_LANG_CODES = [
    'spanish' => 'es', 'español' => 'es', 'arabic' => 'ar', 'العربية' => 'ar', 'chinese (simplified)' => 'zh-Hans',
    'chinese (traditional)' => 'zh-Hant', 'traditional chinese' => 'zh-Hant', 'chinese' => 'zh', 'mandarin' => 'zh', 'cantonese' => 'yue',
    'vietnamese' => 'vi', 'russian' => 'ru', 'french' => 'fr', 'haitian creole' => 'ht', 'somali' => 'so', 'nepali' => 'ne',
    'korean' => 'ko', 'tagalog' => 'tl', 'hebrew' => 'he', 'persian' => 'fa', 'farsi' => 'fa', 'dari' => 'prs', 'urdu' => 'ur',
    'pashto' => 'ps', 'yiddish' => 'yi', 'portuguese' => 'pt', 'german' => 'de', 'italian' => 'it', 'japanese' => 'ja',
    'hindi' => 'hi', 'हिन्दी' => 'hi', 'bengali' => 'bn', 'punjabi' => 'pa', 'gujarati' => 'gu', 'tamil' => 'ta', 'polish' => 'pl',
    'ukrainian' => 'uk', 'amharic' => 'am', 'tigrinya' => 'ti', 'swahili' => 'sw', 'burmese' => 'my', 'thai' => 'th',
    'khmer' => 'km', 'lao' => 'lo', 'hmong' => 'hmn', 'greek' => 'el', 'turkish' => 'tr', 'romanian' => 'ro', 'english' => 'en',
    // Other spellings and regional variants.
    'simplified chinese' => 'zh-Hans', 'chinese simplified' => 'zh-Hans', 'chinese traditional' => 'zh-Hant',
    'portuguese (brazil)' => 'pt-BR', 'portuguese (brazilian)' => 'pt-BR', 'brazilian portuguese' => 'pt-BR',
    'portuguese (portugal)' => 'pt-PT', 'european portuguese' => 'pt-PT', 'spanish (mexico)' => 'es-MX', 'mexican spanish' => 'es-MX',
    'spanish (latin america)' => 'es-419', 'latin american spanish' => 'es-419', 'french (canada)' => 'fr-CA', 'canadian french' => 'fr-CA',
    'haitian' => 'ht', 'kreyol' => 'ht', 'kreyòl' => 'ht', 'filipino' => 'fil', 'cambodian' => 'km', 'laotian' => 'lo',
    'sorani' => 'ckb', 'sorani kurdish' => 'ckb', 'kurmanji' => 'kmr', 'kurmanji kurdish' => 'kmr', 'kurdish' => 'ku',
    'karen' => 'kar', "s'gaw karen" => 'ksw', 'sgaw karen' => 'ksw', 'hakha chin' => 'cnh', 'rohingya' => 'rhg',
    // Further languages common in US refugee, immigrant and VR caseloads.
    'dutch' => 'nl', 'indonesian' => 'id', 'malay' => 'ms', 'kinyarwanda' => 'rw', 'kirundi' => 'rn', 'oromo' => 'om',
    'afaan oromoo' => 'om', 'swedish' => 'sv', 'czech' => 'cs', 'slovak' => 'sk', 'marathi' => 'mr', 'telugu' => 'te',
    'kannada' => 'kn', 'malayalam' => 'ml', 'sinhala' => 'si', 'armenian' => 'hy', 'albanian' => 'sq', 'bosnian' => 'bs',
    'serbian' => 'sr', 'croatian' => 'hr', 'slovenian' => 'sl', 'macedonian' => 'mk', 'bulgarian' => 'bg', 'hungarian' => 'hu',
    'georgian' => 'ka', 'azerbaijani' => 'az', 'uzbek' => 'uz', 'kazakh' => 'kk', 'tajik' => 'tg', 'turkmen' => 'tk',
    'uyghur' => 'ug', 'mongolian' => 'mn', 'tibetan' => 'bo', 'dzongkha' => 'dz', 'marshallese' => 'mh', 'chuukese' => 'chk',
    'samoan' => 'sm', 'tongan' => 'to', 'hawaiian' => 'haw', 'ilocano' => 'ilo', 'cebuano' => 'ceb', 'hausa' => 'ha',
    'yoruba' => 'yo', 'igbo' => 'ig', 'twi' => 'tw', 'ewe' => 'ee', 'wolof' => 'wo', 'fula' => 'ff', 'fulani' => 'ff',
    'lingala' => 'ln', 'luganda' => 'lg', 'shona' => 'sn', 'zulu' => 'zu', 'xhosa' => 'xh', 'afrikaans' => 'af',
    'malagasy' => 'mg', 'tigre' => 'tig', 'cape verdean creole' => 'kea', 'jamaican patois' => 'jam', 'navajo' => 'nv',
    'finnish' => 'fi', 'norwegian' => 'no', 'danish' => 'da', 'icelandic' => 'is', 'estonian' => 'et', 'latvian' => 'lv',
    'lithuanian' => 'lt', 'belarusian' => 'be', 'irish' => 'ga', 'welsh' => 'cy', 'catalan' => 'ca', 'basque' => 'eu',
    'galician' => 'gl',
    // Names written in the language itself.
    'português' => 'pt', 'français' => 'fr', 'deutsch' => 'de', 'italiano' => 'it', 'polski' => 'pl', 'română' => 'ro',
    'türkçe' => 'tr', 'tiếng việt' => 'vi', 'soomaali' => 'so', 'kiswahili' => 'sw', 'nederlands' => 'nl',
    'bahasa indonesia' => 'id', 'русский' => 'ru', 'українська' => 'uk', 'ελληνικά' => 'el', 'עברית' => 'he',
    'فارسی' => 'fa', 'دری' => 'prs', 'اردو' => 'ur', 'پښتو' => 'ps', 'کوردی' => 'ckb', 'नेपाली' => 'ne', 'বাংলা' => 'bn',
    'ਪੰਜਾਬੀ' => 'pa', 'ગુજરાતી' => 'gu', 'தமிழ்' => 'ta', 'मराठी' => 'mr', 'తెలుగు' => 'te', 'አማርኛ' => 'am',
    'ትግርኛ' => 'ti', 'မြန်မာ' => 'my', 'ไทย' => 'th', 'ខ្មែរ' => 'km', 'ລາວ' => 'lo', '中文' => 'zh',
    '简体中文' => 'zh-Hans', '繁體中文' => 'zh-Hant', '日本語' => 'ja', '한국어' => 'ko', 'հայերեն' => 'hy', 'ქართული' => 'ka',
];
// Right-to-left scripts among the codes above.
const TRANSLATE_RTL = ['ar', 'he', 'fa', 'prs', 'ur', 'ps', 'yi', 'ckb', 'ug'];

/** The BCP-47 code for a target language name as listed or typed, or '' when it
 * is not known (the result is then marked lang="" — language unknown — rather
 * than inheriting English). Case, extra spaces and a trailing "language" are
 * ignored; "Portuguese (Brazil)" or "Moroccan Arabic" without an entry of their
 * own fall back to the language they name. */
function translate_lang_code(string $name): string {
    $k = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    $k = preg_replace('/\s+language$/u', '', $k) ?? $k;
    if (isset(TRANSLATE_LANG_CODES[$k])) return TRANSLATE_LANG_CODES[$k];
    $base = trim(preg_replace('/\s*\([^)]*\)\s*/u', ' ', $k) ?? $k);
    if ($base !== '' && isset(TRANSLATE_LANG_CODES[$base])) return TRANSLATE_LANG_CODES[$base];
    $words = preg_split('/[\s-]+/u', $base, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($words) > 1) {
        $last = (string)end($words);
        if (isset(TRANSLATE_LANG_CODES[$last])) return TRANSLATE_LANG_CODES[$last];
    }
    return '';
}

/** Appended to a prompt whose answer is shown on a page: plain text that
 * plain_text_html() can turn into real paragraphs and lists, with no Markdown
 * symbols for a screen reader to read out. */
function ai_plain_text_rule(): string {
    return ' Write plain text with no Markdown or other formatting symbols (no asterisks, pound signs or underscores for emphasis). '
        . 'Put each item of a list on its own line, starting with "- " or with its number and a period, and separate paragraphs with a blank line.';
}

/**
 * Plain text (an AI answer or a knowledge-base article) as accessible HTML, so a
 * screen reader gets real structure instead of symbols: lines starting "- ",
 * "* " or "• " become a bulleted list and "1. " or "1) " a numbered list (a line
 * right after an item, without a blank line between, continues that item); a line
 * starting "# " to "###### " becomes a heading, never above level $topLevel; any
 * other run of lines is a paragraph that keeps its line breaks. With $stripEmphasis
 * (for AI output), Markdown emphasis (**bold**, __bold__, *italic*, `code`) loses
 * its markers. Every piece of text is escaped with h(); nothing in $text ever
 * becomes markup itself.
 */
function plain_text_html(string $text, int $topLevel = 3, bool $stripEmphasis = true): string {
    $topLevel = max(2, min(6, $topLevel));
    $clean = function (string $s) use ($stripEmphasis): string {
        if (!$stripEmphasis) return trim($s);
        $s = preg_replace(['/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/u', '/(?<![\w*])\*(?=\S)([^*\n]+?)(?<=\S)\*(?![\w*])/u', '/`([^`\n]+)`/u'],
            ['$2', '$1', '$1'], $s) ?? $s;
        return trim($s);
    };
    $html = ''; $para = []; $listTag = ''; $items = []; $start = 1;
    $flush = function () use (&$html, &$para, &$listTag, &$items, &$start): void {
        if ($para) { $html .= '<p>' . implode('<br>', array_map('h', $para)) . '</p>'; $para = []; }
        if ($listTag !== '') {
            $html .= '<' . $listTag . ($listTag === 'ol' && $start !== 1 ? ' start="' . $start . '"' : '') . '>';
            foreach ($items as $lines) $html .= '<li>' . implode('<br>', array_map('h', $lines)) . '</li>';
            $html .= '</' . $listTag . '>';
            $listTag = ''; $items = []; $start = 1;
        }
    };
    foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $line) {
        if (trim($line) === '') { $flush(); continue; }
        if (preg_match('/^\s*([-*_])(?:\s*\1){2,}\s*$/u', $line)) { $flush(); continue; }   // a --- rule
        if (preg_match('/^\s{0,3}(#{1,6})\s+(.+?)[\s#]*$/u', $line, $m) && ($t = $clean($m[2])) !== '') {
            $flush();
            $lv = max($topLevel, min(6, strlen($m[1])));
            $html .= '<h' . $lv . '>' . h($t) . '</h' . $lv . '>';
            continue;
        }
        $tag = ''; $item = '';
        if (preg_match('/^\s*[-*•]\s+(.+)$/u', $line, $m)) { $tag = 'ul'; $item = $m[1]; }
        elseif (preg_match('/^\s*(\d{1,3})[.)]\s+(.+)$/u', $line, $m)) { $tag = 'ol'; $item = $m[2]; }
        if ($tag !== '') {
            if ($para || $listTag !== $tag) {
                $flush();
                $listTag = $tag;
                $start = $tag === 'ol' ? max(1, (int)$m[1]) : 1;
            }
            $items[] = [$clean($item)];
            continue;
        }
        if ($listTag !== '') { $items[count($items) - 1][] = $clean($line); continue; }
        $para[] = $clean($line);
    }
    $flush();
    return $html;
}

/* ============================ Governance layer ============================ */

/** AI feature keys → labels. Each is individually switchable on the AI settings page. */
function ai_features(): array {
    return [
        'briefing' => 'Source-linked case briefings and homework adaptations',
        'portal_homework' => 'Client portal homework explanations (opt in)',
        'draft' => 'Drafting assistant (notes, reports, summaries, goals)',
        'recommend' => 'Assistive technology recommendation engine',
        'intake' => 'AI-guided assessment intake',
        'progress' => 'Progress review & goal inference',
        'remediate' => 'Accessible content & remediation',
        'ask' => 'Ask your caseload (natural language)',
        'kb' => 'Knowledge-base assistant',
        'translate' => 'On-demand translation',
        'curriculum' => 'Curriculum generator',
        'homework_draft' => 'Homework drafted from a session note',
        'quiz' => 'Practice quizzes drafted for staff to review (a topic, a curriculum skill, or redacted session notes)',
        'risk' => 'Outcome risk flags',
        'voice' => 'Voice assistant (its fixed commands work even with the AI service off)',
        'readaloud' => 'Human-voice read-aloud (text-to-speech)',
    ];
}

/**
 * The OpenAI-compatible text-to-speech address beside the configured chat
 * endpoint (…/chat/completions → …/audio/speech), so speech and the key go only
 * to the host the admin configured (including an ai_base_url gateway). Null when
 * the provider is not OpenAI or the endpoint is not a chat-completions URL, in
 * which case read-aloud is unavailable and the browser voice is used.
 */
function ai_speech_endpoint(): ?string {
    $cfg = ai_cfg();
    if (!$cfg || $cfg['provider'] !== 'openai') return null;
    $url = preg_replace('#/chat/completions/?(?=\?|$)#', '/audio/speech', $cfg['endpoint'], 1, $n);
    return ($n === 1 && is_string($url) && preg_match('#^https://#i', $url)) ? $url : null;
}

/** True when the configured provider can synthesize speech (OpenAI TTS). */
function ai_speak_capable(): bool {
    return ai_speech_endpoint() !== null;
}

/**
 * Text-to-speech via the provider (OpenAI). Returns raw audio bytes for a
 * natural, human-sounding voice. @return array{ok:bool, bytes?:string, mime?:string, error?:string}
 */
function ai_speak(string $text, string $voice = 'nova', ?int $actorId = null): array {
    if (!ai_feature_enabled('readaloud')) return ['ok' => false, 'error' => 'Read-aloud is turned off.'];
    $url = ai_speech_endpoint();
    if ($url === null) return ['ok' => false, 'error' => 'Human-voice read-aloud needs the OpenAI provider with a chat-completions address (its /audio/speech address is used); the browser voice is used instead.'];
    $cfg = ai_cfg();
    $voices = ['alloy', 'echo', 'fable', 'onyx', 'nova', 'shimmer'];
    if (!in_array($voice, $voices, true)) $voice = 'nova';
    $guard = ai_curl_guard($url);
    if ($guard === null) return ['ok' => false, 'error' => 'The voice service did not respond.'];
    $ch = curl_init($url);
    curl_setopt_array($ch, $guard + [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['content-type: application/json', 'authorization: Bearer ' . $cfg['key']],
        CURLOPT_POSTFIELDS => (string)json_encode(['model' => 'tts-1', 'voice' => $voice, 'input' => mb_substr($text, 0, 4000)]),
    ]);
    $started = microtime(true);
    $resp = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ct = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    // Outcome and provider time are logged as ai_run() logs them, so read-aloud
    // failures count on the AI quality summary instead of showing as "Unknown".
    $ok = $status === 200 && $resp !== false;
    ai_log_usage('readaloud', mb_strlen($text), $ok ? strlen((string)$resp) : 0, false, $actorId, $ok, (int)round((microtime(true) - $started) * 1000));
    if (!$ok) return ['ok' => false, 'error' => 'The voice service did not respond.'];
    return ['ok' => true, 'bytes' => (string)$resp, 'mime' => $ct ?: 'audio/mpeg'];
}

/** A feature is available only when AI is configured AND the feature isn't switched off. */
function ai_feature_enabled(string $key): bool {
    if (!ai_enabled()) return false;
    return (setting('ai_feat_' . $key) ?? ($key === 'portal_homework' ? '0' : '1')) !== '0';
}

// Name parts that are also everyday English words: redacted on their own only
// when capitalised ("Mr. Long", "Long called"), so "will practice with the long
// cane" survives. The full name is always redacted, whatever its parts.
const AI_REDACT_COMMON_WORDS = ['may', 'art', 'don', 'joy', 'ray', 'pat', 'rob', 'sue', 'eve', 'ash', 'ivy', 'sky', 'guy',
    'van', 'max', 'bud', 'jay', 'sun', 'red', 'fox', 'win', 'bay', 'kit', 'dot', 'will', 'long', 'grant', 'rose', 'bill', 'mark', 'hope', 'grace', 'young', 'hall', 'read',
    'best', 'white', 'black', 'brown', 'green', 'gray', 'grey', 'king', 'page', 'park', 'rich', 'wood', 'bell', 'cook',
    'hill', 'lane', 'ward', 'west', 'wells', 'faith', 'june', 'april', 'august', 'love', 'major', 'rock', 'summer',
    'little', 'strong', 'short', 'small', 'good', 'sharp', 'early', 'fair', 'field', 'fields', 'gold', 'light', 'power',
    'ready', 'case', 'house', 'moon', 'more', 'just', 'story', 'sweet', 'wise', 'free', 'worth', 'cross', 'head'];

/** Whether identifier redaction is active (default on). */
function ai_redaction_on(): bool { return (setting('ai_redact') ?? '1') !== '0'; }

/**
 * Data minimization: strip direct identifiers before context leaves for the
 * provider, keeping the functional / clinical description that makes the draft
 * useful. When a client row is supplied, that person's own identifiers are
 * replaced by name; generic email/phone/SSN patterns are always caught.
 */
function ai_redact(string $text, ?array $client = null): string {
    if (!ai_redaction_on()) return $text;
    if ($client) {
        $map = ['name' => '[CLIENT]', 'email' => '[EMAIL]', 'phone' => '[PHONE]', 'address' => '[ADDRESS]',
            'guardian_name' => '[GUARDIAN]', 'guardian_email' => '[EMAIL]', 'guardian_phone' => '[PHONE]',
            'counselor_name' => '[COUNSELOR]', 'counselor_email' => '[EMAIL]', 'counselor_phone' => '[PHONE]'];
        foreach ($map as $f => $tag) {
            $v = trim((string)($client[$f] ?? ''));
            // A one-word name ("Mark", "Ann") is left to the word-bounded pass below:
            // replaced as a substring it would garble "bookmark" or "annual".
            if (in_array($f, ['name', 'guardian_name', 'counselor_name'], true) && !preg_match('/\s/', $v)) continue;
            if ($v !== '' && mb_strlen($v) >= 3) $text = str_ireplace($v, $tag, $text);
        }
        // Each part of the client's, guardian's and counselor's names on its own
        // ("Mr. Lopez", "her mother rosa"), longest first; the client wins a part
        // shared with the guardian. Parts under 3 characters are skipped so short
        // names do not garble ordinary words. A part is matched in any case, except
        // a part that is also a common word (AI_REDACT_COMMON_WORDS), which is
        // matched only when capitalised (Grace, GRACE), so "will practice with the
        // long cane" survives. A tag already inserted is left alone.
        $parts = [];
        foreach (['name' => '[CLIENT]', 'guardian_name' => '[GUARDIAN]', 'counselor_name' => '[COUNSELOR]'] as $f => $tag) {
            foreach (preg_split('/[\s\-]+/u', (string)($client[$f] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                $part = trim($part, ".,;:()\"'");
                $k = mb_strtolower($part);
                if (mb_strlen($part) >= 3 && !isset($parts[$k])) $parts[$k] = [$part, $tag];
            }
        }
        uasort($parts, fn($a, $b) => mb_strlen($b[0]) <=> mb_strlen($a[0]));
        foreach ($parts as $k => [$part, $tag]) {
            if (in_array((string)$k, AI_REDACT_COMMON_WORDS, true)) {
                // Case-sensitive: the part as stored (unless all lower case), capitalised, and in capitals.
                $first = mb_strtoupper(mb_substr($part, 0, 1));
                $forms = [$first . mb_substr($part, 1), $first . mb_strtolower(mb_substr($part, 1)), mb_strtoupper($part)];
                if ($part !== $k) $forms[] = $part;
                $forms = array_values(array_unique($forms));
                $flags = 'u';
            } else {
                $forms = [$part];
                $flags = 'iu';
            }
            // Skips only a whole "[PART]" (a tag already inserted). Invalid UTF-8 makes
            // a /u pattern fail; fall back to a plain replace rather than skip the part.
            $alt = implode('|', array_map(fn($f) => preg_quote($f, '/'), $forms));
            $text = preg_replace('/(?<!\[)\b(?:' . $alt . ')\b|\b(?:' . $alt . ')\b(?!\])/' . $flags, $tag, $text)
                ?? ($flags === 'iu' ? str_ireplace($forms, $tag, $text) : str_replace($forms, $tag, $text));
        }
        // Date of birth as stored and as it is written on screen and in letters.
        $dob = trim((string)($client['dob'] ?? ''));
        if ($dob !== '') {
            $forms = [$dob];
            if (($ts = strtotime($dob)) !== false) array_push($forms, date('F j, Y', $ts), date('M j, Y', $ts), date('m/d/Y', $ts), date('n/j/Y', $ts));
            $text = str_ireplace(array_values(array_unique($forms)), '[DOB]', $text);
        }
    }
    $text = preg_replace('/[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}/', '[EMAIL]', $text);
    // SSN: 3-2-4 digits split by the same hyphen, space or dot each time, or a bare
    // 9-digit run. Phone: optional +1, then 3-3-4 digits split only by a space, dot
    // or hyphen (area code may be in parentheses); or "+" and a country code with
    // at least 8 digits in all. None crosses a line break, and the digit/hyphen
    // look-arounds stop them matching inside a longer number or a date such as
    // 2026-09-30, so dates sent to the AI (auth expiry, last note) survive redaction.
    $text = preg_replace('/(?<![\d-])(?:\d{3}([- .])\d{2}\1\d{4}|\d{9})(?![\d-])/', '[SSN]', $text); // before phone
    $text = preg_replace('/(?<![\d-])(?:\+?1[ .-]?)?(?:\(\d{3}\)|\d{3})[ .-]?\d{3}[ .-]?\d{4}(?![\d-])/', '[PHONE]', $text);
    $text = preg_replace_callback('/(?<![\w+])\+\d{1,3}(?:[ .-]?\d{2,5}){2,5}(?![\d-])/',
        fn($m) => preg_match_all('/\d/', $m[0]) >= 8 ? '[PHONE]' : $m[0], $text) ?? $text;
    return $text;
}

/**
 * 4.29.0: email addresses, 9-digit (SSN-like) numbers and phone numbers in $text replaced by
 * numbered placeholders ("[EMAIL 1]", "[SSN 1]", "[PHONE 1]"), with the same patterns and order
 * as ai_redact(), so ai_redact() finds nothing left to blank. Returns [text, [placeholder => value]]:
 * the voice assistant maps the model's reply back, so a number or address dictated into a note
 * or task is saved as said instead of as "[PHONE]".
 */
function ai_pseudonymize_contacts(string $text): array {
    $map = [];
    $n = ['EMAIL' => 0, 'SSN' => 0, 'PHONE' => 0];
    $swap = function (string $kind) use (&$map, &$n): callable {
        return function (array $m) use ($kind, &$map, &$n): string {
            $found = array_search($m[0], $map, true);
            if ($found !== false && str_starts_with((string)$found, '[' . $kind . ' ')) return (string)$found;
            $tag = '[' . $kind . ' ' . (++$n[$kind]) . ']';
            $map[$tag] = $m[0];
            return $tag;
        };
    };
    $text = preg_replace_callback('/[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}/', $swap('EMAIL'), $text) ?? $text;
    $text = preg_replace_callback('/(?<![\d-])(?:\d{3}([- .])\d{2}\1\d{4}|\d{9})(?![\d-])/', $swap('SSN'), $text) ?? $text;
    $text = preg_replace_callback('/(?<![\d-])(?:\+?1[ .-]?)?(?:\(\d{3}\)|\d{3})[ .-]?\d{3}[ .-]?\d{4}(?![\d-])/', $swap('PHONE'), $text) ?? $text;
    $phone = $swap('PHONE');
    $text = preg_replace_callback('/(?<![\w+])\+\d{1,3}(?:[ .-]?\d{2,5}){2,5}(?![\d-])/',
        fn($m) => preg_match_all('/\d/', $m[0]) >= 8 ? $phone($m) : $m[0], $text) ?? $text;
    return [$text, $map];
}

/**
 * Governed generation: enforces the feature toggle, redacts the prompt (unless
 * an admin turned redaction off), calls the provider, and logs usage METADATA
 * only (feature, provider, model, char counts, redacted flag — never the prompt
 * or the output). Returns the same shape as ai_generate().
 */
/** Per-user rate limit for paid AI calls (shared bucket), via the login_attempts
 * table. Returns false when the user is over the limit. Fails open on DB error. */
function ai_rate_limit(int $userId, int $max = 60, int $mins = 10): bool {
    if ($userId <= 0) return true;
    try {
        $q = db()->prepare("SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)");
        $q->execute(['ai-' . $userId, $mins]);
        if ((int)$q->fetchColumn() >= $max) return false;
        db()->prepare("INSERT INTO login_attempts (ip, email, success) VALUES (?,?,1)")->execute([client_ip(), 'ai-' . $userId]);
    } catch (Throwable $e) { /* never block AI on a limiter error */ }
    return true;
}

/** How many AI calls this person has left now under ai_rate_limit() (its own limits); counting uses none. */
function ai_calls_left(int $userId, int $max = 60, int $mins = 10): int {
    if ($userId <= 0) return $max;
    try {
        $q = db()->prepare("SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)");
        $q->execute(['ai-' . $userId, $mins]);
        return max(0, $max - (int)$q->fetchColumn());
    } catch (Throwable $e) { return $max; }
}

function ai_run(string $feature, string $system, string $prompt, int $maxTokens = 1500, ?array $redactClient = null, ?int $actorId = null): array {
    if (!ai_feature_enabled($feature)) return ['ok' => false, 'text' => '', 'error' => 'That AI feature is turned off. An administrator can enable it under AI assistant settings.'];
    if ($actorId !== null && !ai_rate_limit((int)$actorId)) return ['ok' => false, 'text' => '', 'error' => 'You have reached the AI usage limit for now. Please wait a few minutes and try again.'];
    $redacted = ai_redaction_on();
    $sent = $redacted ? ai_redact($prompt, $redactClient) : $prompt;
    $started = microtime(true);
    $res = ai_generate($system, $sent, $maxTokens);
    $res['usage_id'] = ai_log_usage($feature, mb_strlen($sent), $res['ok'] ? mb_strlen($res['text']) : 0, $redacted, $actorId, (bool)$res['ok'], (int)round((microtime(true)-$started)*1000), !empty($res['truncated']));
    return $res;
}

/**
 * Case notes never call anyone he or she (owner, 2026-12-29): the client is "the client" and the
 * staff member "the clinician". Added to every prompt that drafts a case note: the structured note
 * generator (also used for recordings), Format with AI, the note clean-up and the condensed parts
 * of a long recording.
 */
function ai_neutral_rule(): string {
    return ' Never use gendered pronouns for anyone: not he, him, his, himself, she, her, hers or herself. '
        . 'Call the person served "the client" and the staff member "the clinician", and repeat those words instead of a pronoun '
        . '(for example "the client\'s mother", not "his mother"; "the clinician showed the client", not "she showed him"). '
        . 'Anyone else is called by name or role, such as "the counselor" or "the employer". '
        . 'Do this even where the notes or a transcript say he or she.';
}

/** The gendered pronouns in $text, lower case, each once, in the order found. */
function ai_gendered_words(string $text): array {
    if (!preg_match_all('/(?<![\p{L}\p{N}\'’-])(he|him|his|himself|she|her|hers|herself)(?![\p{L}\p{N}-])/iu', $text, $m)) return [];
    return array_values(array_unique(array_map('mb_strtolower', $m[1])));
}

/** What staff are told when a draft still has gendered pronouns after the second try; $document for a report or letter. */
function ai_gendered_warning(array $words, bool $document = false): string {
    return 'The draft still uses ' . implode(', ', $words) . ($document
        ? ': change it to the client\'s name, "the client" or "the clinician" before you use it.'
        : ': change it to "the client" or "the clinician" before saving.');
}

/**
 * The same rule for reports and letters (owner, 2026-12-29): where a report or letter names the
 * person with a withheld-name tag such as [CLIENT], the tag is kept, and a letter to the client
 * says "you". Added to every report and letter AI drafts: progress and final report cover notes,
 * barriers and recommendations, aggregate narratives, worksite recommendations, the device
 * justification, the AT evaluation report, the case summary, letters and the amendment request.
 */
function ai_neutral_doc_rule(): string {
    return ' Never use gendered pronouns for anyone: not he, him, his, himself, she, her, hers or herself. '
        . 'Call the person served "the client", or by the [CLIENT] tag where that tag is given, and the staff member "the clinician", or by their tag where one is given, and repeat those words instead of a pronoun '
        . '(for example "the client\'s mother", not "his mother"; "the clinician showed the client", not "she showed him"). '
        . 'In a letter written to the client, "you" is right. Anyone else is called by name, tag or role, such as "the counselor" or "the employer". '
        . 'Do this even where the facts given say he or she.';
}

/** A first reply slower than this, in seconds, is not asked for again without he or she: the apps wait 100 seconds for the whole reply. */
const AI_NEUTRAL_RETRY_WITHIN = 25;

/**
 * ai_run() for a case note (or, with $document, a report or letter: ai_neutral_doc_rule()): the prompt gets ai_neutral_rule(), and a reply that still uses he, she
 * or another gendered pronoun is asked for once more, naming the words, when there is time and an AI
 * call to spare. The reply with fewer of them is kept. 'gendered' lists what is left (empty when
 * none) and 'gender_warning' says it for staff (null when none).
 */
function ai_run_neutral(string $feature, string $system, string $prompt, int $maxTokens = 1500, ?array $redactClient = null, ?int $actorId = null, bool $document = false): array {
    $started = microtime(true);
    $rule = $document ? ai_neutral_doc_rule() : ai_neutral_rule();
    $res = ai_run($feature, $system . $rule, $prompt, $maxTokens, $redactClient, $actorId);
    if (!$res['ok'] || !empty($res['truncated'])) return $res + ['gendered' => [], 'gender_warning' => null];
    $found = ai_gendered_words((string)$res['text']);
    if ($found && microtime(true) - $started < AI_NEUTRAL_RETRY_WITHIN && ($actorId === null || ai_calls_left((int)$actorId) >= 1)) {
        $again = ai_run($feature, $system . $rule . ' Your last draft used ' . implode(', ', $found) . '. This draft must use none of them.',
            $prompt, $maxTokens, $redactClient, $actorId);
        if (!empty($again['ok']) && empty($again['truncated']) && count($left = ai_gendered_words((string)$again['text'])) < count($found)) { $res = $again; $found = $left; }
    }
    return $res + ['gendered' => $found, 'gender_warning' => $found ? ai_gendered_warning($found, $document) : null];
}

/**
 * Case-note generator: turn a clinician's messy, raw session notes directly into
 * a clean structured note in the chosen format (BIRP/PAIP/SOAP), plus clarifying
 * questions and any homework the notes imply. Returns
 * ['ok', 'sections'=>[4 strings], 'questions'=>[strings], 'homework'=>[['title','instructions','due']], 'error'].
 * $extraRule (4.42.0): one more instruction, for a call recording's labelled transcript.
 * $updates (4.46.0, inc/session_updates.php): ['goals' => session_update_goals(), 'hours' => bool];
 * the result then also has 'goal_updates', 'tasks' and 'hours_description'.
 */
function ai_generate_case_note(string $messy, string $fmt, ?array $client, int $actorId, string $extraRule = '', ?array $updates = null): array {
    $blank = ['ok' => false, 'error' => '', 'sections' => ['', '', '', ''], 'questions' => [], 'homework' => []];
    // 4.46.0: asked for updates, the same reply also drafts goal progress, follow-up tasks and (for a
    // recording) the hours' description. Without them the instructions are exactly as before.
    [$upShape, $upRules, $upGoals] = $updates !== null ? session_update_prompt($updates['goals'] ?? [], !empty($updates['hours'])) : ['', '', ''];
    if (!isset(NOTE_FORMATS[$fmt]) || $fmt === 'free') $fmt = 'BIRP';
    $labels = NOTE_FORMATS[$fmt];
    $sys = ai_system_base()
        . ' Convert the clinician\'s messy, raw assistive-technology session notes directly into a clean, professional ' . $fmt
        . ' case note. Reply with ONE JSON object and nothing else, shaped exactly: '
        . '{"sections":["<' . $labels[0] . '>","<' . $labels[1] . '>","<' . $labels[2] . '>","<' . $labels[3] . '>"],'
        . '"questions":["..."],"homework":[{"title":"...","instructions":"...","due":"YYYY-MM-DD"}]' . $upShape . '}. '
        . '"sections" is exactly four strings, one each for ' . implode(', ', $labels) . ', in full prose drawn only from the notes. '
        . 'Keep every fact; never invent names, dates, hours, or outcomes — where a detail is missing, leave a [bracketed] placeholder. '
        . '"questions" lists short, specific things the clinician likely left out or that are ambiguous and are needed for a complete note (empty array if the note is already complete). '
        . '"homework" lists any practice, assignment, or task the client is to do before the next session, taken only from the notes (empty array if none); '
        . '"due" is a date written YYYY-MM-DD (today is ' . date('Y-m-d') . ') only when the notes give one, otherwise "".'
        . $upRules
        // 4.42.0: what a call recording's transcript is (recording_call_prompt_rule); nothing is added otherwise.
        . ($extraRule !== '' ? ' ' . $extraRule : '');
    // Room for four full sections, which run about as long as the notes themselves (and, with
    // updates, for a few lines for each goal and task).
    $room = max(1600, ai_output_tokens($messy, 1.6)) + ($updates !== null ? 500 + 120 * count($updates['goals'] ?? []) : 0);
    // Never he or she (owner, 2026-12-29): the rule is added and a reply that still has them is asked for once more.
    $res = ai_run_neutral('draft', $sys, "Messy session notes:\n\n" . $messy . $upGoals, $room, $client, $actorId);
    if (!$res['ok']) { $blank['error'] = $res['error']; return $blank; }
    // Cut off at the token limit: the JSON is incomplete, and retrying fails the same way.
    if (!empty($res['truncated'])) {
        // 4.46.0: the goals and tasks share the reply's room with the note. When the reply was cut
        // off with them asked for, the note is drafted again on its own, exactly as before 4.46.0,
        // so asking for updates never loses a note that used to fit; the result says why it has none.
        if ($updates !== null) {
            $plain = ai_generate_case_note($messy, $fmt, $client, $actorId, $extraRule, null);
            if (!empty($plain['ok'])) $plain += ['goal_updates' => [], 'tasks' => [], 'hours_description' => '',
                'updates_note' => 'These notes are long, so only the note was drafted: record goal progress and add follow-up tasks yourself.'];
            return $plain;
        }
        $blank['error'] = 'These notes are too long to convert in one go. Shorten them or split the session into parts, or use "Format with AI".'; return $blank;
    }
    $txt = $res['text'];
    if (preg_match('/\{.*\}/s', $txt, $m)) $txt = $m[0];
    $j = json_decode($txt, true);
    if (!is_array($j)) { $blank['error'] = 'The AI response could not be read — try again, or use "Format with AI".'; return $blank; }
    // A value the model returned as a list (e.g. a bulleted Plan) becomes one line
    // per item; anything else that is not text is dropped, never cast to "Array".
    $str = function ($v) use (&$str): string {
        if (is_array($v)) return trim(implode("\n", array_filter(array_map($str, array_values($v)), fn($s) => $s !== '')));
        return (is_string($v) || is_int($v) || is_float($v)) ? trim((string)$v) : '';
    };
    $sections = ['', '', '', ''];
    if (isset($j['sections']) && is_array($j['sections'])) {
        $vals = array_values($j['sections']);
        for ($i = 0; $i < 4; $i++) $sections[$i] = isset($vals[$i]) ? $str($vals[$i]) : '';
    }
    // A reply with no section text at all (prose, or another shape of JSON) is refused,
    // so no caller shows four empty sections as the result (4.33.0).
    if (implode('', $sections) === '') { $blank['error'] = 'The AI reply had no note sections in it. Try again, or shorten the notes.'; return $blank; }
    $questions = [];
    if (isset($j['questions']) && is_array($j['questions'])) {
        foreach ($j['questions'] as $q) { $q = $str($q); if ($q !== '') $questions[] = mb_substr($q, 0, 300); }
    }
    $homework = [];
    if (isset($j['homework']) && is_array($j['homework'])) {
        foreach ($j['homework'] as $hw) {
            if (!is_array($hw)) continue;
            $title = $str($hw['title'] ?? ''); if ($title === '') continue;
            $due = $str($hw['due'] ?? '');
            // Only a real YYYY-MM-DD from today on; "May" or "a week" is never guessed into a date.
            $due = valid_date($due) ?? '';
            if ($due !== '' && $due < date('Y-m-d')) $due = '';
            $homework[] = ['title' => mb_substr($title, 0, 190), 'instructions' => mb_substr($str($hw['instructions'] ?? ''), 0, 1000), 'due' => $due];
        }
    }
    // A he or she the second try did not remove is said first among the questions, which every platform shows.
    if (!empty($res['gender_warning'])) array_unshift($questions, $res['gender_warning']);
    $out = ['ok' => true, 'error' => '', 'sections' => $sections, 'questions' => array_slice($questions, 0, 8), 'homework' => array_slice($homework, 0, 10)];
    // 4.46.0: the drafts for the goals, tasks and hours, read leniently: a reply without them still gives the note.
    if ($updates !== null) $out += session_update_parse($j, $updates['goals'] ?? [], !empty($updates['hours']));
    return $out;
}

/**
 * Homework drafted from one session (case) note on a track: what was taught,
 * what the learner found hard and what to practise, as a short title, numbered
 * learner-facing steps, suggested practice minutes and days until due. Shared by
 * track.php (the note list and the Log a session success area) and
 * workflows.php?view=homework. A draft only: nothing is saved here. The AI use is
 * logged by ai_run() and audited as the other AI features are. Returns
 * ['ok', 'title', 'instructions', 'minutes', 'due_days', 'error', 'usage_id'];
 * when the labelled lines cannot be parsed, the whole reply is the instructions.
 */
function homework_draft_from_note(array $note, array $track, int $userId, string $via = ''): array {   // $via (4.49.0): the apps' audit suffix
    $out = ['ok' => false, 'title' => '', 'instructions' => '', 'minutes' => 0, 'due_days' => 0, 'error' => '', 'usage_id' => 0, 'gender_warning' => null];
    if (!ai_feature_enabled('homework_draft')) { $out['error'] = 'Drafting homework from a note is turned off. An administrator can enable it under AI assistant settings.'; return $out; }
    // The note as the staff member reads it: subject, structured sections, narrative.
    $parts = [];
    $subject = trim((string)($note['subject'] ?? ''));
    if ($subject !== '') $parts[] = 'Subject: ' . $subject;
    $fmt = (string)($note['note_format'] ?? 'free');
    $labels = defined('NOTE_FORMATS') && isset(NOTE_FORMATS[$fmt]) && $fmt !== 'free' ? NOTE_FORMATS[$fmt] : null;
    foreach (['birp_behavior', 'birp_intervention', 'birp_response', 'birp_plan'] as $i => $col) {
        $v = trim((string)($note[$col] ?? ''));
        if ($v !== '') $parts[] = ($labels[$i] ?? 'Section ' . ($i + 1)) . ":\n" . $v;
    }
    $body = trim((string)($note['body'] ?? ''));
    if ($body !== '') $parts[] = "Note:\n" . $body;
    if (count($parts) <= ($subject !== '' ? 1 : 0)) { $out['error'] = 'That note has no text to draft homework from.'; return $out; }
    $text = implode("\n\n", $parts);
    if (mb_strlen($text) > 20000) $text = mb_substr($text, 0, 20000);
    // The client's own identifiers are redacted as the note generator redacts them.
    $client = null;
    if (!empty($track['client_id'])) {
        try { $cq = db()->prepare('SELECT * FROM clients WHERE id = ?'); $cq->execute([(int)$track['client_id']]); $client = $cq->fetch() ?: null; } catch (Throwable $e) { $client = null; }
    }
    $sys = ai_system_base()
        . ' From the session note, draft ONE homework assignment the learner practises before the next session: what was taught, what the learner found hard, and what the note says to practise. '
        . 'Write for the learner, in the second person, naming the keystrokes, gestures, settings or app features the note names (for example a JAWS or VoiceOver command). '
        . 'Reply with exactly these labelled lines and nothing else:'
        . "\nTitle: <a short title, at most 190 characters>"
        . "\nInstructions:\n1. <first step>\n2. <next step> (as many numbered steps as needed, each on its own line)"
        . "\nMinutes: <suggested practice minutes per day, a whole number>"
        . "\nDue in days: <days until it is due, a whole number from 1 to 60>"
        . ' Never invent goals, devices or outcomes the note does not mention.' . ai_plain_text_rule()
        // 4.49.0: never he or she (ai_run_neutral(), the document rule); 'gender_warning' says what is left.
        . ' This is written to the learner, so "you" is right for the learner.';
    $res = ai_run_neutral('homework_draft', $sys, 'Training track: ' . trim((string)($track['title'] ?? '')) . "\n\nSession note:\n" . $text, max(900, ai_output_tokens($text, 0.8)), $client, $userId, true);
    $out['usage_id'] = (int)($res['usage_id'] ?? 0);
    $out['gender_warning'] = $res['gender_warning'] ?? null;
    audit($userId, 'ai.homework_draft', 'client', (int)($track['client_id'] ?? 0), 'track #' . (int)($track['id'] ?? 0) . ': homework draft from note #' . (int)($note['id'] ?? 0) . ($res['ok'] ? '' : ' (failed)') . $via);
    if (!$res['ok']) { $out['error'] = (string)$res['error']; return $out; }
    $reply = trim(str_replace(["\r\n", "\r"], "\n", (string)$res['text']));
    if ($reply === '') { $out['error'] = 'The AI returned no text. Try again.'; return $out; }
    // Labelled lines: Title, Instructions (to the next label), Minutes, Due in days.
    $title = ''; $instr = ''; $minutes = 0; $days = 0;
    if (preg_match('/^\s*Title:\s*(.*)$/mi', $reply, $m)) $title = trim($m[1]);
    if (preg_match('/^\s*Instructions:\s*\n?(.*?)(?=^\s*(?:Minutes|Due in days|Title):|\z)/msi', $reply, $m)) $instr = trim($m[1]);
    if (preg_match('/^\s*Minutes:\s*(\d{1,3})/mi', $reply, $m)) $minutes = (int)$m[1];
    if (preg_match('/^\s*Due in days:\s*(\d{1,3})/mi', $reply, $m)) $days = (int)$m[1];
    if ($title === '' && $instr === '') { $instr = $reply; }
    // Markdown emphasis a model may add is stripped the way plain_text_html() strips it.
    $strip = fn(string $s): string => trim(preg_replace(['/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/u', '/`([^`\n]+)`/u'], ['$2', '$1'], $s) ?? $s);
    $out['ok'] = true;
    $out['title'] = mb_substr($strip($title), 0, 190);
    $out['instructions'] = $strip($instr);
    $out['minutes'] = max(0, min(240, $minutes));
    $out['due_days'] = max(0, min(60, $days));
    return $out;
}

function ai_log_usage(string $feature, int $charsIn, int $charsOut, bool $redacted, ?int $actorId = null, ?bool $succeeded = null, ?int $durationMs = null, bool $truncated = false): int {
    $cfg = ai_cfg();
    try {
        db()->prepare('INSERT INTO ai_usage (user_id, feature, provider, model, chars_in, chars_out, redacted, succeeded, duration_ms, truncated) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$actorId, $feature, $cfg['provider'] ?? '', $cfg['model'] ?? '', $charsIn, $charsOut, $redacted ? 1 : 0, $succeeded === null ? null : (int)$succeeded, $durationMs, (int)$truncated]);
        return (int)db()->lastInsertId();
    } catch (Throwable $e) {
        // Usage logging is best-effort. Class and code only: the message could quote the values.
        error_log('ai_log_usage failed: ' . get_class($e) . ' ' . $e->getCode());
        return 0;
    }
}

/** Shared guardrails prepended to every drafting prompt. */
function ai_system_base(): string {
    return "You are a documentation assistant for an assistive-technology vocational rehabilitation (VR) provider. "
        . "You write clear, professional, factual case documentation. Use only the information provided — never invent "
        . "names, dates, hours, diagnoses, or outcomes that are not in the input. When information is missing, leave a "
        . "clearly marked placeholder in square brackets for the staff member to fill in. Write in a respectful, "
        . "person-first, plain-language style appropriate for a VR counselor audience. Produce a draft the staff member "
        . "will review and edit; do not include any preamble like 'Here is the draft' — output only the document text. "
        . "Unless the instructions that follow ask for a specific format (such as JSON or tagged sections) or to keep the "
        . "input's own formatting, write plain text with no Markdown: no # heading marks, no asterisks or underscores for "
        . "emphasis, no tables. Staff read it with screen readers and paste it into case records.";
}

/**
 * The translate tool's checks (4.37.0: moved from translate.php, shared with the apps' ai_translate):
 * the text (required, 6,000 characters at most, refused rather than cut off) and the target language
 * (typed: required, letters, spaces, hyphens, apostrophes, periods and parentheses only, 40 at most;
 * the name becomes part of the AI instruction). Returns [field => sentence] with the fields content
 * and language; empty when it can be sent.
 */
function translate_input_errors(string $content, string $lang): array {
    $errs = [];
    if (trim($content) === '') $errs['content'] = 'Paste the text to translate.';
    elseif (($cLen = mb_strlen($content)) > 6000) $errs['content'] = 'That is too much text to translate at once: shorten it to 6,000 characters or fewer (it has ' . number_format($cLen) . '), or split it into parts and translate each one.';
    $lang = trim($lang);
    if ($lang === '') $errs['language'] = 'Type the language to translate into.';
    elseif (!preg_match('/^[\p{L}\p{M} ()\'’.-]{1,40}$/u', $lang)) $errs['language'] = 'The language name can use only letters, spaces, hyphens, apostrophes, periods and parentheses (40 characters maximum).';
    return $errs;
}

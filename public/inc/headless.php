<?php
declare(strict_types=1);
// Never run on its own (fetched by address): it is a part of the app API.
if (!function_exists('db')) { http_response_code(404); exit; }
/*
 * Administration pages without a browser (4.45.0, the owner's decision: every setting can be
 * changed in the phone and Mac apps). The app API (inc/api_admin.php) runs the website's own
 * administration page, in this process, and reads what the page did:
 *
 *  - a save runs the page's own POST handler, so the validation, the database writes, the
 *    audit entries, the emails and the wording are the website's, with nothing copied;
 *  - a read renders the page and turns its main content into a description of its headings,
 *    text, forms (fields with their labels, help, type, limits and current value), tables and
 *    links, which the three apps draw. A field an administrator adds to a page on the website is
 *    in the apps the same day.
 *
 * What the page does not show is never read: a secret box is rendered empty by the page, so
 * its value is not in the description (only whether one is stored, which the page says).
 * inc/bootstrap.php knows this mode by the constant CMS_HEADLESS: no session cookie, no
 * browser headers, no form token (the API's bearer token is in a header no other site can
 * make a browser send), redirect() ends the page with HeadlessRedirect, and require_login()
 * answers with the API's already checked user.
 */

/** Where a page run without a browser was going when it ended. It is how redirect() ends the
 *  page, not a failure, so it is an Error and not an Exception: a page's own
 *  "catch (RuntimeException $e)" or "catch (Exception $e)" around a step that ends in
 *  redirect() must not take it for the step failing (update.php's download once did, and the
 *  app was told the error "redirect"). Only headless_run() catches it by name; a page that
 *  catches Throwable to undo a transaction throws it on. */
final class HeadlessRedirect extends Error {
    public string $to;
    public function __construct(string $to) { parent::__construct('The page ended by going to another page.'); $this->to = $to; }
}

/** The API's checked user, in the shape require_login() gives a page. */
function headless_user(): array {
    $u = $GLOBALS['HEADLESS_USER'] ?? null;
    if (!is_array($u) || empty($u['id'])) throw new LogicException('No user for a page run without a browser.');
    return $u;
}

/**
 * Run one page. $post null is a read (GET). Returns ['redirect' => ?string, 'html' => string,
 * 'flashes' => [['msg','type']], 'errors' => [key => message]]. A page that ends the request
 * itself is answered by $onExit(bool $fatal), which must not return: $fatal false when the page
 * ended on purpose (a download), true when PHP stopped it (its time or memory limit, a fatal
 * error), which is a step that failed part way and is never to be reported as a download.
 * (Out of memory, PHP 8.1 on Linux ends the whole process and runs nothing after it: then the
 * web server answers, not $onExit, and the apps say the result is not known.)
 */
function headless_run(string $file, string $pageName, array $get, ?array $post, array $files, array $user, callable $onExit): array {
    if (!defined('CMS_HEADLESS')) define('CMS_HEADLESS', true);
    if (!empty($GLOBALS['HEADLESS_RAN'])) throw new LogicException('Only one page can be run in a request.');
    $GLOBALS['HEADLESS_RAN'] = true;
    $GLOBALS['HEADLESS_USER'] = $user;
    $GLOBALS['HEADLESS_FLASHES'] = [];
    $_GET = $get;
    $_POST = $post ?? [];
    $_REQUEST = array_merge($get, $post ?? []);
    $_FILES = $files;
    $_COOKIE = [];
    // Not a browser session: a plain array for this request, which the page's helpers read and write.
    $_SESSION = ['user_id' => (int)$user['id'], 'otp_verified' => true, 'last_activity' => time(), 'csrf' => 'headless'];
    // 4.49.0: what the caller kept from this app session's earlier requests (a form's one-use token; inc/api_pages.php).
    if (is_array($GLOBALS['HEADLESS_SESSION'] ?? null)) $_SESSION += $GLOBALS['HEADLESS_SESSION'];
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    $_SERVER['SCRIPT_NAME'] = '/' . $pageName . '.php';
    $_SERVER['REQUEST_URI'] = '/' . $pageName . '.php' . ($get ? '?' . http_build_query($get) : '');
    // The page must answer as it answers a person, never as it answers its own page script.
    unset($_SERVER['CONTENT_TYPE'], $_SERVER['HTTP_CONTENT_TYPE'], $_SERVER['HTTP_SEC_FETCH_MODE'], $_SERVER['HTTP_SEC_FETCH_SITE'],
        $_SERVER['HTTP_X_CSRF_TOKEN'], $_SERVER['CONTENT_LENGTH'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_ORIGIN']);
    $GLOBALS['HEADLESS_OPEN'] = true;
    $level = ob_get_level();
    // 4.49.0 (inc/api_pages.php): a page that answers with a file (a CSV, a ZIP, a PDF) sends it
    // on as it is. Only when the caller asked for that: an administration section never does.
    $fileMode = !empty($GLOBALS['HEADLESS_FILE']);
    unset($GLOBALS['HEADLESS_FILE_STARTED'], $GLOBALS['HEADLESS_FILE_HTML'], $GLOBALS['HEADLESS_ENDED_HTML'], $GLOBALS['HEADLESS_WENT']);
    register_shutdown_function(static function () use ($onExit, $level, $fileMode): void {
        if (empty($GLOBALS['HEADLESS_OPEN'])) return;
        // The request is ending inside the page: nothing it printed leaves as the API's answer.
        $GLOBALS['HEADLESS_OPEN'] = false;
        // Whether PHP stopped it (the last error is one PHP cannot go on after) or it ended itself.
        $last = error_get_last();
        $fatal = is_array($last) && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true);
        if ($fileMode && headless_file_decide()) {
            // The page sent its file and ended the request (as a download page does): it leaves whole.
            if (!$fatal) { while (ob_get_level() > $level) ob_end_flush(); return; }
            // PHP stopped the page while it was sending a file. Part of it has left: nothing is
            // added to it (the app sees a file cut short).
            if (headers_sent()) { while (ob_get_level() > $level) ob_end_clean(); return; }
            // None of it has left: it is thrown away, and the answer is the error in words.
            $GLOBALS['HEADLESS_FILE_STARTED'] = false;
        }
        // 4.49.0: what the page had printed when it ended itself is kept for the caller that asked
        // for files too (a page that says one thing and stops, such as "This AI tool is turned off").
        $ended = '';
        while (ob_get_level() > $level) $ended = (string)ob_get_clean() . $ended;
        if ($fileMode && !$fatal) $GLOBALS['HEADLESS_ENDED_HTML'] = (string)($GLOBALS['HEADLESS_FILE_HTML'] ?? '') . $ended;
        headless_reset_headers($fatal);
        $onExit($fatal);
    });
    if ($fileMode) ob_start('headless_file_sink', 65536); else ob_start();
    $redirect = null;
    $ended = false;   // the page ran to its end, or went to another page: it did not throw
    try {
        (static function (string $headlessFile): void {
            global $CONFIG;
            require $headlessFile;
        })($file);
        $ended = true;
    } catch (HeadlessRedirect $r) {
        $redirect = $r->to;
        $ended = true;
    } catch (Throwable $e) {
        // The page had already gone to another page, and its own catch (Throwable) took that
        // signal and went on to fail: a browser would have left at the first redirect.
        if (!isset($GLOBALS['HEADLESS_WENT'])) throw $e;
        error_log('headless_run: ' . $pageName . ' went on after its redirect and threw ' . get_class($e));
        $ended = true;
    } finally {
        $html = '';
        // Where the page first went is where it went, with what it had said by then.
        if (isset($GLOBALS['HEADLESS_WENT'])) $redirect = (string)$GLOBALS['HEADLESS_WENT']['to'];
        if ($fileMode && headless_file_decide() && $ended && $redirect === null) {
            // The page sent a file and ended without exit: the rest of it follows as it is.
            while (ob_get_level() > $level) ob_end_flush();
            $GLOBALS['HEADLESS_OPEN'] = false;
        } elseif ($fileMode && headless_file_decide() && headers_sent()) {
            // The page threw while sending a file, and part of it has left: nothing is added to
            // it (the caller ends the request; the app sees a file cut short).
            while (ob_get_level() > $level) ob_end_clean();
            $GLOBALS['HEADLESS_OPEN'] = false;
        } else {
            // (A file the page had named but none of which has left is thrown away: it threw, or
            // went to another page, and the answer is in words.)
            if ($fileMode) $GLOBALS['HEADLESS_FILE_STARTED'] = false;
            while (ob_get_level() > $level) $html = (string)ob_get_clean() . $html;
            // What the page printed before its last piece (file mode passes it through a sink).
            if ($fileMode) $html = (string)($GLOBALS['HEADLESS_FILE_HTML'] ?? '') . $html;
            $GLOBALS['HEADLESS_OPEN'] = false;
            headless_reset_headers();
        }
    }
    $flashes = array_merge($GLOBALS['HEADLESS_FLASHES'] ?? [], (array)($_SESSION['flash'] ?? []));
    // Errors kept for the next page (a redirect), or set for the page just drawn.
    $errors = (array)($_SESSION['field_errors'] ?? []);
    if (isset($GLOBALS['HEADLESS_WENT'])) { $flashes = (array)$GLOBALS['HEADLESS_WENT']['flashes']; $errors = (array)$GLOBALS['HEADLESS_WENT']['errors']; }
    if (!$errors && $redirect === null && $post !== null && function_exists('form_errors')) $errors = form_errors();
    return ['redirect' => $redirect, 'html' => $redirect === null ? $html : '', 'flashes' => array_values($flashes), 'errors' => array_map('strval', $errors)];
}

/** 4.49.0: whether the page is answering with a file: it named one (Content-Disposition) before
 *  printing anything. Decided once, when the page's first output is about to leave or the page
 *  ends, and kept. */
function headless_file_decide(): bool {
    if (!isset($GLOBALS['HEADLESS_FILE_STARTED'])) {
        $isFile = false;
        foreach (headers_list() as $h) if (stripos($h, 'Content-Disposition:') === 0) { $isFile = true; break; }
        $GLOBALS['HEADLESS_FILE_STARTED'] = $isFile;
    }
    return (bool)$GLOBALS['HEADLESS_FILE_STARTED'];
}

/** 4.49.0: where a page's output goes in file mode: on to the app when the page is sending a
 *  file (in pieces, so a large ZIP is never held in memory), kept for describing when it is
 *  drawing itself. */
function headless_file_sink(string $chunk, int $phase): string {
    // The buffer is being thrown away (the page drew itself and its last piece was taken): nothing leaves.
    if ($phase & PHP_OUTPUT_HANDLER_CLEAN) return '';
    if (headless_file_decide()) {
        // The file's own headers leave with it; a length the page gave is kept, and nothing of a browser page's.
        return $chunk;
    }
    $GLOBALS['HEADLESS_FILE_HTML'] = (string)($GLOBALS['HEADLESS_FILE_HTML'] ?? '') . $chunk;
    return '';
}

/** Whatever a page set for a browser is taken off the API's answer. $fatal: PHP stopped the page.
 *  It has then written its own status line (500), after which http_response_code() changes
 *  nothing and only logs a warning that it has no effect: the status is left for
 *  headless_fatal_status(). */
function headless_reset_headers(bool $fatal = false): void {
    if (headers_sent()) return;
    foreach (['Location', 'Content-Disposition', 'Content-Length', 'Content-Security-Policy', 'X-Frame-Options', 'Referrer-Policy', 'Set-Cookie'] as $h) header_remove($h);
    if (!$fatal) http_response_code(200);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
}

/** The status of the answer to a page PHP stopped (500): given as a status line, which takes the
 *  place of the one PHP wrote for the fatal error without a warning. Nothing sets a status after it. */
function headless_fatal_status(): void {
    if (!headers_sent()) header('HTTP/1.1 500 Internal Server Error', true, 500);
}

/* ---------------------------------------------------------------------------------------
   A rendered page as a description the apps draw
   --------------------------------------------------------------------------------------- */

/** Text as a person reads it in an app: one line, single spaces, and without the words a page
 *  adds only for a browser ("(opens in a new tab)": in the apps a link opens as the app opens
 *  links, and VoiceOver or TalkBack says so itself). Used for words that are shown, never for a
 *  value that is sent back. */
function headless_clean(string $s): string {
    $s = trim((string)preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $s)));
    if ($s === '' || !str_contains($s, '(')) return $s;
    return trim((string)preg_replace('/\s*\((?:opens?|se abre)\b[^()]{0,40}\b(?:new (?:tab|window)|(?:pestaña|ventana) nueva|nueva (?:pestaña|ventana))\)/iu', '', $s));
}

/** A secret box's label without what the page adds about whether one is stored ("(none set)",
 *  "(one is stored here; leave empty to keep it)"): the apps say that themselves, from "stored". */
function headless_secret_label(string $label): string {
    return trim((string)preg_replace('/\s*\((?:none set|not set|none|one is stored\b[^()]*|config\.php has one\b[^()]*|a (?:key|secret|value) is (?:saved|stored)\b[^()]*)\)\s*$/iu', '', $label));
}

/** Whether a line only explains how a web form marks its required boxes ("Fields marked * are
 *  required."): the apps mark a required field in their own way, from "required". */
function headless_required_legend(string $text): bool {
    return preg_match('/^(?:fields|boxes|items) marked (?:with )?(?:an asterisk|\*)(?: \((?:asterisk|\*)\))? are required\.?$/iu', $text) === 1;
}

/** Whether an element is not shown or not meant to be read (and so is left out). */
function headless_skipped(DOMElement $el): bool {
    $tag = strtolower($el->tagName);
    if (in_array($tag, ['script', 'style', 'template', 'noscript', 'svg', 'img', 'datalist'], true)) return true;
    if ($el->hasAttribute('hidden') || $el->getAttribute('aria-hidden') === 'true') return true;
    $class = ' ' . $el->getAttribute('class') . ' ';
    if (str_contains($class, ' field-error ') || str_contains($class, ' flash-messages ')) return true;
    $id = $el->getAttribute('id');
    return $id === 'flash-messages' || str_starts_with($id, 'form-error-summary');
}

/** The readable text of a node. $without: elements left out (a label's hint, its control). */
function headless_text(DOMNode $n, array $without = []): string {
    if ($n instanceof DOMText) return $n->nodeValue ?? '';
    if (!($n instanceof DOMElement)) return '';
    if (headless_skipped($n)) return '';
    foreach ($without as $w) if ($w === $n) return '';
    $tag = strtolower($n->tagName);
    if (in_array($tag, ['input', 'select', 'textarea', 'button'], true)) return '';
    $out = '';
    foreach ($n->childNodes as $c) $out .= headless_text($c, $without);
    if (in_array($tag, ['br', 'p', 'div', 'li', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) $out .= ' ';
    return $out;
}

function headless_has_class(DOMElement $el, string $class): bool {
    return str_contains(' ' . $el->getAttribute('class') . ' ', ' ' . $class . ' ');
}

/** A link as the apps use it: another administration section (with its query), or the website. */
/**
 * A page's query for the apps: text by name. A list (a form's group of ticked boxes, cols[]=a&cols[]=b)
 * is left out, as before, unless the caller set $GLOBALS['HEADLESS_LIST_JOIN'] (4.49.0,
 * inc/api_pages.php): then it is its items, each followed by that character (so a list of one
 * is still a list), which the caller splits again when the app sends the query back.
 */
function headless_query_text(array $q): array {
    $join = is_string($GLOBALS['HEADLESS_LIST_JOIN'] ?? null) ? $GLOBALS['HEADLESS_LIST_JOIN'] : null;
    $out = [];
    foreach ($q as $k => $v) {
        if (is_scalar($v)) $out[$k] = (string)$v;
        elseif ($join !== null && is_array($v) && array_is_list($v) && $v && !array_filter($v, fn($i) => !is_scalar($i))) $out[$k] = implode($join, array_map('strval', $v)) . $join;
    }
    return $out;
}

function headless_link(DOMElement $a, array $sections, string $baseUrl): ?array {
    $href = trim($a->getAttribute('href'));
    $label = headless_clean(headless_text($a));
    if ($href === '' || $href[0] === '#' || $label === '' || preg_match('/^(javascript|data|vbscript):/i', $href)) return null;
    if (preg_match('#^(mailto|tel):#i', $href)) return ['type' => 'link', 'label' => $label, 'url' => $href, 'external' => true];
    if (preg_match('#^https?://#i', $href)) return ['type' => 'link', 'label' => $label, 'url' => $href, 'external' => true];
    $parts = parse_url($href);
    $page = is_array($parts) && isset($parts['path']) ? basename($parts['path'], '.php') : '';
    if ($page !== '' && in_array($page, $sections, true) && str_ends_with((string)$parts['path'], '.php')) {
        $q = [];
        parse_str((string)($parts['query'] ?? ''), $q);
        $q = headless_query_text($q);
        return ['type' => 'link', 'label' => $label, 'section' => $page, 'query' => (object)$q]
            + (isset($parts['fragment']) && $parts['fragment'] !== '' ? ['anchor' => (string)$parts['fragment']] : []);
    }
    // Any other page is opened on the website, in the browser (the person signs in there).
    return ['type' => 'link', 'label' => $label, 'url' => rtrim($baseUrl, '/') . '/' . ltrim($href, '/'), 'external' => true];
}

/** The question a button asks before it acts (the website's confirm box), when it is one sentence. */
function headless_confirm(DOMElement $el): ?string {
    foreach ([$el->getAttribute('onclick'), $el->parentNode instanceof DOMElement && strtolower($el->parentNode->tagName) === 'form' ? $el->parentNode->getAttribute('onsubmit') : ''] as $js) {
        if ($js === '' || !preg_match('/confirm\(\s*("(?:[^"\\\\]|\\\\.)*")\s*\)/su', $js, $m)) continue;
        $text = json_decode($m[1]);
        if (is_string($text) && $text !== '') return $text;
    }
    return null;
}

/**
 * The description of a rendered page's main content.
 * $sections: page names the apps can open; $proof: fn(string $page, string $name, string $value): bool.
 */
function headless_describe(string $html, string $pageName, array $sections, string $baseUrl, callable $proof): array {
    if (!class_exists('DOMDocument')) throw new RuntimeException('This server\'s PHP has no DOM extension, so administration cannot be shown in the app. Use the website.');
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $main = $doc->getElementById('main');
    if (!$main) {
        foreach ($doc->getElementsByTagName('main') as $m) { $main = $m; break; }
    }
    if (!$main) return ['title' => '', 'blocks' => []];
    $ctx = new HeadlessDescriber($doc, $pageName, $sections, $baseUrl, $proof);
    $ctx->walk($main);
    return ['title' => $ctx->title, 'blocks' => $ctx->blocks];
}

final class HeadlessDescriber {
    public string $title = '';
    public array $blocks = [];
    private int $forms = 0;
    private DOMXPath $xp;

    public function __construct(private DOMDocument $doc, private string $page, private array $sections, private string $baseUrl, private $proof) {
        $this->xp = new DOMXPath($doc);
    }

    /** The words of the heading the walk is under now (a table's caption that only repeats them is not said again). */
    private string $heading = '';

    private function same(string $a, string $b): bool {
        return $a !== '' && mb_strtolower($a) === mb_strtolower($b);
    }

    private function add(array $block): void {
        $type = $block['type'] ?? '';
        $last = end($this->blocks);
        // The same words twice in a row are said once: a sentence repeated, a sentence that only
        // repeats the heading above it, a heading that only repeats the sentence before it.
        if ($last && $type === 'text' && in_array($last['type'], ['text', 'heading'], true) && $this->same((string)$last['text'], (string)$block['text'])) return;
        if ($last && $type === 'heading' && $last['type'] === 'text' && $this->same((string)$last['text'], (string)$block['text'])) array_pop($this->blocks);
        if ($type === 'heading') $this->heading = (string)$block['text'];
        $this->blocks[] = $block;
    }

    private function addText(string $text, array $extra = []): void {
        $text = headless_clean($text);
        if ($text !== '' && !headless_required_legend($text)) $this->add(['type' => 'text', 'text' => $text] + $extra);
    }

    /** Links inside a piece of text, listed after it. */
    private function addLinks(DOMElement $el): void {
        foreach ($el->getElementsByTagName('a') as $a) {
            $l = headless_link($a, $this->sections, $this->baseUrl);
            if ($l !== null) $this->add($l);
        }
    }

    /** Words and links met in a row inside one element are one sentence, then its links. */
    private function flushRun(string &$text, array &$links): void {
        $t = headless_clean($text);
        $linkText = '';
        foreach ($links as $a) if (headless_link($a, $this->sections, $this->baseUrl) !== null) $linkText .= headless_clean(headless_text($a));
        // A run that is only links (a row of buttons) is just the links.
        if ($t !== '' && str_replace([' ', '·', '|'], '', $t) !== str_replace(' ', '', $linkText)) $this->addText($t);
        foreach ($links as $a) { $l = headless_link($a, $this->sections, $this->baseUrl); if ($l !== null) $this->add($l); }
        $text = ''; $links = [];
    }

    /** A list of terms and their values: "term: value", one line each. */
    private function terms(DOMElement $dl): void {
        $term = '';
        foreach ($dl->childNodes as $c) {
            if (!($c instanceof DOMElement) || headless_skipped($c)) continue;
            $tag = strtolower($c->tagName);
            if ($tag === 'dt') { if ($term !== '') $this->addText($term); $term = headless_clean(headless_text($c)); continue; }
            if ($tag === 'dd' && !$this->holdsBlocks($c)) {
                $value = headless_clean(headless_text($c));
                $this->addText($term !== '' ? rtrim($term, ':') . ': ' . $value : $value);
                $this->addLinks($c);
                $term = '';
                continue;
            }
            if ($term !== '') { $this->addText($term); $term = ''; }
            if ($tag === 'div') $this->terms($c); else $this->walk($c);
        }
        if ($term !== '') $this->addText($term);
    }

    public function walk(DOMNode $node): void {
        $run = ''; $runLinks = [];
        foreach ($node->childNodes as $c) {
            if ($c instanceof DOMText) { $run .= $c->nodeValue ?? ''; continue; }
            if (!($c instanceof DOMElement) || headless_skipped($c)) continue;
            $tag = strtolower($c->tagName);
            if (in_array($tag, ['a', 'span', 'strong', 'em', 'code', 'small', 'b', 'i', 'br', 'abbr', 'kbd', 'time', 'u', 'mark', 'sub', 'sup'], true) && !$this->holdsBlocks($c)
                && $this->xp->query('.//button | .//input | .//select | .//textarea', $c)->length === 0) {
                $run .= $tag === 'br' ? ' ' : headless_text($c);
                if ($tag === 'a') $runLinks[] = $c; else foreach ($c->getElementsByTagName('a') as $a) $runLinks[] = $a;
                continue;
            }
            $this->flushRun($run, $runLinks);
            if ($tag === 'dl') { $this->terms($c); continue; }
            if ($tag === 'nav') continue;   // a page's own jump menu: the apps list the headings themselves
            if (preg_match('/^h([1-6])$/', $tag, $m)) {
                $text = headless_clean(headless_text($c));
                if ($text === '') continue;
                if ($m[1] === '1' && $this->title === '') { $this->title = $text; $this->heading = $text; continue; }
                $this->add(['type' => 'heading', 'level' => (int)$m[1], 'text' => $text] + ($c->getAttribute('id') !== '' ? ['anchor' => $c->getAttribute('id')] : []));
                continue;
            }
            if ($tag === 'form') { $this->add($this->form($c)); continue; }
            if ($tag === 'table') { $this->add($this->table($c)); continue; }
            if ($tag === 'a') { $l = headless_link($c, $this->sections, $this->baseUrl); if ($l !== null) $this->add($l); continue; }
            if (in_array($tag, ['p', 'li', 'dt', 'dd', 'summary', 'caption', 'legend', 'pre', 'blockquote', 'label', 'span', 'strong', 'em', 'code', 'small', 'b', 'i'], true)
                && !$this->holdsBlocks($c)) {
                // A paragraph that is only links (a row of buttons) is just the links.
                $text = headless_clean(headless_text($c));
                $linkText = '';
                foreach ($c->getElementsByTagName('a') as $a) if (headless_link($a, $this->sections, $this->baseUrl) !== null) $linkText .= headless_clean(headless_text($a));
                if ($text !== '' && str_replace([' ', '·', '|'], '', $text) !== str_replace(' ', '', $linkText)) $this->addText($text);
                $this->addLinks($c);
                continue;
            }
            if (in_array($tag, ['p', 'li', 'dd'], true) && $c->getElementsByTagName('form')->length > 0
                && $this->xp->query('.//table | .//ul | .//ol | .//p | .//h2 | .//h3 | .//h4 | .//section', $c)->length === 0) {
                // A line with its own buttons (a signed-in phone and "Sign out"): the words, then the forms.
                $forms = iterator_to_array($c->getElementsByTagName('form'));
                $this->addText(headless_text($c, $forms));
                foreach ($c->getElementsByTagName('a') as $a) {
                    $inForm = false;
                    for ($p = $a->parentNode; $p instanceof DOMElement && $p !== $c; $p = $p->parentNode) if (strtolower($p->tagName) === 'form') $inForm = true;
                    if (!$inForm && ($l = headless_link($a, $this->sections, $this->baseUrl)) !== null) $this->add($l);
                }
                foreach ($forms as $f) $this->add($this->form($f));
                continue;
            }
            if ($tag === 'button' || $tag === 'input' || $tag === 'select' || $tag === 'textarea') continue;   // outside a form: page script only
            $this->walk($c);
        }
        $this->flushRun($run, $runLinks);
    }

    /** Whether an inline-looking element in fact holds forms, tables or headings. */
    private function holdsBlocks(DOMElement $el): bool {
        foreach (['form', 'table', 'h2', 'h3', 'h4', 'h5', 'ul', 'ol', 'p', 'div'] as $t) if ($el->getElementsByTagName($t)->length > 0) return true;
        return false;
    }

    private function table(DOMElement $table): array {
        $caption = '';
        $columns = [];
        $rows = [];
        foreach ($table->getElementsByTagName('caption') as $cap) { $caption = headless_clean(headless_text($cap)); break; }
        // A caption that only repeats the heading the table sits under (a page gives a table both,
        // the caption for screen readers in a browser) is not given: the apps would say it twice.
        if ($this->same($caption, $this->heading)) $caption = '';
        foreach ($this->xp->query('.//thead//th', $table) as $th) $columns[] = headless_clean(headless_text($th));
        foreach ($this->xp->query('.//tbody/tr | ./tr', $table) as $tr) {
            $row = ['title' => '', 'values' => [], 'links' => [], 'forms' => []];
            $i = 0;
            foreach ($tr->childNodes as $cell) {
                if (!($cell instanceof DOMElement) || !in_array(strtolower($cell->tagName), ['td', 'th'], true)) continue;
                $forms = [];
                foreach ($cell->getElementsByTagName('form') as $f) { $forms[] = $f; $row['forms'][] = $this->form($f); }
                foreach ($cell->getElementsByTagName('a') as $a) {
                    $l = headless_link($a, $this->sections, $this->baseUrl);
                    if ($l !== null) $row['links'][] = $l;
                }
                $links = iterator_to_array($cell->getElementsByTagName('a'));
                // A cell's words without its forms; a link's words stay only when it is the cell's only content.
                $text = headless_clean(headless_text($cell, $forms));
                $plain = headless_clean(headless_text($cell, array_merge($forms, $links)));
                $label = $columns[$i] ?? '';
                $isHead = strtolower($cell->tagName) === 'th';
                if ($isHead && $row['title'] === '') $row['title'] = $text;
                elseif ($plain !== '') $row['values'][] = ['label' => $label, 'text' => $plain];
                $i += max(1, (int)$cell->getAttribute('colspan'));
            }
            if ($row['title'] === '' && $row['values']) { $first = array_shift($row['values']); $row['title'] = $first['text']; }
            if ($row['title'] !== '' || $row['values'] || $row['links'] || $row['forms']) $rows[] = $row;
        }
        return ['type' => 'table', 'caption' => $caption, 'columns' => $columns, 'rows' => $rows];
    }

    /** The label element of a control: label[for], or the label around it. */
    private function labelOf(DOMElement $control, DOMElement $form): ?DOMElement {
        $id = $control->getAttribute('id');
        if ($id !== '') {
            foreach ($this->doc->getElementsByTagName('label') as $l) if ($l->getAttribute('for') === $id) return $l;
        }
        for ($p = $control->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
            if (strtolower($p->tagName) === 'label') return $p;
            if ($p === $form) break;
        }
        return null;
    }

    /** [label, help, required] of a control. */
    private function labelParts(DOMElement $control, DOMElement $form): array {
        $label = ''; $help = []; $required = $control->hasAttribute('required') || $control->getAttribute('aria-required') === 'true';
        $el = $this->labelOf($control, $form);
        if ($el !== null) {
            $hints = [];
            foreach ($el->getElementsByTagName('span') as $s) {
                if (headless_has_class($s, 'hint')) { $hints[] = $s; $help[] = headless_clean(headless_text($s)); }
                // required_mark(): "(required)" for screen readers beside a hidden asterisk
                elseif (headless_has_class($s, 'visually-hidden') && in_array(headless_clean($s->textContent), ['(required)', '(obligatorio)'], true)) { $hints[] = $s; $required = true; }
            }
            // Controls inside the label (a tick box in its own label) are not part of its words.
            $label = headless_clean(headless_text($el, $hints));
        }
        if ($label === '' && $control->getAttribute('aria-label') !== '') $label = headless_clean($control->getAttribute('aria-label'));
        if ($label === '' && $control->getAttribute('aria-labelledby') !== '') {
            foreach (preg_split('/\s+/', $control->getAttribute('aria-labelledby')) as $ref) {
                $r = $ref !== '' ? $this->doc->getElementById($ref) : null;
                if ($r) $label = trim($label . ' ' . headless_clean(headless_text($r)));
            }
        }
        if ($label === '' && $control->getAttribute('title') !== '') $label = headless_clean($control->getAttribute('title'));
        if (preg_match('/^(.*\S)\s*\*$/su', $label, $m)) { $label = $m[1]; $required = true; }
        foreach (preg_split('/\s+/', $control->getAttribute('aria-describedby')) as $ref) {
            if ($ref === '' || str_starts_with($ref, 'err-')) continue;
            $r = $this->doc->getElementById($ref);
            $t = $r ? headless_clean(headless_text($r)) : '';
            if ($t !== '' && !in_array($t, $help, true)) $help[] = $t;
        }
        return [$label, implode(' ', array_filter($help)), $required];
    }

    /** The legend of the fieldset a control sits in (the name of a group of tick boxes or choices). */
    private function legendOf(DOMElement $control, DOMElement $form): string {
        for ($p = $control->parentNode; $p instanceof DOMElement && $p !== $form; $p = $p->parentNode) {
            if (strtolower($p->tagName) !== 'fieldset') continue;
            foreach ($p->childNodes as $c) if ($c instanceof DOMElement && strtolower($c->tagName) === 'legend') return (string)preg_replace('/\s*\*$/', '', headless_clean(headless_text($c, $this->hintsIn($c))));
        }
        return '';
    }

    /** The hint spans inside a label or legend. */
    private function hintsIn(DOMElement $el): array {
        $out = [];
        foreach ($el->getElementsByTagName('span') as $sp) if (headless_has_class($sp, 'hint')) $out[] = $sp;
        return $out;
    }

    private function errorOf(string $key): ?string {
        if ($key === '') return null;
        $e = $this->doc->getElementById('err-' . $key);
        return $e ? headless_clean($e->textContent) : null;
    }

    private function form(DOMElement $form): array {
        $this->forms++;
        $action = $form->getAttribute('action');
        $parts = $action !== '' ? parse_url($action) : [];
        $target = is_array($parts) && !empty($parts['path']) ? basename((string)$parts['path'], '.php') : $this->page;
        $query = [];
        if (is_array($parts) && isset($parts['query'])) parse_str((string)$parts['query'], $query);
        $method = strtolower($form->getAttribute('method')) === 'post' ? 'post' : 'get';
        $out = ['type' => 'form', 'id' => 'f' . $this->forms, 'section' => $target, 'method' => $method,
            'query' => (object)array_map('strval', array_filter($query, 'is_scalar')), 'hidden' => [], 'fields' => [], 'actions' => []];
        if (!in_array($target, $this->sections, true)) {
            // It posts to a page the apps do not run (QuickBooks' sign-in): done on this page of the website.
            $out['website_only'] = true;
            $out['url'] = rtrim($this->baseUrl, '/') . '/' . $this->page . '.php';
        }
        if (stripos($form->getAttribute('enctype'), 'multipart') !== false) $out['has_file'] = true;
        $groups = [];   // name => index in fields, for tick-box lists and radio choices
        $outer = $this->heading;
        $this->formWalk($form, $form, $out, $groups);
        $this->heading = $outer;
        $out['fields'] = $this->saidOnce($out['fields']);
        // Whether each button's step needs a fresh proof of identity: asked of the form's hidden
        // names (some forms name their step there) and the button's own.
        foreach ($out['actions'] as &$act) {
            $sent = $out['hidden'] + (is_string($act['name']) ? [$act['name'] => (string)$act['value']] : []);
            if ($method === 'post' && ($this->proof)((string)$out['section'], $sent)) $act['proof'] = true;
        }
        unset($act);
        $out['hidden'] = (object)$out['hidden'];
        return $out;
    }

    /** A form's fields without the lines that would be said twice or are only for a browser:
     *  the note about how required boxes are marked, a note repeated straight after itself, and
     *  a group's heading when the field after it has the same words as its label (a fieldset's
     *  legend names both the group and its one choice). */
    private function saidOnce(array $fields): array {
        $kept = [];
        $n = count($fields);
        for ($i = 0; $i < $n; $i++) {
            $f = $fields[$i];
            $type = $f['type'] ?? '';
            if ($type === 'note' && headless_required_legend((string)$f['text'])) continue;
            $prev = end($kept);
            if ($type === 'note' && $prev && in_array($prev['type'] ?? '', ['note', 'heading'], true) && $this->same((string)$prev['text'], (string)$f['text'])) continue;
            if ($type === 'heading') {
                // The next field that is not a note: when it is a box with the same label, the label says it.
                for ($j = $i + 1; $j < $n && ($fields[$j]['type'] ?? '') === 'note'; $j++);
                $next = $fields[$j] ?? null;
                if ($next !== null && isset($next['label'], $next['name']) && $this->same((string)$f['text'], (string)$next['label'])) continue;
            }
            $kept[] = $f;
        }
        return $kept;
    }

    private function formWalk(DOMElement $node, DOMElement $form, array &$out, array &$groups): void {
        foreach ($node->childNodes as $c) {
            if ($c instanceof DOMText) {
                $t = headless_clean($c->nodeValue ?? '');
                if ($t !== '' && strtolower($node->tagName) !== 'label') $out['fields'][] = ['type' => 'note', 'text' => $t];
                continue;
            }
            if (!($c instanceof DOMElement) || headless_skipped($c)) continue;
            $tag = strtolower($c->tagName);
            if ($tag === 'label') {
                // The label's words belong to its control; only a control inside it is a field.
                foreach ($this->xp->query('.//input | .//select | .//textarea', $c) as $ctl) $this->control($ctl, $form, $out, $groups);
                continue;
            }
            if (in_array($tag, ['input', 'select', 'textarea'], true)) { $this->control($c, $form, $out, $groups); continue; }
            if ($tag === 'button') { $this->button($c, $out); continue; }
            if ($tag === 'legend' || preg_match('/^h[1-6]$/', $tag)) {
                $hints = $this->hintsIn($c);
                $t = headless_clean(headless_text($c, $hints));
                if ($t !== '') { $out['fields'][] = ['type' => 'heading', 'text' => preg_replace('/\s*\*$/', '', $t)]; $this->heading = (string)preg_replace('/\s*\*$/', '', $t); }
                foreach ($hints as $hint) if (($ht = headless_clean(headless_text($hint))) !== '') $out['fields'][] = ['type' => 'note', 'text' => $ht];
                continue;
            }
            if ($tag === 'a') { $l = headless_link($c, $this->sections, $this->baseUrl); if ($l !== null) $out['fields'][] = $l; continue; }
            // A table of facts is a table; a table that lays out boxes to fill in is walked, so its
            // boxes and buttons are described like any others (its words become notes).
            if ($tag === 'table' && $this->xp->query('.//input | .//select | .//textarea | .//button', $c)->length === 0) { $out['fields'][] = $this->table($c); continue; }
            if (in_array($tag, ['p', 'li', 'summary', 'span', 'strong', 'em', 'small', 'code', 'dt', 'dd', 'pre'], true)
                && $this->xp->query('.//input | .//select | .//textarea | .//button | .//label | .//table', $c)->length === 0) {
                $t = headless_clean(headless_text($c));
                if ($t !== '') $out['fields'][] = ['type' => 'note', 'text' => $t];
                foreach ($c->getElementsByTagName('a') as $a) { $l = headless_link($a, $this->sections, $this->baseUrl); if ($l !== null) $out['fields'][] = $l; }
                continue;
            }
            $this->formWalk($c, $form, $out, $groups);
        }
    }

    private function button(DOMElement $b, array &$out): void {
        $type = strtolower($b->getAttribute('type'));
        if ($type === 'button' || $type === 'reset') return;   // page script only
        $label = headless_clean($this->buttonText($b));
        if ($label === '') $label = headless_clean($b->getAttribute('aria-label'));
        $name = $b->getAttribute('name');
        $value = $b->getAttribute('value');
        $a = ['label' => $label, 'name' => $name !== '' ? $name : null, 'value' => $name !== '' ? $value : null,
            'style' => headless_has_class($b, 'btn-danger') ? 'danger' : (headless_has_class($b, 'btn-primary') ? 'primary' : 'secondary')];
        $confirm = headless_confirm($b);
        if ($confirm !== null) $a['confirm'] = $confirm;
        elseif ($b->getAttribute('onclick') !== '' && str_contains($b->getAttribute('onclick'), 'confirm(')) $a['confirm'] = $label . '?';
        if ($b->hasAttribute('disabled')) $a['disabled'] = true;
        $out['actions'][] = $a;
    }

    /** A button's words, with the part only screen readers hear ("Save" + " weekly hours for Ada"). */
    private function buttonText(DOMElement $b): string {
        $out = '';
        foreach ($b->childNodes as $c) $out .= $c instanceof DOMText ? ($c->nodeValue ?? '') : headless_text($c);
        return $out;
    }

    private function control(DOMElement $c, DOMElement $form, array &$out, array &$groups): void {
        $tag = strtolower($c->tagName);
        $type = $tag === 'input' ? strtolower($c->getAttribute('type') ?: 'text') : $tag;
        $name = $c->getAttribute('name');
        if ($type === 'submit' || $type === 'image') {
            $fake = $this->doc->createElement('button');
            foreach (['name', 'value', 'class', 'onclick'] as $at) if ($c->hasAttribute($at)) $fake->setAttribute($at, $c->getAttribute($at));
            $fake->appendChild($this->doc->createTextNode($c->getAttribute('value')));
            $this->button($fake, $out);
            return;
        }
        if ($type === 'button' || $type === 'reset' || $name === '') return;
        if ($type === 'hidden') {
            if ($name === 'csrf' || $name === 'csrf_uid') return;   // the browser's form token: the API has none
            $v = $c->getAttribute('value');
            if (str_ends_with($name, '[]')) $out['hidden'][substr($name, 0, -2)][] = $v;
            else $out['hidden'][$name] = $v;
            return;
        }
        [$label, $help, $required] = $this->labelParts($c, $form);
        $key = $c->getAttribute('data-field') ?: ($c->getAttribute('id') ?: $name);
        $list = str_ends_with($name, '[]');
        $base = $list ? substr($name, 0, -2) : $name;
        // Tick boxes that share a name[] and radio buttons are one choice among several.
        if (($type === 'checkbox' && $list) || $type === 'radio') {
            if (!isset($groups[$name])) {
                $legend = $this->legendOf($c, $form);
                $groupKey = $type === 'radio' || $list ? $base : $key;
                $f = ['type' => 'choice', 'id' => $groupKey, 'name' => $base, 'label' => $legend !== '' ? preg_replace('/\s*\*$/', '', $legend) : $label,
                    'help' => '', 'required' => $required || str_ends_with($legend, '*'), 'multiple' => $type === 'checkbox', 'options' => [],
                    'value' => $type === 'checkbox' ? [] : ''];
                $err = $this->errorOf($groupKey);
                if ($err !== null) $f['error'] = $err;
                $out['fields'][] = $f;
                $groups[$name] = array_key_last($out['fields']);
            }
            $g = &$out['fields'][$groups[$name]];
            $val = $c->hasAttribute('value') ? $c->getAttribute('value') : 'on';
            $g['options'][] = ['value' => $val, 'label' => $label] + ($help !== '' ? ['help' => $help] : []);
            if ($c->hasAttribute('checked')) { if ($g['multiple']) $g['value'][] = $val; else $g['value'] = $val; }
            if ($required) $g['required'] = true;
            unset($g);
            return;
        }
        $f = ['type' => 'text', 'id' => $key, 'name' => $name, 'label' => $label, 'help' => $help, 'required' => $required];
        $limits = [];
        foreach (['maxlength' => 'max_length', 'minlength' => 'min_length', 'min' => 'min', 'max' => 'max', 'step' => 'step', 'pattern' => 'pattern'] as $attr => $lk) {
            if ($c->getAttribute($attr) !== '') $limits[$lk] = in_array($attr, ['maxlength', 'minlength'], true) ? (int)$c->getAttribute($attr) : $c->getAttribute($attr);
        }
        switch ($type) {
            case 'select':
                $f['type'] = 'choice';
                $f['multiple'] = $c->hasAttribute('multiple');
                $f['options'] = [];
                $selected = [];
                foreach ($c->getElementsByTagName('option') as $o) {
                    // (An option without a value is sent as its text, as a browser sends it: only the spaces are tidied.)
                    $val = $o->hasAttribute('value') ? $o->getAttribute('value') : trim((string)preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $o->textContent)));
                    $opt = ['value' => $val, 'label' => headless_clean($o->textContent)];
                    if ($o->parentNode instanceof DOMElement && strtolower($o->parentNode->tagName) === 'optgroup') $opt['group'] = headless_clean($o->parentNode->getAttribute('label'));
                    if ($o->hasAttribute('disabled')) $opt['disabled'] = true;
                    $f['options'][] = $opt;
                    if ($o->hasAttribute('selected')) $selected[] = $val;
                }
                if ($f['multiple']) { $f['value'] = $selected; if ($list) $f['name'] = $base; }
                else $f['value'] = $selected ? end($selected) : (string)($f['options'][0]['value'] ?? '');
                break;
            case 'textarea':
                $f['type'] = 'multiline';
                // The browser drops one line break straight after the opening tag, as the parser has.
                $f['value'] = str_replace("\r\n", "\n", $c->textContent);
                break;
            case 'checkbox':
                $f['type'] = 'toggle';
                $f['on_value'] = $c->hasAttribute('value') ? $c->getAttribute('value') : 'on';
                $f['value'] = $c->hasAttribute('checked');
                break;
            case 'password':
                // Write-only: the page never prints a stored secret, and neither does this.
                $f['type'] = 'secret';
                // Always said: true only when the page says a value is saved.
                $f['stored'] = $c->getAttribute('data-stored') === '1';
                // The apps say whether one is stored in their own words, and show no example in a secret box.
                $f['label'] = headless_secret_label((string)$f['label']);
                break;
            case 'file':
                $f['type'] = 'file';
                if ($c->getAttribute('accept') !== '') $f['accept'] = array_map('trim', explode(',', $c->getAttribute('accept')));
                break;
            case 'number': case 'range': $f['type'] = 'number'; $f['value'] = $c->getAttribute('value'); break;
            case 'date': $f['type'] = 'date'; $f['value'] = $c->getAttribute('value'); break;
            case 'time': $f['type'] = 'time'; $f['value'] = $c->getAttribute('value'); break;
            case 'datetime-local': $f['type'] = 'datetime'; $f['value'] = $c->getAttribute('value'); break;
            case 'color': $f['type'] = 'colour'; $f['value'] = $c->getAttribute('value'); break;
            default:
                $f['value'] = $c->getAttribute('value');
                $format = in_array($type, ['email', 'url', 'tel'], true) ? $type : ['tel' => 'tel', 'numeric' => 'digits', 'decimal' => 'decimal', 'email' => 'email', 'url' => 'url'][strtolower($c->getAttribute('inputmode'))] ?? '';
                if ($format !== '') $f['format'] = $format;
                // A colour typed as #RRGGBB (Settings, Branding) is a colour to the apps too.
                if (preg_match('/\(#RRGGBB\)/', $label)) $f['type'] = 'colour';
        }
        if ($c->getAttribute('placeholder') !== '' && $f['type'] !== 'secret') $f['placeholder'] = $c->getAttribute('placeholder');
        if ($limits) $f['limits'] = $limits;
        if ($c->getAttribute('lang') !== '') $f['lang'] = $c->getAttribute('lang');
        if ($c->hasAttribute('disabled') || $c->hasAttribute('readonly')) {
            // Shown, not changed. A browser sends a read-only box back as it is and leaves a
            // disabled one out: "send" says which, always.
            $f['read_only'] = true;
            $f['send'] = !$c->hasAttribute('disabled');
        }
        $err = $this->errorOf($key);
        if ($err !== null) $f['error'] = $err;
        $out['fields'][] = $f;
    }
}

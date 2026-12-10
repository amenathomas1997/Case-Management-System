<?php
declare(strict_types=1);

/** Self-contained HTML counterparts can be saved, emailed, and read offline. */
final class AccessibleDocument {
    private string $body = '';
    /** The same content as plain lines, for text() (4.38.0). */
    private array $lines = [];
    public function __construct(private string $title) {}
    /** A section heading: level 2 by default; 3 or 4 for an entry inside a section
     *  (a note, an assessment, a compared option), so the outline matches the PDF. */
    public function heading(string $text, int $level = 2): void {
        $level = max(2, min(4, $level));
        $this->body .= '<h' . $level . '>' . h($text) . '</h' . $level . '>';
        $this->lines[] = $text;
    }
    public function subheading(string $text): void { $this->heading($text, 3); }
    public function paragraph(string $text): void { $this->body .= '<p>' . nl2br(h($text)) . '</p>'; $this->lines[] = $text; }
    public function properties(array $pairs): void {
        $this->body .= '<dl>';
        foreach ($pairs as $label => $value) {
            $this->body .= '<dt>' . h((string)$label) . '</dt><dd>' . nl2br(h((string)$value)) . '</dd>';
            $this->lines[] = $label . ': ' . str_replace("\n", ', ', (string)$value);
        }
        $this->body .= '</dl>';
    }
    public function table(string $caption, array $headers, array $rows): void {
        $this->body .= '<div class="scroll" role="region" aria-label="' . h($caption) . '" tabindex="0"><table><caption>' . h($caption) . '</caption><thead><tr>';
        foreach ($headers as $header) $this->body .= '<th scope="col">' . h($header) . '</th>';
        $this->body .= '</tr></thead><tbody>';
        $this->lines[] = $caption;
        foreach ($rows as $row) {
            $this->lines[] = implode(' · ', array_map(fn($c) => str_replace("\n", ', ', (string)$c), $row));
            $this->body .= '<tr>';
            foreach ($row as $cell) $this->body .= '<td>' . nl2br(h((string)$cell)) . '</td>';
            $this->body .= '</tr>';
        }
        $this->body .= '</tbody></table></div>';
    }
    /** Return links only for a copy a signed-in staff member downloads: an emailed or
     *  zipped document goes outside the organization, where CMS links are useless. */
    public function html(bool $appLinks = false): string {
        $base = function_exists('cfg') ? rtrim((string)cfg('base_url'), '/') . '/' : '';
        $navigation = !$appLinks ? '' : '<nav aria-label="CMS navigation"><a href="' . h($base . 'index.php') . '">Dashboard / return to CMS</a> · <a href="' . h($base . 'index.php#main-nav') . '">Go to main menu</a></nav>';
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . h($this->title) . '</title><style>dd,li{max-width:72ch}body{font:1rem/1.6 system-ui,sans-serif;color:#1a1a2e;background:#fff;max-width:70rem;margin:auto;padding:1rem}h1,h2,h3,h4,p,dd,td,th{overflow-wrap:anywhere}p{max-width:70ch;margin:0 0 2.4em}nav a{display:inline-block;min-height:44px;line-height:44px}dt{font-weight:bold}dd{margin:0 0 1rem}table{border-collapse:collapse;width:100%}th,td{padding:.6rem;text-align:left;border:1px solid #555;vertical-align:top}caption{text-align:left;font-weight:bold;padding:.6rem}th{background:#eee}.scroll{overflow:auto}:focus-visible{outline:3px solid #1e40af;outline-offset:3px}@media print{.scroll{overflow:visible}}</style></head><body>' . $navigation . '<main aria-label="Main content"><h1>'
            . h($this->title) . '</h1>' . $this->body . '</main></body></html>';
    }
    /** The document as plain text, one line per heading, paragraph, property ("Label: value") and
     *  table row (cells joined by " · "), for the apps to read and copy (4.38.0). */
    public function text(): string {
        return implode("\n", array_merge([$this->title], $this->lines));
    }
    public function download(string $name): never {
        header('Content-Type: text/html; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $name) . '"');
        echo $this->html(true);
        exit;
    }
}

<?php
namespace App\Services;
class HtmlSanitizer {
    /** Strip scripts, event handlers and dangerous URL schemes from supplier/admin HTML. */
    public static function clean(?string $html): string {
        $html = (string) $html;
        if (trim($html) === '') return $html;
        $html = preg_replace('#<(script|style|iframe|object|embed|form|link|meta|base)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $html = preg_replace('#<(script|style|iframe|object|embed|form|link|meta|base)\b[^>]*/?>#is', '', $html) ?? $html;
        $allowed = '<p><br><strong><b><em><i><u><ul><ol><li><h2><h3><h4><h5><table><thead><tbody><tr><td><th><a><img><div><span><blockquote>';
        $html = strip_tags($html, $allowed);
        // Remove event handlers, style, srcset and javascript:/data: URLs.
        $html = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? $html;
        $html = preg_replace('/\s(style|srcset|formaction|xlink:href)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? $html;
        $html = preg_replace_callback('/\s(href|src)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', function ($m) {
            $url = trim(html_entity_decode($m[3] ?? $m[4] ?? $m[5] ?? '', ENT_QUOTES, 'UTF-8'));
            $compact = strtolower(preg_replace('/[\x00-\x20]+/', '', $url) ?? '');
            if (preg_match('/^(javascript|data|vbscript):/', $compact)) return '';
            return ' ' . $m[1] . '="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"';
        }, $html) ?? $html;
        return $html;
    }
    /** Neutralise spreadsheet formula injection in CSV/XLSX text cells. */
    public static function csvCell($value) {
        if (is_string($value) && $value !== '' && preg_match('/^[\s]*[=+\-@\t\r]/', $value)) {
            return "'" . $value;
        }
        return $value;
    }
}

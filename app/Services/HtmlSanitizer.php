<?php
namespace App\Services;
class HtmlSanitizer {
    private static ?\HTMLPurifier $purifier = null;

    /**
     * Keep only the allowed tags and attributes of supplier/admin HTML (real HTML parser).
     * With $imageAlt, pictures without alternative text get this text.
     */
    public static function clean(?string $html, ?string $imageAlt = null): string {
        $html = (string) $html;
        // Plain text has no tags to clean; the parser would turn "&" into "&amp;".
        if (!str_contains($html, '<')) return $html;
        $html = trim((self::$purifier ??= self::makePurifier())->purify($html));
        return $imageAlt === null ? $html : self::withImageAlt($html, $imageAlt);
    }

    /** Fill in the alternative text of pictures that have none. Expects HTML that went through clean(). */
    public static function withImageAlt(string $html, string $alt): string {
        $alt = htmlspecialchars(trim(strip_tags($alt)), ENT_QUOTES, 'UTF-8');
        if ($alt === '') return $html;
        return preg_replace_callback('/<img\b[^>]*>/i', fn ($m) => preg_match('/\salt="\s*"/i', $m[0])
            ? preg_replace_callback('/\salt="\s*"/i', fn () => ' alt="' . $alt . '"', $m[0], 1)
            : $m[0], $html) ?? $html;
    }

    private static function makePurifier(): \HTMLPurifier {
        $config = \HTMLPurifier_Config::createDefault();
        // No files: the cache folder inside vendor/ is not writable on every server.
        $config->set('Cache.DefinitionImpl', null);
        $config->set('Core.Encoding', 'UTF-8');
        $config->set('Output.Newline', "\n");
        $config->set('HTML.Doctype', 'HTML 4.01 Transitional');
        $config->set('HTML.AllowedElements', 'p,br,strong,b,em,i,u,ul,ol,li,h2,h3,h4,h5,table,thead,tbody,tr,td,th,a,img,div,span,blockquote');
        $config->set('HTML.AllowedAttributes', '*.class,*.id,*.title,*.dir,*.lang,*.align,a.href,a.target,a.rel,a.name,img.src,img.alt,img.width,img.height,img.loading,'
            . 'ol.start,td.colspan,td.rowspan,td.width,td.colwidth,th.colspan,th.rowspan,th.width,th.scope,th.colwidth,table.border,table.width');
        $config->set('Core.HiddenElements', ['script' => true, 'style' => true, 'iframe' => true, 'object' => true, 'noscript' => true, 'title' => true]);
        $config->set('Attr.EnableID', true);
        $config->set('Attr.AllowedFrameTargets', ['_blank']);
        $config->set('Attr.AllowedRel', ['nofollow', 'noopener', 'noreferrer', 'sponsored', 'ugc']);
        $config->set('Attr.DefaultImageAlt', '');
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
        $config->set('HTML.DefinitionID', 'store-html');
        $config->set('HTML.DefinitionRev', 1);
        if ($def = $config->maybeGetRawHTMLDefinition()) {
            $def->addAttribute('img', 'loading', 'Enum#lazy,eager');
            // Column widths of the editor in the admin panel.
            $def->addAttribute('td', 'colwidth', 'Text');
            $def->addAttribute('th', 'colwidth', 'Text');
        }
        return new \HTMLPurifier($config);
    }
    /** Neutralise spreadsheet formula injection in CSV/XLSX text cells. */
    public static function csvCell($value) {
        if (is_string($value) && $value !== '' && preg_match('/^[\s]*[=+\-@\t\r]/', $value)) {
            return "'" . $value;
        }
        return $value;
    }
}

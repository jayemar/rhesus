<?php

// Finds a site's favicon. TT-RSS has its own lookup (RSSUtils::update_favicon),
// run every 12 hours for feeds without a custom icon, but it gives up more
// easily than it needs to:
//
// - It stops at the first icon the page lists that fails to download or has
//   the wrong type (a 404, or an SVG), instead of trying the next one.
//   redlinemaryland.com lists a dead icon first and a working one second.
// - It only reads <link rel="icon">/"shortcut icon"/"alternate icon" exactly,
//   and only inside /html/head.
// - It only falls back to /favicon.ico when the page lists no icons at all.
//
// This tries every candidate in turn: the page's icon links (preferring
// sizes around 32px and up), then apple-touch-icons, then /favicon.ico; and
// for a site URL with a path (a blog under example.github.io/blog/), the
// same again for the site's home page.
//
// Fetching is injected so tests can run without the network, and every URL
// fetched goes through $allowUrl (the plugin's SSRF check), since icon links
// come from arbitrary pages.
class Rhesus_SiteIconFinder
{
    // Same types as saveFeedIcon(). No SVG: it can carry script.
    const ALLOWED_MIME_TYPES = [
        'image/png', 'image/jpeg', 'image/gif', 'image/webp',
        'image/bmp', 'image/x-icon', 'image/vnd.microsoft.icon',
    ];

    /** @var callable(string): array{0: string|false, 1: string} */
    private $fetch;
    /** @var callable(string): bool */
    private $allowUrl;
    private int $maxSize;

    /**
     * @param callable(string): array{0: string|false, 1: string} $fetch
     *   Returns [content or false, final URL after redirects].
     * @param callable(string): bool $allowUrl Whether a URL may be fetched.
     */
    public function __construct(callable $fetch, callable $allowUrl, int $maxSize)
    {
        $this->fetch = $fetch;
        $this->allowUrl = $allowUrl;
        $this->maxSize = $maxSize;
    }

    /** @return array{content: string, url: string}|null The first usable icon. */
    public function find(string $siteUrl): ?array
    {
        $tried = [];
        foreach (self::pagesFor($siteUrl) as $page) {
            if (!($this->allowUrl)($page)) continue;
            [$html, $finalUrl] = ($this->fetch)($page);
            $finalUrl = $finalUrl ?: $page;
            $candidates = is_string($html) && $html !== '' ? self::iconCandidates($html, $finalUrl) : [];
            if ($root = self::origin($finalUrl)) $candidates[] = $root . '/favicon.ico';
            foreach ($candidates as $url) {
                if (isset($tried[$url])) continue;
                $tried[$url] = true;
                if (($content = $this->iconAt($url)) !== null) {
                    return ['content' => $content, 'url' => $url];
                }
            }
        }
        return null;
    }

    // The icon bytes at $url if they're an allowed image type, else null.
    private function iconAt(string $url): ?string
    {
        if (str_starts_with($url, 'data:')) {
            $content = self::decodeDataUri($url);
        } else {
            if (!($this->allowUrl)($url)) return null;
            [$content] = ($this->fetch)($url);
        }
        if (!is_string($content) || $content === '' || strlen($content) > $this->maxSize) {
            return null;
        }
        return self::isAllowedImage($content) ? $content : null;
    }

    public static function isAllowedImage(string $content): bool
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($content);
        return in_array($mime, self::ALLOWED_MIME_TYPES, true);
    }

    /** @return string[] The site URL, then its home page if it has a path. */
    public static function pagesFor(string $siteUrl): array
    {
        $pages = [$siteUrl];
        $path = parse_url($siteUrl, PHP_URL_PATH) ?? '';
        $root = self::origin($siteUrl);
        if ($root && trim($path, '/') !== '') $pages[] = $root . '/';
        return $pages;
    }

    /**
     * Icon URLs listed by an HTML page, best first: rel="icon" links (sized
     * 32px and up, smallest first; then unsized; then smaller than 32px,
     * largest first), then apple-touch-icons. SVGs are left out.
     *
     * @return string[]
     */
    public static function iconCandidates(string $html, string $pageUrl): array
    {
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        // The XML declaration makes libxml read the page as UTF-8
        $loaded = $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$loaded) return [];

        $xpath = new DOMXPath($doc);
        $base = $pageUrl;
        foreach ($xpath->query('//base[@href]') as $b) {
            $base = self::resolve($pageUrl, $b->getAttribute('href')) ?? $pageUrl;
            break;
        }

        $icons = [];
        $touch = [];
        $order = 0;
        foreach ($xpath->query('//link[@rel][@href]') as $link) {
            $rel = preg_split('/\s+/', strtolower(trim($link->getAttribute('rel'))));
            $isIcon = in_array('icon', $rel, true);
            $isTouch = (bool)array_intersect(['apple-touch-icon', 'apple-touch-icon-precomposed'], $rel);
            if (!$isIcon && !$isTouch) continue;

            $href = trim($link->getAttribute('href'));
            $type = strtolower($link->getAttribute('type'));
            if ($href === '' || str_contains($type, 'svg')
                || preg_match('/\.svgz?(?:[?#]|$)/i', $href)
                || preg_match('#^data:image/svg#i', $href)) {
                continue;
            }
            $url = str_starts_with($href, 'data:') ? $href : self::resolve($base, $href);
            if ($url === null) continue;

            $size = 0;
            if (preg_match('/(\d+)\s*x\s*\d+/i', $link->getAttribute('sizes'), $m)) {
                $size = (int)$m[1];
            }
            if ($isIcon) {
                $rank = $size >= 32 ? [0, $size] : ($size === 0 ? [1, 0] : [2, -$size]);
                $icons[] = [$rank, $order++, $url];
            } else {
                $touch[] = [[0, 0], $order++, $url];
            }
        }
        usort($icons, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_values(array_unique(array_merge(
            array_column($icons, 2), array_column($touch, 2))));
    }

    // scheme://host[:port] of an http(s) URL, or null.
    public static function origin(string $url): ?string
    {
        $p = parse_url($url);
        $scheme = strtolower($p['scheme'] ?? '');
        if (($scheme !== 'http' && $scheme !== 'https') || empty($p['host'])) return null;
        return $scheme . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    // $href resolved against $base; null if it isn't an http(s) URL.
    public static function resolve(string $base, string $href): ?string
    {
        $href = trim($href);
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            return self::origin($href) ? $href : null;
        }
        $origin = self::origin($base);
        if (!$origin) return null;
        if (str_starts_with($href, '//')) {
            return parse_url($base, PHP_URL_SCHEME) . ':' . $href;
        }
        if (str_starts_with($href, '/')) {
            return $origin . $href;
        }
        $path = parse_url($base, PHP_URL_PATH) ?? '/';
        if ($href === '' || $href[0] === '?' || $href[0] === '#') {
            return $origin . $path . $href;
        }
        $dir = substr($path, 0, strrpos($path, '/') + 1) ?: '/';
        // Collapse ./ and ../ segments
        $segments = [];
        foreach (explode('/', $dir . $href) as $seg) {
            if ($seg === '..') array_pop($segments);
            elseif ($seg !== '.') $segments[] = $seg;
        }
        $joined = implode('/', $segments);
        return $origin . (str_starts_with($joined, '/') ? '' : '/') . $joined;
    }

    private static function decodeDataUri(string $uri): ?string
    {
        if (!preg_match('#^data:[^,;]*(;[^,]*)?,(.*)$#s', $uri, $m)) return null;
        $data = str_contains($m[1], 'base64') ? base64_decode($m[2], true) : rawurldecode($m[2]);
        return $data === false ? null : $data;
    }
}

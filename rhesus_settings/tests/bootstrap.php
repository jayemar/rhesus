<?php
/**
 * Bootstrap for PHPUnit tests - stubs for TT-RSS framework dependencies.
 *
 * The feed-icon methods under test (removeFeedIcon, fetchIconFromUrl) only
 * ever touch the database through ORM and the icon cache through DiskCache -
 * both are faked here as simple in-memory stores (reset per-test via
 * ORM::reset()/DiskCache::reset()) so tests run without a real Postgres
 * connection or filesystem access, and can assert on exactly what was
 * stored/removed.
 */

require_once __DIR__ . '/../vendor/autoload.php';

date_default_timezone_set('UTC');

class PluginHost
{
    const HOOK_HEADLINES_CUSTOM_SORT_OVERRIDE = 1;
    const HOOK_FEED_FETCHED = 2;
    const HOOK_RENDER_ARTICLE_API = 3;
    const HOOK_HOUSE_KEEPING = 4;
    const HOOK_SANITIZE = 5;
    const HOOK_FETCH_FEED = 6;

    public function add_hook($hook, $plugin, $priority = 10) { return true; }
    public function add_api_method($method, $plugin) { return true; }
    public function add_feed($cat_id, $title, $icon, $plugin) { return 0; }
    public function get($plugin, $key, $default = null) { return $default; }
    public function set($plugin, $key, $value) { return true; }
}

interface IVirtualFeed
{
    function get_unread(int $feed_id): int;
    function get_total(int $feed_id): int;
    function get_headlines(int $feed_id, array $options): array;
}

class Feeds
{
    const CATEGORY_SPECIAL = -1;
    const FEED_ALL = -4;
}

class Plugin
{
    public function api_version() { return 2; }
}

class Debug
{
    const LOG_VERBOSE = 1;
    const LOG_NORMAL = 0;

    public static function log($msg, $level = 0) {}
}

class Db
{
    public static function pdo()
    {
        throw new \RuntimeException('Real database not available in unit tests - use the ORM/DiskCache fakes instead');
    }
}

// Minimal fake of Idiorm's fluent row/query-builder API, just wide enough
// to cover how removeFeedIcon()/fetchIconFromUrl() use it: for_table()
// ->where([...])->find_one(), and for_table()->find_one($id) (unused by
// these two methods today, but supported for completeness).
class FakeOrmRow
{
    private array $data = [];

    public function __get($name) { return $this->data[$name] ?? null; }
    public function __set($name, $value) { $this->data[$name] = $value; }
    public function __isset($name) { return array_key_exists($name, $this->data); }

    public function set(array $fields): self
    {
        foreach ($fields as $k => $v) $this->data[$k] = $v;
        return $this;
    }

    // Set by ORM::create(): save() then adds the row to its table with the
    // next id, like an insert. Rows from seed() are already in their table.
    public ?string $pendingTable = null;

    public function save(): bool
    {
        if ($this->pendingTable !== null) {
            $rows = ORM::$tables[$this->pendingTable] ?? [];
            $this->data['id'] = 1 + max([0, ...array_map(fn($r) => (int)$r->id, $rows)]);
            ORM::$tables[$this->pendingTable][] = $this;
            $this->pendingTable = null;
        }
        return true;
    }

    public function id() { return $this->data['id'] ?? null; }

    public function toArray(): array { return $this->data; }
}

class ORM
{
    /** @var array<string, FakeOrmRow[]> */
    public static array $tables = [];

    private string $table;
    private array $where = [];

    public static function reset(): void { self::$tables = []; }

    public static function seed(string $table, array $row): FakeOrmRow
    {
        $r = new FakeOrmRow();
        $r->set($row);
        self::$tables[$table][] = $r;
        return $r;
    }

    public static function for_table($table): self
    {
        $o = new self();
        $o->table = $table;
        return $o;
    }

    public function where($conditions, $value = null): self
    {
        $this->where = is_array($conditions) ? $conditions : [$conditions => $value];
        return $this;
    }

    public function create(): FakeOrmRow
    {
        $row = new FakeOrmRow();
        $row->pendingTable = $this->table;
        return $row;
    }

    /** @return FakeOrmRow[] */
    public function find_many(): array
    {
        return array_values(array_filter(self::$tables[$this->table] ?? [], function ($row) {
            foreach ($this->where as $k => $v) {
                if ($row->$k != $v) return false;
            }
            return true;
        }));
    }

    public function find_one($id = null)
    {
        $conditions = $id !== null ? ['id' => $id] : $this->where;
        foreach (self::$tables[$this->table] ?? [] as $row) {
            $match = true;
            foreach ($conditions as $k => $v) {
                if ($row->$k != $v) { $match = false; break; }
            }
            if ($match) return $row;
        }
        return false;
    }
}

class DiskCache
{
    /** @var array<string, array<string, string>> */
    public static array $storage = [];

    private string $namespace;

    public static function reset(): void { self::$storage = []; }

    public static function instance($namespace): self
    {
        $o = new self();
        $o->namespace = $namespace;
        return $o;
    }

    public function exists($key): bool { return isset(self::$storage[$this->namespace][$key]); }
    public function remove($key): bool { unset(self::$storage[$this->namespace][$key]); return true; }
    public function put($key, $content): bool { self::$storage[$this->namespace][$key] = $content; return true; }
    public function get($key) { return self::$storage[$this->namespace][$key] ?? null; }
}

class Config
{
    const MAX_FAVICON_FILE_SIZE = 'MAX_FAVICON_FILE_SIZE';

    /** @var array<string, mixed> */
    public static array $overrides = [];

    public static function reset(): void { self::$overrides = []; }

    public static function get($key)
    {
        if (array_key_exists($key, self::$overrides)) return self::$overrides[$key];
        if ($key === self::MAX_FAVICON_FILE_SIZE) return 1048576;
        return null;
    }
}

class UrlHelper
{
    public static $next_result = false;
    public static string $fetch_last_error = 'mock fetch error';
    public static string $fetch_effective_url = '';
    public static string $fetch_last_content_type = '';
    // Per-URL content types (default '')
    public static array $content_types = [];
    // Per-URL results, checked before $next_result (URLs not listed get it)
    public static array $responses = [];
    /** @var string[] Every URL fetched, in order */
    public static array $fetched = [];

    public static function reset(): void
    {
        self::$next_result = false;
        self::$fetch_last_error = 'mock fetch error';
        self::$fetch_effective_url = '';
        self::$responses = [];
        self::$content_types = [];
        self::$fetched = [];
        self::$fetch_last_content_type = '';
    }

    public static function fetch(array $opts)
    {
        self::$fetched[] = $opts['url'];
        self::$fetch_effective_url = $opts['url'];
        self::$fetch_last_content_type = self::$content_types[$opts['url']] ?? '';
        return array_key_exists($opts['url'], self::$responses)
            ? self::$responses[$opts['url']] : self::$next_result;
    }
}

// Just enough of TT-RSS's FeedParser for RSS 2.0 documents.
class FakeFeedItem
{
    public function __construct(private \SimpleXMLElement $item) {}
    public function get_title() { return (string)$this->item->title; }
    public function get_link() { return (string)$this->item->link; }
}

class FeedParser
{
    private ?\SimpleXMLElement $xml = null;

    public function __construct(private string $data) {}

    public function init(): bool
    {
        $xml = @simplexml_load_string($this->data);
        if (!$xml || !isset($xml->channel)) return false;
        $this->xml = $xml;
        return true;
    }

    public function error() { return 'not a feed'; }
    public function get_title() { return (string)$this->xml->channel->title; }
    public function get_link() { return (string)$this->xml->channel->link; }

    public function get_items(): array
    {
        $items = [];
        foreach ($this->xml->channel->item as $item) $items[] = new FakeFeedItem($item);
        return $items;
    }
}

function truncate_string($str, $len, $suffix = '')
{
    return mb_strlen($str) > $len ? mb_substr($str, 0, $len) . $suffix : $str;
}

function clean($str) { return $str; }

function __($str) { return $str; }

// A 1x1 transparent PNG, valid enough for mime_content_type() to detect as
// image/png without needing a real file on disk (still written to a temp
// file, same as fetchIconFromUrl() itself does, so mime sniffing behaves
// identically to production).
// Shared by the tests in namespace Tests.
define('Tests\\PNG_1PX', "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\x0aIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\x0d\x0a\x2d\xb4\x00\x00\x00\x00IEND\xaeB`\x82");

require_once __DIR__ . '/../init.php';

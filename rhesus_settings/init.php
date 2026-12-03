<?php
require_once __DIR__ . '/site_icon_finder.php';

class Rhesus_Settings extends Plugin implements IVirtualFeed {

    private $host;

    public function about() {
        return [
            1.0,
            "Stores per-user UI settings for the Rhesus frontend",
            "jayemar",
            true,  // system plugin - required to register JSON API methods
        ];
    }

    public function init($host) {
        $this->host = $host;
        $host->add_api_method("getUiSettings", $this);
        $host->add_api_method("setUiSettings", $this);
        $host->add_api_method("createLabel", $this);
        $host->add_api_method("deleteLabel", $this);
        $host->add_api_method("getFilters", $this);
        $host->add_api_method("saveFilter", $this);
        $host->add_api_method("deleteFilter", $this);
        $host->add_api_method("setFilterEnabled", $this);
        $host->add_api_method("editFeed", $this);
        $host->add_api_method("createCategory", $this);
        $host->add_api_method("getFeedNotes", $this);
        $host->add_api_method("getFeedSiteUrls", $this);
        $host->add_api_method("removeFeedIcon", $this);
        $host->add_api_method("fetchIconFromUrl", $this);
        $host->add_api_method("findSiteIcon", $this);
        $host->add_api_method("importOpml", $this);
        $host->add_api_method("fetchFullContent", $this);
        $host->add_api_method("resolveSubscribeUrl", $this);
        $host->add_api_method("previewFeed", $this);
        $host->add_api_method("getStarredCount", $this);
        $host->add_api_method("getLabelCounts", $this);
        $host->add_api_method("getAllArticlesCount", $this);
        $host->add_api_method("refetchArticle", $this);
        $host->add_api_method("markArticleOpened", $this);
        $host->add_feed(Feeds::CATEGORY_SPECIAL, self::RECENTLY_OPENED_TITLE, 'history', $this);
        $host->add_hook(PluginHost::HOOK_HEADLINES_CUSTOM_SORT_OVERRIDE, $this);
        $host->add_hook(PluginHost::HOOK_FEED_FETCHED, $this);
        $host->add_hook(PluginHost::HOOK_RENDER_ARTICLE_API, $this);
        $host->add_hook(PluginHost::HOOK_HOUSE_KEEPING, $this);
        $host->add_hook(PluginHost::HOOK_SANITIZE, $this);
        $host->add_hook(PluginHost::HOOK_FETCH_FEED, $this);
    }

    // TT-RSS's JSON API never returns date_entered (the column headline
    // ordering actually sorts by, distinct from `updated`/the publish date) -
    // this adds it to every article/headline response so Rhesus can display
    // it when the user's "Sort articles by" setting is "Retrieval date".
    public function hook_render_article_api($row) {
        $article = $row['headline'] ?? $row['article'] ?? $row;

        if (isset($article['id'])) {
            $sth = $this->pdo->prepare("SELECT date_entered FROM ttrss_entries WHERE id = ?");
            $sth->execute([$article['id']]);
            $date_entered = $sth->fetchColumn();
            $article['date_entered'] = $date_entered ? (int)strtotime($date_entered) : null;
        }

        // Must run here, before this function returns - classes/API.php calls
        // DiskCache::rewrite_urls() immediately after HOOK_RENDER_ARTICLE_API
        // fires, which re-parses $article['content'] with PHP's own
        // DOMDocument (libxml). Some WordPress sites (The Verge, at least)
        // build a data-caption/data-portal-copyright attribute by escaping an
        // embedded <a href="...">...</a> but forgetting to also escape the
        // anchor's OWN quotes - libxml recovers from that far more
        // destructively than a real browser does: it truncates the whole
        // <img> tag right at the embedded quote, and everything that should
        // have been the rest of the attribute value (plus the tag's other
        // attributes and closing bracket) leaks out as literal, visible body
        // text in the API response - confirmed directly against a real
        // article and TT-RSS's own served (not just stored) content. Rhesus's
        // client-side equivalent of this fix runs too late to help here: by
        // the time the browser gets the response, libxml has already
        // destroyed the original tag structure with no way to reconstruct it.
        if (isset($article['content']) && is_string($article['content'])) {
            $article['content'] = $this->fix_unescaped_data_attribute_quotes($article['content']);
        }

        return $article;
    }

    // TT-RSS's sanitizer strips every class and data-* attribute right
    // after this hook, which loses WordPress's mark for a paragraph or
    // group block given a background color (a series note, a correction
    // box). This marks it role="note" instead (ARIA for a set-off aside),
    // which survives, so Rhesus can show it as a highlight box (see
    // siteRules.ts). Runs at display time, so it applies to articles
    // already stored too.
    public function hook_sanitize($doc, $site_url, $allowed_elements, $disallowed_attributes, $article_id) {
        $has = fn(string $c) => "contains(concat(' ', normalize-space(@class), ' '), ' $c ')";
        $xpath = new DOMXPath($doc);
        $boxes = $xpath->query("//p[{$has('has-background')}] | //div[{$has('wp-block-group')} and {$has('has-background')}]");
        foreach ($boxes ?: [] as $el) {
            if (!$el->hasAttribute('role')) $el->setAttribute('role', 'note');
        }
        return [$doc, $allowed_elements, $disallowed_attributes];
    }

    private function fix_unescaped_data_attribute_quotes(string $html): string {
        return preg_replace_callback(
            '#(data-[\w-]+)="([\s\S]*?)"(?=\s+(?:data-[\w-]+=|src=|alt=|title=|fetchpriority=|class=|id=|width=|height=)|\s*/?>)#',
            function ($m) {
                return $m[1] . '="' . str_replace('"', '&quot;', $m[2]) . '"';
            },
            $html
        );
    }

    // --- Feed reader user agent fallback ---
    //
    // TTRSS_HTTP_USER_AGENT (homelab .env) is set to a Chrome user agent, because some
    // sites refuse anything that doesn't look like a browser. Others do the
    // opposite: they refuse a request that claims to be Chrome without
    // Chrome's other headers (Fedi.Garden's Mastodon server returns 403),
    // and accept a feed reader that says what it is.
    //
    // So when a feed's last fetch failed with a 403, this fetches it with
    // TT-RSS's own feed-reader user agent instead. If that works, the feed
    // keeps using it; if it later stops working, the feed goes back to the
    // normal fetch. A feed it didn't help isn't retried for a week, so a
    // feed that's simply gone doesn't get fetched twice every update.
    // Feeds with a login are left to TT-RSS.
    const FEED_READER_UA_RETRY_DAYS = 7;

    public static function feedReaderUserAgent(): string {
        return sprintf('Tiny Tiny RSS/%s (https://github.com/tt-rss/tt-rss)', Config::get_version());
    }

    // Whether a TT-RSS fetch error is the site refusing the request.
    public static function isForbiddenError(?string $last_error): bool {
        return (bool)preg_match('/\b403\b/', (string)$last_error);
    }

    /**
     * Whether to fetch a feed with the feed-reader user agent.
     * @param array{works: bool, checked_at: int}|null $state What's known
     *   from earlier tries, or null if it was never tried.
     */
    public static function useFeedReaderUserAgent(?array $state, ?string $last_error, int $now): bool {
        if ($state && $state['works']) return true;
        if (!self::isForbiddenError($last_error)) return false;
        return !$state || $state['checked_at'] < $now - self::FEED_READER_UA_RETRY_DAYS * 86400;
    }

    public function hook_fetch_feed($feed_data, $fetch_url, $owner_uid, $feed, $last_article_timestamp, $auth_login, $auth_pass) {
        if ($feed_data || $auth_login || !$fetch_url) return $feed_data;
        $pdo = Db::pdo();
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ttrss_plugin_rhesus_feed_reader_ua (
                feed_id INTEGER PRIMARY KEY REFERENCES ttrss_feeds(id) ON DELETE CASCADE,
                works BOOLEAN NOT NULL,
                checked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $sth = $pdo->prepare("SELECT f.last_error, u.works, u.checked_at
            FROM ttrss_feeds f LEFT JOIN ttrss_plugin_rhesus_feed_reader_ua u ON u.feed_id = f.id
            WHERE f.id = ?");
        $sth->execute([$feed]);
        $row = $sth->fetch(PDO::FETCH_ASSOC);
        if (!$row) return $feed_data;
        $state = $row['works'] === null ? null
            : ['works' => (bool)$row['works'], 'checked_at' => (int)strtotime($row['checked_at'])];
        if (!self::useFeedReaderUserAgent($state, $row['last_error'], time())) return $feed_data;

        $data = UrlHelper::fetch([
            'url' => $fetch_url,
            'useragent' => self::feedReaderUserAgent(),
            'timeout' => Config::get(Config::FEED_FETCH_TIMEOUT),
        ]);
        $data = is_string($data) ? trim($data) : '';
        $works = $data !== '';
        Debug::log("Rhesus_Settings: feed $feed with the feed reader user agent: " .
            ($works ? 'OK' : UrlHelper::$fetch_last_error), Debug::LOG_VERBOSE);
        $pdo->prepare("INSERT INTO ttrss_plugin_rhesus_feed_reader_ua (feed_id, works) VALUES (?, ?)
            ON CONFLICT (feed_id) DO UPDATE SET works = EXCLUDED.works, checked_at = CURRENT_TIMESTAMP")
            ->execute([$feed, $works ? 'true' : 'false']);
        // On failure TT-RSS goes on to its normal fetch
        return $works ? $data : $feed_data;
    }

    // Fix common XML malformations in raw feed content before LibXML parsing.
    public function hook_feed_fetched($feed_data, $fetch_url, $owner_uid, $feed): string {
        // If the response is an HTML page (bot-protection challenge, error page, etc.)
        // return empty string so FeedParser stores 'Empty feed data provided' as last_error,
        // which Rhesus maps to a human-readable bot-protection message.
        $trimmed = ltrim($feed_data);
        if (stripos($trimmed, '<html') === 0 || stripos($trimmed, '<!doctype') === 0) {
            return '';
        }

        // Error 23: bare & not part of a valid entity reference (e.g. URLs with &param=value).
        $feed_data = preg_replace(
            '/&(?!(?:[a-zA-Z][a-zA-Z0-9]*|#[0-9]+|#x[0-9a-fA-F]+);)/',
            '&amp;',
            $feed_data
        );

        // Error 76: HTML void elements with attributes that lack a self-closing slash
        // (e.g. <link rel="stylesheet"> or <meta charset="utf-8"> embedded in feed content).
        // Matching on \s ensures the tag has attributes, which distinguishes HTML <link rel=...>
        // from the RSS channel <link>https://...</link> (no attributes, won't match).
        // The [^\/] before > ensures already-self-closed tags are left alone, and
        // the lookahead skips tags that are explicitly closed - Atom writes
        // <link href="..." rel="alternate"></link>, which is valid XML as-is but
        // would become <link .../> plus an orphan </link> (error 76) if closed here.
        $voids = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
                  'link', 'meta', 'param', 'source', 'track', 'wbr'];
        foreach ($voids as $tag) {
            $feed_data = preg_replace(
                '/<' . $tag . '(\s[^>]*[^\/])>(?!\s*<\/' . $tag . '\s*>)/i',
                '<' . $tag . '$1/>',
                $feed_data
            );
        }
        // Also self-close attribute-less <br> and <hr>.
        $feed_data = (string) preg_replace('/<(br|hr)>/i', '<$1/>', $feed_data);

        return $feed_data;
    }

    public function hook_headlines_custom_sort_override($order) {
        if ($order === 'last_marked_asc')   return ["last_marked, date_entered, updated", false];
        if ($order === 'date_entered_desc') return ["date_entered DESC", false];
        if ($order === 'date_entered_asc')  return ["date_entered",      true];
        return ["", false];
    }

    public function api_version() {
        return 2;
    }

    // Returns stored settings as a JSON object.
    // Called via: POST /tt-rss/api/ {"op":"getUiSettings","sid":"..."}
    public function getUiSettings(): array {
        $stored = $this->host->get($this, "settings", null);

        if ($stored === null) {
            $settings = $this->default_settings();
        } else {
            $decoded = json_decode($stored, true);
            $settings = is_array($decoded)
                ? array_merge($this->default_settings(), $decoded)
                : $this->default_settings();
        }

        $uid = $_SESSION['uid'] ?? null;
        $user_name = '';
        if ($uid !== null) {
            $sth = Db::pdo()->prepare("SELECT login FROM ttrss_users WHERE id = ?");
            $sth->execute([$uid]);
            $row = $sth->fetch();
            $user_name = $row ? (string)$row['login'] : '';
        }

        return [0, ["settings" => $settings, "user_name" => $user_name]];
    }

    // Accepts a settings object and persists it.
    // Called via: POST /tt-rss/api/ {"op":"setUiSettings","sid":"...","settings":{...}}
    public function setUiSettings(): array {
        $raw = $_REQUEST["settings"] ?? null;

        if ($raw === null) {
            return [1, ["error" => "MISSING_SETTINGS"]];
        }

        // Accept both a JSON string and an already-decoded object from PHP
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
        } else {
            $decoded = $raw;
        }

        if (!is_array($decoded)) {
            return [1, ["error" => "INVALID_SETTINGS"]];
        }

        // Only persist known keys to avoid storing arbitrary data
        $sanitized = array_intersect_key($decoded, $this->default_settings());

        $this->host->set($this, "settings", json_encode($sanitized));

        return [0, ["status" => "OK"]];
    }

    // Creates a label if it doesn't exist, returns its ID either way.
    // Called via: POST /tt-rss/api/ {"op":"createLabel","sid":"...","caption":"..."}
    public function createLabel(): array {
        $caption = trim($_REQUEST["caption"] ?? '');
        if ($caption === '') {
            return [1, ["error" => "MISSING_CAPTION"]];
        }
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $existing_id = Labels::find_id($caption, $uid);
        if ($existing_id) {
            return [0, ["id" => $existing_id, "caption" => $caption, "created" => false]];
        }
        Labels::create($caption, '', '', $uid);
        $new_id = Labels::find_id($caption, $uid);
        return [0, ["id" => $new_id, "caption" => $caption, "created" => true]];
    }

    // Deletes a label and all its article associations.
    // Called via: POST /tt-rss/api/ {"op":"deleteLabel","sid":"...","label_id":N}
    public function deleteLabel(): array {
        $label_id = (int)($_REQUEST['label_id'] ?? 0);
        if (!$label_id) {
            return [1, ["error" => "MISSING_LABEL_ID"]];
        }
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $pdo = Db::pdo();
        $sth = $pdo->prepare("SELECT id FROM ttrss_labels2 WHERE id = ? AND owner_uid = ?");
        $sth->execute([$label_id, $uid]);
        if (!$sth->fetch()) {
            return [1, ["error" => "LABEL_NOT_FOUND"]];
        }
        $pdo->prepare("DELETE FROM ttrss_user_labels2 WHERE label_id = ?")->execute([$label_id]);
        $pdo->prepare("DELETE FROM ttrss_labels2 WHERE id = ? AND owner_uid = ?")->execute([$label_id, $uid]);
        return [0, ["deleted" => true]];
    }

    // Returns all filters with their rules and actions for the current user.
    public function getFilters(): array {
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) return [1, ["error" => "NOT_LOGGED_IN"]];
        $pdo = Db::pdo();

        $sth = $pdo->prepare("SELECT id, title, enabled, match_any_rule, inverse, last_triggered FROM ttrss_filters2 WHERE owner_uid = ? ORDER BY order_id, id");
        $sth->execute([$uid]);
        $filters = $sth->fetchAll(PDO::FETCH_ASSOC);

        $out = [];
        foreach ($filters as $f) {
            $rsth = $pdo->prepare("SELECT id, reg_exp, filter_type, inverse, feed_id, cat_id, cat_filter FROM ttrss_filters2_rules WHERE filter_id = ?");
            $rsth->execute([$f['id']]);
            $rules = $rsth->fetchAll(PDO::FETCH_ASSOC);

            $asth = $pdo->prepare("SELECT id, action_id, action_param FROM ttrss_filters2_actions WHERE filter_id = ?");
            $asth->execute([$f['id']]);
            $actions = $asth->fetchAll(PDO::FETCH_ASSOC);

            $out[] = [
                "id"            => (int)$f['id'],
                "title"         => (string)$f['title'],
                "enabled"       => (bool)$f['enabled'],
                "match_any_rule"=> (bool)$f['match_any_rule'],
                "inverse"       => (bool)$f['inverse'],
                "last_triggered"=> $f['last_triggered'],
                "rules"         => array_map(fn($r) => [
                    "id"          => (int)$r['id'],
                    "reg_exp"     => (string)$r['reg_exp'],
                    "filter_type" => (int)$r['filter_type'],
                    "inverse"     => (bool)$r['inverse'],
                    "feed_id"     => $r['feed_id'] !== null ? (int)$r['feed_id'] : null,
                    "cat_id"      => $r['cat_id'] !== null ? (int)$r['cat_id'] : null,
                    "cat_filter"  => (bool)$r['cat_filter'],
                ], $rules),
                "actions" => array_map(fn($a) => [
                    "id"           => (int)$a['id'],
                    "action_id"    => (int)$a['action_id'],
                    "action_param" => (string)$a['action_param'],
                ], $actions),
            ];
        }
        return [0, ["filters" => $out]];
    }

    // Creates or updates a filter with its rules and actions.
    // Called via: POST /tt-rss/api/ {"op":"saveFilter","sid":"...","title":"...","enabled":true,...,"rules":"[...]","actions":"[...]"}
    public function saveFilter(): array {
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) return [1, ["error" => "NOT_LOGGED_IN"]];
        $pdo = Db::pdo();

        $id            = isset($_REQUEST['id']) && $_REQUEST['id'] !== '' ? (int)$_REQUEST['id'] : null;
        $title         = trim($_REQUEST['title'] ?? '');
        $enabled       = filter_var($_REQUEST['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $match_any     = filter_var($_REQUEST['match_any_rule'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $inverse       = filter_var($_REQUEST['inverse'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $rules_raw     = $_REQUEST['rules'] ?? '[]';
        $actions_raw   = $_REQUEST['actions'] ?? '[]';

        $rules   = json_decode($rules_raw, true);
        $actions = json_decode($actions_raw, true);
        if (!is_array($rules) || !is_array($actions)) return [1, ["error" => "INVALID_DATA"]];

        if ($id !== null) {
            $sth = $pdo->prepare("SELECT id FROM ttrss_filters2 WHERE id = ? AND owner_uid = ?");
            $sth->execute([$id, $uid]);
            if (!$sth->fetch()) return [1, ["error" => "FILTER_NOT_FOUND"]];
            $pdo->prepare("UPDATE ttrss_filters2 SET title=?, enabled=?, match_any_rule=?, inverse=? WHERE id=?")->execute([$title, $enabled, $match_any, $inverse, $id]);
            $pdo->prepare("DELETE FROM ttrss_filters2_rules WHERE filter_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM ttrss_filters2_actions WHERE filter_id=?")->execute([$id]);
        } else {
            $sth = $pdo->prepare("INSERT INTO ttrss_filters2 (owner_uid, title, enabled, match_any_rule, inverse) VALUES (?,?,?,?,?) RETURNING id");
            $sth->execute([$uid, $title, $enabled, $match_any, $inverse]);
            $id = (int)$sth->fetchColumn();
        }

        foreach ($rules as $r) {
            $pdo->prepare("INSERT INTO ttrss_filters2_rules (filter_id, reg_exp, filter_type, inverse, feed_id, cat_id, cat_filter) VALUES (?,?,?,?,?,?,?)")->execute([
                $id,
                (string)($r['reg_exp'] ?? ''),
                (int)($r['filter_type'] ?? 1),
                ($r['inverse'] ?? false) ? 'true' : 'false',
                isset($r['feed_id']) && $r['feed_id'] !== null && !($r['cat_filter'] ?? false) ? (int)$r['feed_id'] : null,
                isset($r['cat_id']) && $r['cat_id'] !== null && ($r['cat_filter'] ?? false) ? (int)$r['cat_id'] : null,
                ($r['cat_filter'] ?? false) ? 'true' : 'false',
            ]);
        }
        foreach ($actions as $a) {
            $pdo->prepare("INSERT INTO ttrss_filters2_actions (filter_id, action_id, action_param) VALUES (?,?,?)")->execute([
                $id,
                (int)($a['action_id'] ?? 2),
                (string)($a['action_param'] ?? ''),
            ]);
        }

        return [0, ["id" => $id]];
    }

    // Deletes a filter and its rules/actions (via cascade).
    public function deleteFilter(): array {
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) return [1, ["error" => "NOT_LOGGED_IN"]];
        $id = (int)($_REQUEST['id'] ?? 0);
        if (!$id) return [1, ["error" => "MISSING_ID"]];
        $pdo = Db::pdo();
        $sth = $pdo->prepare("SELECT id FROM ttrss_filters2 WHERE id = ? AND owner_uid = ?");
        $sth->execute([$id, $uid]);
        if (!$sth->fetch()) return [1, ["error" => "FILTER_NOT_FOUND"]];
        $pdo->prepare("DELETE FROM ttrss_filters2 WHERE id = ? AND owner_uid = ?")->execute([$id, $uid]);
        return [0, ["deleted" => true]];
    }

    // Enables or disables a filter.
    public function setFilterEnabled(): array {
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) return [1, ["error" => "NOT_LOGGED_IN"]];
        $id      = (int)($_REQUEST['id'] ?? 0);
        $enabled = filter_var($_REQUEST['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        if (!$id) return [1, ["error" => "MISSING_ID"]];
        $pdo = Db::pdo();
        $sth = $pdo->prepare("SELECT id FROM ttrss_filters2 WHERE id = ? AND owner_uid = ?");
        $sth->execute([$id, $uid]);
        if (!$sth->fetch()) return [1, ["error" => "FILTER_NOT_FOUND"]];
        $pdo->prepare("UPDATE ttrss_filters2 SET enabled = ? WHERE id = ?")->execute([$enabled, $id]);
        return [0, ["ok" => true]];
    }

    // Creates a top-level category, or returns the user's existing one with
    // the same title (ignoring case), so picking "New category..." twice
    // with the same name doesn't make duplicates. The core API has no call
    // for this.
    // Called via: POST /tt-rss/api/ {"op":"createCategory","sid":"...","title":"..."}
    public function createCategory(): array {
        $title = trim($_REQUEST['title'] ?? '');
        if ($title === '') {
            return [1, ["error" => "MISSING_TITLE"]];
        }
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $title = mb_substr($title, 0, 200);
        foreach (ORM::for_table('ttrss_feed_categories')->where('owner_uid', $uid)->find_many() as $cat) {
            if (mb_strtolower($cat->title) === mb_strtolower($title)) {
                return [0, ["id" => (int)$cat->id, "title" => $cat->title, "created" => false]];
            }
        }
        $cat = ORM::for_table('ttrss_feed_categories')->create();
        $cat->set([
            'owner_uid' => $uid,
            'parent_cat' => null,
            'order_id' => 0,
            'title' => $title,
        ]);
        $cat->save();
        return [0, ["id" => (int)$cat->id(), "title" => $title, "created" => true]];
    }

    // Updates a feed's title and/or category.
    // Called via: POST /tt-rss/api/ {"op":"editFeed","sid":"...","feed_id":N,"title":"...","cat_id":N}
    public function editFeed(): array {
        $feed_id = (int)($_REQUEST['feed_id'] ?? 0);
        if (!$feed_id) {
            return [1, ["error" => "MISSING_FEED_ID"]];
        }
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $feed = ORM::for_table('ttrss_feeds')
            ->where(['id' => $feed_id, 'owner_uid' => $uid])
            ->find_one();
        if (!$feed) {
            return [1, ["error" => "FEED_NOT_FOUND"]];
        }
        if (isset($_REQUEST['title'])) {
            $title = trim($_REQUEST['title']);
            if ($title !== '') {
                $feed->title = $title;
            }
        }
        if (isset($_REQUEST['feed_url'])) {
            $feed_url = trim($_REQUEST['feed_url']);
            if ($feed_url !== '') {
                $feed->feed_url = $feed_url;
            }
        }
        if (isset($_REQUEST['site_url'])) {
            // Unlike feed_url, an empty site_url is a normal, valid state
            // (not every feed has one) - so blanking the field is allowed
            // to actually clear it, not silently ignored.
            $feed->site_url = trim($_REQUEST['site_url']);
        }
        if (isset($_REQUEST['cat_id'])) {
            $cat_id = (int)$_REQUEST['cat_id'];
            $feed->cat_id = $cat_id > 0 ? $cat_id : null;
        }
        if (isset($_REQUEST['update_interval'])) {
            $feed->update_interval = (int)$_REQUEST['update_interval'];
        }
        if (isset($_REQUEST['note'])) {
            $notes = $this->get_feed_notes_map();
            $note = trim($_REQUEST['note']);
            if ($note === '') {
                unset($notes[$feed_id]);
            } else {
                $notes[$feed_id] = $note;
            }
            $this->host->set($this, "feed_notes", json_encode($notes));
        }
        $feed->save();
        return [0, ["status" => "OK"]];
    }

    // --- Recently opened ---
    //
    // TT-RSS's own "Recently read" list goes by when an article was marked
    // read, which includes swiping it away or scrolling past it. This one
    // only has the articles actually opened in the reader, most recent
    // first. It's a plugin virtual feed, so it shows up under Lists in the
    // feed tree and is read with getHeadlines like any other feed; its id
    // (around -129) depends on plugin load order, so Rhesus finds it by
    // title.
    const RECENTLY_OPENED_TITLE = 'Recently opened';
    // Opens kept per user; older ones are dropped as new ones come in.
    const RECENTLY_OPENED_KEEP = 1000;

    private static bool $openedTableReady = false;

    private function ensureOpenedTable(): void {
        if (self::$openedTableReady) return;
        Db::pdo()->exec("
            CREATE TABLE IF NOT EXISTS ttrss_plugin_rhesus_opened (
                owner_uid INTEGER NOT NULL REFERENCES ttrss_users(id) ON DELETE CASCADE,
                ref_id INTEGER NOT NULL REFERENCES ttrss_entries(id) ON DELETE CASCADE,
                opened_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (owner_uid, ref_id)
            );
            CREATE INDEX IF NOT EXISTS ttrss_plugin_rhesus_opened_recent
                ON ttrss_plugin_rhesus_opened (owner_uid, opened_at DESC);
        ");
        self::$openedTableReady = true;
    }

    // Records that the user opened an article in the reader.
    // Called via: POST /tt-rss/api/ {"op":"markArticleOpened","sid":"...","article_id":N}
    public function markArticleOpened(): array {
        $article_id = (int)($_REQUEST['article_id'] ?? 0);
        if (!$article_id) {
            return [1, ["error" => "MISSING_ARTICLE_ID"]];
        }
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $this->ensureOpenedTable();
        $pdo = Db::pdo();
        $sth = $pdo->prepare("INSERT INTO ttrss_plugin_rhesus_opened (owner_uid, ref_id)
            SELECT owner_uid, ref_id FROM ttrss_user_entries WHERE owner_uid = ? AND ref_id = ?
            ON CONFLICT (owner_uid, ref_id) DO UPDATE SET opened_at = CURRENT_TIMESTAMP");
        $sth->execute([$uid, $article_id]);
        if ($sth->rowCount() === 0) {
            return [1, ["error" => "ARTICLE_NOT_FOUND"]];
        }
        $pdo->prepare("DELETE FROM ttrss_plugin_rhesus_opened WHERE owner_uid = ? AND opened_at < (
                SELECT opened_at FROM ttrss_plugin_rhesus_opened WHERE owner_uid = ?
                ORDER BY opened_at DESC OFFSET " . (self::RECENTLY_OPENED_KEEP - 1) . " LIMIT 1)")
            ->execute([$uid, $uid]);
        return [0, ["status" => "OK"]];
    }

    // IVirtualFeed: the headlines for "Recently opened".
    public function get_headlines(int $feed_id, array $options): array {
        $uid = (int)($_SESSION['uid'] ?? 0);
        $this->ensureOpenedTable();
        $opened = "(SELECT o.opened_at FROM ttrss_plugin_rhesus_opened o
            WHERE o.owner_uid = $uid AND o.ref_id = ttrss_entries.id)";
        return Feeds::_get_headlines(array_merge($options, [
            // "All articles" includes archived articles and adds each
            // article's feed title; the strategy narrows it to opened ones
            "feed" => Feeds::FEED_ALL,
            "override_strategy" => "ttrss_entries.id IN
                (SELECT ref_id FROM ttrss_plugin_rhesus_opened WHERE owner_uid = $uid)",
            "override_order" => "$opened DESC",
            "ignore_vfeed_group" => true,
        ]));
    }

    // IVirtualFeed: no unread badge; opened articles are read.
    public function get_unread(int $feed_id): int {
        return 0;
    }

    public function get_total(int $feed_id): int {
        $this->ensureOpenedTable();
        $sth = Db::pdo()->prepare("SELECT COUNT(*) FROM ttrss_plugin_rhesus_opened WHERE owner_uid = ?");
        $sth->execute([$_SESSION['uid'] ?? 0]);
        return (int)$sth->fetchColumn();
    }

    // Returns the current user's {feed_id: note} map, decoded from plugin storage.
    private function get_feed_notes_map(): array {
        $raw = $this->host->get($this, "feed_notes", null);
        $decoded = $raw !== null ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    }

    // Returns all of the current user's feed notes as {feed_id: note}.
    // Called via: POST /tt-rss/api/ {"op":"getFeedNotes","sid":"..."}
    public function getFeedNotes(): array {
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        return [0, ["notes" => $this->get_feed_notes_map()]];
    }

    // TT-RSS core's own getFeeds API method doesn't select site_url at all
    // (see classes/API.php's _api_get_feeds()), even though it's a real
    // ttrss_feeds column - this fills that gap without needing to patch
    // core. Returns all of the current user's feeds' site_url as
    // {feed_id: site_url}, omitting feeds where it's blank.
    // Called via: POST /tt-rss/api/ {"op":"getFeedSiteUrls","sid":"..."}
    public function getFeedSiteUrls(): array {
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $rows = ORM::for_table('ttrss_feeds')
            ->select_many('id', 'site_url')
            ->where('owner_uid', $uid)
            ->where_not_equal('site_url', '')
            ->find_many();

        $urls = [];
        foreach ($rows as $row) {
            $urls[(int)$row->id] = $row->site_url;
        }
        return [0, ["urls" => $urls]];
    }

    // Total starred article count (read + unread). Native TT-RSS's
    // getFeedTree/getUnread always call Feeds::_get_counters() with
    // unread_only hardcoded to true, so there's no way to get a total
    // through the public API for the Starred virtual feed - this mirrors
    // what that function does internally for FEED_STARRED, just without
    // the unread_only filter.
    public function getStarredCount(): array {
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $sth = Db::pdo()->prepare("SELECT COUNT(*) AS count FROM ttrss_user_entries WHERE owner_uid = ? AND marked = true");
        $sth->execute([$uid]);
        $row = $sth->fetch();
        return [0, ["count" => (int)($row['count'] ?? 0)]];
    }

    // Total (read + unread) article count across every feed for the current
    // user - i.e. what "All articles" (feed_id -4) actually contains. Mirrors
    // getStarredCount(): native TT-RSS's getFeedTree/getCounters only ever
    // report unread-only counts, even for -4, which has no feed_id
    // restriction of its own (TT-RSS's Feeds::_get_headlines() sets its
    // match condition to unconditional "true" for -4), so this is simply
    // every row for this user with no additional filter.
    public function getAllArticlesCount(): array {
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $sth = Db::pdo()->prepare("SELECT COUNT(*) AS count FROM ttrss_user_entries WHERE owner_uid = ?");
        $sth->execute([$uid]);
        $row = $sth->fetch();
        return [0, ["count" => (int)($row['count'] ?? 0)]];
    }

    // Total (read + unread) article count per label for the current user,
    // keyed by label DB id. Mirrors getStarredCount(): native TT-RSS's
    // getFeedTree/getCounters only ever report unread-only counts for
    // labels (like every other feed), so this fills the same gap.
    public function getLabelCounts(): array {
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $sth = Db::pdo()->prepare(
            "SELECT l.id AS label_id, COUNT(ul.article_id) AS count
             FROM ttrss_labels2 l
             LEFT JOIN ttrss_user_labels2 ul ON ul.label_id = l.id
             WHERE l.owner_uid = ?
             GROUP BY l.id"
        );
        $sth->execute([$uid]);
        $counts = [];
        foreach ($sth->fetchAll() as $row) {
            $counts[(int)$row['label_id']] = (int)$row['count'];
        }
        return [0, ["counts" => $counts]];
    }

    // Removes a feed's custom icon, restoring core's normal auto-detected
    // favicon behavior. Mirrors Pref_Feeds::removeIcon().
    // Called via: POST /tt-rss/api/ {"op":"removeFeedIcon","sid":"...","feed_id":N}
    public function removeFeedIcon(): array {
        $feed_id = (int)($_REQUEST['feed_id'] ?? 0);
        if (!$feed_id) {
            return [1, ["error" => "MISSING_FEED_ID"]];
        }
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $feed = ORM::for_table('ttrss_feeds')
            ->where(['id' => $feed_id, 'owner_uid' => $uid])
            ->find_one();
        if (!$feed) {
            return [1, ["error" => "FEED_NOT_FOUND"]];
        }

        $cache = DiskCache::instance('feed-icons');
        if ($cache->exists((string)$feed_id)) {
            $cache->remove((string)$feed_id);
        }

        $feed->set([
            'favicon_avg_color' => null,
            'favicon_last_checked' => '1970-01-01',
            'favicon_is_custom' => false,
        ]);
        $feed->save();

        self::forgetFeedIcon((int)$uid, $feed_id);

        return [0, ["status" => "OK"]];
    }

    // Validates icon bytes (size, then real sniffed MIME type rather than a
    // trusted header/extension) and, if valid, stores them as $feed's custom
    // icon. Shared by fetchIconFromUrl() below and upload_icon.php, which is
    // a standalone script (not a Plugin API method, since it needs
    // multipart/form-data for its file upload) that requires this file
    // directly to reach this method - so both paths produce an identical
    // result from one place rather than two hand-maintained copies. Static
    // since it needs no plugin/host state, only $feed and the bytes.
    // Returns ["error" => null] on success, or ["error" => CODE, ...extra]
    // on failure (extra fields like max_size/detected_type for the caller
    // to pass straight through to the client).
    public static function saveFeedIcon($feed, string $content): array {
        $max_size = (int)Config::get(Config::MAX_FAVICON_FILE_SIZE);
        if (strlen($content) > $max_size) {
            return ["error" => "ICON_FILE_TOO_LARGE", "max_size" => $max_size];
        }

        // Sniff the real content rather than trusting a Content-Type header
        // or the browser-reported upload type (either can lie, or be
        // absent) - this is what stops an SVG (which can carry embedded
        // <script>) from being accepted just because its header claims to
        // be a PNG, or because a browser upload dialog only checks that the
        // type starts with "image/", which image/svg+xml also satisfies.
        $tmp = tempnam(sys_get_temp_dir(), 'rhesus_icon_');
        if ($tmp === false || file_put_contents($tmp, $content) === false) {
            return ["error" => "ICON_READ_FAILED"];
        }
        $mime_type = mime_content_type($tmp);
        unlink($tmp);

        $allowed_mime_types = [
            'image/png', 'image/jpeg', 'image/gif', 'image/webp',
            'image/bmp', 'image/x-icon', 'image/vnd.microsoft.icon',
        ];
        if (!in_array($mime_type, $allowed_mime_types, true)) {
            return ["error" => "ICON_INVALID_TYPE", "detected_type" => $mime_type];
        }

        $cache = DiskCache::instance('feed-icons');
        if (!$cache->put((string)$feed->id, $content)) {
            return ["error" => "ICON_SAVE_FAILED"];
        }

        $feed->set([
            'favicon_avg_color' => null,
            'favicon_is_custom' => true,
        ]);
        $feed->save();

        self::backupFeedIcon($feed, $content);

        return ["error" => null];
    }

    // Custom feed icons otherwise exist only as files in the app volume's
    // feed-icons cache, named by feed id - lost with that volume (which
    // sync-disks doesn't copy), and on unsubscribe (Pref_Feeds deletes the
    // file, and a resubscribed feed gets a new id regardless). So keep a copy
    // of each in the database, keyed by feed URL: it's included in database
    // dumps, and hook_house_keeping() puts it back when the same URL is
    // subscribed again or the file goes missing.
    private static bool $icon_backup_schema_ready = false;

    private static function ensureIconBackupSchema(): void {
        if (self::$icon_backup_schema_ready) return;
        Db::pdo()->exec("
            CREATE TABLE IF NOT EXISTS ttrss_plugin_rhesus_feed_icons (
                owner_uid INTEGER NOT NULL REFERENCES ttrss_users(id) ON DELETE CASCADE,
                feed_url TEXT NOT NULL,
                feed_id INTEGER NOT NULL,
                content TEXT NOT NULL,
                sha1 CHAR(40) NOT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                restored_at TIMESTAMP,
                PRIMARY KEY (owner_uid, feed_url)
            )
        ");
        self::$icon_backup_schema_ready = true;
    }

    // Records $content as $feed's backed-up custom icon. Never throws - a
    // failed backup mustn't fail setting the icon itself.
    public static function backupFeedIcon($feed, string $content): void {
        try {
            self::ensureIconBackupSchema();
            $pdo = Db::pdo();
            $pdo->beginTransaction();
            // A feed whose URL has been edited leaves its row under the old URL
            $pdo->prepare("DELETE FROM ttrss_plugin_rhesus_feed_icons
                WHERE owner_uid = ? AND feed_id = ? AND feed_url <> ?")
                ->execute([$feed->owner_uid, $feed->id, $feed->feed_url]);
            $pdo->prepare("INSERT INTO ttrss_plugin_rhesus_feed_icons (owner_uid, feed_url, feed_id, content, sha1)
                VALUES (?, ?, ?, ?, ?)
                ON CONFLICT (owner_uid, feed_url) DO UPDATE SET
                    feed_id = EXCLUDED.feed_id, content = EXCLUDED.content, sha1 = EXCLUDED.sha1,
                    updated_at = CURRENT_TIMESTAMP, restored_at = NULL")
                ->execute([$feed->owner_uid, $feed->feed_url, $feed->id, base64_encode($content), sha1($content)]);
            $pdo->commit();
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            Debug::log("Rhesus_Settings: could not back up icon for feed {$feed->id}: " . $e->getMessage());
        }
    }

    // Drops a feed's backed-up icon after the user resets it to the default,
    // so it isn't restored later. Never throws, same as backupFeedIcon().
    public static function forgetFeedIcon(int $owner_uid, int $feed_id): void {
        try {
            self::ensureIconBackupSchema();
            Db::pdo()->prepare("DELETE FROM ttrss_plugin_rhesus_feed_icons WHERE owner_uid = ? AND feed_id = ?")
                ->execute([$owner_uid, $feed_id]);
        } catch (Throwable $e) {
            Debug::log("Rhesus_Settings: could not forget icon for feed $feed_id: " . $e->getMessage());
        }
    }

    // Runs in the updater (task 0, after each batch), never mid-update of a
    // single feed - see restoreFeedIcon() for why that matters.
    public function hook_house_keeping() {
        try {
            $this->syncFeedIconBackups();
        } catch (Throwable $e) {
            Debug::log("Rhesus_Settings: feed icon backup sync failed: " . $e->getMessage());
        }
        try {
            $this->findMissingFeedIcons();
        } catch (Throwable $e) {
            Debug::log("Rhesus_Settings: finding missing feed icons failed: " . $e->getMessage());
        }
    }

    // Feeds still showing the default icon after TT-RSS's own favicon lookup
    // get another try with Rhesus_SiteIconFinder, which is more thorough (see
    // site_icon_finder.php). A few feeds per pass, each retried weekly at
    // most, since a site with no favicon at all won't grow one soon.
    //
    // A found icon is stored the way TT-RSS stores its own: not marked
    // custom, so TT-RSS's 12-hourly refresh can still replace it if the
    // site's icon changes (it only ever overwrites with a working icon).
    const MISSING_ICON_FEEDS_PER_PASS = 3;
    const MISSING_ICON_RETRY_DAYS = 7;

    private function findMissingFeedIcons(): void {
        $pdo = Db::pdo();
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ttrss_plugin_rhesus_icon_lookups (
                feed_id INTEGER PRIMARY KEY REFERENCES ttrss_feeds(id) ON DELETE CASCADE,
                looked_up_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                found_url TEXT
            )
        ");
        $cache = DiskCache::instance('feed-icons');
        // favicon_last_checked is set by TT-RSS's own lookup, so a new feed
        // gets that first.
        $rows = $pdo->query("SELECT f.id, f.feed_url, f.site_url
            FROM ttrss_feeds f
            LEFT JOIN ttrss_plugin_rhesus_icon_lookups l ON l.feed_id = f.id
            WHERE f.favicon_is_custom IS NOT TRUE
                AND f.favicon_last_checked > '1970-01-02'
                AND (l.looked_up_at IS NULL
                    OR l.looked_up_at < NOW() - INTERVAL '" . self::MISSING_ICON_RETRY_DAYS . " day')
            ORDER BY l.looked_up_at NULLS FIRST, f.id")->fetchAll(PDO::FETCH_ASSOC);

        $done = 0;
        foreach ($rows as $row) {
            if ($done >= self::MISSING_ICON_FEEDS_PER_PASS) break;
            $id = (int)$row['id'];
            if ($cache->exists((string)$id)) continue;
            $done++;

            $site = self::feedSiteUrl($row['site_url'], $row['feed_url']);
            $found = $site !== '' && $this->validateFetchUrl($site) === null
                ? $this->siteIconFinder(10)->find($site) : null;
            if ($found && $cache->put((string)$id, $found['content'])) {
                $pdo->prepare("UPDATE ttrss_feeds SET favicon_avg_color = NULL WHERE id = ?")->execute([$id]);
                Debug::log("Rhesus_Settings: found icon for feed $id at {$found['url']}");
            }
            $pdo->prepare("INSERT INTO ttrss_plugin_rhesus_icon_lookups (feed_id, found_url) VALUES (?, ?)
                ON CONFLICT (feed_id) DO UPDATE SET looked_up_at = CURRENT_TIMESTAMP, found_url = EXCLUDED.found_url")
                ->execute([$id, $found['url'] ?? null]);
        }
    }

    // The page to look for a feed's icon on: its site URL, or the feed URL's
    // home page when the site URL is missing or not http(s).
    public static function feedSiteUrl(?string $site_url, ?string $feed_url): string {
        $site_url = trim((string)$site_url);
        if (Rhesus_SiteIconFinder::origin($site_url)) return $site_url;
        $root = Rhesus_SiteIconFinder::origin(trim((string)$feed_url));
        return $root ? $root . '/' : '';
    }

    private function siteIconFinder(int $timeout = 0): Rhesus_SiteIconFinder {
        $max_size = (int)Config::get(Config::MAX_FAVICON_FILE_SIZE);
        return new Rhesus_SiteIconFinder(
            function (string $url) use ($timeout, $max_size) {
                // Pages can be larger than icons; icons are checked against
                // $max_size by the finder itself.
                $opts = ['url' => $url];
                if ($timeout) $opts['timeout'] = $timeout;
                $content = UrlHelper::fetch($opts);
                return [$content, UrlHelper::$fetch_effective_url ?? $url];
            },
            fn(string $url) => $this->validateFetchUrl($url) === null,
            $max_size
        );
    }

    private function syncFeedIconBackups(): void {
        self::ensureIconBackupSchema();
        $pdo = Db::pdo();
        $cache = DiskCache::instance('feed-icons');

        // Custom icons with no backup yet, or a different one: set through
        // TT-RSS's own UI (which never calls this plugin), or already custom
        // before backups existed.
        $rows = $pdo->query("SELECT f.id, f.owner_uid, f.feed_url, b.sha1,
                b.restored_at > NOW() - INTERVAL '1 hour' AS recently_restored
            FROM ttrss_feeds f
            LEFT JOIN ttrss_plugin_rhesus_feed_icons b
                ON b.owner_uid = f.owner_uid AND b.feed_url = f.feed_url
            WHERE f.favicon_is_custom")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $content = $cache->exists((string)$row['id']) ? $cache->get((string)$row['id']) : null;
            if (!$content || $row['sha1'] === sha1($content)) continue;
            // A feed update that loaded its row just before restoreFeedIcon()
            // still sees it as non-custom and downloads the site's favicon over
            // the restored file. Put the backup back rather than backing up
            // the wrong image.
            if ($row['recently_restored']) {
                $this->restoreFeedIcon((int)$row['id'], (int)$row['owner_uid'], $row['feed_url']);
                continue;
            }
            self::backupFeedIcon((object)$row, $content);
        }

        $rows = $pdo->query("SELECT f.id, f.owner_uid, f.feed_url, f.favicon_is_custom,
                b.feed_id AS backup_feed_id,
                EXISTS (SELECT 1 FROM ttrss_feeds o WHERE o.id = b.feed_id) AS backup_feed_exists
            FROM ttrss_plugin_rhesus_feed_icons b
            JOIN ttrss_feeds f ON f.owner_uid = b.owner_uid AND f.feed_url = b.feed_url")
            ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            if ($row['favicon_is_custom']) {
                // Still flagged custom but the file is gone: the app volume
                // was lost, or the database restored from a dump.
                if (!$cache->exists((string)$id)) {
                    $this->restoreFeedIcon($id, (int)$row['owner_uid'], $row['feed_url']);
                }
            } else if ((int)$row['backup_feed_id'] === $id) {
                // Same feed, no longer custom: reset to the default outside
                // Rhesus (Rhesus's own reset already forgets it).
                self::forgetFeedIcon((int)$row['owner_uid'], $id);
            } else if (!$row['backup_feed_exists']) {
                // The feed it was backed up from is gone and this URL has been
                // subscribed again. (If that feed still exists, this is a
                // deliberate second subscription - leave it alone.)
                $this->restoreFeedIcon($id, (int)$row['owner_uid'], $row['feed_url']);
            }
        }
    }

    // Writes a feed's backed-up icon back and marks it custom. Skipped while
    // the feed is being updated: update_rss_feed() loads the feed's row once,
    // up front, and refreshes the favicon later in the same run unless that
    // row says custom - so restoring mid-update would just get overwritten.
    // Batch updates mark last_update_started before loading, which the
    // FOR UPDATE check below sees; a skipped feed is retried next pass.
    private function restoreFeedIcon(int $feed_id, int $owner_uid, string $feed_url): void {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $sth = $pdo->prepare("SELECT 1 FROM ttrss_feeds WHERE id = ?
                AND NOT (last_update_started > COALESCE(last_updated, '1970-01-01')
                    AND last_update_started > NOW() - INTERVAL '10 minute')
                FOR UPDATE");
            $sth->execute([$feed_id]);
            if (!$sth->fetchColumn()) {
                $pdo->rollBack();
                return;
            }
            $sth = $pdo->prepare("SELECT content FROM ttrss_plugin_rhesus_feed_icons WHERE owner_uid = ? AND feed_url = ?");
            $sth->execute([$owner_uid, $feed_url]);
            $content = base64_decode((string)$sth->fetchColumn(), true);
            if (!$content || !DiskCache::instance('feed-icons')->put((string)$feed_id, $content)) {
                $pdo->rollBack();
                return;
            }
            $pdo->prepare("UPDATE ttrss_feeds SET favicon_is_custom = true, favicon_avg_color = NULL WHERE id = ?")
                ->execute([$feed_id]);
            $pdo->prepare("UPDATE ttrss_plugin_rhesus_feed_icons SET feed_id = ?, restored_at = NOW()
                WHERE owner_uid = ? AND feed_url = ?")
                ->execute([$feed_id, $owner_uid, $feed_url]);
            $pdo->commit();
            Debug::log("Rhesus_Settings: restored custom icon for feed $feed_id");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    // Fetches an image from a URL server-side and sets it as a feed's icon -
    // an alternative to upload_icon.php's file upload, for when you just
    // have a link to an icon rather than a local file. The fetch itself
    // reuses the same SSRF-guarded fetch as previewFeed()/resolveSubscribeUrl()
    // - this endpoint fetches an arbitrary user-supplied URL server-side too,
    // so it needs the same protection.
    // Called via: POST /tt-rss/api/ {"op":"fetchIconFromUrl","sid":"...","feed_id":N,"url":"..."}
    public function fetchIconFromUrl(): array {
        $feed_id = (int)($_REQUEST['feed_id'] ?? 0);
        if (!$feed_id) {
            return [1, ["error" => "MISSING_FEED_ID"]];
        }
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $feed = ORM::for_table('ttrss_feeds')
            ->where(['id' => $feed_id, 'owner_uid' => $uid])
            ->find_one();
        if (!$feed) {
            return [1, ["error" => "FEED_NOT_FOUND"]];
        }

        $url = trim($_REQUEST['url'] ?? '');
        if ($url === '') {
            return [1, ["error" => "MISSING_URL"]];
        }
        if ($err = $this->validateFetchUrl($url)) {
            return [1, ["error" => $err]];
        }

        $content = UrlHelper::fetch(['url' => $url]);
        if (!$content) {
            return [1, ["error" => "FETCH_FAILED", "message" => truncate_string(clean(UrlHelper::$fetch_last_error), 250, '…')]];
        }

        // A web page rather than an image: use that site's icon
        if (!Rhesus_SiteIconFinder::isAllowedImage($content) && preg_match('/<html|<head|<!doctype html/i', substr($content, 0, 4096))) {
            $found = $this->siteIconFinder()->find($url);
            if (!$found) {
                return [1, ["error" => "NO_ICON_FOUND"]];
            }
            $content = $found['content'];
        }

        $result = self::saveFeedIcon($feed, $content);
        if ($result['error']) {
            return [1, $result];
        }

        return [0, ["status" => "OK"]];
    }

    // Finds the favicon of a feed's site (see site_icon_finder.php) and sets
    // it as the feed's icon. url is optional: the page to look on, default
    // the feed's site URL (or its feed URL's home page).
    // Called via: POST /tt-rss/api/ {"op":"findSiteIcon","sid":"...","feed_id":N,"url":"..."}
    public function findSiteIcon(): array {
        $feed_id = (int)($_REQUEST['feed_id'] ?? 0);
        if (!$feed_id) {
            return [1, ["error" => "MISSING_FEED_ID"]];
        }
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $feed = ORM::for_table('ttrss_feeds')
            ->where(['id' => $feed_id, 'owner_uid' => $uid])
            ->find_one();
        if (!$feed) {
            return [1, ["error" => "FEED_NOT_FOUND"]];
        }

        $url = trim($_REQUEST['url'] ?? '') ?: self::feedSiteUrl($feed->site_url, $feed->feed_url);
        if ($url === '') {
            return [1, ["error" => "MISSING_URL"]];
        }
        if ($err = $this->validateFetchUrl($url)) {
            return [1, ["error" => $err]];
        }

        $found = $this->siteIconFinder()->find($url);
        if (!$found) {
            return [1, ["error" => "NO_ICON_FOUND"]];
        }
        $result = self::saveFeedIcon($feed, $found['content']);
        if ($result['error']) {
            return [1, $result];
        }
        return [0, ["status" => "OK", "icon_url" => $found['url']]];
    }

    // Imports an OPML file supplied as a string.
    // Called via: POST /tt-rss/api/ {"op":"importOpml","sid":"...","content":"<?xml ..."}
    public function importOpml(): array {
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }
        $content = $_REQUEST['content'] ?? '';
        if ($content === '') {
            return [1, ["error" => "MISSING_CONTENT"]];
        }
        $tmp = tempnam(sys_get_temp_dir(), 'rhesus_opml_');
        if ($tmp === false || file_put_contents($tmp, $content) === false) {
            return [1, ["error" => "TEMP_FILE_ERROR"]];
        }
        $opml = new OPML($_REQUEST);
        ob_start();
        $result = $opml->opml_import($uid, $tmp);
        ob_end_clean();
        unlink($tmp);
        if ($result) {
            return [0, ["status" => "OK"]];
        }
        return [1, ["error" => "IMPORT_FAILED"]];
    }

    // Fetches the full HTML of an article's source URL and returns the body content.
    // Called via: POST /tt-rss/api/ {"op":"fetchFullContent","sid":"...","article_id":N}
    public function fetchFullContent(): array {
        $article_id = (int)($_REQUEST['article_id'] ?? 0);
        if (!$article_id) {
            return [1, ["error" => "MISSING_ARTICLE_ID"]];
        }
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }

        $sth = Db::pdo()->prepare(
            "SELECT ttrss_entries.link
             FROM ttrss_entries
             JOIN ttrss_user_entries ON ttrss_entries.id = ttrss_user_entries.ref_id
             WHERE ttrss_user_entries.ref_id = ? AND ttrss_user_entries.owner_uid = ?
             LIMIT 1"
        );
        $sth->execute([$article_id, $uid]);
        $row = $sth->fetch();

        if (!$row || empty($row['link'])) {
            return [1, ["error" => "ARTICLE_NOT_FOUND"]];
        }

        $url = $row['link'];
        $html = UrlHelper::fetch(['url' => $url]);

        if (!$html) {
            return [1, ["error" => "FETCH_FAILED", "message" => truncate_string(clean(UrlHelper::$fetch_last_error), 250, '…')]];
        }

        return [0, ["content" => $html, "url" => $url]];
    }

    // Forces a full re-fetch and re-ingest of the feed this article belongs
    // to, bypassing two things that would otherwise make this a no-op:
    // TT-RSS's content-hash short-circuit (RSSUtils::update_rss_feed()
    // normally skips HOOK_ARTICLE_FILTER entirely - and leaves the stored
    // row untouched - when the feed's raw item content hash hasn't changed
    // since last fetch) and HTTP conditional-GET caching (which could
    // otherwise return an empty 304 body). Both are opt-out via the same
    // force_rehash/force_refetch request flags TT-RSS's own "Force refetch/
    // Force rehash" debug feed options use. This lets already-stored
    // articles pick up fixes to import-time content processing (ours or
    // any other plugin's) that would otherwise only apply to articles
    // fetched from now on - the render-time fix in hook_render_article_api()
    // above doesn't need this, but not every fix is implemented there.
    // Called via: POST /tt-rss/api/ {"op":"refetchArticle","sid":"...","article_id":N}
    public function refetchArticle(): array {
        $article_id = (int)($_REQUEST['article_id'] ?? 0);
        if (!$article_id) {
            return [1, ["error" => "MISSING_ARTICLE_ID"]];
        }
        $uid = $_SESSION['uid'] ?? null;
        if ($uid === null) {
            return [1, ["error" => "NOT_LOGGED_IN"]];
        }

        $sth = Db::pdo()->prepare(
            "SELECT ttrss_user_entries.feed_id, ttrss_entries.content_hash
             FROM ttrss_user_entries
             JOIN ttrss_entries ON ttrss_entries.id = ttrss_user_entries.ref_id
             WHERE ttrss_user_entries.ref_id = ? AND ttrss_user_entries.owner_uid = ?
             LIMIT 1"
        );
        $sth->execute([$article_id, $uid]);
        $row = $sth->fetch();

        if (!$row || !$row['feed_id']) {
            return [1, ["error" => "ARTICLE_NOT_FOUND"]];
        }

        $feed_id = (int)$row['feed_id'];
        $hash_before = $row['content_hash'];

        $prev_force_rehash = $_REQUEST['force_rehash'] ?? null;
        $prev_force_refetch = $_REQUEST['force_refetch'] ?? null;
        $_REQUEST['force_rehash'] = true;
        $_REQUEST['force_refetch'] = true;

        try {
            $ok = RSSUtils::update_rss_feed($feed_id);
        } finally {
            if ($prev_force_rehash === null) {
                unset($_REQUEST['force_rehash']);
            } else {
                $_REQUEST['force_rehash'] = $prev_force_rehash;
            }
            if ($prev_force_refetch === null) {
                unset($_REQUEST['force_refetch']);
            } else {
                $_REQUEST['force_refetch'] = $prev_force_refetch;
            }
        }

        if (!$ok) {
            return [1, ["error" => "FETCH_FAILED"]];
        }

        $sth = Db::pdo()->prepare("SELECT content_hash FROM ttrss_entries WHERE id = ?");
        $sth->execute([$article_id]);
        $hash_after = $sth->fetchColumn();

        return [0, [
            "success" => true,
            "changed" => $hash_after !== $hash_before,
        ]];
    }

    // Exact hostnames (comma-separated, e.g. "centre.example.ts.net,nas.lan")
    // exempted from the non-standard-port and private/reserved-IP checks
    // below. Server-operator config only, via RHESUS_TRUSTED_URL_HOSTS in
    // .env - never hardcoded here, since what counts as "trusted" is
    // specific to each deployment. Exact match only (not a domain suffix):
    // e.g. trusting centre.example.ts.net doesn't also trust other devices
    // on the same tailnet. Empty/unset by default, so this is opt-in and
    // changes nothing unless explicitly configured.
    private function trustedUrlHosts(): array {
        $raw = getenv('RHESUS_TRUSTED_URL_HOSTS') ?: '';
        $hosts = [];
        foreach (explode(',', $raw) as $h) {
            $h = strtolower(trim($h));
            if ($h !== '') $hosts[] = $h;
        }
        return $hosts;
    }

    private function hostIsTrustedUrlHost(string $host): bool {
        return in_array(strtolower($host), $this->trustedUrlHosts(), true);
    }

    // resolveSubscribeUrl() fetches url and, if HTML with one autodiscovery
    // feed link, returns the discovered feed URL; with several, it returns
    // them as choices for the user to pick from.
    // Works around a TT-RSS bug where subscribeToFeed returns code 6 because it
    // fails to re-fetch content after extracting the autodiscovered feed URL.
    // Blocks anything other than plain http(s) on standard ports, and any
    // hostname resolving to a private/reserved IP (SSRF protection), unless
    // the hostname is an operator-configured trusted host (see
    // trustedUrlHosts() above) - resolveSubscribeUrl(), previewFeed(), and
    // fetchIconFromUrl() all fetch a user-supplied URL server-side, so all
    // three need this.
    private function validateFetchUrl(string $url): ?string {
        $parsed = parse_url($url);
        $scheme = strtolower($parsed['scheme'] ?? '');
        if ($scheme !== 'http' && $scheme !== 'https') {
            return "INVALID_URL";
        }
        $host = $parsed['host'] ?? '';

        if ($this->hostIsTrustedUrlHost($host)) {
            return null;
        }

        $port = isset($parsed['port']) ? (int)$parsed['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port !== 80 && $port !== 443) {
            return "INVALID_URL";
        }
        $ip = gethostbyname($host);
        if (filter_var($ip, FILTER_VALIDATE_IP) &&
            !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return "INVALID_URL";
        }
        return null;
    }

    public function previewFeed(): array {
        $url = trim($_REQUEST['url'] ?? '');
        if ($url === '') return [1, ["error" => "MISSING_URL"]];
        if (($_SESSION['uid'] ?? null) === null) return [1, ["error" => "NOT_LOGGED_IN"]];

        if ($err = $this->validateFetchUrl($url)) return [1, ["error" => $err]];

        $contents = UrlHelper::fetch(['url' => $url]);
        if (empty($contents)) {
            return [1, ["error" => "FETCH_FAILED", "message" => truncate_string(clean(UrlHelper::$fetch_last_error), 250, '…')]];
        }

        $fp = new FeedParser($contents);
        // get_type() alone (as native subscribe uses) only validates the feed
        // is recognizable - it doesn't populate items/title/link. init() is
        // what actually parses the document into FeedItem objects.
        if (!$fp->init()) {
            $msg = $fp->error() ?: $contents;
            return [1, ["error" => "PARSE_FAILED", "message" => truncate_string(clean($msg), 250, '…')]];
        }

        $items = [];
        foreach (array_slice($fp->get_items(), 0, 20) as $item) {
            $items[] = [
                "title" => $item->get_title(),
                "link" => $item->get_link(),
                "date" => $item->get_date() ?: null,
                "description" => truncate_string(strip_tags($item->get_description()), 200),
            ];
        }

        return [0, [
            "title" => $fp->get_title(),
            "link" => $fp->get_link(),
            "items" => $items,
        ]];
    }

    public function resolveSubscribeUrl(): array {
        $url = trim($_REQUEST['url'] ?? '');
        if ($url === '') return [1, ["error" => "MISSING_URL"]];
        if (($_SESSION['uid'] ?? null) === null) return [1, ["error" => "NOT_LOGGED_IN"]];

        if ($err = $this->validateFetchUrl($url)) return [1, ["error" => $err]];

        $contents = UrlHelper::fetch(['url' => $url]);

        if ($contents) {
            $ct = UrlHelper::$fetch_last_content_type ?? '';
            if (str_contains($ct, 'html')) {
                $links = $this->extractFeedLinks($url, $contents);
                if ($links) {
                    $candidates = array_keys($links);
                    if (count($candidates) === 1) return [0, ["url" => $candidates[0], "discovered" => true]];

                    // Several feeds: describe each so the user can pick one,
                    // dropping candidates that aren't feeds and ones that
                    // repeat an earlier feed's items.
                    $choices = [];
                    $seen_first_items = [];
                    foreach ($candidates as $candidate) {
                        $info = $this->describeFeed($candidate);
                        if (!$info) continue;
                        if ($info["first_link"] !== '') {
                            if (isset($seen_first_items[$info["first_link"]])) continue;
                            $seen_first_items[$info["first_link"]] = true;
                        }
                        $choices[] = [
                            "url" => $candidate,
                            "title" => $info["title"] ?: ($links[$candidate] ?? ''),
                            "sample" => $info["sample"],
                        ];
                    }
                    if (count($choices) === 1) return [0, ["url" => $choices[0]["url"], "discovered" => true]];
                    if (count($choices) > 1) return [0, ["choices" => $choices, "discovered" => true]];
                    // None parsed: hand the first one on so the preview shows why.
                    return [0, ["url" => $candidates[0], "discovered" => true]];
                }
            } elseif (str_contains($ct, 'rss') || str_contains($ct, 'atom') || str_contains($ct, 'xml')) {
                return [0, ["url" => $url, "discovered" => false]];
            }
        }

        // Homepage fetch failed or had no discoverable feed links.
        // Try common feed path patterns before giving up.
        $parsed_base = parse_url($url);
        $origin = $parsed_base['scheme'] . '://' . $parsed_base['host'];
        $candidates = [
            $origin . '/feed/',
            $origin . '/rss/',
            $origin . '/atom.xml',
            $origin . '/feed.xml',
            $origin . '/rss.xml',
        ];
        foreach ($candidates as $candidate) {
            $probe = UrlHelper::fetch(['url' => $candidate]);
            if ($probe) {
                $ct = UrlHelper::$fetch_last_content_type ?? '';
                if (str_contains($ct, 'rss') || str_contains($ct, 'atom') || str_contains($ct, 'xml')) {
                    return [0, ["url" => $candidate, "discovered" => true]];
                }
            }
        }

        return [0, ["url" => $url, "discovered" => false]];
    }

    // Feed links a page advertises, as [url => title], in page order.
    private function extractFeedLinks(string $baseUrl, string $html): array {
        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new DOMXPath($dom);
        $links = $xpath->query('//link[@rel="alternate"]');
        $feeds = [];
        foreach ($links as $link) {
            $type = $link->getAttribute('type');
            $href = $link->getAttribute('href');
            if (!$href || (!str_contains($type, 'rss') && !str_contains($type, 'atom'))) continue;
            if (!str_starts_with($href, 'http')) {
                $parsed = parse_url($baseUrl);
                $href = str_starts_with($href, '/')
                    ? $parsed['scheme'] . '://' . $parsed['host'] . $href
                    : rtrim($baseUrl, '/') . '/' . $href;
            }
            if (!isset($feeds[$href])) $feeds[$href] = trim($link->getAttribute('title'));
        }
        return $feeds;
    }

    // Fetches and parses a candidate feed for the picker: its title, its
    // newest item's title (the sample - feeds of one site often share a
    // title) and link. Null if it can't be fetched or isn't a feed.
    private function describeFeed(string $url): ?array {
        if ($this->validateFetchUrl($url)) return null;
        $contents = UrlHelper::fetch(['url' => $url]);
        if (!$contents) return null;
        $fp = new FeedParser($contents);
        if (!$fp->init()) return null;
        $first = $fp->get_items()[0] ?? null;
        return [
            "title" => trim((string)$fp->get_title()),
            "sample" => $first ? trim(strip_tags((string)$first->get_title())) : '',
            "first_link" => $first ? (string)$first->get_link() : '',
        ];
    }

    private function default_settings(): array {
        return [
            "theme"                   => "dark",
            "sort_order"              => "newest",
            "sidebar_collapsed"       => false,
            "show_thumbnails"         => true,
            "show_excerpt"            => true,
            "excerpt_lines"           => 2,
            "mark_on_scroll"          => true,
            "swipe_right_action"      => "none",
            "swipe_left_action"       => "none",
            "long_press_title"        => "copy_markdown",
            "font_size"               => 14,
            "font_family"             => "system",
            "date_sort"               => "retrieval",
            "load_on_startup"         => false,
            "poll_interval"           => 0,
        ];
    }
}

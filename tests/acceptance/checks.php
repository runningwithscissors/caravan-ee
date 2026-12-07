<?php
/**
 * Acceptance helpers, one subcommand each, so the shell script never has to pass quoted
 * PHP through `ddev exec`. Runs inside the web container.
 *
 *   php checks.php checksums
 *   php checks.php variants <bundle.zip> <dir>        tamper / v2 / v11 / img copies
 *   php checks.php clash <bundle.zip> <dir>           a copy whose WordPress names clash in EE
 *   php checks.php nonlatin <bundle.zip> <dir>         a copy with Japanese slugs and ?p= style links
 *   php checks.php plugins <bundle.zip> <dir>          a format 1.2 copy with WooCommerce, Polylang, events, Redirection
 *   php checks.php status <url_title>
 *   php checks.php plan-names <plan.json>
 *   php checks.php builder-clean <in.html> [builder]   cleaned HTML on stdout
 *   php checks.php inventory <a.html> <b.html>         "same" when text, images, links, embeds match
 *   php checks.php old-links <host>                    distinct hrefs to <host> left in RTE fields
 *   php checks.php plan-set <plan.json> <dotted.key> <json value>
 *   php checks.php page-uri <entry_id>                 the entry's Structure URI (site_pages)
 *   php checks.php structure-vs-menu <bundle.zip> <source:id> <source_site>
 *                                                       Structure tree vs a menu's pages (order, nesting)
 *   php checks.php plan-title <plan.json> <post_type>=<title>
 *   php checks.php plan-summary <plan.json>
 *   php checks.php sha <bundle.zip> <uploads dir>
 *   php checks.php content <dump.json>
 *   php checks.php redirects-expected <bundle.zip>
 *   php checks.php plan-members <plan.json> <strategy>
 *   php checks.php same <a> <b>
 *   php checks.php table-exists <table>
 *   php checks.php plan-get <plan.json> <dotted.key>…        values, space-separated (JSON for non-scalars)
 *   php checks.php plan-channel-set <plan.json> <post_type> <key> <json value>
 *   php checks.php caravan-pages                          Structure URI of every open entry Caravan imported
 *   php checks.php route-urls <channel> <prefix>          /<prefix>/<url_title> of the channel's open entries
 */

[$cmd, $a, $b] = array_pad(array_slice($argv, 1), 3, null);
$db = fn () => new mysqli('db', 'db', 'db', 'db');
$unzip = function (string $zip, string $file): string {
    $z = new ZipArchive();
    $z->open($zip);
    $s = (string) $z->getFromName($file);
    $z->close();

    return $s;
};

switch ($cmd) {
    case 'checksums':
        $m = $db();
        // Logs and caches EE (and the Structure add-on on this site, which records a history
        // row for every entry deletion) keep for themselves: not imported content.
        $skip = '/^exp_(caravan_|sessions|security_hashes|cp_log|throttle|remember_me|online_users|developer_log|update_log|captcha|email_console_cache|structure_nav_history)/';
        $t = array_filter(array_column($m->query('SHOW TABLES')->fetch_all(), 0), fn ($x) => ! preg_match($skip, $x));
        foreach ($m->query('CHECKSUM TABLE ' . implode(',', $t))->fetch_all() as $r) {
            echo $r[0], ' ', $r[1], "\n";
        }
        break;

    case 'variants':
        foreach (['tamper', 'v2', 'v11', 'img'] as $v) {
            @mkdir("$b/$v", 0777, true);
            $z = new ZipArchive();
            $z->open($a);
            $z->extractTo("$b/$v");
            $z->close();
        }
        file_put_contents("$b/tamper/content/post.ndjson", 'x', FILE_APPEND);
        $m = json_decode(file_get_contents("$b/v2/manifest.json"), true);
        $m['format_version'] = '2.0';
        file_put_contents("$b/v2/manifest.json", json_encode($m));
        $m = json_decode(file_get_contents("$b/v11/manifest.json"), true);
        $m['format_version'] = '1.1';
        $m['added_in_1_1'] = true;
        foreach (array_keys($m['files']) as $f) {
            if (! str_ends_with($f, '.ndjson')) {
                continue;
            }
            $out = '';
            foreach (file("$b/v11/$f") as $l) {
                $r = json_decode($l, true);
                $r['added_in_1_1'] = ['unknown' => true];
                $out .= json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            }
            file_put_contents("$b/v11/$f", $out);
            $m['files'][$f] = 'sha256:' . hash_file('sha256', "$b/v11/$f");
        }
        file_put_contents("$b/v11/manifest.json", json_encode($m));
        // img: term images (format 1.2 from WordPress 0.6.0). Boston gets the first file; Northeast
        // one that is not in the bundle.
        $m = json_decode(file_get_contents("$b/img/manifest.json"), true);
        $media = json_decode(strtok(file_get_contents("$b/img/media.ndjson"), "\n"), true);
        $out = '';
        foreach (file("$b/img/terms.ndjson") as $l) {
            $r = json_decode($l, true);
            $r['image'] = ['Boston' => (int) $media['id'], 'Northeast' => 999999][$r['name']] ?? null;
            $out .= json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
        file_put_contents("$b/img/terms.ndjson", $out);
        $m['files']['terms.ndjson'] = 'sha256:' . hash_file('sha256', "$b/img/terms.ndjson");
        file_put_contents("$b/img/manifest.json", json_encode($m));
        file_put_contents("$b/img-media-id", (string) $media['id']);
        // builder: two pages built with Elementor (the real pages in fixtures/builder), one image
        // pointed at a file in the bundle and one link at an imported page.
        @mkdir("$b/builder", 0777, true);
        $z = new ZipArchive();
        $z->open($a);
        $z->extractTo("$b/builder");
        $z->close();
        $m = json_decode(file_get_contents("$b/builder/manifest.json"), true);
        $fx = __DIR__ . '/../fixtures/builder';
        $home = (string) preg_replace('/src="[^"]*element_0-820x1024\.webp"/', 'src="' . $media['url'] . '"', file_get_contents("$fx/elementor-home.html"), 1);
        $home = str_replace('href="/content"', 'href="https://wordpress-test.ddev.site/sample-page/"', $home);
        $pages = ['lorem-ipsum' => $home, 'page-with-comments-disabled' => file_get_contents("$fx/elementor-contact.html")];
        $out = '';
        foreach (file("$b/builder/content/page.ndjson") as $l) {
            $r = json_decode($l, true);
            if (isset($pages[$r['slug']])) {
                $r['content']['format'] = 'builder:elementor';
                $r['content']['rendered'] = $pages[$r['slug']];
            }
            $out .= json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
        file_put_contents("$b/builder/content/page.ndjson", $out);
        $m['files']['content/page.ndjson'] = 'sha256:' . hash_file('sha256', "$b/builder/content/page.ndjson");
        file_put_contents("$b/builder/manifest.json", json_encode($m));
        echo "ok\n";
        break;

    case 'clash':
        // What a real site did (Hostinger + Elementor + Meta Box): labels repeat, a custom post
        // type is labelled "Posts", and plugins register post types that are not content.
        // Its own source site, so it shares nothing with the fixture's identity map.
        $d = "$b/clash";
        @mkdir($d, 0777, true);
        $z = new ZipArchive();
        $z->open($a);
        $z->extractTo($d);
        $z->close();
        $m = json_decode(file_get_contents("$d/manifest.json"), true);
        $m['site']['url'] = $m['site']['home'] = 'https://clash-test.example';
        $schema = json_decode(file_get_contents("$d/schema.json"), true);
        foreach ($schema['post_types'] as &$pt) {
            if ($pt['name'] === 'service') {
                $pt['label'] = 'Posts';
            }
        }
        unset($pt);
        foreach ($schema['taxonomies'] as &$tax) {
            if ($tax['name'] === 'service_area') {
                $tax['label'] = 'Categories';
            }
        }
        unset($tax);
        $schema['post_types'][] = ['name' => 'elementor_library', 'label' => 'My Templates', 'singular_label' => 'Template', 'hierarchical' => false, 'public' => true, 'has_archive' => false, 'rewrite_slug' => null, 'count_by_status' => []];
        $schema['post_types'][] = ['name' => 'acme_log', 'label' => 'Logs', 'singular_label' => 'Log', 'hierarchical' => false, 'public' => false, 'has_archive' => false, 'rewrite_slug' => null, 'count_by_status' => []];
        $schema['taxonomies'][] = ['name' => 'elementor_library_category', 'label' => 'Categories', 'hierarchical' => true, 'public' => false, 'rewrite_slug' => null, 'object_types' => ['elementor_library'], 'count' => 0];
        file_put_contents("$d/schema.json", json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        foreach (['elementor_library', 'acme_log'] as $type) {
            file_put_contents("$d/content/{$type}.ndjson", '');
            $m['files']["content/{$type}.ndjson"] = 'sha256:' . hash_file('sha256', "$d/content/{$type}.ndjson");
            $m['counts']['content'][$type] = 0;
        }
        $m['files']['schema.json'] = 'sha256:' . hash_file('sha256', "$d/schema.json");
        file_put_contents("$d/manifest.json", json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        echo "ok\n";
        break;

    case 'nonlatin':
        // Post 1 and category 2 get Japanese slugs; post 1 links to WordPress's query addresses and
        // to content type archives (pages, which live in Structure, are given one at /all-pages/).
        $d = "$b/nonlatin";
        @mkdir($d, 0777, true);
        $z = new ZipArchive();
        $z->open($a);
        $z->extractTo($d);
        $z->close();
        $m = json_decode(file_get_contents("$d/manifest.json"), true);
        $site = $m['site']['url'];
        $edit = function (string $f, callable $fn) use ($d, &$m) {
            $out = '';
            foreach (file("$d/$f") as $l) {
                $out .= json_encode($fn(json_decode($l, true)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            }
            file_put_contents("$d/$f", $out);
            $m['files'][$f] = 'sha256:' . hash_file('sha256', "$d/$f");
        };
        $schema = json_decode(file_get_contents("$d/schema.json"), true);
        foreach ($schema['post_types'] as &$pt) {
            if ($pt['name'] === 'page') {
                $pt['has_archive'] = 'all-pages';
            }
        }
        unset($pt);
        file_put_contents("$d/schema.json", json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $m['files']['schema.json'] = 'sha256:' . hash_file('sha256', "$d/schema.json");
        $jp = strtolower(rawurlencode('日本語'));
        $other = 0;
        $edit('content/post.ndjson', function ($r) use (&$other) {
            $other = $other ?: ($r['id'] !== 1 && $r['status'] === 'publish' && ! $r['password_protected'] ? (int) $r['id'] : 0);

            return $r;
        });
        $edit('content/post.ndjson', function ($r) use ($jp, $site, $other) {
            if ($r['id'] === 1) {
                $r['slug'] = $jp;
                $r['permalink'] = "$site/uncategorized/$jp/";
                $html = '';
                foreach (["?p=$other", '?cat=1', '?p=999999', '?utm_source=x', "?p=$other&#038;utm_source=y", 'services/', 'all-pages/'] as $q) {
                    $html .= "<p><a href=\"$site/$q\">link</a></p>\n";
                }
                $r['content'] = ['raw' => $html, 'rendered' => $html, 'format' => 'classic'] + $r['content'];
            }

            return $r;
        });
        $edit('terms.ndjson', function ($r) use ($jp, $site) {
            if ($r['id'] === 2 && $r['taxonomy'] === 'category') {
                $r['slug'] = $jp;
                $r['link'] = "$site/category/$jp/";
            }

            return $r;
        });
        file_put_contents("$d/manifest.json", json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        echo "$other\n";
        break;

    case 'trial3':
        // A site with plain permalinks, a code block, a photo named .JPG (its sizes are .jpg), two
        // pages with one slug under different parents, and "R&amp;D" as a category name.
        $d = "$b/trial3";
        @mkdir($d, 0777, true);
        $z = new ZipArchive();
        $z->open($a);
        $z->extractTo($d);
        $z->close();
        $m = json_decode(file_get_contents("$d/manifest.json"), true);
        $site = $m['site']['url'];
        $edit = function (string $f, callable $fn) use ($d, &$m) {
            $out = '';
            foreach (file("$d/$f") as $l) {
                $out .= json_encode($fn(json_decode($l, true)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            }
            file_put_contents("$d/$f", $out);
            $m['files'][$f] = 'sha256:' . hash_file('sha256', "$d/$f");
        };
        $m['site']['permalink_structure'] = '';
        $edit('terms.ndjson', function ($r) use ($site) {
            $q = $r['taxonomy'] === 'category' ? "cat={$r['id']}" : ($r['taxonomy'] === 'post_tag' ? "tag={$r['slug']}" : "{$r['taxonomy']}={$r['slug']}");
            $r['link'] = "$site/?$q";
            if ($r['taxonomy'] === 'category' && $r['id'] === 2) {
                $r['name'] = 'R&amp;D &lt;x&gt;';
            }

            return $r;
        });
        $edit('media.ndjson', function ($r) {
            if ($r['id'] === 611) {
                $r['url'] = str_replace('canola2.jpg', 'canola2.JPG', $r['url']);
                $r['relative_path'] = '2008/06/canola2.JPG';
            }

            return $r;
        });
        $edit('content/page.ndjson', function ($r) use ($site) {
            $r['permalink'] = "$site/?page_id={$r['id']}";
            if ($r['id'] === 156) {
                $r['slug'] = 'page-a';
            }

            return $r;
        });
        $edit('content/post.ndjson', function ($r) use ($site) {
            $r['permalink'] = "$site/?p={$r['id']}";
            if ($r['id'] === 1) {
                $html = "<pre class=\"wp-block-code\"><code>one</code></pre><p>AFTER</p><pre><code>two</code></pre><p><img src=\"$site/wp-content/uploads/2008/06/canola2-300x225.jpg\"></p><p><a href=\"$site/?cat=2\">link</a></p>";
                $r['content'] = ['raw' => $html, 'rendered' => $html, 'format' => 'classic'] + $r['content'];
            }

            return $r;
        });
        file_put_contents("$d/manifest.json", json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        break;

    case 'plugins':
        // Format 1.2 with plugin data: a WooCommerce cart page, Polylang's language taxonomy
        // (labelled "Tags"), an event from The Events Calendar listed at /events/, and two
        // Redirection rules (one plain, one a pattern).
        $d = "$b/plugins";
        @mkdir($d, 0777, true);
        $z = new ZipArchive();
        $z->open($a);
        $z->extractTo($d);
        $z->close();
        $m = json_decode(file_get_contents("$d/manifest.json"), true);
        $site = $m['site']['url'];
        $j = fn ($r) => json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        $m['format_version'] = '1.2';
        $m['site']['woocommerce_pages'] = ['shop' => 0, 'cart' => 735, 'checkout' => 0, 'myaccount' => 0];
        $m['detected']['multilingual'] = 'polylang';
        $sc = json_decode(file_get_contents("$d/schema.json"), true);
        $sc['taxonomies'][] = ['name' => 'language', 'label' => 'Tags', 'hierarchical' => false, 'public' => false, 'rewrite_slug' => null, 'object_types' => ['post', 'page'], 'count' => 1];
        foreach ($sc['post_types'] as $pt) {
            if ($pt['name'] === 'post') {
                $sc['post_types'][] = ['name' => 'tribe_events', 'label' => 'Events', 'singular_label' => 'Event', 'hierarchical' => false, 'public' => true, 'has_archive' => true, 'rewrite_slug' => 'event', 'archive_link' => "$site/events/", 'taxonomies' => []] + $pt;
                $sc['post_types'][] = ['name' => 'tribe_venue', 'label' => 'Venues', 'singular_label' => 'Venue', 'hierarchical' => false, 'public' => false, 'has_archive' => false, 'rewrite_slug' => 'venue', 'archive_link' => null, 'taxonomies' => []] + $pt;
            }
        }
        file_put_contents("$d/schema.json", json_encode($sc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        file_put_contents("$d/terms.ndjson", $j(['id' => 9001, 'taxonomy' => 'language', 'name' => 'English', 'slug' => 'en', 'description' => '', 'parent' => 0, 'count' => 1, 'link' => null, 'meta' => []]), FILE_APPEND);
        $post = json_decode(strtok(file_get_contents("$d/content/post.ndjson"), "\n"), true);
        $html = '<p>EVENTBODY</p>';
        $event = ['id' => 9100, 'type' => 'tribe_events', 'slug' => 'ink-workshop', 'title' => 'Ink workshop', 'status' => 'publish', 'parent' => 0, 'permalink' => "$site/event/ink-workshop/", 'permalink_is_final' => true, 'old_slugs' => [], 'terms' => (object) [], 'fields' => (object) [], 'seo' => null, 'featured_media' => null, 'excerpt' => '', 'comment_status' => 'closed', 'password_protected' => false, 'template' => null, 'sticky' => false,
            'content' => ['raw' => $html, 'rendered' => $html, 'format' => 'classic', 'render_error' => null, 'blocks_used' => [], 'shortcodes_used' => [], 'embeds' => []],
            'meta_other' => ['_EventStartDateUTC' => ['2027-03-06 00:00:00'], '_EventEndDateUTC' => ['2027-03-06 02:00:00'], '_EventTimezone' => ['America/Chicago'], '_EventCost' => ['15'], '_EventVenueID' => ['9101']]] + $post;
        file_put_contents("$d/content/tribe_events.ndjson", $j($event));
        $venue = ['id' => 9101, 'type' => 'tribe_venue', 'slug' => 'town-hall', 'title' => 'Town Hall', 'permalink' => "$site/venue/town-hall/",
            'content' => ['raw' => '', 'rendered' => '', 'format' => 'classic', 'render_error' => null, 'blocks_used' => [], 'shortcodes_used' => [], 'embeds' => []],
            'meta_other' => ['_VenueCity' => ['Sampletown']]] + $event;
        file_put_contents("$d/content/tribe_venue.ndjson", $j($venue));
        file_put_contents("$d/redirects.ndjson",
            $j(['id' => 1, 'source' => 'redirection', 'url' => '/old-sample', 'match_type' => 'url', 'regex' => false, 'action_type' => 'url', 'code' => 301, 'target' => '/sample-page/', 'enabled' => true, 'group' => 'Redirections', 'title' => ''])
            . $j(['id' => 2, 'source' => 'redirection', 'url' => '/old-pattern/(.*)', 'match_type' => 'url', 'regex' => true, 'action_type' => 'url', 'code' => 301, 'target' => '/blog/$1', 'enabled' => true, 'group' => 'Redirections', 'title' => '']));
        $m['counts']['content']['tribe_events'] = 1;
        $m['counts']['content']['tribe_venue'] = 1;
        $m['counts']['terms']++;
        $m['counts']['redirects'] = 2;
        foreach (['schema.json', 'terms.ndjson', 'content/tribe_events.ndjson', 'content/tribe_venue.ndjson', 'redirects.ndjson'] as $f) {
            $m['files'][$f] = 'sha256:' . hash_file('sha256', "$d/$f");
        }
        file_put_contents("$d/manifest.json", json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        break;

    case 'rehost':
        // The same bundle as another site's: every URL on https://other.example.
        $d = "$b/rehost";
        @mkdir($d, 0777, true);
        $z = new ZipArchive();
        $z->open($a);
        $z->extractTo($d);
        $z->close();
        $m = json_decode(file_get_contents("$d/manifest.json"), true);
        $site = $m['site']['url'];
        foreach (array_keys($m['files']) as $f) {
            file_put_contents("$d/$f", str_replace($site, 'https://other.example', file_get_contents("$d/$f")));
            $m['files'][$f] = 'sha256:' . hash_file('sha256', "$d/$f");
        }
        file_put_contents("$d/manifest.json", str_replace($site, 'https://other.example', json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        break;

    case 'dead-uris':
        // Structure/Pages addresses whose entry no longer exists.
        $m = $db();
        $pages = unserialize(base64_decode($m->query('SELECT site_pages FROM exp_sites WHERE site_id = 1')->fetch_row()[0])) ?: [];
        $live = array_flip(array_column($m->query('SELECT entry_id FROM exp_channel_titles')->fetch_all(), 0));
        echo count(array_diff_key($pages[1]['uris'] ?? [], $live)), "\n";
        break;

    case 'status':
        $r = $db()->query("SELECT status FROM exp_channel_titles WHERE url_title = '" . addslashes($a) . "'")->fetch_row();
        echo $r[0] ?? 'missing', "\n";
        break;

    case 'plan-names':
        // channels: type=Title (or off); category groups: taxonomy=Name (or off); field groups: titles
        $p = json_decode(file_get_contents($a), true);
        echo 'channels: ', implode(' ', array_map(fn ($c) => $c['post_type'] . '=' . ($c['import'] ? $c['title'] : 'off'), $p['channels'])), '; ';
        echo 'category groups: ', implode(' ', array_map(fn ($g) => $g['taxonomy'] . '=' . ($g['import'] ? $g['name'] : 'off'), $p['category_groups'])), '; ';
        echo 'field groups: ', implode(' | ', array_map(fn ($g) => $g['title'], $p['field_groups'])), "\n";
        break;

    case 'plan-title':
        // plan-title <plan.json> <post_type>=<title>
        [$type, $title] = explode('=', $b, 2);
        $p = json_decode(file_get_contents($a), true);
        foreach ($p['channels'] as &$c) {
            if ($c['post_type'] === $type) {
                $c['title'] = $title;
            }
        }
        unset($c);
        file_put_contents($a, json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        echo "ok\n";
        break;

    case 'builder-clean':
        require_once __DIR__ . '/../../Import/BuilderHtml.php';
        $r = \BisonDigital\Caravan\Import\BuilderHtml::clean(file_get_contents($a), $b ?: 'elementor');
        echo $r['html'];
        fwrite(STDERR, json_encode($r['stats']) . "\n");
        break;

    case 'inventory':
        // Everything a reader sees or follows: text (whitespace collapsed), images, links, embeds,
        // forms. Script/style/template text and decorative (aria-hidden) icons do not count.
        $inv = function (string $file): array {
            $d = new DOMDocument();
            libxml_use_internal_errors(true);
            $d->loadHTML('<?xml encoding="UTF-8"><div>' . file_get_contents($file) . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            $x = new DOMXPath($d);
            $text = [];
            foreach ($x->query('//text()[not(ancestor::script or ancestor::style or ancestor::noscript or ancestor::template or ancestor::*[@aria-hidden="true"])]') as $t) {
                $v = trim(preg_replace('/\s+/u', ' ', $t->nodeValue));
                if ($v !== '') {
                    $text[] = $v;
                }
            }
            $list = fn ($q, $attrs) => array_map(fn ($n) => implode(' ', array_map(fn ($at) => $at . '=' . $n->getAttribute($at), $attrs)), iterator_to_array($x->query($q)));

            return [
                'text'   => preg_replace('/\s+/u', ' ', implode(' ', $text)),
                'images' => $list('//img', ['src', 'alt']),
                'links'  => $list('//a[@href]', ['href', 'target', 'rel']),
                'embeds' => $list('//iframe|//video|//audio', ['src']),
                'forms'  => $list('//form', ['action', 'method']),
                'fields' => $list('//input|//textarea|//select|//button', ['name', 'type']),
            ];
        };
        $ia = $inv($a);
        $ib = $inv($b);
        $diff = [];
        foreach ($ia as $k => $v) {
            if ($v !== $ib[$k]) {
                $diff[] = $k;
            }
        }
        echo $diff ? 'different: ' . implode(', ', $diff) . "\n" : 'same: ' . strlen($ia['text']) . ' chars of text, ' . count($ia['images']) . ' images, ' . count($ia['links']) . ' links, ' . count($ia['embeds']) . ' embeds, ' . count($ia['forms']) . " forms\n";
        break;

    case 'old-links':
        $m = $db();
        $out = [];
        foreach ($m->query("SELECT field_id, legacy_field_data FROM exp_channel_fields WHERE field_type = 'rte'")->fetch_all(MYSQLI_ASSOC) as $f) {
            $id = (int) $f['field_id'];
            $table = $f['legacy_field_data'] === 'y' ? 'exp_channel_data' : "exp_channel_data_field_{$id}";
            foreach ($m->query("SELECT field_id_{$id} v FROM {$table} WHERE field_id_{$id} LIKE '%" . $m->real_escape_string($a) . "%'")->fetch_all(MYSQLI_ASSOC) as $r) {
                preg_match_all('#href=["\'](https?://' . preg_quote($a, '#') . '[^"\']*)#i', (string) $r['v'], $mm);
                foreach ($mm[1] as $u) {
                    $out[html_entity_decode($u)] = true;
                }
            }
        }
        ksort($out);
        echo implode("\n", array_keys($out)), $out ? "\n" : '';
        break;

    case 'page-uri':
        $row = $db()->query('SELECT site_pages FROM exp_sites WHERE site_id = 1')->fetch_row();
        $all = unserialize(base64_decode((string) $row[0]));
        echo $all[1]['uris'][(int) $a] ?? '', "\n";
        break;

    case 'plan-set':
        $p = json_decode(file_get_contents($a), true);
        $ref = &$p;
        foreach (explode('.', $b) as $k) {
            $ref = &$ref[$k];
        }
        $ref = json_decode($argv[4], true);
        unset($ref);
        file_put_contents($a, json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        echo "ok\n";
        break;

    case 'structure-vs-menu':
        // Every page item of the menu is a Structure node whose parent is the item's nearest page
        // ancestor in the menu, and siblings keep the menu's order.
        [$source, $menuId] = explode(':', $b, 2);
        $site = $argv[4] ?? '';
        $m = $db();
        $z = new ZipArchive();
        $z->open($a);
        $menu = null;
        foreach (array_filter(explode("\n", (string) $z->getFromName('menus.ndjson'))) as $l) {
            $r = json_decode($l, true);
            if ($r['source'] === $source && (string) $r['id'] === $menuId) {
                $menu = $r;
            }
        }
        $z->close();
        $ee = [];
        foreach ($m->query("SELECT source_id, ee_id FROM exp_caravan_ids WHERE kind = 'entry' AND source_site = '" . $m->real_escape_string($site) . "'")->fetch_all(MYSQLI_ASSOC) as $r) {
            $ee[(int) $r['source_id']] = (int) $r['ee_id'];
        }
        $nodes = [];
        foreach ($m->query('SELECT entry_id, parent_id, lft FROM exp_structure')->fetch_all(MYSQLI_ASSOC) as $r) {
            $nodes[(int) $r['entry_id']] = ['parent' => (int) $r['parent_id'], 'lft' => (int) $r['lft']];
        }
        $problems = [];
        $page = [];
        $parentOf = [];
        $siblings = [];
        $seen = [];
        foreach ($menu['items'] ?? [] as $i) {
            $key = (string) $i['id'];
            $parentOf[$key] = (string) $i['parent'];
            $page[$key] = $i['kind'] === 'entry' && $i['object_type'] === 'page' ? (int) $i['object_id'] : 0;
            if (! $page[$key] || isset($seen[$page[$key]])) {
                continue;
            }
            $seen[$page[$key]] = true;
            $want = 0;
            for ($p = $parentOf[$key]; $p !== '' && $p !== '0'; $p = $parentOf[$p] ?? '') {
                if (! empty($page[$p])) {
                    $want = $ee[$page[$p]] ?? -1;
                    break;
                }
            }
            $id = $ee[$page[$key]] ?? 0;
            if (! isset($nodes[$id])) {
                $problems[] = "page {$page[$key]} not in Structure";
                continue;
            }
            if ($nodes[$id]['parent'] !== $want) {
                $problems[] = "page {$page[$key]}: parent {$nodes[$id]['parent']}, menu says {$want}";
            }
            $siblings[$want][] = $nodes[$id]['lft'];
        }
        foreach ($siblings as $parent => $lfts) {
            $sorted = $lfts;
            sort($sorted);
            if ($sorted !== $lfts) {
                $problems[] = "children of {$parent} are not in menu order";
            }
        }
        echo $problems ? 'PROBLEMS: ' . implode('; ', array_slice($problems, 0, 5)) : sprintf('tree matches %s: %d pages, %d with a parent', $menu['name'] ?? '?', count($seen), count(array_filter($siblings, fn ($v, $k) => $k !== 0, ARRAY_FILTER_USE_BOTH)) ? array_sum(array_map('count', array_filter($siblings, fn ($k) => $k !== 0, ARRAY_FILTER_USE_KEY))) : 0), "\n";
        break;

    case 'plan-summary':
        $p = json_decode(file_get_contents($a), true);
        $g = current(array_filter($p['field_groups'], fn ($g) => $g['key'] === 'group_caravan_fixture'));
        $acf = array_unique(array_map(fn ($f) => explode('.', explode('#', explode('/', $f['key'])[1])[0])[0], $g['fields']));
        printf(
            "channels=%s cat_groups=%s acf_groups=%d unassigned=%d fixture_acf_fields=%d\n",
            implode(',', array_column($p['channels'], 'name')),
            implode(',', array_column($p['category_groups'], 'taxonomy')),
            count(array_filter($p['field_groups'], fn ($g) => $g['origin'] === 'acf')),
            count($p['unassigned_field_groups']),
            count($acf)
        );
        break;

    case 'sha':
        $ok = $bad = 0;
        foreach (explode("\n", trim($unzip($a, 'media.ndjson'))) as $l) {
            $m = json_decode($l, true);
            $p = rtrim($b, '/') . '/' . $m['relative_path'];
            (is_file($p) && hash_file('sha256', $p) === $m['sha256']) ? $ok++ : $bad++;
        }
        echo "$ok ok, $bad bad\n";
        break;

    case 'mason':
        // Mason bodies in a dump: valid documents, no EE tags or old upload URLs, images and
        // Embed bricks present, links to the old site ($b = its host) rewritten.
        $d = json_decode(file_get_contents($a), true);
        $t = ['bodies' => 0, 'invalid' => 0, 'tags' => 0, 'uploads' => 0, 'images' => 0, 'bricks' => 0, 'links' => 0, 'old_links' => 0, 'relative' => 0];
        $walk = function ($n) use (&$walk, &$t, $b) {
            $type = $n['type'] ?? '';
            $type === 'image' && $t['images']++;
            $type === 'masonBrick' && ($n['attrs']['type'] ?? '') === 'caravan_embed' && $t['bricks']++;
            foreach ($n['marks'] ?? [] as $m) {
                if (($m['type'] ?? '') === 'link') {
                    $h = (string) ($m['attrs']['href'] ?? '');
                    $t['links']++;
                    // Date archives, wp-admin and wp-login stay (reported); anything else is a miss.
                    str_contains($h, $b) && ! preg_match('#://[^/]+/(\d{4}/\d{2}/(\d{2}/)?$|wp-admin/|wp-login\.php)#', $h) && $t['old_links']++;
                    str_starts_with($h, '/') && $t['relative']++;
                }
            }
            foreach ($n['content'] ?? [] as $c) {
                $walk($c);
            }
        };
        foreach ($d as $e) {
            foreach ($e['fields'] as $f => $v) {
                if (! is_string($v) || ! str_ends_with($f, '_body') || $v === '') {
                    continue;
                }
                $t['bodies']++;
                $doc = json_decode($v, true);
                if (! is_array($doc) || ($doc['type'] ?? '') !== 'doc' || ($doc['schemaVersion'] ?? 0) !== 1) {
                    $t['invalid']++;
                    continue;
                }
                $t['tags'] += preg_match_all('/\{file:\d+:url\}|\{filedir_\d+\}/', $v);
                $t['uploads'] += substr_count($v, '/wp-content/uploads/');
                $walk($doc);
            }
        }
        echo json_encode($t), "\n";
        break;

    case 'mason-layout-kinds':
        // A flexible content layout with a field of every type the planner gives a layout → the
        // brick MasonLayouts builds, through Mason's own definition normalizer: every field kept,
        // of the expected kind; the partial's loops balanced and every field referenced.
        $root = dirname(__DIR__, 2);
        foreach (['Plan/Plan.php', 'Plan/FieldTypeMap.php', 'Import/MasonLayouts.php'] as $f) {
            require_once "$root/$f";
        }
        require_once dirname($root) . '/mason/Service/BrickLibrary.php';
        $f = fn ($name, $type, $settings = [], $extra = []) => ['key' => "k/$name", 'label' => ucfirst($name), 'name' => "sections_demo_$name", 'source' => ['path' => [$name]], 'type' => $type, 'settings' => $settings] + $extra;
        $layout = ['name' => 'demo', 'group' => ['short_name' => 'sections_demo', 'title' => 'Sections: Demo'], 'fields' => [
            $f('heading', 'text'), $f('intro', 'textarea'), $f('body', 'rte'), $f('email', 'email_address'), $f('link', 'url'),
            $f('count', 'number', ['min' => 1]), $f('level', 'slider', ['min' => 0, 'max' => 10, 'step' => 1]), $f('tint', 'colorpicker'),
            $f('when', 'date'), $f('wide', 'toggle'), $f('tier', 'select', ['choices' => ['a' => 'A', 'b' => 'B']]),
            $f('side', 'radio', ['choices' => ['l' => 'Left']]), $f('size', 'selectable_buttons', ['choices' => ['s' => 'S']]),
            $f('tags', 'multi_select', ['choices' => ['x' => 'X']]), $f('extras', 'checkboxes', ['choices' => ['y' => 'Y']]),
            $f('photo', 'file', ['content_type' => 'image']), $f('doc', 'file', ['content_type' => 'all']), $f('photos', 'file_grid'),
            $f('rows', 'grid', [], ['columns' => [['name' => 'label', 'label' => 'Label', 'type' => 'text', 'settings' => []], ['name' => 'pic', 'label' => 'Pic', 'type' => 'file', 'settings' => ['content_type' => 'image']], ['name' => 'more', 'label' => 'More', 'type' => 'rte', 'settings' => []]]]),
            $f('related', 'relationship', ['max' => 3]), $f('owner', 'member'), $f('map', 'textarea', ['json' => true]),
            $f('skipped', 'text', [], ['import' => false]),
        ]];
        $want = ['heading' => 'text', 'intro' => 'textarea', 'body' => 'rich_text', 'email' => 'email', 'link' => 'url', 'count' => 'number', 'level' => 'range', 'tint' => 'color',
            'when' => 'date', 'wide' => 'toggle', 'tier' => 'select', 'side' => 'radio', 'size' => 'buttons', 'tags' => 'multi_select', 'extras' => 'checkboxes',
            'photo' => 'file', 'doc' => 'file', 'photos' => 'repeater', 'rows' => 'repeater', 'related' => 'relationship', 'owner' => 'text', 'map' => 'textarea'];
        $brick = \BisonDigital\Caravan\Import\MasonLayouts::brick($layout);
        $norm = (new \BisonDigital\Mason\Service\BrickLibrary(1))->normalize([['handle' => 'sections_demo'] + $brick]);
        $got = [];
        foreach ($norm[0]['fields'] ?? [] as $fd) {
            $got[$fd['handle']] = $fd['kind'];
        }
        $problems = [];
        $got === $want || $problems[] = 'kinds ' . json_encode(array_diff_assoc($want, $got) + array_diff_assoc($got, $want));
        $cols = array_column($norm[0]['fields'][array_search('rows', array_keys($got))]['settings']['columns'] ?? [], 'kind', 'handle');
        $cols === ['label' => 'text', 'pic' => 'file', 'more' => 'rich_text'] || $problems[] = 'grid columns ' . json_encode($cols);
        preg_match_all('/\{brick:([a-z_]+)\}/', $brick['partial'], $m);
        preg_match_all('/\{\/brick:([a-z_]+)\}/', $brick['partial'], $close);
        foreach ($close[1] as $loop) {
            substr_count($brick['partial'], '{brick:' . $loop . '}') === 1 || $problems[] = "loop $loop opened more than once";
        }
        $missing = array_diff(array_diff(array_keys($want), ['wide', 'tint']), $m[1]);
        $missing && $problems[] = 'not in the partial: ' . implode(', ', $missing);
        substr_count($brick['partial'], '{if ') === substr_count($brick['partial'], '{/if}') || $problems[] = 'unbalanced {if}';
        str_contains($brick['partial'], '<h2 class="caravan-layout__heading">') || $problems[] = 'heading not an h2';
        echo $problems ? implode('; ', $problems) : 'ok ' . count($got) . ' fields', "\n";
        break;

    case 'mason-offers':
        // How many Mason fields offer brick $a (field settings are serialized and base64-encoded).
        $db = new mysqli('db', 'db', 'db', 'db');
        $n = 0;
        foreach ($db->query("SELECT field_settings FROM exp_channel_fields WHERE field_type = 'mason'") as $r) {
            $set = @unserialize(base64_decode((string) $r['field_settings'])) ?: json_decode((string) $r['field_settings'], true);
            $n += in_array($a, (array) ($set['mason_bricks'] ?? []), true) ? 1 : 0;
        }
        echo $n, "\n";
        break;

    case 'variant-blocks':
        // A 1.3 bundle ($a) unpacked into $b with three pages given the blocks of the Gallery,
        // Column Blocks and Common Blocks posts (posts have no page address on the test site).
        @mkdir($b, 0777, true);
        $z = new ZipArchive();
        $z->open($a);
        $z->extractTo($b);
        $z->close();
        $posts = [];
        foreach (file("$b/content/post.ndjson") as $l) {
            $r = json_decode($l, true);
            $posts[$r['slug']] = $r['content'];
        }
        $pages = ['lorem-ipsum' => $posts['block-gallery'], 'page-with-comments-disabled' => $posts['column-blocks'], 'page-image-alignment' => $posts['block-category-common']];
        $out = '';
        foreach (file("$b/content/page.ndjson") as $l) {
            $r = json_decode($l, true);
            if (isset($pages[$r['slug']])) {
                $r['content'] = $pages[$r['slug']];
            }
            $out .= json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
        file_put_contents("$b/content/page.ndjson", $out);
        $m = json_decode(file_get_contents("$b/manifest.json"), true);
        $m['files']['content/page.ndjson'] = 'sha256:' . hash_file('sha256', "$b/content/page.ndjson");
        file_put_contents("$b/manifest.json", json_encode($m));
        echo "ok\n";
        break;

    case 'variant-layout':
        // A 1.3 bundle ($a) unpacked into $b with the lorem-ipsum page built with Elementor:
        // fixtures/builder/elementor-layout.{html,json} (the exporter's synthetic page: a section
        // of two columns, a flexbox container with a background image), its background image an
        // attachment in the bundle and its button linking to an imported page.
        @mkdir($b, 0777, true);
        $z = new ZipArchive();
        $z->open($a);
        $z->extractTo($b);
        $z->close();
        $media = json_decode(strtok(file_get_contents("$b/media.ndjson"), "\n"), true);
        $fx = __DIR__ . '/../fixtures/builder';
        $html = str_replace('href="/contact/"', 'href="https://wordpress-test.ddev.site/sample-page/"', file_get_contents("$fx/elementor-layout.html"));
        $layout = json_decode(str_replace(['4242', '/contact/'], [(string) $media['id'], 'https://wordpress-test.ddev.site/sample-page/'], file_get_contents("$fx/elementor-layout.json")), true);
        $out = '';
        foreach (file("$b/content/page.ndjson") as $l) {
            $r = json_decode($l, true);
            if ($r['slug'] === 'lorem-ipsum') {
                $r['content'] = array_merge($r['content'], ['format' => 'builder:elementor', 'rendered' => $html, 'blocks' => null, 'layout' => $layout]);
            }
            $out .= json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
        file_put_contents("$b/content/page.ndjson", $out);
        $m = json_decode(file_get_contents("$b/manifest.json"), true);
        $m['files']['content/page.ndjson'] = 'sha256:' . hash_file('sha256', "$b/content/page.ndjson");
        file_put_contents("$b/manifest.json", json_encode($m));
        echo "ok\n";
        break;

    case 'mason-blocks':
        // Mason bodies from a 1.3 bundle's blocks: bricks per type with well-formed values (file
        // tags only as brick file values, rich text as documents), no old-site links or upload
        // URLs anywhere, including inside bricks.
        $d = json_decode(file_get_contents($a), true);
        $t = ['bodies' => 0, 'bricks' => [], 'bad_values' => 0, 'stray_tags' => 0, 'uploads' => 0, 'old_links' => 0, 'rows' => 0];
        $old = function (string $h) use ($b): bool {
            return str_contains($h, $b) && ! preg_match('#://[^/]+/(\d{4}/\d{2}/(\d{2}/)?$|wp-admin/|wp-login\.php)#', $h);
        };
        // dump-entries.php shows {file:ID:url} as file:<name> (file:missing when the file is gone).
        $isFile = fn ($v) => is_string($v) && preg_match('/^file:(?!missing$).+$/', $v);
        $walk = function ($n) use (&$walk, &$t, $old, $isFile) {
            foreach ($n['marks'] ?? [] as $m) {
                ($m['type'] ?? '') === 'link' && $old((string) ($m['attrs']['href'] ?? '')) && $t['old_links']++;
            }
            if (($n['type'] ?? '') === 'masonBrick') {
                $type = (string) ($n['attrs']['type'] ?? '');
                $v = (array) ($n['attrs']['values'] ?? []);
                $t['bricks'][$type] = ($t['bricks'][$type] ?? 0) + 1;
                $docs = [];
                switch ($type) {
                    case 'caravan_gallery':
                        foreach ((array) ($v['images'] ?? []) as $r) {
                            $t['rows']++;
                            $isFile($r['image'] ?? null) || $t['bad_values']++;
                        }
                        empty($v['images']) && $t['bad_values']++;
                        break;
                    case 'caravan_columns':
                        foreach ((array) ($v['columns'] ?? []) as $r) {
                            $t['rows']++;
                            ($r['content']['type'] ?? '') === 'doc' ? $docs[] = $r['content'] : $t['bad_values']++;
                        }
                        break;
                    case 'caravan_cover':
                    case 'caravan_media_text':
                        ($v['content']['type'] ?? '') === 'doc' ? $docs[] = $v['content'] : $t['bad_values']++;
                        $img = $v['image'] ?? $v['media'] ?? '';
                        $img === '' || $isFile($img) || $t['bad_values']++;
                        break;
                    case 'caravan_buttons':
                        foreach ((array) ($v['buttons'] ?? []) as $r) {
                            $t['rows']++;
                            $u = (string) ($r['link']['url'] ?? '');
                            ($r['link']['text'] ?? '') === '' && $t['bad_values']++;
                            $old($u) && $t['old_links']++;
                            str_contains($u, '{') && $t['bad_values']++;
                        }
                        break;
                    case 'caravan_file':
                        $isFile($v['file'] ?? null) || $t['bad_values']++;
                        break;
                }
                foreach ($docs as $doc) {
                    $walk($doc);
                }

                return;
            }
            foreach ($n['content'] ?? [] as $c) {
                $walk($c);
            }
        };
        foreach ($d as $e) {
            foreach ($e['fields'] as $f => $v) {
                if (! is_string($v) || ! str_ends_with($f, '_body') || $v === '') {
                    continue;
                }
                $t['bodies']++;
                $doc = json_decode($v, true);
                // File tags belong only in brick file values: take those out, then count the rest.
                $rest = preg_replace('/"(image|media|file)":"file:[^"]*"/', '', $v);
                $t['stray_tags'] += preg_match_all('/"file:[^"]*"|\{file:\d+:url\}|\{filedir_\d+\}/', $rest);
                $t['uploads'] += substr_count($v, '/wp-content/uploads/');
                is_array($doc) && $walk($doc);
            }
        }
        ksort($t['bricks']);
        echo json_encode($t), "\n";
        break;

    case 'content':
        $d = json_decode(file_get_contents($a), true);
        $n = $tags = 0;
        foreach ($d as $e) {
            foreach ($e['fields'] as $f => $v) {
                if (is_string($v) && (str_ends_with($f, '_body') || $f === 'body')) {
                    $n += substr_count($v, '/wp-content/uploads/');
                    $tags += preg_match_all('/\{file:\d+:url\}/', $v);
                }
            }
        }
        echo "$n upload URLs left, $tags file tags\n";
        break;

    case 'redirects-expected':
        $n = 0;
        foreach (['page', 'post', 'service'] as $t) {
            foreach (explode("\n", trim($unzip($a, "content/$t.ndjson"))) as $l) {
                $e = json_decode($l, true);
                if ($e['permalink']) {
                    $n += 1 + count($e['old_slugs']);
                }
            }
        }
        echo $n, "\n";
        break;

    case 'plan-members':
        $p = json_decode(file_get_contents($a), true);
        $p['members']['strategy'] = $b;
        file_put_contents($a, json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        echo "ok\n";
        break;

    case 'site-pages':
        // Structure rewrites site_pages.url (to its {base_url}/index.php/ default) whenever an entry
        // is saved or deleted; the page URIs and templates are what matter.
        $r = $db()->query('SELECT site_pages FROM exp_sites')->fetch_all(MYSQLI_ASSOC);
        $out = [];
        foreach ($r as $row) {
            foreach ((array) unserialize(base64_decode((string) $row['site_pages'])) as $site => $pages) {
                $out[$site] = ['uris' => $pages['uris'] ?? [], 'templates' => $pages['templates'] ?? []];
            }
        }
        echo md5(json_encode($out)), "\n";
        break;

    case 'plan-redirects':
        // Redirects on, and services moved from WordPress's /services/x to /service/x.
        $p = json_decode(file_get_contents($a), true);
        $p['redirects']['enabled'] = true;
        if (isset($p['structure'])) {
            $p['structure']['enabled'] = false; // this check is about URL patterns; Structure has its own
        }
        foreach ($p['channels'] as &$c) {
            if ($c['name'] === 'service') {
                $c['url_pattern'] = '/service/{url_title}';
            }
        }
        unset($c);
        file_put_contents($a, json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        echo "ok\n";
        break;

    case 'nginx-test':
        // Is the exported nginx file valid inside a server block?
        $dir = sys_get_temp_dir() . '/caravan-ngx-' . getmypid();
        @mkdir($dir);
        copy($a, "$dir/r.conf");
        file_put_contents("$dir/nginx.conf", "pid $dir/nginx.pid; error_log $dir/error.log; events {} http { access_log off; server { listen 18080; include $dir/r.conf; } }\n");
        exec('nginx -t -c ' . escapeshellarg("$dir/nginx.conf") . ' 2>&1', $out, $rc);
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
        echo $rc === 0 ? "syntax ok\n" : 'error: ' . implode(' ', $out) . "\n";
        break;

    case 'same':
        echo (is_file($a) && is_file($b) && md5_file($a) === md5_file($b)) ? "identical\n" : "different\n";
        break;

    case 'plan-get':
        $p = json_decode(file_get_contents($a), true);
        $out = [];
        foreach (array_slice($argv, 3) as $key) {
            $v = $p;
            foreach (explode('.', $key) as $k) {
                $v = is_array($v) ? ($v[$k] ?? null) : null;
            }
            $out[] = is_scalar($v) ? var_export($v, true) : json_encode($v);
        }
        echo str_replace("'", '', implode(' ', $out)), "\n";
        break;

    case 'plan-channel-set': // <plan.json> <post_type> <key> <json value>
        $p = json_decode(file_get_contents($a), true);
        foreach ($p['channels'] as &$c) {
            if ($c['post_type'] === $b) {
                $c[$argv[4]] = json_decode($argv[5], true);
            }
        }
        unset($c);
        file_put_contents($a, json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        echo "ok\n";
        break;

    case 'caravan-pages':
        $m = $db();
        $pages = unserialize(base64_decode((string) $m->query('SELECT site_pages FROM exp_sites WHERE site_id = 1')->fetch_row()[0]));
        $ids = array_column($m->query("SELECT t.entry_id FROM exp_channel_titles t JOIN exp_caravan_ids i ON i.ee_id = t.entry_id AND i.kind = 'entry' WHERE t.status = 'open' AND t.entry_date <= UNIX_TIMESTAMP()")->fetch_all(), 0); // EE hides future entries
        foreach ($ids as $id) {
            if (isset($pages[1]['uris'][$id])) {
                echo $pages[1]['uris'][$id], "\n";
            }
        }
        break;

    case 'route-urls':
        $m = $db();
        $st = $m->prepare("SELECT t.url_title FROM exp_channel_titles t JOIN exp_channels c USING (channel_id) WHERE c.channel_name = ? AND t.status = 'open' AND t.entry_date <= UNIX_TIMESTAMP()");
        $st->bind_param('s', $a);
        $st->execute();
        foreach ($st->get_result()->fetch_all() as $r) {
            echo '/', $b, '/', $r[0], "\n";
        }
        break;

    case 'table-exists':
        echo $db()->query("SHOW TABLES LIKE '" . addslashes($a) . "'")->num_rows ? "yes\n" : "no\n";
        break;
}

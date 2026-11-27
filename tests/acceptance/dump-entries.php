<?php
/**
 * Acceptance helper: a canonical JSON dump of everything Caravan imported, keyed by
 * WordPress IDs (via exp_caravan_ids), so two imports can be compared regardless of EE's
 * auto-increment IDs. Files become file names, related entries and parents become WordPress
 * IDs, categories become names, Grid and Fluid rows keep their order.
 *
 *   php dump-entries.php > dump.json
 */

$db = new mysqli('db', 'db', 'db', 'db');
$q = fn (string $sql) => $db->query($sql)->fetch_all(MYSQLI_ASSOC);

$wpOf = [];
foreach ($q("SELECT kind, source_id, ee_id FROM exp_caravan_ids WHERE kind IN ('entry','media')") as $r) {
    $wpOf[$r['kind']][(int) $r['ee_id']] = $r['source_id'];
}
$files = array_column($q('SELECT file_id, file_name FROM exp_files'), 'file_name', 'file_id');
// File tags (whole values, and tags embedded in HTML) become file names: EE file IDs differ
// between two imports.
$norm = function ($v) use ($files) {
    if (! is_string($v)) {
        return $v;
    }

    return preg_replace_callback('/\{file:(\d+):url\}/', fn ($m) => 'file:' . ($files[$m[1]] ?? 'missing'), $v);
};

$fields = $q('SELECT field_id, field_name, field_type FROM exp_channel_fields');
$fieldName = array_column($fields, 'field_name', 'field_id');
$cols = [];
foreach ($q('SELECT col_id, field_id, col_name FROM exp_grid_columns') as $c) {
    $cols[$c['field_id']][$c['col_id']] = $c['col_name'];
}

$out = [];
foreach ($q("SELECT t.entry_id, c.channel_name, t.title, t.url_title, t.status, t.author_id, t.entry_date, t.sticky, t.allow_comments FROM exp_channel_titles t JOIN exp_channels c ON c.channel_id = t.channel_id WHERE t.entry_id IN (SELECT ee_id FROM exp_caravan_ids WHERE kind = 'entry') ORDER BY t.entry_id") as $e) {
    $id = (int) $e['entry_id'];
    $key = $e['channel_name'] . ':' . $wpOf['entry'][$id];
    unset($e['entry_id']);
    // Group/name: the same name can exist in two groups (a category and a tag "Template").
    $e['categories'] = array_column($q("SELECT CONCAT(g.group_name, '/', c.cat_name) n FROM exp_category_posts p JOIN exp_categories c ON c.cat_id = p.cat_id JOIN exp_category_groups g ON g.group_id = c.group_id WHERE p.entry_id = {$id} ORDER BY n"), 'n');
    $e['fields'] = [];
    foreach ($fields as $f) {
        $fid = $f['field_id'];
        $type = $f['field_type'];
        if (in_array($type, ['grid', 'file_grid'], true)) {
            $rows = $q("SELECT * FROM exp_channel_grid_field_{$fid} WHERE entry_id = {$id} AND fluid_field_data_id = 0 ORDER BY row_order");
            if ($rows) {
                $e['fields'][$f['field_name']] = array_map(function ($r) use ($cols, $fid, $norm) {
                    $o = [];
                    foreach ($cols[$fid] ?? [] as $cid => $name) {
                        $o[$name] = $norm($r['col_id_' . $cid] ?? null);
                    }

                    return $o;
                }, $rows);
            }
        } elseif ($type === 'relationship') {
            $kids = array_map(fn ($r) => $wpOf['entry'][(int) $r['child_id']] ?? ('ee:' . $r['child_id']), $q("SELECT child_id FROM exp_relationships WHERE parent_id = {$id} AND field_id = {$fid} AND grid_field_id = 0 AND fluid_field_data_id = 0 ORDER BY `order`"));
            if ($kids) {
                $e['fields'][$f['field_name']] = $kids;
            }
        } elseif ($type === 'fluid_field') {
            $rows = $q("SELECT ff.field_id, ff.field_data_id, ff.`group` g, ff.`order` o FROM exp_fluid_field_data ff WHERE ff.entry_id = {$id} AND ff.fluid_field_id = {$fid} ORDER BY ff.`order`");
            $groups = [];
            foreach ($rows as $r) {
                $v = $q("SELECT field_id_{$r['field_id']} v FROM exp_channel_data_field_{$r['field_id']} WHERE id = {$r['field_data_id']}")[0]['v'] ?? null;
                $groups[$r['g']][$fieldName[$r['field_id']]] = $norm($v);
            }
            if ($groups) {
                $e['fields'][$f['field_name']] = array_values($groups);
            }
        } else {
            $r = $q("SELECT field_id_{$fid} v FROM exp_channel_data_field_{$fid} WHERE entry_id = {$id} LIMIT 1");
            if ($r && $r[0]['v'] !== null && $r[0]['v'] !== '') {
                $e['fields'][$f['field_name']] = $norm($r[0]['v']);
            }
        }
    }
    ksort($e['fields']);
    $out[$key] = $e;
}
ksort($out);
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";

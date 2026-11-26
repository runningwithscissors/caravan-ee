<?php
/**
 * Acceptance helper: read the imported `web-design` service straight from the database and
 * print `PASS|…` or `FAIL|…` lines, one per field check. Runs inside the web container:
 *   php spot-check.php
 */

$db = new mysqli('db', 'db', 'db', 'db');
$q = fn (string $sql) => $db->query($sql)->fetch_all(MYSQLI_ASSOC);
$one = fn (string $sql) => ($r = $q($sql)) ? $r[0] : null;

$field = function (string $name) use ($one) {
    return $one("SELECT field_id, field_type FROM exp_channel_fields WHERE field_name = '" . addslashes($name) . "'");
};
$value = function (int $entryId, string $name) use ($field, $one) {
    $f = $field($name);
    if (! $f) {
        return null;
    }
    $row = $one("SELECT field_id_{$f['field_id']} v" . ($f['field_type'] === 'date' ? ", field_dt_{$f['field_id']} dt" : '') . " FROM exp_channel_data_field_{$f['field_id']} WHERE entry_id = {$entryId}");

    return $f['field_type'] === 'date' ? $row : ($row['v'] ?? null);
};
$fileName = function (?string $tag) use ($one) {
    return $tag && preg_match('/^\{file:(\d+):url\}$/', $tag, $m) ? ($one("SELECT file_name FROM exp_files WHERE file_id = {$m[1]}")['file_name'] ?? 'missing') : null;
};
$check = function (string $label, bool $ok, string $evidence) {
    echo ($ok ? 'PASS' : 'FAIL'), '|', $label, '|', $evidence, "\n";
};

$service = $one("SELECT t.entry_id, t.title, t.url_title, t.status, t.author_id FROM exp_channel_titles t JOIN exp_channels c ON c.channel_id = t.channel_id WHERE c.channel_name = 'service' AND t.url_title = 'web-design'");
if (! $service) {
    $check('web-design service exists', false, 'not found');
    exit;
}
$id = (int) $service['entry_id'];
$check('core', $service['title'] === 'Web Design' && $service['status'] === 'open', json_encode($service));

$cats = array_column($q("SELECT c.cat_name FROM exp_category_posts p JOIN exp_categories c ON c.cat_id = p.cat_id WHERE p.entry_id = {$id}"), 'cat_name');
$check('categories', $cats === ['Boston'], implode(',', $cats));

$check('subtitle', $value($id, 'subtitle') === 'Web Design for growing teams', (string) $value($id, 'subtitle'));
$check('body (rte)', str_contains((string) $value($id, 'body'), '<strong>Web Design</strong>'), (string) $value($id, 'body'));
$check('hero_image (file)', $fileName($value($id, 'hero_image')) === 'canola2.jpg', $value($id, 'hero_image') . ' → ' . $fileName($value($id, 'hero_image')));
$check('featured (toggle)', (string) $value($id, 'featured') === '1', (string) $value($id, 'featured'));
$check('tier (select)', $value($id, 'tier') === 'premium', (string) $value($id, 'tier'));
$d = $value($id, 'launch_date');
$check('launch_date (date, fixed)', $d && gmdate('Y-m-d', (int) $d['v']) === '2025-03-01' && $d['dt'] !== '', json_encode($d) . ' = ' . ($d ? gmdate('Y-m-d H:i e', (int) $d['v']) : ''));
$cta = [$value($id, 'cta_url'), $value($id, 'cta_title'), $value($id, 'cta_target')];
$check('cta (link → 3 fields)', $cta[1] === 'Get a quote' && $cta[2] === '_blank' && str_ends_with((string) $cta[0], '/contact/'), json_encode($cta));
$contact = [$value($id, 'contact_name'), $value($id, 'contact_email'), $fileName($value($id, 'contact_photo'))];
$check('contact (group → flattened)', $contact[0] === 'Sam Rivera' && $contact[1] === 'sam@example.com' && $contact[2] !== null, json_encode($contact));
$badge = [$value($id, 'badge_text'), $value($id, 'badge_color')];
$check('badge (seamless clone)', $badge === ['New', '#cc3300'], json_encode($badge));

$rel = $field('related');
$related = array_column($q("SELECT t.title FROM exp_relationships r JOIN exp_channel_titles t ON t.entry_id = r.child_id WHERE r.parent_id = {$id} AND r.field_id = {$rel['field_id']} AND r.grid_field_id = 0 AND r.fluid_field_data_id = 0 ORDER BY r.`order`"), 'title');
$check('related (relationship, pass 2)', count($related) === 3 && in_array('Hello world!', $related, true), implode(' | ', $related));

$gal = $field('gallery');
$col = $one("SELECT col_id FROM exp_grid_columns WHERE field_id = {$gal['field_id']} AND col_name = 'file'");
$rows = $q("SELECT col_id_{$col['col_id']} f FROM exp_channel_grid_field_{$gal['field_id']} WHERE entry_id = {$id} ORDER BY row_order");
$check('gallery (file_grid)', count($rows) === 3 && ! in_array(null, array_map(fn ($r) => $fileName($r['f']), $rows), true), implode(', ', array_map(fn ($r) => $fileName($r['f']), $rows)));

$feat = $field('features');
$cols = array_column($q("SELECT col_id, col_name FROM exp_grid_columns WHERE field_id = {$feat['field_id']}"), 'col_id', 'col_name');
$rows = $q("SELECT col_id_{$cols['label']} label, col_id_{$cols['included']} inc FROM exp_channel_grid_field_{$feat['field_id']} WHERE entry_id = {$id} ORDER BY row_order");
$check('features (grid)', count($rows) === 3 && $rows[0]['label'] === 'Kickoff workshop' && (string) $rows[2]['inc'] === '0', json_encode($rows));

$sec = $field('sections');
$fluid = $q("SELECT ff.field_id, ff.`order`, ff.`group`, g.short_name, cf.field_name FROM exp_fluid_field_data ff JOIN exp_channel_fields cf ON cf.field_id = ff.field_id LEFT JOIN exp_field_groups g ON g.group_id = ff.field_group_id WHERE ff.entry_id = {$id} AND ff.fluid_field_id = {$sec['field_id']} ORDER BY ff.`group`, ff.`order`");
$layouts = [];
foreach ($fluid as $r) {
    $layouts[$r['group']] = $r['short_name'];
}
$hf = $field('sections_text_block_heading');
$texts = array_column($q("SELECT d.field_id_{$hf['field_id']} v FROM exp_fluid_field_data ff JOIN exp_channel_data_field_{$hf['field_id']} d ON d.id = ff.field_data_id WHERE ff.entry_id = {$id} AND ff.fluid_field_id = {$sec['field_id']} AND ff.field_id = {$hf['field_id']} ORDER BY ff.`group`"), 'v');
$check('sections (fluid, layout order)', array_values($layouts) === ['sections_text_block', 'sections_image_block', 'sections_text_block'] && $texts === ['Why us', 'Next steps'], json_encode(array_values($layouts)) . ' headings ' . json_encode($texts));

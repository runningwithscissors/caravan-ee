#!/usr/bin/env bash
# Caravan acceptance run against a DDEV ExpressionEngine 7.5 site (see tests/fixtures/README.md
# for the fixture bundle and the media copy). Run from anywhere:
#
#   bash system/user/addons/caravan/tests/acceptance-ddev.sh
#
# Prints PASS/FAIL/INFO lines with evidence and exits non-zero when any check fails.
# It undoes any previous import first, imports several times, and ends with the fixture
# imported. The uninstall check saves Caravan's two tables first and restores them afterwards
# (verified), so the imported content stays undoable.
set -u

HERE="$(cd "$(dirname "$0")" && pwd)"
ADDON="$(cd "$HERE/.." && pwd)"
cd "$ADDON/../../../.."                          # EE root (= DDEV project root)

C=/var/www/html                                  # EE root inside the container
A=$C/system/user/addons/caravan                   # add-on inside the container
B=system/user/addons/caravan/tests/fixtures/caravan-fixture.zip
MEDIA=$C/import-media
T=/tmp/caravan-acc                                # scratch inside the container
BIG=import-bundles/big-2000.zip                  # optional, for the memory check

RESULTS=()
r() { RESULTS+=("$1"); printf '%-4s %s\n     %s\n' "$1" "$2" "$3"; }
x() { ddev exec "$@" 2>/dev/null | tr -d '\r'; }
ee() { ddev exec php system/ee/eecli.php "$@" 2>&1; }
q() { ddev mysql -N -e "$1" 2>/dev/null | tr -d '\r'; }
# Plans keep bodies in the Rich Text Editor (the path every site without Mason takes, and what
# the HTML checks read); section 8c imports into Mason.
rte() { ddev exec php system/user/addons/caravan/tests/acceptance/checks.php plan-set "$1" content.body_editor '"rte"' >/dev/null 2>&1; }
latest_job() { q "SELECT job_id FROM exp_caravan_jobs ORDER BY created_at DESC, job_id LIMIT 1"; }
checksums() { x php $A/tests/acceptance/checks.php checksums; }

x "rm -rf $T; mkdir -p $T"
ee caravan:undo --force >/dev/null
ddev mysql -e "DELETE FROM exp_caravan_jobs" 2>/dev/null
checksums > /tmp/caravan-acc-pristine
pages_pristine=$(x php $A/tests/acceptance/checks.php site-pages)
structure_pristine=$(q "SELECT COUNT(*) FROM exp_structure")
schan_pristine=$(q "SELECT GROUP_CONCAT(CONCAT(channel_id,':',type,':',template_id) ORDER BY channel_id) FROM exp_structure_channels")

# 1. Bundle gate ------------------------------------------------------------------------------
out=$(ee caravan:plan $B --plan=$T/plan.json)
[[ "$out" == *"Bundle verified"*"content/service | 3"* && "$out" == *"Warning: 2 embedded items"*"will import as plain links"* ]] && r PASS "caravan:plan prints site, versions and counts, and warns that the 2 embeds WordPress had not cached will import as links" "$(echo "$out" | sed -n '2,3p' | tr -s ' ' | tr '\n' ';')" || r FAIL "plan summary" "$out"

x php $A/tests/acceptance/checks.php variants $C/$B $T >/dev/null
tamper=$(ee caravan:plan $T/tamper | grep -- '- ')
v2=$(ee caravan:plan $T/v2 | grep -- '- ')
[[ "$tamper" == *"content/post.ndjson does not match its checksum"* ]] && r PASS "one changed byte fails verification, naming the file" "$tamper" || r FAIL "tamper" "$tamper"
[[ "$v2" == *"2.0 is not supported"* ]] && r PASS "format_version 2.0 is refused" "$v2" || r FAIL "version 2.0" "$v2"

# 1b. Page-builder HTML cleaner (pure; real Elementor pages from a Hostinger site) ----------------
FX=$A/tests/fixtures/builder
bh=""; bh_ok=1
for f in home about contact; do
  out=$(x "php $A/tests/acceptance/checks.php builder-clean $FX/elementor-$f.html 2>/dev/null > $T/clean-$f.html; cmp -s $T/clean-$f.html $FX/elementor-$f.clean.html && echo exact || echo DIFFERENT; php $A/tests/acceptance/checks.php inventory $FX/elementor-$f.html $T/clean-$f.html; php $A/tests/acceptance/checks.php builder-clean $T/clean-$f.html 2>/dev/null | cmp -s - $T/clean-$f.html && echo stable || echo UNSTABLE; grep -cE 'data-|elementor-|e-con|<svg' $T/clean-$f.html")
  bh="$bh$f: $(echo $out | cut -c1-90); "
  [[ "$out" == exact*"same:"*stable*$'\n'0 ]] || bh_ok=0
done
[[ $bh_ok == 1 ]] && r PASS "page-builder cleaner: expected output, same text/images/links/forms, stable, no builder attributes left" "$bh" || r FAIL "page-builder cleaner" "$bh"

# 2. Plan -----------------------------------------------------------------------------------
checksums > /tmp/caravan-acc-before-plan
ee caravan:plan $B --plan=$T/plan.json >/dev/null
rte $T/plan.json
checksums > /tmp/caravan-acc-after-plan
plan=$(x php $A/tests/acceptance/checks.php plan-summary $T/plan.json)
if [[ "$plan" == "channels=page,post,service cat_groups=category,post_format,post_tag,service_area acf_groups=1 unassigned=1 fixture_acf_fields=14" ]] && diff -q /tmp/caravan-acc-before-plan /tmp/caravan-acc-after-plan >/dev/null; then
  r PASS "plan: 3 channels, 4 category groups, both ACF groups (clone source unassigned), 14 fixture fields; no DB writes" "$plan; exp_* checksums unchanged"
else r FAIL "plan" "$plan $(diff /tmp/caravan-acc-before-plan /tmp/caravan-acc-after-plan | head -3)"; fi

x php $A/tests/acceptance/checks.php plan-redirects $T/plan.json >/dev/null   # redirects on, services moved

# 3. Structure ------------------------------------------------------------------------------
ee caravan:import $B --plan=$T/plan.json --only=structure >/dev/null
s1=$(checksums)
second=$(ee caravan:import $B --plan=$T/plan.json --only=structure | grep -E '^\s+structure +\{' )
s2=$(checksums)
types=$(q "SELECT GROUP_CONCAT(CONCAT(field_name,':',field_type) ORDER BY field_name) FROM exp_channel_fields WHERE field_name IN ('features','sections','related','contact_name','contact_email','contact_photo','cta_url','cta_title','cta_target','gallery')")
fluid_groups=$(q "SELECT COUNT(*) FROM exp_field_groups WHERE short_name IN ('sections_text_block','sections_image_block')")
if [[ "$types" == "contact_email:email_address,contact_name:text,contact_photo:file,cta_target:text,cta_title:text,cta_url:url,features:grid,gallery:file_grid,related:relationship,sections:fluid_field" && "$fluid_groups" == 2 && "$s1" == "$s2" && -z "$second" ]]; then
  r PASS "structure: grid, fluid (2 layout groups), relationship, file grid, flattened contact_*/cta_*; second run changes nothing" "$types"
else r FAIL "structure" "types=$types fluid_groups=$fluid_groups second='$second' same=$([[ "$s1" == "$s2" ]] && echo y || echo n)"; fi

# 4. Full import ----------------------------------------------------------------------------
ee caravan:import $B --plan=$T/plan.json --media-from=$MEDIA > /tmp/caravan-acc-import.txt
counts=$(q "SELECT GROUP_CONCAT(CONCAT(c.channel_name,'=',(SELECT COUNT(*) FROM exp_channel_titles t WHERE t.channel_id=c.channel_id)) ORDER BY c.channel_name) FROM exp_channels c WHERE c.channel_name IN ('page','post','service')")
cats=$(q "SELECT GROUP_CONCAT(CONCAT(g.group_name,'=',(SELECT COUNT(*) FROM exp_categories c WHERE c.group_id=g.group_id)) ORDER BY g.group_name) FROM exp_category_groups g")
boston=$(q "SELECT p.cat_name FROM exp_categories c JOIN exp_categories p ON p.cat_id=c.parent_id WHERE c.cat_name='Boston'")
sha=$(x php $A/tests/acceptance/checks.php sha $C/$B $C/uploads/wp)
files=$(q "SELECT COUNT(*) FROM exp_files WHERE model_type='File' AND upload_location_id=(SELECT ee_id FROM exp_caravan_ids WHERE kind='upload_dir')")
[[ "$counts" == "page=23,post=59,service=3" ]] && r PASS "entry counts per channel match manifest.counts.content" "$counts" || r FAIL "entry counts" "$counts"
[[ "$cats" == *"Categories=68"*"Formats=9"*"Service Areas=3"*"Tags=114"* && "$boston" == Northeast ]] && r PASS "categories per taxonomy; Boston's parent is Northeast" "$cats; Boston → $boston" || r FAIL "categories" "$cats boston=$boston"
[[ "$files" == 37 && "$sha" == "37 ok, 0 bad" ]] && r PASS "37 files registered, every sha256 matches the bundle" "files=$files; $sha" || r FAIL "files" "files=$files $sha"

# 4b. SEO → MetaCraft (when MetaCraft is installed) -------------------------------------------
if [[ "$(x php $A/tests/acceptance/checks.php table-exists exp_metacraft_entries)" == yes ]]; then
  seo=$(q "SELECT CONCAT_WS('|', m.title, m.title_exact, m.description, IFNULL(m.canonical_url,'-'), IFNULL(m.robots_index,'-'), (SELECT file_name FROM exp_files f WHERE f.file_id=m.og_image_file_id)) FROM exp_metacraft_entries m JOIN exp_channel_titles t ON t.entry_id=m.entry_id JOIN exp_channels c ON c.channel_id=t.channel_id WHERE c.channel_name='service' AND t.url_title='web-design'")
  hello=$(q "SELECT m.robots_index FROM exp_metacraft_entries m JOIN exp_channel_titles t ON t.entry_id=m.entry_id JOIN exp_channels c ON c.channel_id=t.channel_id WHERE c.channel_name='post' AND t.url_title='hello-world'")
  rows=$(q "SELECT COUNT(*) FROM exp_metacraft_entries")
  enabled=$(q "SELECT COUNT(*) FROM exp_metacraft_channel_settings s JOIN exp_channels c ON c.channel_id=s.channel_id WHERE c.channel_name IN ('page','post','service') AND s.settings LIKE '%\"enabled\":true%' AND s.settings LIKE '%\"show_tab\":true%'")
  [[ "$seo" == "Web Design Services - My WordPress site|1|Fast, accessible websites designed for growing teams.|-|-|canola2.jpg" && "$hello" == 0 && "$rows" == 85 && "$enabled" == 3 ]] \
    && r PASS "SEO into MetaCraft: resolved title (exact), description, social image; self-canonical and default robots not written; noindex kept; channels enabled with the tab" "web-design: $seo; hello-world robots_index=$hello; rows=$rows; channels enabled=$enabled" \
    || r FAIL "SEO into MetaCraft" "web-design: $seo; hello=$hello rows=$rows enabled=$enabled"
  before=$(q "CHECKSUM TABLE exp_metacraft_entries" | awk '{print $2}')
  ee caravan:import $B --plan=$T/plan.json --only=seo >/dev/null
  q "UPDATE exp_metacraft_entries m JOIN exp_channel_titles t ON t.entry_id=m.entry_id SET m.title='Edited in EE' WHERE t.url_title='web-design'"
  ee caravan:import $B --plan=$T/plan.json --only=seo >/dev/null
  kept=$(q "SELECT m.title FROM exp_metacraft_entries m JOIN exp_channel_titles t ON t.entry_id=m.entry_id WHERE t.url_title='web-design'")
  q "UPDATE exp_metacraft_entries m JOIN exp_channel_titles t ON t.entry_id=m.entry_id SET m.title='Web Design Services - My WordPress site' WHERE t.url_title='web-design'"
  after=$(q "CHECKSUM TABLE exp_metacraft_entries" | awk '{print $2}')
  [[ "$kept" == "Edited in EE" && "$before" == "$after" ]] && r PASS "SEO fill-empty: re-import changes nothing, and an edit made in EE survives it" "edited title after re-import: '$kept'" || r FAIL "SEO fill-empty" "kept='$kept' same=$([[ "$before" == "$after" ]] && echo y || echo n)"
else
  r INFO "SEO checks skipped" "MetaCraft is not installed"
fi

# 4c. Redirects ------------------------------------------------------------------------------
U=https://caravan-ee.ddev.site
hdr() { curl -sk -o /dev/null -D - "$1" | tr -d '\r' | grep -iE '^(HTTP|location)' | tr '\n' ' '; }
rrows=$(q "SELECT GROUP_CONCAT(CONCAT(old_path,'>',new_url) ORDER BY old_path) FROM exp_caravan_redirects WHERE new_url NOT LIKE '%/uploads/%'")
# Format 1.1: every attachment page redirects to its file.
att=$(q "SELECT COUNT(*) FROM exp_caravan_redirects WHERE new_url LIKE '%/uploads/%'")
att_want=$(x "unzip -p $C/$B media.ndjson | grep -c '\"attachment_page\":\"http'")
att_path=$(q "SELECT old_path FROM exp_caravan_redirects WHERE new_url LIKE '%/uploads/%' ORDER BY old_path LIMIT 1")
att_hit=$(hdr "$U$att_path/")
hit=$(hdr "$U/services/web-design/")
hits=$(q "SELECT hits FROM exp_caravan_redirects WHERE old_path='/services/web-design'")
slug=$(hdr "$U/6-1/8-2/")
cp_=$(hdr "$U/admin.php?/cp/login")
J=$(latest_job)
ngx=$(x php $A/tests/acceptance/checks.php nginx-test $C/system/user/cache/caravan/jobs/$J/redirects.nginx.conf)
csv_redirects=$(x "grep -c ',redirect\$' $C/system/user/cache/caravan/jobs/$J/redirects.csv")
if [[ "$rrows" == "/6-1/8-2>/6-1/text-category-blocks,/greek/επίπεδο-2>/greek/page-1811,/greek/επίπεδο-2/επίπεδο-3>/greek/page-1811/page-1813,/services>/service,/services/hosting>/service/hosting,/services/seo-audits>/service/seo-audits,/services/web-design>/service/web-design" && "$hit" == *"301"*"/service/web-design"* && "$hits" -ge 1 && "$slug" == *"301"*"text-category-blocks"* && "$cp_" == *"200"* && "$ngx" == "syntax ok" && "$csv_redirects" == 6 ]]; then
  [[ "$att" == "$att_want" && "$att_hit" == *301*"/uploads/"* ]] && r PASS "attachment pages (format 1.1): each redirects to its file, served over HTTP" "$att of $att_want; GET $att_path/ → $att_hit" || r FAIL "attachment redirects" "rows $att, expected $att_want; GET $att_path/ → $att_hit"
  r PASS "redirects: one 301 per changed final URL (services moved + an old slug + two Greek pages whose slugs EE cannot hold + the services archive), none for unchanged or draft URLs; served over HTTP with hit counts; CP untouched; nginx export valid" "rows: $rrows; GET /services/web-design/ → $hit(hits $hits); CP → $cp_; nginx: $ngx; csv redirect rows: $csv_redirects"
else r FAIL "redirects" "rows=$rrows hit=$hit hits=$hits slug=$slug cp=$cp_ nginx=$ngx csv=$csv_redirects"; fi

# 5. Field spot check ------------------------------------------------------------------------
spot=$(x php $A/tests/acceptance/spot-check.php)
fails=$(echo "$spot" | grep -c '^FAIL'); passes=$(echo "$spot" | grep -c '^PASS')
[[ "$fails" == 0 && "$passes" -ge 15 ]] && r PASS "web-design service: every field type populated correctly ($passes checks)" "$(echo "$spot" | cut -d'|' -f2 | tr '\n' ',' )" || r FAIL "spot check" "$(echo "$spot" | grep FAIL)"

# 6. Content --------------------------------------------------------------------------------
x "php $A/tests/acceptance/dump-entries.php > $T/dump-clean.json"
content=$(x php $A/tests/acceptance/checks.php content $T/dump-clean.json)
[[ "$content" == "0 upload URLs left, "* ]] && r PASS "body HTML: no WordPress upload URLs; media point at EE files (size variants → originals)" "$content" || r FAIL "content rewrite" "$content"

# 7. Members --------------------------------------------------------------------------------
authors=$(q "SELECT COUNT(*) FROM exp_channel_titles t LEFT JOIN exp_members m ON m.member_id=t.author_id WHERE t.entry_id IN (SELECT ee_id FROM exp_caravan_ids WHERE kind='entry') AND m.member_id IS NULL")
[[ "$authors" == 0 ]] && r PASS "match-or-assign: every entry has a valid author" "entries without a member: $authors" || r FAIL "authors" "$authors"

# 8. Idempotency -----------------------------------------------------------------------------
rows() { q "SELECT CONCAT_WS(' ',(SELECT COUNT(*) FROM exp_channel_titles),(SELECT COUNT(*) FROM exp_categories),(SELECT COUNT(*) FROM exp_files),(SELECT COUNT(*) FROM exp_caravan_ids),(SELECT COUNT(*) FROM exp_relationships),(SELECT COUNT(*) FROM exp_fluid_field_data))"; }
before=$(rows)
again=$(ee caravan:import $B --plan=$T/plan.json --media-from=$MEDIA | grep -E '^\s+Entries: ')
after=$(rows)
x "php $A/tests/acceptance/dump-entries.php > $T/dump-again.json"
same=$(x php $A/tests/acceptance/checks.php same $T/dump-clean.json $T/dump-again.json)
[[ "$again" == *updated* && "$again" != *created* && "$before" == "$after" && "$same" == identical ]] && r PASS "re-import: 0 created, all updated; row counts and entry data identical" "$(echo $again); rows (titles cats files ids rels fluid): $after; dump $same" || r FAIL "idempotency" "$again | $before → $after | $same"

v11=$(ee caravan:import $T/v11 --media-from=$MEDIA)
v11e=$(echo "$v11" | grep -E '^\s+Entries: ')
[[ "$v11" == *"Import finished"* && "$v11e" == *updated* && "$v11e" != *created* ]] && r PASS "a format 1.1 bundle with an unknown key on every record imports fine" "$(echo "$v11e" | tr -s ' ')" || r FAIL "1.1 bundle" "$(echo "$v11" | tail -3)"

# 8b. Category images (a term's `image`) ------------------------------------------------------
# Boston's image is set from the bundle and recorded as used; Northeast's is not in the bundle
# (reported); an image an editor gave Formats' first category survives a re-import.
cimg() { q "SELECT IFNULL(c.cat_image,'') FROM exp_categories c JOIN exp_caravan_ids i ON i.ee_id=c.cat_id AND i.kind='term' WHERE c.cat_name='$1' LIMIT 1"; }
wpfile=$(x cat $T/img-media-id)
eefile=$(q "SELECT ee_id FROM exp_caravan_ids WHERE kind='media' AND source_id='$wpfile'")
edited=$(q "SELECT c.cat_id FROM exp_categories c JOIN exp_category_groups g ON g.group_id=c.group_id WHERE g.group_name='Formats' ORDER BY c.cat_id LIMIT 1")
q "UPDATE exp_categories SET cat_image='{file:$eefile:url}' WHERE cat_id=$edited"
img=$(ee caravan:import $T/img --plan=$T/plan.json --media-from=$MEDIA)
boston_img=$(cimg Boston); ne_img=$(cimg Northeast)
usage=$(q "SELECT COUNT(*) FROM exp_file_usage u JOIN exp_categories c ON c.cat_id=u.cat_id WHERE c.cat_name='Boston' AND u.file_id='$eefile'")
kept=$(q "SELECT cat_image FROM exp_categories WHERE cat_id=$edited")
missing=$(x grep -c 'category image' $C/system/user/cache/caravan/jobs/$(latest_job)/report.md)
img2=$(ee caravan:import $T/img --plan=$T/plan.json --media-from=$MEDIA | grep -E '^\s+Categories: ')
q "UPDATE exp_categories SET cat_image=NULL WHERE cat_id=$edited"
[[ -n "$eefile" && "$boston_img" == "{file:$eefile:url}" && -z "$ne_img" && "$usage" == 1 && "$kept" == "{file:$eefile:url}" && "$img" == *"1 image set"* && "$missing" -ge 1 && "$img2" == *"1 image unchanged"* ]] \
  && r PASS "category images: set from the term's image and recorded as used; a missing one is reported; an editor's image survives; re-import changes nothing" "Boston=$boston_img usage=$usage Northeast=${ne_img:-none} edited=$kept; again: $(echo $img2)" \
  || r FAIL "category images" "eefile=$eefile Boston=$boston_img NE=$ne_img usage=$usage kept=$kept missing=$missing | $(echo "$img" | grep -E 'Categories|rror') | $img2"

# 8c. Mason bodies (content.body_editor "mason", the default when Mason is installed) ----------
# Skipped when Mason is not installed. Bodies become Mason documents: images at the imported
# files' URLs, embeds as Embed bricks, links rewritten; pages render through Mason; undo removes
# the Embed brick with the fields.
if [[ "$(q "SELECT COUNT(*) FROM exp_modules WHERE module_name='Mason'")" == 1 ]]; then
  ee caravan:undo --force >/dev/null
  ee caravan:plan $B --plan=$T/plan-mason.json >/dev/null
  editor=$(x php $A/tests/acceptance/checks.php plan-get $T/plan-mason.json content.body_editor)
  mimp=$(ee caravan:import $B --plan=$T/plan-mason.json --media-from=$MEDIA)
  mfields=$(q "SELECT COUNT(*) FROM exp_channel_fields WHERE field_type='mason'")
  brick=$(q "SELECT COUNT(*) FROM exp_mason_bricks b JOIN exp_caravan_ids i ON i.ee_id=b.brick_id AND i.kind='mason_brick' WHERE b.handle='caravan_embed'")
  x "php $A/tests/acceptance/dump-entries.php > $T/dump-mason.json"
  mstats=$(x php $A/tests/acceptance/checks.php mason $T/dump-mason.json wordpress-test.ddev.site)
  curl -sk -o /dev/null "$U/about/page-image-alignment/"
  mpage=$(curl -sk "$U/about/page-image-alignment/"); mimgs=$(echo "$mpage" | grep -o '<img src="/' | wc -l | tr -d ' ')
  ee caravan:undo --force >/dev/null
  left=$(q "SELECT (SELECT COUNT(*) FROM exp_mason_bricks) + (SELECT COUNT(*) FROM exp_channel_fields WHERE field_type='mason')")
  m() { echo "$mstats" | sed -n "s/.*\"$1\":\([0-9]*\).*/\1/p"; }
  [[ "$editor" == mason && "$mfields" == 3 && "$brick" == 1 && "$(m bodies)" -ge 80 && "$(m invalid)" == 0 && "$(m tags)" == 0 && "$(m uploads)" == 0 && "$(m images)" -ge 100 && "$(m bricks)" -ge 10 && "$(m old_links)" == 0 && "$(m relative)" -ge 100 && "$mimgs" -ge 10 && "$mimp" == *"Mason bodies"* && "$left" == 0 ]] \
    && r PASS "Mason: bodies import as Mason documents (images, Embed bricks, rewritten links), pages render through Mason, undo removes the fields and the brick" "$mstats; page images=$mimgs; after undo: $left" \
    || r FAIL "Mason bodies" "editor=$editor fields=$mfields brick=$brick $mstats imgs=$mimgs left=$left | $(echo "$mimp" | grep -E 'Content|rror')"
else
  r SKIP "Mason bodies" "Mason is not installed"
fi

# 8e. Mason bricks from blocks (bundle 1.3: content.blocks) ----------------------------------------
# The 1.3 fixture is the same WordPress site exported with each entry's blocks. Galleries, columns,
# covers, media and text, buttons and file downloads become Caravan's bricks (created with the
# Mason field, which offers them); their files stay EE file tags, their rich text is a Mason
# document, links inside them are rewritten; the pages render (three pages carry the Gallery,
# Column Blocks and Common Blocks posts' blocks: posts have no address on the test site); undo
# removes the bricks.
B13=system/user/addons/caravan/tests/fixtures/caravan-fixture-1.3.zip
if [[ "$(q "SELECT COUNT(*) FROM exp_modules WHERE module_name='Mason'")" == 1 ]]; then
  ee caravan:undo --force >/dev/null
  x php $A/tests/acceptance/checks.php variant-blocks $C/$B13 $T/blocks13 >/dev/null
  ee caravan:plan $T/blocks13 --plan=$T/plan-m13.json >/dev/null
  bimp=$(ee caravan:import $T/blocks13 --plan=$T/plan-m13.json --media-from=$MEDIA)
  bricks=$(q "SELECT GROUP_CONCAT(b.handle ORDER BY b.handle) FROM exp_mason_bricks b JOIN exp_caravan_ids i ON i.ee_id=b.brick_id AND i.kind='mason_brick'")
  offered=$(x php $A/tests/acceptance/checks.php mason-offers caravan_gallery)
  x "php $A/tests/acceptance/dump-entries.php > $T/dump-m13.json"
  bstats=$(x php $A/tests/acceptance/checks.php mason-blocks $T/dump-m13.json wordpress-test.ddev.site)
  bp() { echo "$bstats" | sed -n "s/.*\"$1\":\([0-9]*\).*/\1/p"; }
  curl -sk -o /dev/null "$U/lorem-ipsum/"
  bpage=$(curl -sk "$U/lorem-ipsum/" | tr -d '\n')
  bgal=$(echo "$bpage" | grep -o 'class="caravan-gallery"' | wc -l | tr -d ' ')
  bimg=$(echo "$bpage" | grep -o 'caravan-gallery__item[^>]*><img src="[^"]*/uploads/' | wc -l | tr -d ' ')
  cpage=$(curl -sk "$U/about/page-with-comments-disabled/" | tr -d '\n')
  bcol=$(echo "$cpage" | grep -o 'class="caravan-column"' | wc -l | tr -d ' ')
  opage=$(curl -sk "$U/about/page-image-alignment/" | tr -d '\n')
  bcov=$(echo "$opage" | grep -o 'class="caravan-cover"[^>]*background:url(.https://[^)]*/uploads/' | wc -l | tr -d ' ')
  bfile=$(echo "$opage" | grep -o '<p class="caravan-file"><a href="https://[^"]*/uploads/[^"]*" download>[^<]' | wc -l | tr -d ' ')
  bleak=$(echo "$bpage$cpage$opage" | grep -o '{brick:\|{if \|{file:[0-9]' | wc -l | tr -d ' ')
  ee caravan:undo --force >/dev/null
  bleft=$(q "SELECT COUNT(*) FROM exp_mason_bricks")
  [[ "$bricks" == "caravan_buttons,caravan_columns,caravan_cover,caravan_embed,caravan_file,caravan_gallery,caravan_media_text" && "$offered" -ge 1 \
     && "$(bp bad_values)" == 0 && "$(bp stray_tags)" == 0 && "$(bp uploads)" == 0 && "$(bp old_links)" == 0 && "$(bp rows)" -ge 10 \
     && "$(bp caravan_gallery)" -ge 1 && "$(bp caravan_columns)" -ge 1 \
     && "$bgal" -ge 1 && "$bimg" -ge 2 && "$bcol" -ge 2 && "$bcov" -ge 1 && "$bfile" -ge 1 && "$bleak" == 0 && "$bimp" == *"WordPress blocks as Mason bricks"* && "$bleft" == 0 ]] \
    && r PASS "Mason bricks from blocks: galleries, columns, covers, media and text, buttons and files as Caravan bricks (file tags as values, rich text as documents, links rewritten); pages render them; undo removes the bricks" "$bstats; gallery page: $bgal galleries, $bimg images; columns page: $bcol columns; common blocks page: $bcov covers with images, $bfile file links; template tags left: $bleak; after undo: $bleft bricks" \
    || r FAIL "Mason bricks from blocks" "bricks=$bricks offered=$offered $bstats gal=$bgal img=$bimg col=$bcol cov=$bcov file=$bfile leak=$bleak left=$bleft | $(echo "$bimp" | grep -E 'Content|rror|Mason' | head -5)"
else
  r SKIP "Mason bricks from blocks" "Mason is not installed"
fi

# 8d. PageCraft layouts (content.builder_layout "pagecraft", the default when PageCraft is installed)
# Two pages in the builder variant were built with Elementor. Their layout goes into a PageCraft
# field as native sections, one per builder section; images keep EE file tags, links are
# rewritten; the page renders through PageCraft; other pages show their body; undo removes it.
if [[ "$(q "SELECT COUNT(*) FROM exp_modules WHERE module_name='Page_craft'")" == 1 ]]; then
  ee caravan:undo --force >/dev/null
  ee caravan:plan $T/builder --plan=$T/plan-pc.json >/dev/null
  rte $T/plan-pc.json
  layout=$(x php $A/tests/acceptance/checks.php plan-get $T/plan-pc.json content.builder_layout)
  pimp=$(ee caravan:import $T/builder --plan=$T/plan-pc.json --media-from=$MEDIA)
  pf=$(q "SELECT field_id FROM exp_channel_fields WHERE field_name='page_layout' AND field_type='page_craft'")
  pfilled=$(q "SELECT COUNT(*) FROM exp_channel_data_field_$pf WHERE field_id_$pf <> ''")
  psect=$(q "SELECT SUM((LENGTH(field_id_$pf) - LENGTH(REPLACE(field_id_$pf, 'is-section is-box', ''))) / 17) FROM exp_channel_data_field_$pf")
  ptags=$(q "SELECT COUNT(*) FROM exp_channel_data_field_$pf WHERE field_id_$pf REGEXP '\\{file:[0-9]+:url\\}' AND field_id_$pf LIKE '%/sample-page%'")
  curl -sk -o /dev/null "$U/lorem-ipsum/"
  ppage=$(curl -sk "$U/lorem-ipsum/" | tr -d '\n')
  pplain=$(curl -sk "$U/sample-page/" | tr -d '\n')
  pmd5() { q "SELECT MD5(GROUP_CONCAT(field_id_$pf ORDER BY entry_id)) FROM exp_channel_data_field_$pf"; }
  pbefore=$(pmd5); ee caravan:import $T/builder --plan=$T/plan-pc.json --media-from=$MEDIA >/dev/null; pagain=$([[ "$(pmd5)" == "$pbefore" ]] && echo unchanged || echo CHANGED)
  ee caravan:undo --force >/dev/null
  pleft=$(q "SELECT COUNT(*) FROM exp_channel_fields WHERE field_type='page_craft'")
  [[ "$layout" == pagecraft && -n "$pf" && "$pfilled" == 2 && "${psect%%.*}" == 7 && "$ptags" == 1 \
     && "$ppage" == *'contentbox-runtime.css'* && "$ppage" == *'class="is-section is-box is-section-auto" id="hero"'* && "$ppage" == *'src="'"$U"'/uploads/'* && "$ppage" == *'href="/sample-page"'* \
     && "$pplain" != *'is-section'* && "$pimp" == *"2 page-builder layouts as PageCraft sections"* && "$pagain" == unchanged && "$pleft" == 0 ]] \
    && r PASS "PageCraft: builder pages' layout as native sections (one per builder section, ids kept), file tags and rewritten links, rendered by PageCraft; other pages show the body; re-import unchanged; undo removes the field" "layouts $pfilled, sections ${psect%%.*}; re-import: layouts $pagain; after undo: $pleft" \
    || r FAIL "PageCraft layouts" "layout=$layout field=$pf filled=$pfilled sections=$psect tags=$ptags plain-has-section=$([[ "$pplain" == *is-section* ]] && echo y) left=$pleft | $(echo "$pimp" | grep -E 'Content|rror') | $pagain"
else
  r SKIP "PageCraft layouts" "PageCraft is not installed"
fi

# 8f. PageCraft layouts from the builder's layout tree (bundle 1.3: content.layout) --------------
# The lorem-ipsum page is the exporter's synthetic Elementor page: a section of two columns
# (40.5% and 50%) on a colour, and a container (#cta) of two columns on a global colour with a
# background image. They keep their columns, widths, backgrounds, padding and content width.
if [[ "$(q "SELECT COUNT(*) FROM exp_modules WHERE module_name='Page_craft'")" == 1 ]]; then
  ee caravan:undo --force >/dev/null
  x php $A/tests/acceptance/checks.php variant-layout $C/$B13 $T/layout13 >/dev/null
  ee caravan:plan $T/layout13 --plan=$T/plan-l13.json >/dev/null
  rte $T/plan-l13.json
  limp=$(ee caravan:import $T/layout13 --plan=$T/plan-l13.json --media-from=$MEDIA)
  curl -sk -o /dev/null "$U/lorem-ipsum/"
  lpage=$(curl -sk "$U/lorem-ipsum/" | tr -d '\n')
  lcols=$(echo "$lpage" | grep -o 'class="column" style="width: [0-9.]*%' | sed 's/.*width: //' | tr '\n' ' ')
  lsect=$(echo "$lpage" | grep -o 'class="is-section is-box is-section-auto"' | wc -l | tr -d ' ')
  lbg=$(echo "$lpage" | grep -o 'is-overlay" style="background-color: #123456;"\|is-overlay" style="background-color: #2E7D32;"><div class="is-overlay-bg" style="background-image: url(&quot;https://[^&]*/uploads/' | wc -l | tr -d ' ')
  lmisc=$(echo "$lpage" | grep -o 'id="cta"\|is-content-980\|is-content-800\|padding: 40px 0 40px 0;\|href="/sample-page\|Hello columns\|Second column' | sort -u | wc -l | tr -d ' ')
  lleft=$(echo "$lpage" | grep -o 'elementor-\|data-id=\|{file:' | wc -l | tr -d ' ')
  [[ "$lcols" == "40.5% 50% 50% 50% " && "$lsect" == 2 && "$lbg" == 2 && "$lmisc" == 7 && "$lleft" == 0 && "$limp" == *"PageCraft columns"* ]] \
    && r PASS "PageCraft from the layout tree: sections keep their columns and widths, backgrounds (colour, global colour, image as a file), padding, content width and ids; widgets cleaned, links rewritten" "column widths $lcols; sections $lsect; backgrounds $lbg; ids/widths/padding/links/text $lmisc of 7; builder markup or tags left: $lleft" \
    || r FAIL "PageCraft from the layout tree" "cols=$lcols sections=$lsect bg=$lbg misc=$lmisc left=$lleft | $(echo "$limp" | grep -E 'Content|rror' | head -3)"
else
  r SKIP "PageCraft from the layout tree" "PageCraft is not installed"
fi

# 8g. ACF flexible content as Mason bricks (content.flexible "mason") ---------------------------------
# The services' Sections field (layouts Text block and Image block) becomes a Mason field offering a
# brick per layout, each row a brick; no Fluid field groups are made; the starter template shows
# the bricks (and nothing for an entry without rows); undo removes the bricks. A layout with a field
# of every type the planner gives one checks MasonLayouts against Mason's own brick normalizer.
if [[ "$(q "SELECT COUNT(*) FROM exp_modules WHERE module_name='Mason'")" == 1 ]]; then
  ee caravan:undo --force >/dev/null
  fkinds=$(x php $A/tests/acceptance/checks.php mason-layout-kinds)
  ee caravan:plan $B13 --plan=$T/plan-fx.json >/dev/null
  x php $A/tests/acceptance/checks.php plan-set $T/plan-fx.json content.flexible '"mason"' >/dev/null
  rte $T/plan-fx.json
  fimp=$(ee caravan:import $B13 --plan=$T/plan-fx.json --media-from=$MEDIA)
  fbricks=$(q "SELECT GROUP_CONCAT(b.handle ORDER BY b.handle) FROM exp_mason_bricks b JOIN exp_caravan_ids i ON i.ee_id=b.brick_id AND i.kind='mason_brick'")
  ftype=$(q "SELECT field_type FROM exp_channel_fields WHERE field_name='sections'")
  fgroups=$(q "SELECT COUNT(*) FROM exp_field_groups WHERE short_name LIKE 'sections\\_%'")
  curl -sk -o /dev/null "$U/services/web-design/"
  fpage=$(curl -sk "$U/services/web-design/" | tr -d '\n')
  ftext=$(echo "$fpage" | grep -o 'caravan-layout--sections_text_block' | wc -l | tr -d ' ')
  fimg=$(echo "$fpage" | grep -o 'caravan-layout__image" src="https://[^"]*/uploads/' | wc -l | tr -d ' ')
  fhead=$(echo "$fpage" | grep -o '<h2 class="caravan-layout__heading">Why us</h2>\|<div class="caravan-layout__text"><p>Book a call.</p></div>\|<div class="caravan-layout__caption">Our studio</div>' | sort -u | wc -l | tr -d ' ')
  fleft=$(echo "$fpage" | grep -o '{brick:\|{if \|{file:' | wc -l | tr -d ' ')
  fempty=$(curl -sk "$U/sample-page/" | grep -c '<dt>Sections</dt>\|caravan-layout')
  ee caravan:undo --force >/dev/null
  fafter=$(q "SELECT COUNT(*) FROM exp_mason_bricks WHERE handle LIKE 'sections\\_%'")
  [[ "$fkinds" == "ok 22 fields" && "$fbricks" == "sections_image_block,sections_text_block" && "$ftype" == mason && "$fgroups" == 0 && "$ftext" == 2 && "$fimg" == 1 && "$fhead" == 3 && "$fleft" == 0 && "$fempty" == 0 && "$fafter" == 0 && "$fimp" == *"9 flexible content rows as Mason bricks"* ]] \
    && r PASS "ACF flexible content as Mason: a brick per layout (every planned field type maps to a Mason kind), each row a brick in order with its text, rich text and image; no Fluid groups; undo removes the bricks" "$fkinds; bricks $fbricks; field $ftype; Fluid groups $fgroups; page: text blocks $ftext, images $fimg, values $fhead of 3, tags left $fleft; empty entry shows $fempty; after undo: $fafter" \
    || r FAIL "ACF flexible content as Mason" "kinds=$fkinds bricks=$fbricks type=$ftype groups=$fgroups text=$ftext img=$fimg head=$fhead left=$fleft empty=$fempty after=$fafter | $(echo "$fimp" | grep -E 'Content|rror' | head -3)"
else
  r SKIP "ACF flexible content as Mason" "Mason is not installed"
fi

# 9. Resume ---------------------------------------------------------------------------------
ee caravan:undo --force >/dev/null
crash=$(ddev exec "CARAVAN_DEBUG_DIE_AFTER_RECORDS=470 php system/ee/eecli.php caravan:import $B --plan=$T/plan.json --media-from=$MEDIA" 2>&1 | grep -c "CARAVAN_DEBUG_DIE_AFTER_RECORDS reached")
J=$(latest_job); mid=$(q "SELECT COUNT(*) FROM exp_caravan_ids WHERE kind='entry'"); phase=$(q "SELECT phase FROM exp_caravan_jobs WHERE job_id='$J'")
ee caravan:resume $J >/dev/null
x "php $A/tests/acceptance/dump-entries.php > $T/dump-resumed.json"
same=$(x php $A/tests/acceptance/checks.php same $T/dump-clean.json $T/dump-resumed.json)
dupes=$(q "SELECT COUNT(*) - COUNT(DISTINCT channel_id, url_title) FROM exp_channel_titles")
[[ "$crash" == 1 && "$same" == identical && "$dupes" == 0 ]] && r PASS "crash mid-entries + caravan:resume = clean import, no duplicates" "died in $phase with $mid entries written; resumed; dump $same; duplicate URL titles: $dupes" || r FAIL "resume" "crash=$crash phase=$phase same=$same dupes=$dupes"

# 9b. Slices (the control panel's mode): the same import driven by 2-second slices ---------------
ee caravan:undo --force >/dev/null
first=$(ee caravan:import $B --plan=$T/plan.json --media-from=$MEDIA --slice=1 --batch-size=10)
J=$(latest_job); first_status=$(q "SELECT status FROM exp_caravan_jobs WHERE job_id='$J'"); slices=1
while [[ $slices -lt 120 ]] && ! ee caravan:resume $J --slice=1 | grep -qE "Import finished|already finished"; do slices=$((slices+1)); done
final=$(q "SELECT status FROM exp_caravan_jobs WHERE job_id='$J'")
x "php $A/tests/acceptance/dump-entries.php > $T/dump-slices.json"
same=$(x php $A/tests/acceptance/checks.php same $T/dump-clean.json $T/dump-slices.json)
[[ "$first" == *"Slice done"* && "$first_status" == paused && "$final" == finished && "$same" == identical ]] && r PASS "an import driven only by 1-second slices pauses between them and equals a CLI import" "first slice left the job $first_status; $((slices+1)) slices in all; final $final; dump $same" || r FAIL "slices" "first=$first_status final=$final slices=$slices same=$same"

# 10. Lock ----------------------------------------------------------------------------------
(ddev mysql -N -e "SELECT GET_LOCK('caravan_import_db', 0), SLEEP(20)" >/dev/null 2>&1 &)
sleep 4
li=$(ee caravan:import $B --only=members | grep -c "Another Caravan import")
lr=$(ee caravan:resume $J | grep -cE "Another Caravan import|already finished")
lu=$(ee caravan:undo --force | grep -c "Another Caravan import")
[[ "$li" == 1 && "$lu" == 1 ]] && r PASS "while the lock is held, import and undo refuse with a clear message" "import refused: $li, undo refused: $lu, resume of a finished job: $lr" || r FAIL "lock" "import=$li undo=$lu"
sleep 17

# 11. Report --------------------------------------------------------------------------------
J=$(latest_job); dir=$C/system/user/cache/caravan/jobs/$J
md=$(x "grep -c '^## ' $dir/report.md; grep -c '| links to the old site rewritten |' $dir/report.md")
# Links: every href to the old site still in an RTE field is listed in the report with a reason.
left=$(x php $A/tests/acceptance/checks.php old-links wordpress-test.ddev.site)
unlisted=0; for u in $left; do x "grep -qF -- '$u ' $dir/report.md" || unlisted=$((unlisted+1)); done
rewritten=$(x "grep -oE 'links to the old site rewritten \| [0-9]+' $dir/report.md" | grep -oE '[0-9]+$')
forms=$(x "grep -c 'WordPress comment form, submits to' $dir/report.md; grep -c 'WordPress search block' $dir/report.md" | tr '\n' ' ')
embeds=$(x "awk '/^## Embeds imported as plain links/{on=1;next} /^## /{on=0} on && /^- [a-z_]+\/[^:]+: https?:/' $dir/report.md" | wc -l | tr -d ' ')
redirects=$(x "tail -n +2 $dir/redirects.csv | wc -l" | tr -d ' ')
# With MetaCraft, SEO is imported: the report must not list it as "not imported".
stale=0; [[ "$(x php $A/tests/acceptance/checks.php table-exists exp_metacraft_entries)" == yes ]] && stale=$(x "grep -c 'with SEO values' $dir/report.md" | tr -d ' ')
expected=$(x php $A/tests/acceptance/checks.php redirects-expected $C/$B)
[[ "$redirects" == "$expected" && "$md" == *$'\n'1 && "$stale" == 0 && "${rewritten:-0}" -gt 0 && "$unlisted" == 0 && "$forms" == "1 2 " && "$embeds" == 2 ]] && r PASS "report.md lists fallbacks, unresolved references, the forms to rebuild (search, comment) and the 2 embeds left as links; ${rewritten:-0} links to the old site rewritten, the $(echo $left | wc -w | tr -d ' ') left each listed with a reason (SEO not listed as missing); redirects.csv has one row per permalink and old slug" "$(echo $md | cut -d' ' -f1) report sections; redirects.csv rows $redirects (expected $expected)" || r FAIL "report" "md=$md redirects=$redirects expected=$expected embeds=$embeds"

# 12. Members: match-or-create ----------------------------------------------------------------
ee caravan:undo --force >/dev/null
x php $A/tests/acceptance/checks.php plan-members $T/plan.json match-or-create >/dev/null
has_mail=$(x php $A/tests/acceptance/checks.php table-exists exp_email_console_cache)
mails_before=$([[ "$has_mail" == yes ]] && q "SELECT COUNT(*) FROM exp_email_console_cache" || echo 0)
ee caravan:import $B --plan=$T/plan.json --only=structure >/dev/null; ee caravan:import $B --plan=$T/plan.json --only=members >/dev/null
created=$(q "SELECT GROUP_CONCAT(CONCAT(m.username,'/',IF(m.password LIKE '\$2y\$%' OR LENGTH(m.password) >= 60,'hashed','PLAIN')) ORDER BY m.username) FROM exp_members m JOIN exp_caravan_ids i ON i.ee_id=m.member_id AND i.kind='user' AND i.created_by_caravan=1")
mails_after=$([[ "$has_mail" == yes ]] && q "SELECT COUNT(*) FROM exp_email_console_cache" || echo 0)
n=$(echo "$created" | tr ',' '\n' | grep -c /hashed)
[[ "$n" == 3 && "$mails_before" == "$mails_after" ]] && r PASS "match-or-create (--no-pii bundle): 3 members with hashed random passwords, no email sent" "$created (username/password); emails queued: $mails_before → $mails_after" || r FAIL "match-or-create" "$created mails ${mails_before}→${mails_after}"

# 13. Undo ----------------------------------------------------------------------------------
ee caravan:undo --force >/dev/null
checksums > /tmp/caravan-acc-undone
d=$(diff /tmp/caravan-acc-pristine /tmp/caravan-acc-undone | grep '^>' | awk '{print $2}' | tr '\n' ' ')
left=$(x "ls $C/uploads/wp 2>/dev/null | wc -l" | tr -d ' ')
left=$((left + $(q "SELECT COUNT(*) FROM exp_caravan_redirects")))
reindex_only=$(q "SELECT COUNT(*) FROM exp_config WHERE \`key\`='search_reindex_needed'")
pages_now=$(x php $A/tests/acceptance/checks.php site-pages)
other=$(echo "$d" | tr ' ' '\n' | grep . | grep -vxE 'db\.exp_config|db\.exp_sites' | tr '\n' ' ')
if [[ -z "$other" && "$reindex_only" == 1 && "$pages_now" == "$pages_pristine" ]] && [[ "$left" == 0 ]]; then
  r PASS "undo returns every exp_* table to its pre-import checksum and removes the files" "tables differing: ${d:-none}(exp_config: only EE's search_reindex_needed timestamp; exp_sites: Structure's site_pages URIs and templates unchanged); files left: $left"
else r FAIL "undo" "differing: $d; files left: $left"; fi

# 13b. A real site's names ---------------------------------------------------------------------
# Found migrating a Hostinger + Elementor + Meta Box site: three taxonomies labelled
# "Categories", a custom post type labelled "Posts", and plugin post types that are not content.
CK=$C/system/user/addons/caravan/tests/acceptance/checks.php
x php $CK clash $C/$B $T >/dev/null
CL=$T/clash
ee caravan:plan $CL --plan=$T/clash-plan.json >/dev/null
rte $T/clash-plan.json
names=$(x php $CK plan-names $T/clash-plan.json)
want="channels: page=Pages post=Posts service=Service elementor_library=off acme_log=off; category groups: category=Categories post_format=Formats post_tag=Tags service_area=Service Area elementor_library_category=off;"
[[ "$names" == "$want"* && "$names" == *"Service (WordPress)"* ]] && r PASS "clashing WordPress labels get unique EE names; builder templates and non-public post types (and their taxonomies) start off" "$names" || r FAIL "unique names / default-off types" "$names"

checksums > /tmp/caravan-acc-c0
x cp $T/clash-plan.json $T/clash-bad.json; x php $CK plan-title $T/clash-bad.json service=Posts >/dev/null
bad=$(ee caravan:import $CL --plan=$T/clash-bad.json)
checksums > /tmp/caravan-acc-c1
q "INSERT INTO exp_channels (site_id, channel_name, channel_title, channel_lang, channel_url, deft_status) VALUES (1, 'clash_probe', 'Service', 'en', '', 'open')"
checksums > /tmp/caravan-acc-c2
probe=$(ee caravan:import $CL --plan=$T/clash-plan.json)
checksums > /tmp/caravan-acc-c3
q "DELETE FROM exp_channels WHERE channel_name = 'clash_probe'"
if [[ "$bad" == *'channel title "Posts" is used twice'* && "$probe" == *'channel title "Service"'*'Nothing was imported'* ]] \
  && diff -q /tmp/caravan-acc-c0 /tmp/caravan-acc-c1 >/dev/null && diff -q /tmp/caravan-acc-c2 /tmp/caravan-acc-c3 >/dev/null; then
  r PASS "name clashes stop the import before anything is written: in the plan itself, and with an existing EE channel" "$(echo "$bad" | grep -m1 'used twice' | tr -s ' '); $(echo "$probe" | grep -m1 'existing channel' | tr -s ' ')"
else r FAIL "clash refusal" "plan: $(echo "$bad" | tail -3 | tr '\n' ' ') | site: $(echo "$probe" | tail -3 | tr '\n' ' ') | $(diff /tmp/caravan-acc-c0 /tmp/caravan-acc-c1 | head -2) $(diff /tmp/caravan-acc-c2 /tmp/caravan-acc-c3 | head -2)"; fi

out=$(ee caravan:import $CL --plan=$T/clash-plan.json)
pw=$(x php $CK status template-password-protected)
groups=$(q "SELECT GROUP_CONCAT(group_name ORDER BY group_name SEPARATOR ', ') FROM exp_category_groups g JOIN exp_caravan_ids i ON i.ee_id = g.group_id AND i.kind = 'taxonomy' AND i.source_site = 'https://clash-test.example'")
[[ "$out" == *"Import finished"* && "$pw" == closed && "$groups" == "Categories, Formats, Service Area, Tags" ]] && r PASS "the default plan imports such a site with no edits; a password-protected post arrives closed" "category groups: $groups; password-protected post: $pw" || r FAIL "clash import" "$(echo "$out" | grep -iE 'failed|finished' | head -2) groups=$groups password=$pw"
ee caravan:undo --source=https://clash-test.example --force >/dev/null

# 14. Memory (informational; needs import-bundles/big-2000.zip, see tests/fixtures/README.md) --
if [[ -f "$BIG" ]]; then
  ee caravan:import $BIG --only=structure >/dev/null
  mem=$(ee caravan:import $BIG --only=entries --debug | grep 'entries:post' | sed -n '1p;$p' | sed -E 's/.*entries:post +([0-9]+\/[0-9]+).*memory ([0-9.]+ MB), peak ([0-9.]+ MB).*/\1: \2 (peak \3)/' | tr '\n' ' ')
  r INFO "memory over the 2,000-post bundle (first and last batch)" "$mem"
  ee caravan:undo --force >/dev/null
else
  r INFO "memory check skipped" "$BIG not found"
fi

# 15. Code and install/uninstall ----------------------------------------------------------------
lint=$(x "find $A -name '*.php' -not -path '*/tests/*' -print0 | xargs -0 -n1 php -l | grep -vc '^No syntax errors'")
[[ "$lint" == 0 ]] && r PASS "php -l clean on every add-on file" "files with errors: $lint" || r FAIL "lint" "$lint"

ee caravan:import $B --plan=$T/plan.json --media-from=$MEDIA >/dev/null
entries=$(q "SELECT COUNT(*) FROM exp_channel_titles")
ids_before=$(q "SELECT COUNT(*) FROM exp_caravan_ids")
ddev exec -s db "mysqldump db exp_caravan_ids exp_caravan_jobs exp_caravan_redirects > /tmp/caravan-acc-tables.sql" 2>/dev/null
un=$(ee addons:uninstall --addon=caravan | tail -1)
tables=$(q "SHOW TABLES LIKE 'exp_caravan%'" | wc -l | tr -d ' '); kept=$(q "SELECT COUNT(*) FROM exp_channel_titles")
in=$(ee addons:install --addon=caravan | tail -1); tables2=$(q "SHOW TABLES LIKE 'exp_caravan%'" | wc -l | tr -d ' ')
ddev exec -s db "mysql db < /tmp/caravan-acc-tables.sql && rm -f /tmp/caravan-acc-tables.sql" 2>/dev/null
ids_after=$(q "SELECT COUNT(*) FROM exp_caravan_ids")
if [[ "$ids_after" != "$ids_before" ]]; then
  r FAIL "restore Caravan's tables after the uninstall check" "identity rows before $ids_before, after $ids_after: the imported content is no longer undoable. Rebuild the test site."
fi
[[ "$tables" == 0 && "$kept" == "$entries" && "$tables2" == 3 && "$ids_after" == "$ids_before" ]] && r PASS "uninstall drops exp_caravan_* and leaves imported content; install recreates them" "$un; caravan tables after uninstall: $tables; entries kept: $kept/$entries; after install: $tables2; identity rows restored: $ids_after/$ids_before" || r FAIL "install/uninstall" "tables=$tables kept=$kept/$entries tables2=$tables2"

# 16. A second WordPress site alongside the first ------------------------------------------------
# The fixture is imported again here. The clash bundle (another source site) reuses the same
# ACF field names, so its fields and Fluid layout groups need names of their own.
fixture_ids=$(q "SELECT COUNT(*) FROM exp_caravan_ids WHERE source_site='https://wordpress-test.ddev.site'")
ee caravan:plan $CL --plan=$T/second.json >/dev/null
rte $T/second.json
second=$(ee caravan:import $CL --plan=$T/second.json)
layouts=$(q "SELECT GROUP_CONCAT(g.group_name SEPARATOR ' | ') FROM exp_field_groups g JOIN exp_caravan_ids i ON i.ee_id = g.group_id AND i.kind = 'field_group' AND i.source_site = 'https://clash-test.example' WHERE g.group_name LIKE 'Sections:%'")
ee caravan:undo --source=https://clash-test.example --force >/dev/null
fixture_after=$(q "SELECT COUNT(*) FROM exp_caravan_ids WHERE source_site='https://wordpress-test.ddev.site'")
[[ "$second" == *"Import finished"* && "$layouts" == *"sections_2_"* && "$fixture_after" == "$fixture_ids" ]] && r PASS "a second WordPress site imports alongside the first (own field and layout group names); undoing it leaves the first intact" "layout groups: $layouts; fixture identity rows $fixture_ids → $fixture_after" || r FAIL "second site" "$(echo "$second" | grep -iE 'failed|finished' | head -2) layouts=$layouts fixture $fixture_ids → $fixture_after"

# 17. Format 1.1: comments, Structure tree and navigation, menus -----------------------------------
# The fixture's classic "All Pages" menu (18 pages, 11 nested) is made the main menu so the tree
# is checked against a known shape; a throwaway template group lets the pages render.
U=https://caravan-ee.ddev.site
CK=$C/system/user/addons/caravan/tests/acceptance/checks.php
ee caravan:undo --force >/dev/null
TG=$C/system/user/templates/default_site/caravan_acceptance.group
x "mkdir -p $TG && printf '%s' 'PAGE:{exp:channel:entries limit=\"1\" require_entry=\"yes\" dynamic=\"yes\"}{title}{/exp:channel:entries}|NAV:{exp:structure:nav max_depth=\"1\" show_depth=\"1\"}' > $TG/page.html"
# EE creates a template from its file on a front-end request, except when Strict URLs is off and
# the site has no default template group (as here, after the undo): it 404s first. Turn Strict
# URLs on for that one request.
strict0=$(q "SELECT value FROM exp_config WHERE site_id = 1 AND \`key\` = 'strict_urls'")
q "UPDATE exp_config SET value = 'y' WHERE site_id = 1 AND \`key\` = 'strict_urls'" >/dev/null
curl -sk -o /dev/null "$U/caravan_acceptance/page"
q "UPDATE exp_config SET value = '${strict0:-n}' WHERE site_id = 1 AND \`key\` = 'strict_urls'" >/dev/null
TID=$(q "SELECT t.template_id FROM exp_templates t JOIN exp_template_groups g USING(group_id) WHERE g.group_name='caravan_acceptance' AND t.template_name='page'")
P11=$T/p11.json
ee caravan:plan $B --plan=$P11 >/dev/null
rte $P11
x php $CK plan-set $P11 structure.main_menu '{"id":179,"source":"classic","name":"All Pages","why":"acceptance"}' >/dev/null
x php $CK plan-set $P11 structure.template_id "${TID:-0}" >/dev/null
out=$(ee caravan:import $B --plan=$P11 --media-from=$MEDIA)
J=$(latest_job); dir=$C/system/user/cache/caravan/jobs/$J

cm=$(q "SELECT CONCAT(SUM(status='o'),'/',SUM(status='p')) FROM exp_comments")
cm_bad=$(q "SELECT COUNT(*) FROM exp_channel_titles t WHERE t.comment_total <> (SELECT COUNT(*) FROM exp_comments c WHERE c.entry_id = t.entry_id AND c.status = 'o')")
cm_replies=$(x "grep -oE 'replies flattened[^|]*\\| [0-9]+' $dir/report.md" | grep -oE '[0-9]+$')
[[ "$out" == *"Import finished"* && "$cm" == "32/3" && "$cm_bad" == 0 && "$cm_replies" == 10 ]] && r PASS "comments: 32 open and 3 pending in the Comment module, 10 replies flattened, every entry's comment_total right" "open/pending $cm; entries with a wrong total: $cm_bad; replies $cm_replies" || r FAIL "comments" "open/pending=$cm wrong totals=$cm_bad replies=$cm_replies $(echo "$out" | grep -iE 'failed' | head -1)"

tree=$(x php $CK structure-vs-menu $C/$B classic:179 https://wordpress-test.ddev.site)
child=$(q "SELECT s.entry_id FROM exp_structure s JOIN exp_caravan_ids i ON i.ee_id = s.entry_id AND i.kind = 'entry' WHERE s.parent_id > 0 ORDER BY s.lft LIMIT 1")
curi=$(x php $CK page-uri "$child"); ctitle=$(q "SELECT title FROM exp_channel_titles WHERE entry_id = '$child'")
page=$(curl -sk "$U$curi" | tr -d '\n'); top=$(q "SELECT t.title FROM exp_structure s JOIN exp_caravan_ids i ON i.ee_id = s.entry_id AND i.kind = 'entry' JOIN exp_channel_titles t ON t.entry_id = s.entry_id WHERE s.parent_id = 0 AND s.hidden = 'n' ORDER BY s.lft LIMIT 1")
[[ "$tree" == "tree matches"* && "$page" == *"PAGE:$ctitle"* && "$page" == *"$top"* ]] && r PASS "Structure: the tree matches the main menu (order, nesting); a nested page renders at its Structure URL; {exp:structure:nav} lists the menu's pages" "$tree; GET $curi → PAGE:$ctitle; nav includes $top" || r FAIL "Structure" "$tree; $curi page=$(echo "$page" | cut -c1-120) top=$top"

menus=$(x "php -r 'echo count(json_decode(file_get_contents(\"$dir/menus.json\"), true));'")
att_links=$(x "grep -oE 'attachment-page links pointed at their files \\| [0-9]+' $dir/report.md" | grep -oE '[0-9]+$')
att_left=$(x "grep -c '(attachment page)' $dir/report.md")
[[ "$menus" == 7 && $(x "grep -c '^## Menus' $dir/report.md") == 1 && "${att_links:-0}" -gt 0 && "$att_left" == 0 ]] && r PASS "menus: all 7 in the report and menus.json; links to attachment pages point at the files" "menus $menus; attachment links rewritten ${att_links:-0}; attachment-page leftovers $att_left" || r FAIL "menus / attachment links" "menus=$menus att_links=$att_links att_left=$att_left"

snap() { q "SELECT entry_id,parent_id,lft,rgt,hidden,structure_url_title,listing_cid,template_id FROM exp_structure ORDER BY lft"; q "SELECT * FROM exp_structure_channels ORDER BY channel_id"; q "SELECT MD5(site_pages) FROM exp_sites"; q "SELECT comment_id,entry_id,status,comment_date FROM exp_comments ORDER BY comment_id"; }
snap > /tmp/caravan-acc-s1; ee caravan:import $B --plan=$P11 --media-from=$MEDIA >/dev/null; snap > /tmp/caravan-acc-s2
ee caravan:undo --force >/dev/null
s_after=$(q "SELECT COUNT(*) FROM exp_structure"); schan_after=$(q "SELECT GROUP_CONCAT(CONCAT(channel_id,':',type,':',template_id) ORDER BY channel_id) FROM exp_structure_channels")
pages_after=$(x php $A/tests/acceptance/checks.php site-pages); c_after=$(q "SELECT COUNT(*) FROM exp_comments")
if diff -q /tmp/caravan-acc-s1 /tmp/caravan-acc-s2 >/dev/null && [[ "$s_after" == "$structure_pristine" && "$schan_after" == "$schan_pristine" && "$pages_after" == "$pages_pristine" && "$c_after" == 0 ]]; then
  r PASS "re-import changes nothing in Structure, site_pages or comments; undo restores Structure (nodes, channel roles, site_pages) and removes the comments" "nodes $s_after, roles $schan_after"
else r FAIL "Structure re-import / undo" "reimport: $(diff /tmp/caravan-acc-s1 /tmp/caravan-acc-s2 | head -3 | tr '\n' ' ') nodes $s_after (want $structure_pristine) roles $schan_after (want $schan_pristine) comments $c_after"; fi
x rm -rf $TG; q "DELETE t, g FROM exp_templates t JOIN exp_template_groups g USING(group_id) WHERE g.group_name = 'caravan_acceptance'" >/dev/null

# 19. Starter templates, menu snippets, Strict URLs, summaries, dry-run previews (Prompt 5) -----
# With Strict URLs on (restored afterwards) and no Caravan templates on the site. Pages are
# fetched logged out, so EE Pro's front-end editing adds nothing.
strict0=$(q "SELECT value FROM exp_config WHERE site_id = 1 AND \`key\` = 'strict_urls'")
setstrict() { q "UPDATE exp_config SET value = '$1' WHERE site_id = 1 AND \`key\` = 'strict_urls'" >/dev/null; }
setstrict y
routes0=$(q "SELECT COUNT(*) FROM exp_template_routes")
P19=$T/p19.json
ee caravan:plan $B --plan=$P19 >/dev/null
rte $P19
defaults=$(x php $CK plan-get $P19 templates.create structure.template_id menus.snippets)
G=$(x php $CK plan-get $P19 templates.group)
x php $CK plan-set $P19 structure.main_menu '{"id":179,"source":"classic","name":"All Pages","why":"acceptance"}' >/dev/null
x php $CK plan-set $P19 structure.listings '{"post":703}' >/dev/null
x "cp $P19 $T/p19-root.json"
x php $CK plan-set $T/p19-root.json structure.listings '{}' >/dev/null
x php $CK plan-channel-set $T/p19-root.json post url_pattern '"/{url_title}"' >/dev/null
warn_on=$(ee caravan:import $B --plan=$T/p19-root.json --media-from=$MEDIA --dry-run | grep -c 'Strict URLs on')
setstrict n
warn_off=$(ee caravan:import $B --plan=$T/p19-root.json --media-from=$MEDIA --dry-run | grep -c 'Strict URLs on')
setstrict y
[[ "$defaults" == "true starter true" && "$warn_on" -ge 1 && "$warn_off" == 0 ]] && r PASS "default plan: starter templates in a new group, Structure pages use them, menu snippets on; the Strict URLs warning appears only while Strict URLs is on and posts keep /{url_title}" "templates.create structure.template_id menus.snippets = $defaults; group $G; warning on/off $warn_on/$warn_off" || r FAIL "starter defaults / Strict URLs warning" "defaults=$defaults warn_on=$warn_on warn_off=$warn_off"

dry=$(ee caravan:import $B --plan=$P19 --media-from=$MEDIA --dry-run)
[[ "$dry" == *"Comments: 32 open and 3 pending"* && "$dry" == *"Home page:"* && "$dry" == *"Top level, in menu order:"* && "$dry" == *"Posts listed under a Blog page (/blog"* && "$dry" == *"Template: the starter template $G/page"* && "$dry" == *"Template group $G (new"* && "$dry" == *"{caravan_menu_"* && "$dry" != *'{"'* ]] && r PASS "the dry run previews comments, the Structure tree (home, top level, listing, template), the starter templates and menu snippets, in sentences" "$(echo "$dry" | grep -E 'Comments:|Top level|Template group' | tr -s ' ' | tr '\n' ';' | cut -c1-220)" || r FAIL "dry run previews" "$(echo "$dry" | head -30 | tr '\n' ';' | cut -c1-400)"

out=$(ee caravan:import $B --plan=$P19 --media-from=$MEDIA)
J=$(latest_job)
fails=""; n=0; shown=0
first=""
for u in $(x php $CK caravan-pages) $(x php $CK route-urls service services); do
  first=${first:-$u}
  n=$((n+1)); page=$(curl -sk "$U$u" | tr -d '\n'); code=$(curl -sk -o /dev/null -w '%{http_code}' "$U$u")
  [[ "$code" == 200 && "$page" == *"<h1>"* && "$page" == *'<header class="site">'*'<nav><ul'* && "$page" != *'{exp:comment'* && "$page" != *'{comment}'* ]] || fails="$fails $u:$code"
  shown=$(( shown + $(echo "$page" | grep -o '<article class="comment">' | wc -l) ))
done
# Every approved comment on a public entry shows once, on its page (pending ones stay hidden, and
# so does the password-protected post, imported closed).
open_comments=$(q "SELECT COUNT(*) FROM exp_comments c JOIN exp_channel_titles t USING (entry_id) WHERE c.status = 'o' AND t.status = 'open'")
# A channel list's later pages are the list, not an entry called "P20"; an unknown entry is a 404.
list=$(x php $CK route-urls service services | tr ' ' '\n' | sed -n 1p | cut -d/ -f2)
lp=$(curl -sk -w 'HTTP:%{http_code}' "$U/$list/P20"); lmiss=$(curl -sk -o /dev/null -w '%{http_code}' "$U/$list/no-such-entry")
[[ "$lp" == *'<div class="listing">'*"HTTP:200" && "$lmiss" == 404 ]] || fails="$fails /$list/P20:${lp##*HTTP:} /$list/no-such-entry:$lmiss"
snip=$(q "SELECT snippet_name FROM exp_snippets WHERE snippet_name LIKE 'caravan_menu_%' ORDER BY snippet_name" | tr '\n' ' ')
footer=$(curl -sk "$U$first" | tr -d '\n' | grep -o '<footer class="site">.*</footer>' | grep -c '<nav> *<ul> *<li><a ')
# Field groups on the entry page: the Web Design service's ACF fields, each in its own form.
wd=$(x php $CK route-urls service services | tr ' ' '\n' | grep '/web-design$' | head -1)
wdp=$(curl -sk "$U$wd" | tr -d '\n')
wdmain=$(echo "$wdp" | sed 's/<style.*<\/style>//')
wdok=0
[[ "$wdp" == *'<dl class="fields">'* && "$wdp" == *'<dd>Web Design for growing teams</dd>'* && "$wdp" == *'<dd>March 1, 2025</dd>'* \
  && "$wdp" == *'<td>Kickoff workshop</td><td>Yes</td>'* && "$wdp" == *'">Get a quote</a>'* && "$wdp" == *'<dt>Featured</dt><dd>Yes</dd>'* \
  && $(echo "$wdmain" | grep -o '<dt>Gallery</dt><dd>.*</dd>' | grep -o '<img ' | wc -l) -ge 1 && "$wdmain" != *'{exp:'* && $(echo "$wdmain" | grep -cE '\{[a-z_]+(:[a-z_]+)*\}') == 0 ]] && wdok=1
[[ "$wdok" == 1 ]] && r PASS "entry pages list the entry's field-group fields: text, a date in WordPress's own zone, a repeater as a table, a link with its title, a toggle, gallery images; no unparsed tags" "$wd" || r FAIL "field-group fields on the entry page" "$wd: $(echo "$wdp" | grep -o '<dl class="fields">.*</dl>' | cut -c1-600)"
[[ "$out" == *"Import finished"* && "$out" == *"Entries: "* && "$out" != *'{"'* && $n -gt 40 && -z "$fails" && -n "$snip" && "$footer" == 1 && "$shown" == "$open_comments" ]] && r PASS "into a site with no templates: every Structure page, every post (listed under Blog) and every service (template route, Strict URLs on) returns 200 with the main menu and its approved comments; the footer menu snippet is on the page; the CLI summary is sentences" "$n URLs fetched; comments shown $shown of $open_comments approved; snippets: $snip" || r FAIL "starter templates render" "n=$n fails=[$(echo $fails | cut -c1-300)] snippets=[$snip] footer=$footer comments=$shown/$open_comments $(echo "$out" | grep -iE 'failed|error' | head -2)"

# Category and tag archives at their WordPress URLs (nested three deep in the fixture); links to
# them in content now point there, so the report lists none as an archive page left unchanged.
arch_fail=""
for u in /category/block/ /category/parent/child-1/child-2/ /tag/content-2/; do
  page=$(curl -sk "$U$u" | tr -d '\n'); code=$(curl -sk -o /dev/null -w '%{http_code}' "$U$u")
  [[ "$code" == 200 && "$page" == *"<h1>"* && "$page" == *'<article>'*'<h2><a href="'* ]] || arch_fail="$arch_fail $u:$code"
done
# Page 2 is linked from page 1, answers, and shows other entries.
arch_t() { curl -sk "$U$1" | grep -o '<h2><a href="[^"]*"' | sort; }
arch_next=$(curl -sk "$U/category/classic/" | grep -c 'category/classic/P20"')
arch_p1=$(arch_t /category/classic/); arch_p2=$(arch_t /category/classic/P20)
arch_same=$(comm -12 <(echo "$arch_p1") <(echo "$arch_p2") | wc -l | tr -d ' ')
[[ "$arch_next" -ge 1 && -n "$arch_p1" && -n "$arch_p2" && "$arch_same" == 0 ]] || arch_fail="$arch_fail page2(next=$arch_next same=$arch_same)"
arch_miss=$(curl -sk -o /dev/null -w '%{http_code}' "$U/category/no-such-category/")
arch_left=$(x "grep -c ' archive page: ' $C/system/user/cache/caravan/jobs/$J/report.md")
[[ -z "$arch_fail" && "$arch_miss" == 404 && "$arch_left" == 0 && "$dry" == *"archive_category_3 (/category/{p1}/{p2}/{cat}/{page:pagination})"* && "$dry" == *"archive_tag (/tag/{cat}/{page:pagination})"* ]] && r PASS "category and tag archives answer at their WordPress URLs (three levels deep) and list their entries; an unknown category is a 404; content links to archives are rewritten, none left in the report" "/category/block/, /category/parent/child-1/child-2/, /tag/content-2/ → 200" || r FAIL "term archives" "fails=[$arch_fail] unknown=$arch_miss left in report=$arch_left $(echo "$dry" | grep -o 'archive_[^,]*' | tr '\n' ' ')"

TPL=$C/system/user/templates/default_site/$G.group
x "printf '\n<!-- edited -->\n' >> $TPL/page.html"
curl -sk -o /dev/null "$U/"
ee caravan:import $B --plan=$P19 --media-from=$MEDIA >/dev/null
J=$(latest_job); kept=$(x "tail -1 $TPL/page.html"); noted=$(x "grep -c '$G/page was edited after Caravan created it' $C/system/user/cache/caravan/jobs/$J/report.md")
undo=$(ee caravan:undo --force)
left=$(q "SELECT GROUP_CONCAT(t.template_name) FROM exp_templates t JOIN exp_template_groups g USING (group_id) WHERE g.group_name = '$G'")
snip_left=$(q "SELECT COUNT(*) FROM exp_snippets WHERE snippet_name LIKE 'caravan_menu_%'")
[[ "$kept" == "<!-- edited -->" && "$noted" == 1 && "$left" == page && "$snip_left" == 0 && "$undo" == *"Kept starter template $G/page"* ]] && r PASS "an edited starter template survives re-import (reported) and undo, which removes every other starter template and the snippets and keeps the group" "left in $G: $left; snippets left $snip_left" || r FAIL "edited starter template" "kept=$kept noted=$noted left=$left snippets=$snip_left $(echo "$undo" | grep -E 'Kept snippet' | head -2 | tr '\n' ' ')"
x rm -rf $TPL; q "DELETE t, g FROM exp_templates t JOIN exp_template_groups g USING (group_id) WHERE g.group_name = '$G'" >/dev/null

ee caravan:import $B --plan=$P19 --media-from=$MEDIA >/dev/null
ee caravan:undo --force >/dev/null
g_left=$(q "SELECT COUNT(*) FROM exp_template_groups WHERE group_name = '$G'"); routes_left=$(q "SELECT COUNT(*) FROM exp_template_routes")
schan_after=$(q "SELECT GROUP_CONCAT(CONCAT(channel_id,':',type,':',template_id) ORDER BY channel_id) FROM exp_structure_channels")
[[ "$g_left" == 0 && "$routes_left" == "$routes0" && $(x "test -d $TPL && echo yes || echo no") == no && "$schan_after" == "$schan_pristine" ]] && r PASS "undo without edits removes the starter group, its templates, routes, files and the snippets; Structure's channel templates are as before" "roles $schan_after" || r FAIL "starter undo" "groups=$g_left routes=$routes_left (want $routes0) roles=$schan_after (want $schan_pristine)"

# 19b. Non-Latin slugs, query links, unknown addresses (second trial) ------------------------------
# EE cannot hold such slugs (routes, category rules, Structure): a Japanese post used to take the
# blog page's own address. With Strict URLs off an unknown address used to be a blank page (200).
setstrict n
other=$(x php $CK nonlatin $C/$B $T)
NL=$T/p-nonlatin.json
ee caravan:plan $T/nonlatin --plan=$NL >/dev/null
rte $NL
x php $CK plan-set $NL structure.listings '{"post":703}' >/dev/null
x php $CK plan-set $NL redirects.enabled true >/dev/null
nl_out=$(ee caravan:import $T/nonlatin --plan=$NL --media-from=$MEDIA)
J=$(latest_job); nl_fail=""
blog=$(curl -sk -o /dev/null -w '%{http_code} %{redirect_url}' "$U/blog"); blog_h1=$(curl -skL "$U/blog" | grep -o '<h1>[^<]*' | head -1)
[[ "$blog" == "200 " && "$blog_h1" == "<h1>a Blog page"* ]] || nl_fail="$nl_fail blog($blog $blog_h1)"
JP=%e6%97%a5%e6%9c%ac%e8%aa%9e
[[ "$(curl -skL "$U/uncategorized/$JP/" | grep -c '<h1>Hello world!')" == 1 ]] || nl_fail="$nl_fail old-post-url"
nl_cat=$(curl -skL -w 'HTTP:%{http_code}' "$U/category/$JP/" | tr -d '\n'); [[ "$nl_cat" == *'<h1>6.1'*'<article>'*"HTTP:200" ]] || nl_fail="$nl_fail old-category-url"
nl_titles=$(q "SELECT (SELECT url_title FROM exp_channel_titles WHERE title='Hello world!'), (SELECT cat_url_title FROM exp_categories WHERE cat_name='6.1')" | tr '\t' ' ')
[[ "$nl_titles" == "post-1 category-2" ]] || nl_fail="$nl_fail slugs($nl_titles)"
nl_uris=$(q "SELECT site_pages FROM exp_sites WHERE site_id=1" | base64 -d | grep -oE 's:[0-9]+:"/[^"]*"' | sort | uniq -d | wc -l | tr -d ' ')
[[ "$nl_uris" == 0 ]] || nl_fail="$nl_fail duplicate-uris($nl_uris)"
nl_post=$(curl -skL "$U/uncategorized/$JP/" | tr -d '\n' | grep -oE '<a href="[^"]*">link' | tr '\n' ' ')
other_title=$(q "SELECT t.url_title FROM exp_channel_titles t JOIN exp_caravan_ids i ON i.ee_id=t.entry_id AND i.kind='entry' WHERE i.source_id='$other'")
[[ "$nl_post" == *"/blog/$other_title/\">"*"/category/uncategorized\">"*"?p=999999\">"*"?utm_source=x\">"*"/blog/$other_title/?utm_source=y\">"*"/services\">"*"/all-pages\">"* ]] || nl_fail="$nl_fail links($nl_post)"
nl_rep=$(ddev exec cat $C/system/user/cache/caravan/jobs/$J/report.json | python3 -c 'import json,sys; t=json.dumps(json.load(sys.stdin), ensure_ascii=False); print(sum(w in t for w in ("the slug 日本語 is now post-1 ", "the slug 日本語 is now category-2 ", "?p=999999 (no exported entry")))')
[[ "$nl_rep" == 3 ]] || nl_fail="$nl_fail report($nl_rep)"
for u in /no-such-page /a/b/c; do code=$(curl -sk -o /dev/null -w '%{http_code}' "$U$u"); [[ "$code" == 404 ]] || nl_fail="$nl_fail $u:$code"; done
# Content type archives: services' own list, and a list made for pages (they live in Structure).
for u in /services /all-pages /all-pages/P20; do ta=$(curl -sk -w 'HTTP:%{http_code}' "$U$u" | tr -d '\n'); [[ "$ta" == *'<div class="listing">'*'<h2><a href="'*"HTTP:200" ]] || nl_fail="$nl_fail $u:${ta##*HTTP:}"; done
ta_link=$(curl -sk "$U/all-pages" | grep -o '<h2><a href="[^"]*"' | head -1 | cut -d'"' -f2); [[ "$(curl -skL -o /dev/null -w '%{http_code}' "$ta_link")" == 200 ]] || nl_fail="$nl_fail all-pages-link($ta_link)"
home=$(curl -sk -w 'HTTP:%{http_code}' "$U/" | tr -d '\n'); [[ "$home" == *"<h1>"*"HTTP:200" ]] || nl_fail="$nl_fail home(${home##*HTTP:})"
nl_before=$(q "SELECT MD5(site_pages) FROM exp_sites WHERE site_id=1"); ee caravan:import $T/nonlatin --plan=$NL --media-from=$MEDIA >/dev/null
[[ "$(q "SELECT MD5(site_pages) FROM exp_sites WHERE site_id=1")" == "$nl_before" ]] || nl_fail="$nl_fail reimport-changed-uris"
ee caravan:undo --force >/dev/null
[[ "$nl_out" == *"Import finished"* && -z "$nl_fail" ]] && r PASS "non-Latin slugs become valid ones (reported; old post and category addresses redirect; the blog page keeps its address, no two pages share one, re-import changes none); ?p= and ?cat= links are rewritten or reported; with Strict URLs off an unknown address is a 404 and the home page still answers; content type archives answer (page 2 too) and links to them are rewritten" "$nl_titles; report lines $nl_rep" || r FAIL "non-Latin slugs, query links, unknown addresses" "$nl_fail"
setstrict "$strict0"

# 19c. Third trial: plain permalinks, code blocks, .JPG sizes, one slug twice, encoded names -----------
setstrict n
x php $CK trial3 $C/$B $T
x "cp -r $MEDIA $T/media3 && mv $T/media3/2008/06/canola2.jpg $T/media3/2008/06/canola2.JPG"
T3=$T/p-trial3.json; t3_fail=""
ee caravan:plan $T/trial3 --plan=$T3 >/dev/null
rte $T3
x php $CK plan-set $T3 structure.listings '{"post":703}' >/dev/null
x php $CK plan-set $T3 structure.main_menu 'null' >/dev/null
x php $CK plan-set $T3 redirects.enabled true >/dev/null
t3_out=$(ee caravan:import $T/trial3 --plan=$T3 --media-from=$T/media3)
t3_post=$(curl -skL "$U/?p=1" | tr -d '\n')
[[ "$t3_post" == *'<pre class="wp-block-code"><code>one</code></pre><p>AFTER</p><pre><code>two</code></pre>'* ]] || t3_fail="$t3_fail pre($(echo "$t3_post" | grep -o '<pre class.\{0,90\}'))"
[[ "$t3_post" == *'2008/06/canola2.JPG"'* && "$t3_post" != *canola2-300x225* ]] || t3_fail="$t3_fail jpg-size"
[[ "$t3_post" == *'/category/6-1">link'* ]] || t3_fail="$t3_fail cat-link"
t3_cat=$(curl -skL -w 'HTTP:%{http_code} %{url_effective}' "$U/?cat=2" | tr -d '\n'); [[ "$t3_cat" == *'<h1>R&amp;D &lt;x&gt;</h1>'*'<article>'*"HTTP:200 $U/category/6-1"* ]] || t3_fail="$t3_fail cat-redirect(${t3_cat##*HTTP:} $(echo "$t3_cat" | grep -o '<h1>[^/]*'))"
t3_name=$(q "SELECT cat_name FROM exp_categories WHERE cat_url_title='6-1'"); [[ "$t3_name" == 'R&D &lt;x&gt;' ]] || t3_fail="$t3_fail cat-name($t3_name)"
for u in /page-a /about/page-a; do t3_h=$(curl -sk -w 'HTTP:%{http_code}' "$U$u" | tr -d '\n'); [[ "$t3_h" == *"<h1>"*"HTTP:200" ]] || t3_fail="$t3_fail $u:${t3_h##*HTTP:}"; done
t3_before=$(q "SELECT MD5(site_pages) FROM exp_sites WHERE site_id=1"); ee caravan:import $T/trial3 --plan=$T3 --media-from=$T/media3 >/dev/null
[[ "$(q "SELECT MD5(site_pages) FROM exp_sites WHERE site_id=1")" == "$t3_before" ]] || t3_fail="$t3_fail reimport-changed-uris"
ee caravan:undo --force >/dev/null
[[ "$t3_out" == *"Import finished"* && -z "$t3_fail" ]] && r PASS "plain permalinks: category archives at /category/…, old /?cat= addresses redirect there; EE keeps a code block's </pre>; sizes of a .JPG point at it; /page-a and /about/page-a both keep their address (re-import changes none); \"R&amp;D\" is stored as R&D" "/?cat=2 → /category/6-1" || r FAIL "third trial" "$t3_fail $(echo "$t3_out" | grep -iE 'failed' | head -1)"

# 19d. Two WordPress sites in one EE site: a warning first; undoing either leaves no dead addresses.
x php $CK rehost $C/$B $T
ee caravan:plan $B --plan=$T/two-a.json >/dev/null; x php $CK plan-set $T/two-a.json structure.listings '{"post":703}' >/dev/null
rte $T/two-a.json
ee caravan:import $B --plan=$T/two-a.json --media-from=$MEDIA >/dev/null
ee caravan:plan $T/rehost --plan=$T/two-b.json >/dev/null; x php $CK plan-set $T/two-b.json structure.listings '{"post":733}' >/dev/null
rte $T/two-b.json
two_first=$(ee caravan:import $B --plan=$T/two-a.json --media-from=$MEDIA --dry-run | grep -c 'those entries move there')
two_out=$(ee caravan:import $T/rehost --plan=$T/two-b.json --media-from=$MEDIA)
ee caravan:undo --source=https://other.example --force >/dev/null; two_dead1=$(x php $CK dead-uris); two_left=$(q "SELECT COUNT(*) FROM exp_channel_titles")
ee caravan:undo --force >/dev/null; two_dead2=$(x php $CK dead-uris)
[[ "$two_first" == 0 && "$two_out" == *"those entries move there"*"Import finished"* && "$two_left" -gt 40 && "$two_dead1" == 0 && "$two_dead2" == 0 ]] && r PASS "a second WordPress site into the same channels: warned before anything is written that the first one's entries move; undoing one, then the other, leaves no dead addresses" "entries left after the first undo: $two_left" || r FAIL "two sites" "warned own re-import=$two_first dead=$two_dead1/$two_dead2 left=$two_left $(echo "$two_out" | grep -iE 'warning|failed' | head -2)"
setstrict "$strict0"

# 19e. Plugin data (format 1.2): WooCommerce pages left out, Polylang's taxonomy skipped, event dates,
# the events list at WordPress's address, Redirection's plain rules imported even with redirects off.
setstrict n
x php $CK plugins $C/$B $T
PL=$T/p-plugins.json; pl_fail=""
pl_plan=$(ee caravan:plan $T/plugins --plan=$PL)
rte $PL
x php $CK plan-set $PL structure.listings '{"post":703}' >/dev/null
[[ "$pl_plan" == *"multilingual (Polylang)"* ]] || pl_fail="$pl_fail no-language-warning"
pl_groups=$(x php $CK plan-get $PL category_groups); [[ "$pl_groups" != *'"language"'* ]] || pl_fail="$pl_fail language-group"
pl_out=$(ee caravan:import $T/plugins --plan=$PL --media-from=$MEDIA)
[[ "$(q "SELECT COUNT(*) FROM exp_channel_titles WHERE url_title='page-b'")" == 0 ]] || pl_fail="$pl_fail cart-page-imported"
pl_r=$(curl -sk -o /dev/null -w '%{http_code} %{redirect_url}' "$U/old-sample"); [[ "$pl_r" == "301 $U/sample-page" ]] || pl_fail="$pl_fail old-sample($pl_r)"
pl_list=$(curl -sk -w 'HTTP:%{http_code}' "$U/events" | tr -d '\n'); [[ "$pl_list" == *"Ink workshop"*"HTTP:200" ]] || pl_fail="$pl_fail events(${pl_list##*HTTP:})"
pl_ev=$(curl -sk "$U/event/ink-workshop" | tr -d '\n'); [[ "$pl_ev" == *"March 5, 2027, 6:00 pm – March 5, 2027, 8:00 pm"*"Venue: Town Hall"*"Cost: 15"*"EVENTBODY"* ]] || pl_fail="$pl_fail event-page($(echo "$pl_ev" | grep -o '<p class="meta">[^<]*'))"
pl_rep=$(x "grep -c 'old-pattern' $C/system/user/cache/caravan/jobs/$(latest_job)/report.md"); [[ "$pl_rep" -ge 1 ]] || pl_fail="$pl_fail pattern-not-reported"
ee caravan:undo --force >/dev/null
[[ "$pl_out" == *"Import finished"* && -z "$pl_fail" ]] && r PASS "plugin data (1.2): a WooCommerce cart page is left out; Polylang's language taxonomy makes no category group (and a warning says languages share channels); an event's start and end show in its own time zone, with its venue (a private type imported because events link to it); its list answers at /events as in WordPress; a plain Redirection rule redirects with redirects off and a pattern rule is reported" "/old-sample → /sample-page" || r FAIL "plugin data" "$pl_fail $(echo "$pl_out" | grep -iE 'failed' | head -1)"
setstrict "$strict0"

# 18. A format 1.0 bundle imports as before ------------------------------------------------------
B10=system/user/addons/caravan/tests/fixtures/caravan-fixture-1.0.zip
ee caravan:plan $B10 --plan=$T/p10.json >/dev/null
rte $T/p10.json
keys=$(x "php -r '\$p = json_decode(file_get_contents(\"$T/p10.json\"), true); echo implode(\",\", array_intersect(array_keys(\$p), [\"comments\", \"structure\", \"attachment_pages\"]));'")
out10=$(ee caravan:import $B10 --plan=$T/p10.json --media-from=$MEDIA)
s10=$(q "SELECT COUNT(*) FROM exp_structure"); c10=$(q "SELECT COUNT(*) FROM exp_comments")
[[ -z "$keys" && "$out10" == *"Import finished"* && "$s10" == "$structure_pristine" && "$c10" == 0 ]] && r PASS "a format 1.0 bundle plans without the 1.1 keys and imports without touching Structure or comments" "1.1 keys in plan: ${keys:-none}; Structure nodes $s10; comments $c10" || r FAIL "format 1.0" "keys=$keys nodes=$s10 comments=$c10 $(echo "$out10" | grep -iE 'failed' | head -1)"
ee caravan:undo --force >/dev/null
ee caravan:import $B --plan=$T/plan.json --media-from=$MEDIA >/dev/null   # end as documented: the fixture imported

# 20. Control panel (Prompt 6) -------------------------------------------------------------
# Static: views carry no <style> blocks or inline styles (except a computed progress width), and
# css/caravan.css is scoped to .caravan with colours only from EE's variables.
AH=$(cd "$(dirname "$0")/.." && pwd)   # the add-on on the host
inline=$(grep -rlE '<style' "$AH/views" | sed "s#$AH/##" | tr '\n' ' ')
styleattr=$(grep -rnE 'style="' "$AH/views" | grep -v 'class="progress" style="width:' | sed "s#$AH/##" | cut -d: -f1,2 | tr '\n' ' ')
unscoped=$(grep -E '^[^@ /}*-][^{]*\{|^    [^-@ /}*][^{]*\{' "$AH/css/caravan.css" | sed 's/{.*//' | tr ',' '\n' | sed 's/^ *//' | grep -vE '^\.caravan( |$|\.|\[|:|>)' | grep -v '^$' | head -3 | tr '\n' ';')
colours=$(grep -nE '#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(' "$AH/css/caravan.css" | head -3 | tr '\n' ';')
[[ -z "$inline" && -z "$styleattr" && -z "$unscoped" && -z "$colours" ]] && r PASS "CP styles: no <style> blocks or inline styles in views; every css/caravan.css selector under .caravan; no hard-coded colours" "$(grep -c '{' "$AH/css/caravan.css") rules checked" || r FAIL "CP styles" "style blocks: ${inline:-none}; style attrs: ${styleattr:-none}; unscoped: ${unscoped:-none}; colours: ${colours:-none}"

# Signed in: every Caravan screen answers 200 with the .caravan root and loads caravan.css once.
# Needs a CP session: CARAVAN_CP_COOKIE='exp_sessionid=…; exp_csrf_token=…' (copy from a signed-in
# browser); without it this check is reported as INFO, not run.
if [[ -n "${CARAVAN_CP_COOKIE:-}" ]]; then
  J=$(latest_job); bad=""; n=0
  for path in "" start "plan/$J" "run/$J" "report/$J" redirects undo; do
    n=$((n+1)); url="$U/admin.php?/cp/addons/settings/caravan${path:+/$path}"
    body=$(curl -sk -b "$CARAVAN_CP_COOKIE" -w '\nHTTP:%{http_code}' "$url")
    code=${body##*HTTP:}; css=$(echo "$body" | grep -oE 'package=caravan(&amp;|&)file=caravan' | wc -l | tr -d ' ')
    [[ "$code" == 200 && "$body" == *'class="panel caravan'* && "$css" == 1 ]] || bad="$bad ${path:-index}($code, css $css)"
  done
  [[ -z "$bad" ]] && r PASS "CP screens: all $n answer 200 with the .caravan root and load caravan.css once" "index, start, plan, run, report, redirects, undo" || r FAIL "CP screens" "$bad"
else
  r INFO "CP screens not checked" "set CARAVAN_CP_COOKIE to a signed-in session to check every screen"
fi

# Summary ----------------------------------------------------------------------------------
pass=0; fail=0
for s in "${RESULTS[@]}"; do case "$s" in PASS) pass=$((pass+1));; FAIL) fail=$((fail+1));; esac; done
echo; echo "Summary: $pass passed, $fail failed."
x rm -rf $T; rm -f /tmp/caravan-acc-*
[[ $fail -eq 0 ]]

# Fixtures

`caravan-fixture-1.3.zip` is the same site exported by Caravan for WordPress 12acfe4 (format 1.3,
with each entry's blocks, `--no-pii`), for the Mason bricks check (suite 8e).

`caravan-fixture.zip` is a Caravan for WordPress 0.3.0 bundle (format 1.1) of the WordPress dev site (~/ddev/wordpress-test), exported
with `--no-pii` so it holds no email or IP addresses. `caravan-fixture-1.0.zip` is the earlier
0.2.0 export (format 1.0), kept to check that 1.0 bundles still import as before:

```sh
cd ~/ddev/wordpress-test
ddev wp caravan export --no-pii --output=/var/www/html/.export-test/caravan
cp .export-test/caravan/caravan-*.zip ~/ddev/caravan-ee/system/user/addons/caravan/tests/fixtures/caravan-fixture.zip
```

It contains 59 posts, 23 pages and 3 `service` entries, 35 comments (approved and pending,
with replies, pingbacks and trackbacks; the seeded spam comment is left out), 7 menus (6 classic,
1 block navigation), (every ACF field type: repeater, group,
seamless clone, flexible content, relationship, gallery, link…), 194 terms in 4 taxonomies
(category, post_tag, post_format, service_area), 3 users and 37 media references.

Media files are not in the bundle. For imports, copy the WordPress uploads directory into the
EE project (DDEV containers cannot see other projects), and do not commit it:

```sh
rsync -a ~/ddev/wordpress-test/wp-content/uploads/ ~/ddev/caravan-ee/import-media/
# then: caravan:import … --media-from=/var/www/html/import-media
```

## Memory check bundle (optional, not committed)

Generate 2,000 posts **with content** on the WordPress dev site, export, then delete them so that
site returns to its fixture state (59 posts, 23 pages, 3 services):

```sh
cd ~/ddev/wordpress-test
ddev wp post generate --count=2000 --post_content --post_author=2 --format=ids < .export-test/gen-content.html > /tmp/ids.txt
ddev wp caravan export --no-pii --output=/var/www/html/.export-test/caravan-big
ddev wp post delete $(cat /tmp/ids.txt) --force
cp .export-test/caravan-big/caravan-*.zip ~/ddev/caravan-ee/import-bundles/big-2000.zip
```

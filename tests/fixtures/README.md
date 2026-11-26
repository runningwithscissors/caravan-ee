# Fixtures

`caravan-fixture.zip` is a Caravan 0.2.0 bundle (format 1.0) of the Caravan dev site, exported
with `--no-pii` so it holds no email addresses:

```sh
cd ~/ddev/wordpress-test
ddev wp caravan export --no-pii --output=/var/www/html/.export-test/corral
cp .export-test/corral/caravan-*.zip ~/ddev/corral-ee/system/user/addons/corral/tests/fixtures/caravan-fixture.zip
```

It contains 59 posts, 23 pages and 3 `service` entries (every ACF field type: repeater, group,
seamless clone, flexible content, relationship, gallery, link…), 194 terms in 4 taxonomies
(category, post_tag, post_format, service_area), 3 users and 37 media references.

Media files are not in the bundle. For imports, copy the WordPress uploads directory into the
EE project (DDEV containers cannot see other projects), and do not commit it:

```sh
rsync -a ~/ddev/wordpress-test/wp-content/uploads/ ~/ddev/corral-ee/import-media/
# then: corral:import … --media-from=/var/www/html/import-media
```

## Memory check bundle (optional, not committed)

Generate 2,000 posts **with content** on the Caravan dev site, export, then delete them so that
site returns to its fixture state (59 posts, 23 pages, 3 services):

```sh
cd ~/ddev/wordpress-test
ddev wp post generate --count=2000 --post_content --post_author=2 --format=ids < .export-test/gen-content.html > /tmp/ids.txt
ddev wp caravan export --no-pii --output=/var/www/html/.export-test/corral-big
ddev wp post delete $(cat /tmp/ids.txt) --force
cp .export-test/corral-big/caravan-*.zip ~/ddev/corral-ee/import-bundles/big-2000.zip
```

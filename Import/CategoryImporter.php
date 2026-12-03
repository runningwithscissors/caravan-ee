<?php

namespace BisonDigital\Caravan\Import;

/**
 * terms.ndjson → EE categories, in the category group mapped to each term's taxonomy.
 * Parents are set in a second pass (category_parents), because a parent can appear after
 * its child in the file. Images (a term's `image`, e.g. WooCommerce product category
 * thumbnails) are set in a third pass (category_images), after the media phase.
 */
final class CategoryImporter
{
    private Context $ctx;

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
    }

    public static function key(string $taxonomy, int $id): string
    {
        return $taxonomy . ':' . $id;
    }

    /** WordPress stores "R&amp;D"; EE stores what the editor typed. Angle brackets stay encoded: EE prints names as they are. */
    public static function name(string $name): string
    {
        $name = str_replace(['<', '>'], ['&lt;', '&gt;'], html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return mb_substr($name, 0, 100);
    }

    public function import(array $term): void
    {
        $groupId = $this->ctx->map->eeId('taxonomy', (string) $term['taxonomy']);
        if (! $groupId) {
            $this->ctx->report->count('categories', 'skipped (taxonomy not imported)');

            return;
        }
        $key = self::key($term['taxonomy'], (int) $term['id']);
        $catId = $this->ctx->map->eeId('term', $key);
        $category = $catId ? ee('Model')->get('Category', $catId)->first() : null;
        $created = $category === null;

        if ($created) {
            $category = ee('Model')->make('Category', [
                'site_id'   => $this->ctx->siteId,
                'group_id'  => $groupId,
                'parent_id' => 0,
                'cat_order' => 1,
            ]);
        }
        $category->cat_name = self::name((string) $term['name']);
        $slug = Slug::ascii((string) $term['slug'], preg_replace('/[^a-z0-9_-]+/', '-', strtolower((string) $term['taxonomy'])) . '-' . (int) $term['id']);
        $category->cat_url_title = $this->urlTitle($slug, $groupId, $created ? null : (int) $category->cat_id);
        if ($slug !== rawurldecode((string) $term['slug'])) {
            $this->ctx->report->note('categories', sprintf('%s "%s": the slug %s is now %s (EE category URLs allow only a-z, 0-9, _ and -), so its archive address changes', $term['taxonomy'], $term['name'], rawurldecode((string) $term['slug']), $category->cat_url_title));
        }
        $category->cat_description = (string) ($term['description'] ?? '');
        $category->save();

        $this->ctx->map->record('term', $key, 'category', (int) $category->cat_id, true);
        $this->ctx->report->count('categories', $created ? 'created' : 'updated');
        if (! empty($term['meta'])) {
            $this->ctx->report->note('term meta not imported', $term['taxonomy'], 1);
        }
    }

    public function parent(array $term): void
    {
        if (empty($term['parent'])) {
            return;
        }
        $catId = $this->ctx->map->eeId('term', self::key($term['taxonomy'], (int) $term['id']));
        $parentId = $this->ctx->map->eeId('term', self::key($term['taxonomy'], (int) $term['parent']));
        if (! $catId) {
            return;
        }
        if (! $parentId) {
            $this->ctx->report->note('unresolved references', 'category parent', 1);

            return;
        }
        ee()->db->where('cat_id', $catId)->update('categories', ['parent_id' => $parentId]);
        $this->ctx->report->count('categories', 'parents set');
    }

    /**
     * The term's image becomes the category's own image (EE's {category_image}). A term
     * without one leaves the category's image as it is, so an image added in EE survives a
     * re-import.
     */
    public function image(array $term): void
    {
        if (empty($term['image'])) {
            return;
        }
        $catId = $this->ctx->map->eeId('term', self::key((string) $term['taxonomy'], (int) $term['id']));
        if (! $catId) {
            return;
        }
        $fileId = $this->ctx->map->eeId('media', (string) (int) $term['image']);
        if (! $fileId) {
            $this->ctx->report->note('unresolved references', 'category image', 1);

            return;
        }
        $value = '{file:' . $fileId . ':url}';
        $category = ee('Model')->get('Category', $catId)->first();
        if (! $category || $category->cat_image === $value) {
            $this->ctx->report->count('categories', 'images unchanged');

            return;
        }
        // Through the model, so EE records the file as used by this category.
        $category->cat_image = $value;
        $category->save();
        $this->ctx->report->count('categories', 'images set');
    }

    /** Category URL titles are unique within a group; WordPress slugs are unique within a taxonomy. */
    private function urlTitle(string $slug, int $groupId, ?int $self): string
    {
        $base = substr(preg_replace('/[^a-z0-9_-]+/', '-', strtolower($slug !== '' ? rawurldecode($slug) : 'category')), 0, 75) ?: 'category';
        $candidate = $base;
        for ($i = 2; ; $i++) {
            ee()->db->where('group_id', $groupId)->where('cat_url_title', $candidate);
            if ($self) {
                ee()->db->where('cat_id !=', $self);
            }
            if (ee()->db->count_all_results('categories') === 0) {
                return $candidate;
            }
            $candidate = $base . '-' . $i;
        }
    }
}

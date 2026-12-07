<?php

namespace BisonDigital\Caravan\Import;

use BisonDigital\Caravan\Plan\PlanConflict;

/**
 * Creates the EE structure the plan describes: statuses, the upload destination, category
 * groups, channels, fields (Grid columns, File Grid, Fluid with its layout field groups),
 * field groups, and the channels' associations.
 *
 * Field creation issues DDL, which commits implicitly, so this phase cannot be one
 * transaction (Shepherd, Decision 4). It is idempotent instead: every object is looked up
 * in the identity map first; an object that exists is left alone (structure changes after a
 * first import are out of scope: undo and re-import), and a create interrupted before its
 * identity row was written is adopted on the next run by its exact short name and type.
 *
 * Order matters: relationship fields need channel IDs, Fluid fields need their layout
 * field groups, and channels need their field groups.
 */
final class StructureApplier
{
    private Context $ctx;

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
    }

    public function apply(): void
    {
        $this->preflight();
        $this->statuses();
        $this->uploadDestination();
        $this->categoryGroups();
        $this->channels();

        $specs = $this->ctx->plan->fieldSpecs();
        foreach ($specs as $item) {
            if ($item['spec']['type'] === 'mason' && \BisonDigital\Caravan\Plan\Plan::imports($item['spec'])) {
                // Before the fields that offer them: a body's bricks, or a flexible content field's layouts.
                if (isset($item['spec']['layouts'])) {
                    foreach ($item['spec']['layouts'] as $layout) {
                        Mason::ensureBrick($this->ctx, MasonLayouts::handle($layout), MasonLayouts::brick($layout));
                    }
                } else {
                    foreach (Mason::handles() as $handle) {
                        Mason::ensureBrick($this->ctx, $handle);
                    }
                }
            }
        }
        $order = 1;
        foreach ($specs as $item) {
            if ($item['spec']['type'] !== 'fluid_field') {
                $this->field($item['spec'], $order++);
            }
        }
        $this->layoutGroups();
        foreach ($specs as $item) {
            if ($item['spec']['type'] === 'fluid_field') {
                $this->field($item['spec'], $order++);
            }
        }
        $this->fieldGroups();
        $this->channelAssociations();
    }

    // ---------------------------------------------------------------- statuses

    private function statuses(): void
    {
        $names = array_values(array_unique(array_values($this->ctx->plan->get('statuses', []))));
        foreach ($names as $name) {
            if ($this->ctx->map->eeId('status', $name) && $this->exists('Status', 'status_id', $this->ctx->map->eeId('status', $name))) {
                continue;
            }
            $existing = ee('Model')->get('Status')->filter('status', $name)->first();
            if ($existing) {
                $this->ctx->map->record('status', $name, 'status', (int) $existing->status_id, false);
                $this->ctx->report->count('structure', 'statuses reused');
                continue;
            }
            $order = (int) ee()->db->select_max('status_order', 'm')->get('statuses')->row('m') + 1;
            $status = ee('Model')->make('Status', ['status' => $name, 'status_order' => $order, 'highlight' => '000000']);
            $this->save($status, "status {$name}");
            $this->ctx->map->record('status', $name, 'status', (int) $status->status_id);
            $this->ctx->report->count('structure', 'statuses created');
        }
    }

    // ---------------------------------------------------------------- upload destination

    private function uploadDestination(): void
    {
        $plan = $this->ctx->plan->get('upload_destination');
        $mapped = $this->ctx->map->eeId('upload_dir', 'uploads');
        if ($mapped && $this->exists('UploadDestination', 'id', $mapped)) {
            return;
        }
        if (! empty($plan['reuse_existing_id'])) {
            $this->ctx->map->record('upload_dir', 'uploads', 'upload_dir', (int) $plan['reuse_existing_id'], false);
            $this->ctx->report->count('structure', 'upload destinations reused');

            return;
        }

        $path = self::expandPath((string) $plan['server_path']);
        if (! is_dir($path) && ! mkdir($path, 0775, true) && ! is_dir($path)) {
            throw new \RuntimeException("Cannot create the upload directory {$path}");
        }

        $existing = ee('Model')->get('UploadDestination')->filter('site_id', $this->ctx->siteId)->filter('name', $plan['name'])->first();
        if ($existing) {
            // Interrupted create: adopt it.
            $this->ctx->map->record('upload_dir', 'uploads', 'upload_dir', (int) $existing->id);

            return;
        }

        $dest = ee('Model')->make('UploadDestination', [
            'site_id'            => $this->ctx->siteId,
            'name'               => $plan['name'],
            'adapter'            => 'local',
            'server_path'        => $plan['server_path'],
            'url'                => $plan['url'],
            'allowed_types'      => ['all'],
            'allow_subfolders'   => true,
            'subfolders_on_top'  => true,
            'default_modal_view' => 'list',
            'module_id'          => 0,
        ]);
        $this->save($dest, 'upload destination');
        $this->ctx->map->record('upload_dir', 'uploads', 'upload_dir', (int) $dest->id, true, ['path' => $path]);
        $this->ctx->report->count('structure', 'upload destinations created');
    }

    public static function expandPath(string $path): string
    {
        return str_replace(['{base_path}', '{base_url}'], [rtrim((string) ee()->config->item('base_path'), '/') . '/', rtrim((string) ee()->config->item('base_url'), '/') . '/'], $path);
    }

    // ---------------------------------------------------------------- category groups

    private function categoryGroups(): void
    {
        foreach ($this->ctx->plan->categoryGroups() as $g) {
            $mapped = $this->ctx->map->eeId('taxonomy', $g['taxonomy']);
            if ($mapped && $this->exists('CategoryGroup', 'group_id', $mapped)) {
                continue;
            }
            if (! empty($g['reuse_existing_id'])) {
                $this->ctx->map->record('taxonomy', $g['taxonomy'], 'category_group', (int) $g['reuse_existing_id'], false);
                $this->ctx->report->count('structure', 'category groups reused');
                continue;
            }
            $group = ee('Model')->make('CategoryGroup', [
                'site_id'               => $this->ctx->siteId,
                'group_name'            => $g['name'],
                'sort_order'            => 'a',
                'exclude_group'         => 0,
                'field_html_formatting' => 'all',
                'can_edit_categories'   => '',
                'can_delete_categories' => '',
            ]);
            $this->save($group, "category group {$g['name']}");
            $this->ctx->map->record('taxonomy', $g['taxonomy'], 'category_group', (int) $group->group_id, true, ['hierarchical' => $g['hierarchical']]);
            $this->ctx->report->count('structure', 'category groups created');
        }
    }

    // ---------------------------------------------------------------- channels

    private function channels(): void
    {
        foreach ($this->ctx->plan->channels() as $c) {
            $mapped = $this->ctx->map->eeId('post_type', $c['post_type']);
            if ($mapped && $this->exists('Channel', 'channel_id', $mapped)) {
                continue;
            }
            if (! empty($c['reuse_existing_id'])) {
                $this->ctx->map->record('post_type', $c['post_type'], 'channel', (int) $c['reuse_existing_id'], false);
                $this->ctx->report->count('structure', 'channels reused');
                continue;
            }
            $existing = ee('Model')->get('Channel')->filter('site_id', $this->ctx->siteId)->filter('channel_name', $c['name'])->first();
            if ($existing) {
                $this->ctx->map->record('post_type', $c['post_type'], 'channel', (int) $existing->channel_id);
                continue;
            }
            $channel = ee('Model')->make('Channel', [
                'site_id'       => $this->ctx->siteId,
                'channel_name'  => $c['name'],
                'channel_title' => $c['title'],
                'channel_lang'  => 'en',
                'channel_url'   => '',
                'deft_status'   => 'open',
            ]);
            $this->save($channel, "channel {$c['name']}");
            $this->ctx->map->record('post_type', $c['post_type'], 'channel', (int) $channel->channel_id);
            $this->ctx->report->count('structure', 'channels created');
        }
    }

    private function channelAssociations(): void
    {
        foreach ($this->ctx->plan->channels() as $c) {
            $channel = ee('Model')->get('Channel', $this->ctx->map->eeId('post_type', $c['post_type']))->first();
            if (! $channel) {
                continue;
            }

            $groupIds = array_values(array_filter(array_map(fn ($key) => $this->ctx->map->eeId('field_group', $key), $c['field_groups'])));
            $catIds = array_values(array_filter(array_map(fn ($tax) => $this->ctx->map->eeId('taxonomy', $tax), $c['category_groups'])));
            $statusNames = ['open', 'closed'];
            foreach (array_keys($c['statuses']) as $wp) {
                $statusNames[] = $this->ctx->plan->get('statuses')[$wp] ?? 'closed';
            }
            $statusIds = ee('Model')->get('Status')->filter('status', 'IN', array_values(array_unique($statusNames)))->all()->pluck('status_id');

            // Add to what is there (a reused channel keeps its own groups).
            $have = $channel->FieldGroups->pluck('group_id');
            $channel->FieldGroups = ee('Model')->get('ChannelFieldGroup', array_values(array_unique(array_merge($have, $groupIds))))->all();
            $haveCats = $channel->CategoryGroups->pluck('group_id');
            $channel->CategoryGroups = ee('Model')->get('CategoryGroup', array_values(array_unique(array_merge($haveCats, $catIds))))->all();
            $haveStatuses = $channel->Statuses->pluck('status_id');
            $channel->Statuses = ee('Model')->get('Status', array_values(array_unique(array_merge($haveStatuses, $statusIds))))->all();
            $this->save($channel, "channel {$c['name']} associations");
        }
    }

    // ---------------------------------------------------------------- fields

    private function field(array $spec, int $order): void
    {
        $mapped = $this->ctx->map->eeId('field', $spec['key']);
        if ($mapped && $this->exists('ChannelField', 'field_id', $mapped)) {
            return;
        }

        $existing = ee('Model')->get('ChannelField')->filter('field_name', $spec['name'])->first();
        if ($existing) {
            if ($existing->field_type !== $spec['type']) {
                throw new \RuntimeException(sprintf(
                    'Field "%s" already exists as a %s field, but the plan needs a %s field. Rename it in the plan.',
                    $spec['name'],
                    $existing->field_type,
                    $spec['type']
                ));
            }
            // An earlier run created it and died before recording it: adopt.
            $this->ctx->map->record('field', $spec['key'], 'field', (int) $existing->field_id);

            return;
        }

        $values = FieldSettings::channelField($spec, $this->ctx->siteId, $order, $this->ctx->resolver());
        if ($spec['type'] === 'fluid_field') {
            $values['field_channel_field_groups'] = $this->layoutGroupIds($spec);
        }

        $this->flushTableCache();
        $field = ee('Model')->make('ChannelField', $values);
        $this->save($field, "field {$spec['name']}");
        $this->flushTableCache();

        $fieldId = (int) $field->field_id;
        self::forgetFieldColumns($fieldId);
        if (in_array($spec['type'], ['rte', 'textarea', 'mason', 'page_craft'], true)) {
            $this->widenColumn($fieldId);
        }
        if ($spec['type'] === 'grid') {
            $this->gridColumns($fieldId, $spec['columns'] ?? []);
        } elseif ($spec['type'] === 'file_grid') {
            $this->gridColumns($fieldId, [[
                'name' => 'file', 'label' => 'File', 'type' => 'file', 'instructions' => '',
                'settings' => ['content_type' => 'image'],
            ]]);
        }

        $this->ctx->map->record('field', $spec['key'], 'field', $fieldId, true, ['name' => $spec['name'], 'type' => $spec['type']]);
        $this->ctx->report->count('structure', 'fields created');
        if (! empty($spec['fallback'])) {
            $this->ctx->report->note('fallbacks', "{$spec['name']}: {$spec['fallback']}");
        }
        foreach ($spec['columns'] ?? [] as $col) {
            if (! empty($col['fallback'])) {
                $this->ctx->report->note('fallbacks', "{$spec['name']}.{$col['name']}: {$col['fallback']}");
            }
        }
    }

    /**
     * Grid columns go through Grid_lib (Grid's post_save_settings() only works with a
     * CP form POST: Shepherd's fieldtype screening).
     */
    private function gridColumns(int $fieldId, array $columns): void
    {
        if (! $columns) {
            return;
        }
        $cols = [];
        foreach (array_values($columns) as $i => $col) {
            $cols['new_' . $i] = FieldSettings::gridColumn($col, $this->ctx->resolver());
        }

        ee()->load->add_package_path(SYSPATH . 'ee/ExpressionEngine/Addons/grid/');
        ee()->load->library('grid_lib');
        ee()->load->model('grid_model');
        ee()->grid_lib->content_type = 'channel';
        $this->flushTableCache();
        ee()->grid_lib->apply_settings(['field_id' => $fieldId, 'grid' => ['cols' => $cols]]);
        $this->flushTableCache();
    }

    // ---------------------------------------------------------------- field groups

    /** One EE field group per Fluid layout, holding that layout's fields. */
    private function layoutGroups(): void
    {
        foreach ($this->ctx->plan->fieldSpecs() as $item) {
            if ($item['spec']['type'] !== 'fluid_field') {
                continue;
            }
            foreach ($item['spec']['layouts'] as $layout) {
                $key = $item['spec']['key'] . '/' . $layout['name'];
                $fieldIds = [];
                foreach ($layout['fields'] as $inner) {
                    if (\BisonDigital\Caravan\Plan\Plan::imports($inner) && ($id = $this->ctx->map->eeId('field', $inner['key']))) {
                        $fieldIds[] = $id;
                    }
                }
                $this->group($key, $layout['group']['short_name'], $layout['group']['title'], $fieldIds);
            }
        }
    }

    private function layoutGroupIds(array $fluid): array
    {
        $ids = [];
        foreach ($fluid['layouts'] as $layout) {
            $id = $this->ctx->map->eeId('field_group', $fluid['key'] . '/' . $layout['name']);
            if ($id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function fieldGroups(): void
    {
        foreach ($this->ctx->plan->fieldGroups() as $g) {
            $fieldIds = [];
            foreach ($g['fields'] as $spec) {
                if (\BisonDigital\Caravan\Plan\Plan::imports($spec) && ($id = $this->ctx->map->eeId('field', $spec['key']))) {
                    $fieldIds[] = $id;
                }
            }
            $this->group($g['key'], $g['short_name'], $g['title'], $fieldIds);
        }
    }

    private function group(string $key, string $shortName, string $title, array $fieldIds): void
    {
        $id = $this->ctx->map->eeId('field_group', $key);
        $group = $id ? ee('Model')->get('ChannelFieldGroup', $id)->first() : null;
        if (! $group) {
            $group = ee('Model')->get('ChannelFieldGroup')->filter('short_name', $shortName)->first();
        }
        $created = ! $group;
        if ($created) {
            $group = ee('Model')->make('ChannelFieldGroup', [
                'site_id'    => $this->ctx->siteId,
                'group_name' => mb_substr($title, 0, 50),
                'short_name' => $shortName,
            ]);
        }
        $group->ChannelFields = ee('Model')->get('ChannelField', $fieldIds ?: [0])->all();
        $this->save($group, "field group {$shortName}");
        if ($created || ! $id) {
            $this->ctx->map->record('field_group', $key, 'field_group', (int) $group->group_id);
            $this->ctx->report->count('structure', 'field groups created');
        }
    }

    // ---------------------------------------------------------------- preflight

    /**
     * Before the first write: every object this run will create needs a name EE accepts.
     * Plan::validate() checks the plan against itself; this checks it against the site, so a
     * clash stops the import before anything exists instead of halfway through.
     */
    private function preflight(): void
    {
        $problems = [];
        $site = $this->ctx->siteId;
        foreach ($this->ctx->plan->categoryGroups() as $g) {
            if (empty($g['reuse_existing_id']) && $this->willCreate('taxonomy', $g['taxonomy'], 'CategoryGroup', 'group_id')
                && ($id = $this->taken('category_groups', 'group_id', 'group_name', $g['name'], [$site]))) {
                $problems[] = "category group \"{$g['name']}\" (taxonomy {$g['taxonomy']}) already exists in ExpressionEngine (#{$id})";
            }
        }
        foreach ($this->ctx->plan->channels() as $c) {
            if (empty($c['reuse_existing_id']) && $this->willCreate('post_type', $c['post_type'], 'Channel', 'channel_id')
                && ! ee('Model')->get('Channel')->filter('site_id', $site)->filter('channel_name', $c['name'])->count()
                && ($id = $this->taken('channels', 'channel_id', 'channel_title', $c['title'], [$site]))) {
                $problems[] = "channel title \"{$c['title']}\" (post type {$c['post_type']}) is used by existing channel #{$id}";
            }
        }
        $groups = [];
        foreach ($this->ctx->plan->fieldGroups() as $g) {
            $groups[] = [$g['key'], $g['short_name'], $g['title']];
        }
        foreach ($this->ctx->plan->fieldSpecs() as $item) {
            foreach ($item['spec']['type'] === 'fluid_field' ? $item['spec']['layouts'] : [] as $layout) {
                $groups[] = [$item['spec']['key'] . '/' . $layout['name'], $layout['group']['short_name'], $layout['group']['title']];
            }
        }
        foreach ($groups as [$key, $short, $title]) {
            $title = mb_substr((string) $title, 0, 50);
            if ($this->willCreate('field_group', $key, 'ChannelFieldGroup', 'group_id')
                && ! ee('Model')->get('ChannelFieldGroup')->filter('short_name', $short)->count()
                && ($id = $this->taken('field_groups', 'group_id', 'group_name', $title, [0, $site]))) {
                $problems[] = "field group name \"{$title}\" ({$short}) is used by existing field group #{$id}";
            }
        }
        foreach ($this->ctx->plan->fieldSpecs() as $item) {
            foreach ($item['spec']['type'] === 'mason' && Mason::installed() ? $item['spec']['layouts'] ?? [] : [] as $layout) {
                $handle = MasonLayouts::handle($layout);
                if (! $this->ctx->map->eeId('mason_brick', $handle) && ($id = $this->taken('mason_bricks', 'brick_id', 'handle', $handle, [$site]))) {
                    $problems[] = "Mason brick \"{$handle}\" (layout {$layout['name']} of {$item['spec']['name']}) is used by existing brick #{$id}";
                }
            }
        }
        if ($problems) {
            $problems[] = 'Nothing was imported. Rename them in the plan, or run caravan:plan again (it picks free names), then import.';
            throw new PlanConflict($problems);
        }
    }

    private function willCreate(string $kind, string $sourceId, string $model, string $pk): bool
    {
        $mapped = $this->ctx->map->eeId($kind, $sourceId);

        return ! ($mapped && $this->exists($model, $pk, $mapped));
    }

    /** ID of an existing row whose name matches (MySQL compares case-insensitively), or 0. */
    private function taken(string $table, string $pk, string $column, string $name, array $sites): int
    {
        $row = ee()->db->select($pk)->where($column, $name)->where_in('site_id', $sites)->limit(1)->get($table)->row_array();

        return $row ? (int) $row[$pk] : 0;
    }

    // ---------------------------------------------------------------- helpers

    private function exists(string $model, string $pk, ?int $id): bool
    {
        return $id !== null && ee('Model')->get($model)->filter($pk, $id)->count() > 0;
    }

    /**
     * Validate, then save. EE's save() does not validate (Shepherd, Decision 16), and a
     * field that looks created but is wrong is worse than an error.
     */
    private function save($object, string $what): void
    {
        $result = $object->validate();
        if (! $result->isValid()) {
            $errors = [];
            foreach ($result->getAllErrors() as $property => $rules) {
                foreach ((array) $rules as $rule => $message) {
                    $errors[] = "{$property}: " . strip_tags(is_string($message) ? $message : $rule);
                }
            }
            throw new \RuntimeException("Cannot save {$what}: " . implode('; ', $errors));
        }
        $object->save();
    }

    /**
     * EE caches each field's data-table column names (FieldModel::getColumnNames(), key
     * "/{class}/{field_id}", no expiry) and never drops the entry when a field is deleted;
     * `cache:clear` does not remove it either. Field IDs are reused (after an undo, or a
     * restored database), so a new field would inherit a deleted field's columns, e.g. a
     * field_dt_N that its table does not have. Forget the entry whenever Caravan creates or
     * deletes a field.
     */
    public static function forgetFieldColumns(int $fieldId): void
    {
        ee()->cache->delete('/' . \ExpressionEngine\Model\Channel\ChannelField::class . '/' . $fieldId);
    }

    /**
     * EE stores rte and textarea data in TEXT (64 KB). WordPress content regularly runs
     * past that once rendered (galleries, embeds), so widen the column to MEDIUMTEXT.
     */
    private function widenColumn(int $fieldId): void
    {
        $table = ee()->db->dbprefix . 'channel_data_field_' . $fieldId;
        $this->flushTableCache();
        if (ee()->db->table_exists('channel_data_field_' . $fieldId)) {
            ee()->db->query("ALTER TABLE `{$table}` MODIFY `field_id_{$fieldId}` MEDIUMTEXT NULL");
        }
        $this->flushTableCache();
    }

    /** DDL never invalidates EE's table-name cache (Shepherd, Decision 5a). */
    private function flushTableCache(): void
    {
        unset(ee()->db->data_cache['table_names']);
    }
}

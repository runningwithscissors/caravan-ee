<?php

namespace BisonDigital\Caravan\Import;

/**
 * Entries, pass 2: fields that reference other entries (relationships, Grids and Fluid
 * fields containing them, the core parent field), now that every entry has an EE ID.
 * Unresolved IDs are left empty and counted, never guessed. Also rewrites links to the old
 * site in RTE fields (LinkRewriter), which needs every entry's new URL.
 */
final class ReferenceResolver
{
    private Context $ctx;
    private string $type;
    private ValueConverter $values;
    /** @var array[] */
    private array $specs = [];
    /** @var array[] top-level RTE fields whose links are rewritten */
    private array $rte = [];
    private ?LinkRewriter $links = null;

    public function __construct(Context $ctx, string $type)
    {
        $this->ctx = $ctx;
        $this->type = $type;
        $this->values = new ValueConverter($ctx);
        foreach ($ctx->plan->channel($type)['field_groups'] ?? [] as $key) {
            foreach ($ctx->plan->fieldGroup($key)['fields'] ?? [] as $spec) {
                if (\BisonDigital\Caravan\Plan\Plan::imports($spec) && ValueConverter::hasReferences($spec)) {
                    $this->specs[] = $spec;
                }
                if (\BisonDigital\Caravan\Plan\Plan::imports($spec) && ($spec['type'] ?? '') === 'rte') {
                    $this->rte[] = $spec;
                }
            }
        }
        $links = new LinkRewriter($ctx);
        if ($this->rte && $links->enabled()) {
            $this->links = $links;
        }
    }

    public function resolve(array $e): void
    {
        if (! $this->specs && ! $this->links) {
            return;
        }
        $entryId = $this->ctx->map->eeId('entry', (string) $e['id']);
        $entry = $entryId ? ee('Model')->get('ChannelEntry', $entryId)->first() : null;
        if (! $entry) {
            return;
        }
        foreach ($this->specs as $spec) {
            foreach ($this->values->forEntry($spec, $e, true) as $property => $value) {
                $entry->$property = $value;
            }
        }
        $changed = (bool) $this->specs;
        foreach ($this->links ? $this->rte : [] as $spec) {
            $fieldId = $this->ctx->map->eeId('field', $spec['key']);
            $property = 'field_id_' . $fieldId;
            $html = $fieldId ? (string) $entry->$property : '';
            $new = $html !== '' ? $this->links->rewrite($html) : $html;
            if ($new !== $html) {
                $entry->$property = $new;
                $changed = true;
            }
        }
        if (! $changed) {
            return;
        }
        $entry->save();
        if ($this->specs) {
            $this->ctx->report->count('references', 'entries resolved ' . $this->type);
        }
    }
}

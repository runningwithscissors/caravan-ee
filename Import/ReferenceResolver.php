<?php

namespace BisonDigital\Caravan\Import;

/**
 * Entries, pass 2: fields that reference other entries (relationships, Grids and Fluid
 * fields containing them, the core parent field), now that every entry has an EE ID.
 * Unresolved IDs are left empty and counted, never guessed.
 */
final class ReferenceResolver
{
    private Context $ctx;
    private string $type;
    private ValueConverter $values;
    /** @var array[] */
    private array $specs = [];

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
            }
        }
    }

    public function resolve(array $e): void
    {
        if (! $this->specs) {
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
        $entry->save();
        $this->ctx->report->count('references', 'entries resolved ' . $this->type);
    }
}

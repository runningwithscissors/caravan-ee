<?php

namespace BisonDigital\Corral\Import;

/** Entries, pass 1 (built in step 5). */
final class EntryImporter
{
    public function __construct(Context $ctx, string $type)
    {
    }

    public function import(array $entry): void
    {
        throw new \RuntimeException('Entry import is not built yet.');
    }
}

<?php

namespace BisonDigital\Corral\Import;

/** Entries, pass 2 (built in step 5). */
final class ReferenceResolver
{
    public function __construct(Context $ctx, string $type)
    {
    }

    public function resolve(array $entry): void
    {
        throw new \RuntimeException('Reference resolution is not built yet.');
    }
}

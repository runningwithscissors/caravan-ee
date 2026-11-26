<?php

namespace BisonDigital\Corral\Import;

/**
 * Rewrites media URLs in imported HTML (step 7). Pass-through for now.
 */
final class ContentRewriter
{
    private Context $ctx;

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
    }

    public function rewrite(string $html, string $field): string
    {
        return $html;
    }
}

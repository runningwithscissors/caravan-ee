<?php

namespace BisonDigital\Caravan\Import;

/**
 * Maps a phase name to the callable that imports one record.
 */
final class Handlers
{
    private Context $ctx;
    private array $cache = [];

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
    }

    public function for(string $phase): callable
    {
        if (isset($this->cache[$phase])) {
            return $this->cache[$phase];
        }

        switch ($phase) {
            case 'members':
                $h = [new MemberImporter($this->ctx), 'import'];
                break;
            case 'categories':
                $h = [new CategoryImporter($this->ctx), 'import'];
                break;
            case 'category_parents':
                $h = [new CategoryImporter($this->ctx), 'parent'];
                break;
            case 'category_images':
                $h = [new CategoryImporter($this->ctx), 'image'];
                break;
            case 'media':
                $h = [new MediaImporter($this->ctx), 'import'];
                break;
            case 'comments':
                $h = [new CommentImporter($this->ctx), 'import'];
                break;
            case 'redirects_terms':
                $h = [new RedirectImporter($this->ctx, ''), 'term'];
                break;
            case 'redirects_plugin':
                $h = [new RedirectImporter($this->ctx, ''), 'plugin'];
                break;
            case 'redirects_media':
                $h = [new RedirectImporter($this->ctx, ''), 'attachment'];
                break;
            default:
                [$kind, $type] = explode(':', $phase, 2) + [1 => ''];
                if ($kind === 'entries') {
                    $h = [new EntryImporter($this->ctx, $type), 'import'];
                } elseif ($kind === 'references') {
                    $h = [new ReferenceResolver($this->ctx, $type), 'resolve'];
                } elseif ($kind === 'seo') {
                    $h = [new SeoImporter($this->ctx, $type), 'import'];
                } elseif ($kind === 'redirects') {
                    $h = [new RedirectImporter($this->ctx, $type), 'import'];
                } else {
                    throw new \RuntimeException("Unknown phase {$phase}");
                }
        }

        return $this->cache[$phase] = $h;
    }

    public function finish(ImportJob $job): void
    {
        (new ReportWriter($this->ctx))->write($job->dir());
    }
}

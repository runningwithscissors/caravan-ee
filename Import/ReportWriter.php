<?php

namespace BisonDigital\Corral\Import;

/**
 * Writes report.json into the job directory (report.md and redirects.csv: step 7).
 */
final class ReportWriter
{
    private Context $ctx;

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
    }

    public function write(string $dir): void
    {
        file_put_contents($dir . '/report.json', json_encode($this->ctx->report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
}

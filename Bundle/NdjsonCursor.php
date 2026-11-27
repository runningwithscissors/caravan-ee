<?php

namespace BisonDigital\Caravan\Bundle;

/**
 * Reads an NDJSON file one line at a time from a byte offset.
 *
 * offset() is the position after the last record returned, which is exactly what a job
 * commits after a batch: resuming with that offset continues at the next record. Files
 * are never loaded whole.
 */
class NdjsonCursor
{
    /** @var resource|null */
    private $handle;
    private int $offset;
    private string $path;
    private int $line = 0;

    public function __construct(string $path, int $offset = 0)
    {
        $this->path = $path;
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open {$path}");
        }
        if ($offset > 0 && fseek($handle, $offset) !== 0) {
            fclose($handle);
            throw new \RuntimeException("Cannot seek {$path} to byte {$offset}");
        }
        $this->handle = $handle;
        $this->offset = $offset;
    }

    /**
     * The next record, or null at the end of the file.
     */
    public function next(): ?array
    {
        if ($this->handle === null) {
            return null;
        }
        $line = fgets($this->handle);
        if ($line === false) {
            return null;
        }
        $this->offset += strlen($line);
        $this->line++;
        $record = json_decode($line, true);
        if (! is_array($record)) {
            throw new \RuntimeException(sprintf('%s: line after byte %d is not a JSON object', basename($this->path), $this->offset - strlen($line)));
        }

        return $record;
    }

    public function offset(): int
    {
        return $this->offset;
    }

    public function close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}

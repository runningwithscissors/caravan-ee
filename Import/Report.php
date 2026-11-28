<?php

namespace BisonDigital\Caravan\Import;

/**
 * Counts and findings for one run. Persisted with the job state between batches, and
 * written out as report.json / report.md at the end (step 7 adds the full rendering).
 */
final class Report
{
    private array $data;

    public function __construct(array $data = [])
    {
        $this->data = $data + ['counts' => [], 'notes' => []];
    }

    public function count(string $phase, string $what, int $n = 1): void
    {
        $this->data['counts'][$phase][$what] = ($this->data['counts'][$phase][$what] ?? 0) + $n;
    }

    /** A finding worth reporting, grouped by topic and keyed so repeats are counted, not listed. */
    public function note(string $topic, string $key, int $n = 1): void
    {
        $this->data['notes'][$topic][$key] = ($this->data['notes'][$topic][$key] ?? 0) + $n;
    }

    /** Lines describing what a dry run would do (Structure, templates…), keyed by a label. */
    public function preview(string $label, array $lines): void
    {
        if ($lines) {
            $this->data['preview'][$label] = array_values($lines);
        }
    }

    /** @return array<string, string[]> */
    public function previews(): array
    {
        return $this->data['preview'] ?? [];
    }

    public function counts(string $phase): array
    {
        return $this->data['counts'][$phase] ?? [];
    }

    public function notes(): array
    {
        return $this->data['notes'];
    }

    public function toArray(): array
    {
        return $this->data;
    }
}

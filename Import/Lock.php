<?php

namespace BisonDigital\Caravan\Import;

/**
 * One import (or undo) per site at a time.
 *
 * A MySQL/MariaDB advisory lock, like Shepherd's: it belongs to the database connection,
 * so a killed or crashed process releases it automatically and there is never a stale
 * lock to clear by hand. Named per database so two projects on one server don't block
 * each other.
 */
final class Lock
{
    private bool $held = false;

    public function acquire(): bool
    {
        $row = ee()->db->query('SELECT GET_LOCK(' . ee()->db->escape($this->name()) . ', 0) AS got')->row();
        // The driver may return int or string: compare on the value (Shepherd, Lock.php).
        $this->held = $row !== null && $row->got !== null && (string) $row->got === '1';

        return $this->held;
    }

    public function release(): void
    {
        if ($this->held) {
            ee()->db->query('SELECT RELEASE_LOCK(' . ee()->db->escape($this->name()) . ')');
            $this->held = false;
        }
    }

    /** Connection id of the holder, or null when free. */
    public function holder(): ?int
    {
        $row = ee()->db->query('SELECT IS_USED_LOCK(' . ee()->db->escape($this->name()) . ') AS conn')->row();

        return $row && $row->conn !== null ? (int) $row->conn : null;
    }

    private function name(): string
    {
        return substr(CARAVAN_SLUG . '_import_' . ee()->db->database, 0, 64);
    }
}

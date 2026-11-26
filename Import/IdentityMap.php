<?php

namespace BisonDigital\Corral\Import;

/**
 * Source object → EE object, per source site (exp_corral_ids).
 *
 * Every object Corral creates or adopts is recorded here, which is what makes an import an
 * upsert: a record that is already mapped is updated, never created twice. Rows with
 * created_by_corral = 0 are existing EE objects Corral reused (a matched member, an
 * existing status); undo never deletes those.
 *
 * Lookups are cached per kind for the life of the object, because entry import resolves
 * thousands of IDs.
 */
class IdentityMap
{
    private string $site;
    /** @var array<string, array<string, int>> kind → source_id → ee_id */
    private array $cache = [];

    public function __construct(string $sourceSite)
    {
        $this->site = $sourceSite;
    }

    public function site(): string
    {
        return $this->site;
    }

    public function eeId(string $kind, string $sourceId): ?int
    {
        $this->load($kind);

        return $this->cache[$kind][$sourceId] ?? null;
    }

    /**
     * Record (or update) a mapping. Call inside the same transaction as the EE write.
     */
    public function record(string $kind, string $sourceId, string $eeType, int $eeId, bool $createdByCorral = true, ?array $meta = null): void
    {
        $table = ee()->db->dbprefix . CORRAL_TABLE_PREFIX . 'ids';
        ee()->db->query(
            "INSERT INTO {$table} (source_site, kind, source_id, ee_type, ee_id, created_by_corral, meta, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE ee_type = VALUES(ee_type), ee_id = VALUES(ee_id),
                 created_by_corral = created_by_corral, meta = VALUES(meta), updated_at = VALUES(updated_at)",
            [$this->site, $kind, $sourceId, $eeType, $eeId, $createdByCorral ? 1 : 0, $meta === null ? null : json_encode($meta), time()]
        );
        if (isset($this->cache[$kind])) {
            $this->cache[$kind][$sourceId] = $eeId;
        }
    }

    /**
     * @return array<int, array{kind: string, source_id: string, ee_type: string, ee_id: int, created_by_corral: int, meta: ?array}>
     */
    public function rows(?string $kind = null): array
    {
        ee()->db->where('source_site', $this->site);
        if ($kind !== null) {
            ee()->db->where('kind', $kind);
        }
        $rows = ee()->db->order_by('id', 'desc')->get(CORRAL_TABLE_PREFIX . 'ids')->result_array();

        return array_map(static function ($r) {
            $r['ee_id'] = (int) $r['ee_id'];
            $r['created_by_corral'] = (int) $r['created_by_corral'];
            $r['meta'] = $r['meta'] === null ? null : json_decode($r['meta'], true);

            return $r;
        }, $rows);
    }

    public function forget(string $kind, string $sourceId): void
    {
        ee()->db->where(['source_site' => $this->site, 'kind' => $kind, 'source_id' => $sourceId])->delete(CORRAL_TABLE_PREFIX . 'ids');
        unset($this->cache[$kind][$sourceId]);
    }

    public function forgetAll(): void
    {
        ee()->db->where('source_site', $this->site)->delete(CORRAL_TABLE_PREFIX . 'ids');
        $this->cache = [];
    }

    /** Drop cached lookups (between batches, to keep memory flat). */
    public function flush(): void
    {
        $this->cache = [];
    }

    private function load(string $kind): void
    {
        if (isset($this->cache[$kind])) {
            return;
        }
        $this->cache[$kind] = [];
        $rows = ee()->db->select('source_id, ee_id')->where('source_site', $this->site)->where('kind', $kind)->get(CORRAL_TABLE_PREFIX . 'ids')->result_array();
        foreach ($rows as $r) {
            $this->cache[$kind][$r['source_id']] = (int) $r['ee_id'];
        }
    }
}

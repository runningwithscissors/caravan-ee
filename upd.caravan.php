<?php

use ExpressionEngine\Service\Addon\Installer;

/**
 * Installs Caravan's tables and its route hook. Uninstalling drops the tables (and stops the
 * redirects) but leaves imported content alone: content belongs to the site (use
 * `caravan:undo` first to remove it).
 */
class Caravan_upd extends Installer
{
    public $has_cp_backend = 'y';
    public $has_publish_fields = 'n';

    // Before Structure's route hook (priority 10): see ext.caravan.php.
    public $methods = [
        ['hook' => 'core_template_route', 'priority' => 5],
    ];

    public function install()
    {
        parent::install();
        $this->createTables();

        return true;
    }

    public function update($current = '')
    {
        if ($current === '' || version_compare($current, $this->version, '>=')) {
            return false;
        }
        parent::update($current);
        $this->createTables(); // 0.2.0 adds exp_caravan_redirects

        return true;
    }

    public function uninstall()
    {
        parent::uninstall();
        ee()->load->dbforge();
        foreach (['ids', 'jobs', 'redirects'] as $table) {
            ee()->dbforge->drop_table(CARAVAN_TABLE_PREFIX . $table);
        }
        unset(ee()->db->data_cache['table_names']);

        return true;
    }

    private function createTables(): void
    {
        ee()->load->dbforge();
        $prefix = ee()->db->dbprefix;
        unset(ee()->db->data_cache['table_names']);

        // Identity map: source object → EE object. The unique key is what makes every
        // import an upsert (re-running never duplicates).
        if (! ee()->db->table_exists(CARAVAN_TABLE_PREFIX . 'ids')) {
            ee()->dbforge->add_field([
                'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
                'source_site'       => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => false],
                'kind'              => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => false],
                'source_id'         => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => false],
                'ee_type'           => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => false],
                'ee_id'             => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0],
                'created_by_caravan' => ['type' => 'TINYINT', 'unsigned' => true, 'null' => false, 'default' => 1],
                'meta'              => ['type' => 'TEXT', 'null' => true],
                'updated_at'        => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0],
            ]);
            ee()->dbforge->add_key('id', true);
            ee()->dbforge->create_table(CARAVAN_TABLE_PREFIX . 'ids', true);
            ee()->db->query("ALTER TABLE {$prefix}" . CARAVAN_TABLE_PREFIX . "ids
                ADD UNIQUE KEY `source_object` (`source_site`, `kind`, `source_id`),
                ADD KEY `ee_object` (`ee_type`, `ee_id`)");
        }

        // Import jobs: one row per run, state saved after every batch.
        if (! ee()->db->table_exists(CARAVAN_TABLE_PREFIX . 'jobs')) {
            ee()->dbforge->add_field([
                'job_id'      => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => false],
                'source_site' => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => false],
                'bundle_path' => ['type' => 'TEXT', 'null' => false],
                'status'      => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => false],
                'phase'       => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => false, 'default' => ''],
                'state'       => ['type' => 'MEDIUMTEXT', 'null' => true],
                'error'       => ['type' => 'TEXT', 'null' => true],
                'created_at'  => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0],
                'updated_at'  => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0],
            ]);
            ee()->dbforge->add_key('job_id', true);
            ee()->dbforge->create_table(CARAVAN_TABLE_PREFIX . 'jobs', true);
        }

        // Redirects from old WordPress URLs, served by ext.caravan.php.
        if (! ee()->db->table_exists(CARAVAN_TABLE_PREFIX . 'redirects')) {
            ee()->dbforge->add_field([
                'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
                'site_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 1],
                'old_path'    => ['type' => 'VARCHAR', 'constraint' => 2000, 'null' => false],
                'old_hash'    => ['type' => 'CHAR', 'constraint' => 40, 'null' => false],
                'new_url'     => ['type' => 'VARCHAR', 'constraint' => 2000, 'null' => false],
                'status'      => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => false, 'default' => 301],
                'source_site' => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => false, 'default' => ''],
                'entry_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0],
                'hits'        => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0],
                'last_hit'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'created_at'  => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0],
            ]);
            ee()->dbforge->add_key('id', true);
            ee()->dbforge->create_table(CARAVAN_TABLE_PREFIX . 'redirects', true);
            ee()->db->query("ALTER TABLE {$prefix}" . CARAVAN_TABLE_PREFIX . "redirects ADD UNIQUE KEY `site_old` (`site_id`, `old_hash`)");
        }

        unset(ee()->db->data_cache['table_names']);
    }
}

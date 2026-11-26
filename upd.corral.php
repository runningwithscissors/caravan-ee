<?php

/**
 * Installs Corral's two tables. Uninstalling drops them and nothing else: content Corral
 * imported belongs to the site (use `corral:undo` first to remove it).
 */
class Corral_upd
{
    public $version = CORRAL_VERSION;

    public function install()
    {
        ee()->load->dbforge();
        $prefix = ee()->db->dbprefix;

        // Identity map: source object → EE object. The unique key is what makes every
        // import an upsert (re-running never duplicates).
        ee()->dbforge->add_field([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'source_site'       => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => false],
            'kind'              => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => false],
            'source_id'         => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => false],
            'ee_type'           => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => false],
            'ee_id'             => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0],
            'created_by_corral' => ['type' => 'TINYINT', 'unsigned' => true, 'null' => false, 'default' => 1],
            'meta'              => ['type' => 'TEXT', 'null' => true],
            'updated_at'        => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0],
        ]);
        ee()->dbforge->add_key('id', true);
        ee()->dbforge->create_table(CORRAL_TABLE_PREFIX . 'ids', true);
        ee()->db->query("ALTER TABLE {$prefix}" . CORRAL_TABLE_PREFIX . "ids
            ADD UNIQUE KEY `source_object` (`source_site`, `kind`, `source_id`),
            ADD KEY `ee_object` (`ee_type`, `ee_id`)");

        // Import jobs: one row per run, state saved after every batch.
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
        ee()->dbforge->create_table(CORRAL_TABLE_PREFIX . 'jobs', true);

        // DDL never invalidates EE's table-name cache (Shepherd, Decision 5a).
        unset(ee()->db->data_cache['table_names']);

        ee()->db->insert('modules', [
            'module_name'        => 'Corral',
            'module_version'     => $this->version,
            'has_cp_backend'     => 'y',
            'has_publish_fields' => 'n',
        ]);

        return true;
    }

    public function uninstall()
    {
        ee()->load->dbforge();
        ee()->dbforge->drop_table(CORRAL_TABLE_PREFIX . 'ids');
        ee()->dbforge->drop_table(CORRAL_TABLE_PREFIX . 'jobs');
        unset(ee()->db->data_cache['table_names']);

        $module = ee()->db->select('module_id')->get_where('modules', ['module_name' => 'Corral'])->row();
        if ($module) {
            ee()->db->delete('module_member_roles', ['module_id' => $module->module_id]);
        }
        ee()->db->delete('modules', ['module_name' => 'Corral']);

        return true;
    }

    public function update($current = '')
    {
        return version_compare($current, $this->version, '<');
    }
}

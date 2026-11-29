<?php

namespace BisonDigital\Caravan\ControlPanel\Routes;

use BisonDigital\Caravan\ControlPanel\Page;
use BisonDigital\Caravan\ControlPanel\PlanForm;
use BisonDigital\Caravan\Import\DryRun;
use BisonDigital\Caravan\Import\JobRunner;
use BisonDigital\Caravan\Import\MetaCraft;
use BisonDigital\Caravan\Plan\Plan as PlanFile;
use BisonDigital\Caravan\Plan\PlanConflict;

/**
 * Plan review for a job that has not started: summary tables, the editable subset
 * (PlanForm), plan JSON download/upload, and the dry run.
 */
class Plan extends Page
{
    protected $route_path = 'plan';

    public function process($id = false)
    {
        $this->boot(lang('caravan_review_plan'));
        $job = $this->job($id);
        $this->addBreadcrumb('plan/' . $job->id(), lang('caravan_review_plan'));
        [$bundle, $plan] = JobRunner::open($job);
        $planned = ($job->state()['status'] ?? '') === 'planned';
        $dry = null;

        if (ee('Request')->isPost()) {
            if (! $planned) {
                show_error(lang('caravan_plan_locked'), 409);
            }
            try {
                $action = (string) ee()->input->post('action');
                if ($action === 'upload' && ! empty($_FILES['plan_file']['tmp_name']) && is_uploaded_file($_FILES['plan_file']['tmp_name'])) {
                    $raw = json_decode((string) file_get_contents($_FILES['plan_file']['tmp_name']), true);
                    if (! is_array($raw)) {
                        throw new PlanConflict([lang('caravan_plan_not_json')]);
                    }
                    $new = new PlanFile($raw);
                    if ($new->sourceSite() !== $bundle->sourceSite()) {
                        throw new PlanConflict([lang('caravan_plan_other_source')]);
                    }
                    $new->validate();
                } else {
                    $post = [];
                    foreach (['channels', 'fields', 'statuses', 'members', 'upload_destination', 'seo_enabled', 'seo_mode', 'seo_fallback', 'seo_fallback_present', 'redirects_enabled', 'content_builder_html', 'content_links', 'content_forms', 'comments_present', 'comments_import', 'comments_pending', 'structure_present', 'structure_enabled', 'structure_main_menu', 'structure_listing_post', 'structure_template_id', 'structure_hide_unlisted', 'templates_present', 'templates_create', 'menus_snippets'] as $key) {
                        $value = ee()->input->post($key);
                        if ($value !== false && $value !== null) {
                            $post[$key] = $value;
                        }
                    }
                    $new = PlanForm::apply($plan, $post, $bundle);
                }
                $job->replacePlan($new);
                $plan = $new;
                if ($action === 'dry_run') {
                    $dry = (new DryRun($bundle, $plan, $job->options()['media_from'] ?? null))->run();
                    $this->alert('success', lang('caravan_dry_run_done'));
                } else {
                    $this->alert('success', lang('caravan_plan_saved'));
                }
            } catch (PlanConflict $e) {
                $this->alert('error', lang('caravan_plan_invalid'), '<ul><li>' . implode('</li><li>', array_map('htmlspecialchars', $e->problems())) . '</li></ul>');
            }
        }

        $data = $plan->data();
        $firstEntries = [];
        foreach ($plan->data()['channels'] as $c) {
            $cursor = $bundle->cursor('content/' . $c['post_type'] . '.ndjson');
            while (($e = $cursor->next()) !== null) {
                if (! empty($e['permalink_is_final'])) {
                    $firstEntries[$c['post_type']] = $e;
                    break;
                }
            }
            $cursor->close();
        }
        $statusOptions = array_values(array_unique(array_merge(
            ee('Model')->get('Status')->all()->pluck('status'),
            array_values($data['statuses']),
            ['open', 'closed', 'draft', 'pending', 'private']
        )));
        $members = [];
        foreach (ee('Model')->get('Member')->fields('member_id', 'screen_name', 'role_id')->filter('role_id', 1)->limit(100)->all() as $m) {
            $members[$m->member_id] = $m->screen_name;
        }
        $roles = [];
        foreach (ee('Model')->get('Role')->fields('role_id', 'name')->all() as $r) {
            $roles[$r->role_id] = $r->name;
        }
        $uploads = [0 => lang('caravan_upload_new') . ' (' . $data['upload_destination']['name'] . ')'];
        foreach (ee('Model')->get('UploadDestination')->filter('site_id', ee()->config->item('site_id'))->filter('module_id', 0)->all() as $u) {
            $uploads[$u->id] = $u->name;
        }

        // Structure choices (bundle format 1.1): menus, pages for the listing parent, templates.
        $menus = [];
        if ($bundle->hasFile('menus.ndjson')) {
            $cursor = $bundle->cursor('menus.ndjson');
            while (($m = $cursor->next()) !== null) {
                $menus[$m['source'] . ':' . $m['id']] = $m['name'] . ' (' . $m['source'] . ($m['locations'] ? ', ' . implode(', ', $m['locations']) : '') . ')';
            }
            $cursor->close();
        }
        $pages = [];
        if (isset($data['structure']) && $bundle->hasFile('content/page.ndjson')) {
            $cursor = $bundle->cursor('content/page.ndjson');
            while (($e = $cursor->next()) !== null) {
                $pages[(int) $e['id']] = $e['title'] . ' (' . $e['slug'] . ')';
            }
            $cursor->close();
        }
        $templates = isset($data['templates']) ? ['starter' => sprintf(lang('caravan_structure_starter_template'), $data['templates']['group'] ?? 'site')] : [];
        $templates[0] = lang('caravan_structure_no_template');
        foreach (ee()->db->select('t.template_id, g.group_name, t.template_name')->from('templates t')->join('template_groups g', 'g.group_id = t.group_id')->where('t.site_id', ee()->config->item('site_id'))->order_by('g.group_name, t.template_name')->get()->result_array() as $t) {
            $templates[(int) $t['template_id']] = $t['group_name'] . '/' . $t['template_name'];
        }

        $this->setBody('plan', [
            'menus'        => $menus,
            'pages'        => $pages,
            'templates'    => $templates,
            'warnings'     => \BisonDigital\Caravan\Plan\Warnings::for($plan),
            'job'          => $job,
            'context'      => $this->jobContext($job),
            'planned'      => $planned,
            'manifest'     => $bundle->manifest(),
            'plan'         => $data,
            'planObject'   => $plan,
            'fieldRows'    => PlanForm::fieldRows($plan),
            'examples'     => array_map(fn ($c) => PlanForm::example($c, $firstEntries[$c['post_type']] ?? null), $data['channels']),
            'statusOptions'=> $statusOptions,
            'members'      => $members,
            'roles'        => $roles,
            'uploads'      => $uploads,
            'metacraft'    => MetaCraft::installed(),
            'dry'          => $dry,
            'action'       => $this->link('plan/' . $job->id()),
            'runUrl'       => $this->link('run/' . $job->id()),
            'downloadUrl'  => $this->link('download/' . $job->id(), ['file' => 'plan.json']),
            'mediaFrom'    => $job->options()['media_from'] ?? null,
        ]);

        return $this;
    }
}

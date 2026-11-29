<?php

namespace BisonDigital\Caravan\ControlPanel\Routes;

use BisonDigital\Caravan\Bundle\BundleInvalid;
use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\ControlPanel\Page;
use BisonDigital\Caravan\ControlPanel\Sources;
use BisonDigital\Caravan\Import\ImportJob;
use BisonDigital\Caravan\Plan\Plan;
use BisonDigital\Caravan\Plan\PlanConflict;
use BisonDigital\Caravan\Plan\Planner;

/**
 * New import: a bundle (upload or server path) and the media folder (server path). The
 * bundle is verified, the default plan is built, and a job is created in the `planned`
 * state for review.
 */
class Start extends Page
{
    protected $route_path = 'start';

    public function process($id = false)
    {
        $this->boot(lang('caravan_nav_new'));
        ee()->cp->load_package_js('caravan');
        $this->addBreadcrumb('start', lang('caravan_nav_new'));

        $values = ['source' => 'upload', 'bundle_path' => '', 'media_path' => ''];
        if (ee('Request')->isPost()) {
            foreach (array_keys($values) as $key) {
                $values[$key] = trim((string) ee()->input->post($key, true));
            }
            try {
                $bundlePath = $this->bundlePath($values);
                $media = null;
                if (trim($values['media_path']) !== '') {
                    $media = Sources::allowed($values['media_path']);
                    if ($media === null || ! is_dir($media)) {
                        throw new \RuntimeException(sprintf(lang('caravan_path_not_allowed'), $values['media_path'], implode(', ', Sources::roots())));
                    }
                }
                $bundle = BundleReader::open($bundlePath);
                $plan = new Plan((new Planner($bundle))->build());
                $plan->validate();
                $job = ImportJob::create($bundle, $plan, [
                    'batch_size' => 50,
                    'media_from' => $media,
                    'only'       => null,
                    'dry_run'    => false,
                    'started_by' => (int) ee()->session->userdata('member_id'),
                    'status'     => 'planned',
                ]);
                ee()->functions->redirect($this->link('plan/' . $job->id()));
            } catch (BundleInvalid | PlanConflict $e) {
                $this->alert('error', lang('caravan_bundle_rejected'), '<ul><li>' . implode('</li><li>', array_map('htmlspecialchars', $e->problems())) . '</li></ul>');
            } catch (\Throwable $e) {
                $this->alert('error', lang('caravan_cannot_start'), htmlspecialchars($e->getMessage()));
            }
        }

        $this->setBody('start', [
            'action'      => $this->link('start'),
            'values'      => $values,
            'uploadLimit' => Sources::uploadLimit(),
            'roots'       => Sources::roots(),
        ]);

        return $this;
    }

    private function bundlePath(array $values): string
    {
        if ($values['source'] === 'upload') {
            if (empty($_FILES['bundle_file']['name'])) {
                throw new \RuntimeException(lang('caravan_choose_file'));
            }

            return Sources::storeUpload($_FILES['bundle_file']);
        }
        $path = Sources::allowed((string) $values['bundle_path']);
        if ($path === null) {
            throw new \RuntimeException(sprintf(lang('caravan_path_not_allowed'), $values['bundle_path'], implode(', ', Sources::roots())));
        }

        return $path;
    }
}

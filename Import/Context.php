<?php

namespace BisonDigital\Caravan\Import;

use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Plan\Plan;

/**
 * Everything one import run shares: bundle, plan, identity map, site, options, report.
 */
final class Context
{
    public BundleReader $bundle;
    public Plan $plan;
    public IdentityMap $map;
    public Report $report;
    public int $siteId;
    public ?string $mediaFrom;
    public bool $dryRun;
    /** @var callable(string): void */
    public $log;

    public function __construct(BundleReader $bundle, Plan $plan, Report $report, int $siteId, ?string $mediaFrom, bool $dryRun, callable $log)
    {
        $this->bundle = $bundle;
        $this->plan = $plan;
        $this->map = new IdentityMap($bundle->sourceSite());
        $this->report = $report;
        $this->siteId = $siteId;
        $this->mediaFrom = $mediaFrom;
        $this->dryRun = $dryRun;
        $this->log = $log;
        self::bootCli();
    }

    /**
     * Some fieldtypes' save_settings() defer a control-panel alert (toggle: "search
     * reindex needed"), which needs a session object, and others reach for the CP library
     * (relationship, fluid). The CLI has neither, so load EE's, as EE's own addons:install
     * command does.
     */
    public static function bootCli(): void
    {
        if (! isset(ee()->session)) {
            ee()->load->library('session');
        }
        if (! isset(ee()->cp)) {
            ee()->router->set_class('cp'); // The CP library refuses to load for the 'ee' class.
            ee()->load->library('cp');
        }
    }

    public function log(string $message): void
    {
        ($this->log)($message);
    }

    /** Resolver for FieldSettings: (kind, sourceId) → EE id. */
    public function resolver(): callable
    {
        return fn (string $kind, string $sourceId) => $this->map->eeId($kind, $sourceId);
    }
}

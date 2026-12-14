<?php

namespace Lookout\Console;

use Illuminate\Console\Command;
use Lookout\Lookout;
use Lookout\Services\Sources;

/**
 * Registers a project that has its own NightOwl database (lookout.projects.<slug>) together with the service its
 * NightOwl telemetry belongs to, so the project and that service show up in the project and service pickers.
 */
final class ProjectCommand extends Command
{
    protected $signature = 'lookout:project {project} {--label=} {--service=laravel} {--service-label=Laravel}';

    protected $description = 'Register a project with its own NightOwl database (lookout.projects) and its NightOwl service';

    public function handle(Sources $sources): int
    {
        if (! Sources::enabled()) {
            $this->error('Lookout sources are disabled.');

            return self::FAILURE;
        }

        $project = (string) $this->argument('project');
        $service = (string) $this->option('service');
        $label = trim((string) ($this->option('label') ?: $project));
        $serviceLabel = trim((string) $this->option('service-label'));

        if (! preg_match('/\A'.Sources::SLUG.'\z/', $project) || ! preg_match('/\A'.Sources::SLUG.'\z/', $service)
            || $label === '' || mb_strlen($label) > 100 || $serviceLabel === '' || mb_strlen($serviceLabel) > 100) {
            $this->error('Invalid project, service or label.');

            return self::INVALID;
        }

        if (! in_array($project, Lookout::nightowlProjects(), true)) {
            $this->error("Project [{$project}] is not in lookout.projects: add its NightOwl database there first.");

            return self::FAILURE;
        }

        $db = $sources->connection();
        $db->transaction(function () use ($db, $project, $label, $service, $serviceLabel): void {
            $db->table('lookout_projects')->insertOrIgnore(['slug' => $project, 'label' => $label]);

            if (! $db->table('lookout_sources')->where('project', $project)->where('existing_nightowl', true)->exists()) {
                $db->table('lookout_sources')->insert([
                    'project' => $project,
                    'slug' => $service,
                    'label' => $serviceLabel,
                    'connector' => 'nightowl',
                    'existing_nightowl' => true,
                ]);
            }
        });

        $this->info("Project [{$project}] is registered with its NightOwl service [{$project}/{$service}].");

        return self::SUCCESS;
    }
}

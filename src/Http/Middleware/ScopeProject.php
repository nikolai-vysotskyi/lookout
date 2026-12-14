<?php

namespace Lookout\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Lookout\Lookout;
use Lookout\Services\Sources;
use Symfony\Component\HttpFoundation\Response;

/**
 * Points the JSON API at one project's NightOwl database: ?project=<slug>. Without it, or with the host's own project,
 * nothing changes. A project the host has no NightOwl database for answers 404 where it would read telemetry
 * (Lookout::connection()); the sources catalog, queries and worker progress of its OpenTelemetry services still work.
 */
class ScopeProject
{
    public function handle(Request $request, Closure $next): Response
    {
        $project = $request->query('project');

        Lookout::useProject(is_string($project) && preg_match('~\A'.Sources::SLUG.'\z~', $project) === 1 ? $project : null);

        try {
            return $next($request);
        } finally {
            // Octane keeps the process: a project must not leak into the next request.
            Lookout::useProject(null);
        }
    }
}

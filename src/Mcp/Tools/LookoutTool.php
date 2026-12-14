<?php

namespace Lookout\Mcp\Tools;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tool;
use Lookout\Lookout;
use Lookout\Services\Sources;

/**
 * A tool of the Lookout MCP server. The route's AuthenticateMcpToken middleware already refuses everyone else;
 * the tools check the MCP gate again so they stay closed if one is ever registered on another server.
 */
abstract class LookoutTool extends Tool
{
    protected function admin(Request $request): ?Authenticatable
    {
        $user = request()->user() ?? $request->user();

        if (! $user instanceof Authenticatable || ! Lookout::allowsMcp($user)) {
            return null;
        }

        // Every tool starts here: it reads the NightOwl database of the project the call names, the host's own by default.
        $project = $request->get('project');
        Lookout::useProject(is_string($project) && preg_match('~\A'.Sources::SLUG.'\z~', $project) === 1 ? $project : null);

        return $user;
    }

    /**
     * The project argument of a tool that reads or changes one project's NightOwl data. Only with several projects.
     *
     * @return array<string, mixed>
     */
    protected static function projectSchema(JsonSchema $schema): array
    {
        if (! Sources::enabled() || count(Lookout::nightowlProjects()) < 2) {
            return [];
        }

        return ['project' => $schema->string()->description('Project slug from list_sources. Default: '.Lookout::hostProject().'.')];
    }

    protected static function hours(Request $request): int
    {
        return max(1, min((int) ($request->get('hours') ?? 24), 24 * 400));
    }

    protected static function limit(Request $request, int $default = 20): int
    {
        return max(1, min((int) ($request->get('limit') ?? $default), 100));
    }
}

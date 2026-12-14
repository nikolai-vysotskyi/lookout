<?php

namespace Lookout;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Lookout's runtime settings: where it lives, who may open it, which connection reads the NightOwl data
 * and which users issues can be assigned to. Everything app-specific comes from config('lookout') or from the
 * hooks below, set in a service provider of the app.
 */
class Lookout
{
    /** The Gate ability the web app and the Nova menu link check (deny unless the app defines it). */
    public const GATE = 'viewLookout';

    /** Without a scope, at most this many users (by name) are checked against the gate for the assignee list. */
    public const ASSIGNABLE_SCAN_LIMIT = 2000;

    /** @var (Closure(Builder): (Builder|null))|null */
    protected static ?Closure $assignableScope = null;

    /** The project whose NightOwl database the current request, MCP call or command reads (null = the host's own). */
    protected static ?string $project = null;

    public static function path(): string
    {
        return trim((string) config('lookout.path', 'lookout'), '/');
    }

    /**
     * On unless config says otherwise; lookout.enabled = null follows nightowl.enabled at the time of the call.
     */
    public static function enabled(): bool
    {
        $enabled = config('lookout.enabled');

        return (bool) ($enabled ?? config('nightowl.enabled'));
    }

    public static function gate(): string
    {
        return (string) (config('lookout.gate') ?: self::GATE);
    }

    public static function mcpGate(): string
    {
        return (string) (config('lookout.mcp.gate') ?: self::gate());
    }

    /**
     * The connection of the host app's own NightOwl database. Projects, services and OTLP spans always live here,
     * whichever project is selected.
     */
    public static function hostConnection(): string
    {
        return (string) (config('lookout.connection') ?: 'nightowl_read');
    }

    /**
     * The connection that holds the NightOwl telemetry, issues and settings of the selected project: the host's own
     * unless a project of lookout.projects is selected (see usingProject()).
     */
    public static function connection(): string
    {
        $project = self::project();

        if ($project === null || $project === self::hostProject()) {
            return self::hostConnection();
        }

        $name = self::projectConnection($project);

        return $name ?? throw new NotFoundHttpException("Project [{$project}] has no NightOwl database in this Lookout.");
    }

    /** The slug of the project the host app's own NightOwl telemetry belongs to (lookout.sources.nightowl_project). */
    public static function hostProject(): string
    {
        return (string) config('lookout.sources.nightowl_project', 'default');
    }

    /** The selected project, null for the host's own. */
    public static function project(): ?string
    {
        return static::$project;
    }

    public static function useProject(?string $project): void
    {
        static::$project = $project === '' ? null : $project;
    }

    /**
     * Runs the callback with a project selected and restores the previous selection afterwards.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function usingProject(?string $project, Closure $callback): mixed
    {
        $previous = static::$project;
        static::useProject($project);

        try {
            return $callback();
        } finally {
            static::$project = $previous;
        }
    }

    /**
     * Every project with NightOwl telemetry this Lookout can read: the host's own, then lookout.projects.
     *
     * @return list<string>
     */
    public static function nightowlProjects(): array
    {
        return array_values(array_unique([self::hostProject(), ...array_keys((array) config('lookout.projects', []))]));
    }

    /** The Laravel connection of a project's NightOwl database; null when it has none. */
    public static function projectConnection(string $project): ?string
    {
        if ($project === self::hostProject()) {
            return self::hostConnection();
        }

        $config = config("lookout.projects.{$project}");
        if (! is_array($config)) {
            return null;
        }

        return (string) ($config['connection'] ?? 'lookout_project_'.str_replace('-', '_', $project));
    }

    /**
     * @return class-string<Model&Authenticatable>
     */
    public static function userModel(): string
    {
        return (string) (config('lookout.user_model') ?: config('auth.providers.users.model'));
    }

    public static function allows(?Authenticatable $user): bool
    {
        return $user !== null && Gate::forUser($user)->allows(self::gate());
    }

    public static function allowsMcp(?Authenticatable $user): bool
    {
        return $user !== null && Gate::forUser($user)->allows(self::mcpGate());
    }

    /**
     * Who may open the app: Lookout on and the gate passed.
     */
    public static function visibleTo(Request $request): bool
    {
        return self::enabled() && self::allows($request->user());
    }

    /**
     * Narrows the users issues can be assigned to, e.g. fn ($query) => $query->where('role', 'admin'). Without it
     * every user that passes the gate is assignable, checked one by one over the first ASSIGNABLE_SCAN_LIMIT users by
     * name: set a scope on apps with large user tables.
     *
     * @param  (Closure(Builder): (Builder|null))|null  $scope
     */
    public static function assignableUsersUsing(?Closure $scope): void
    {
        static::$assignableScope = $scope;
    }

    /**
     * @return list<array{id: int, name: string, email: string}>
     */
    public static function assignableUsers(int $limit = 200): array
    {
        $limit = max(1, min($limit, 200));
        $query = (self::userModel())::query()->orderBy('name');

        if (static::$assignableScope !== null) {
            $users = ((static::$assignableScope)($query) ?? $query)->limit($limit)->get(['id', 'name', 'email']);
        } else {
            $users = $query->lazy(500)->take(self::ASSIGNABLE_SCAN_LIMIT)->filter(fn (Model $user): bool => self::allows($user))->take($limit)->values();
        }

        return $users->map(fn (Model $u): array => ['id' => (int) $u->id, 'name' => $u->name, 'email' => $u->email])->values()->all();
    }

    public static function isAssignable(int $userId): bool
    {
        $query = (self::userModel())::query()->whereKey($userId);

        if (static::$assignableScope !== null) {
            return ((static::$assignableScope)($query) ?? $query)->exists();
        }

        $user = $query->first();

        return $user instanceof Authenticatable && self::allows($user);
    }
}

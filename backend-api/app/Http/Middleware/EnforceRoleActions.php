<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\PermissionMatrix;
use App\Support\RoleOverrides;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 2026-12-02 (owner request) - a client role's View / Create / Edit / Delete ticks, enforced on every API call.
 *
 * Applies only to a user whose roles that count are ALL the client's own (custom roles, or the client's edited copy
 * of a built-in role, which replaces it - see RoleOverrides). Unedited built-in roles (admin, agent, user, ...) and the
 * Super Admin are unaffected: their routes are guarded exactly as before.
 *
 * The request's module is the longest PermissionMatrix prefix of its path; the action comes from the HTTP method
 * (GET = view, POST = create, PUT/PATCH = update, DELETE = delete). A path no module owns passes through: the
 * route's own `permission:` check still applies, and a client role only holds the route permissions of modules
 * it has ticked (PermissionMatrix::expand), every one of whose paths is listed in the matrix.
 *
 * Runs in the `api` group (before the route's auth middleware), so the Sanctum user is resolved here; a request
 * without a valid token passes through to the route's own auth check.
 */
class EnforceRoleActions
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = preg_replace('#^api/#', '', ltrim($request->path(), '/')) ?? '';
        $module = PermissionMatrix::moduleForPath($path);
        if ($module === null) {
            return $next($request);
        }

        $user = Auth::guard('sanctum')->user();
        if (! $user instanceof User || $user->account_id === null) {
            return $next($request);
        }

        // A client's edited copy of a built-in role (RoleOverrides): make sure this person holds the copies that
        // match their built-in roles (a role given before the edit), then check against the roles that count.
        if ($user->roles->contains(fn ($role) => $role->account_id === null && in_array($role->name, RoleOverrides::EDITABLE, true))
            && ($user->roles->contains(fn ($role) => $role->base_role !== null) || RoleOverrides::accountHasAny((int) $user->account_id))) {
            RoleOverrides::sync($user);
        }
        if (! RoleOverrides::isRestricted($user)) {
            return $next($request);
        }

        $action = PermissionMatrix::actionForMethod($request->method());
        $definition = PermissionMatrix::MODULES[$module];
        // A module with no such action (e.g. Analytics has only View): a write there is part of viewing it
        // (a POST that only reads, like a search), so View decides.
        if (! isset($definition['actions'][$action])) {
            $action = 'view';
        }

        if (RoleOverrides::allows($user, "{$module}.{$action}")) {
            return $next($request);
        }

        $verb = strtolower($definition['actions'][$action]);

        return response()->json([
            'message' => "Your role does not allow this ({$definition['label']}: {$verb}). Ask your admin to change your role.",
            'error_code' => 'ROLE_ACTION_DENIED',
            'module' => $module,
            'action' => $action,
        ], 403);
    }
}

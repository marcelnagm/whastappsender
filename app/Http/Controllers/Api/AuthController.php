<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\LoginRequest;
use App\Services\Team\TeamRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends ApiController
{
    public function login(LoginRequest $request)
    {
        $credentials = $request->getCredentials();

        if (!Auth::validate($credentials)) {
            return $this->error('Invalid credentials.', 401);
        }

        $user = Auth::getProvider()->retrieveByCredentials($credentials);

        if (!$user->isActive()) {
            return $this->error('Account is disabled.', 403);
        }

        $tokenName = $request->input('token_name', 'agent-api');
        $abilities = $request->input('abilities', ['*']);
        $token = $user->createToken($tokenName, $abilities);

        return $this->success([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'user' => $this->formatUser($user),
        ], 'Authenticated successfully.');
    }

    public function me(Request $request)
    {
        $team = app(\App\Services\Team\TeamContext::class);
        if ($team->isMember()) {
            // a member sees themselves (the request itself runs as the account owner, whose data is not theirs to read)
            $m = $team->member();

            return $this->success(['id' => $m->id, 'name' => $m->name, 'email' => $m->email, 'username' => $m->username, 'role' => 'member', 'team_role' => $m->team_role,
                'account_owner_id' => $m->parent_user_id, 'permissions' => TeamRoles::permissionsFor($m->team_role)]);
        }

        return $this->success($this->formatUser($request->user()) + ['team_role' => null, 'permissions' => TeamRoles::permissionsFor(null)]);
    }

    /**
     * What the caller may do, and (optionally) whether one specific thing is allowed, so a client can check before it tries:
     * ?tool=name | ?api_path=contacts/1&method=DELETE | ?route=campaigns.index. The answer repeats what the middleware would decide.
     */
    public function permissions(Request $request)
    {
        $team = app(\App\Services\Team\TeamContext::class);
        $role = $team->isMember() ? $team->member()->team_role : null;
        $out = ['team_role' => $role, 'is_owner' => $role === null, 'permissions' => TeamRoles::permissionsFor($role), 'checks' => []];

        $check = function (string $kind, string $target, string|array|null $required, array $ownerOnlyPatterns) use ($role, &$out) {
            $ownerOnly = \Illuminate\Support\Str::is($ownerOnlyPatterns, $target);
            $out['checks'][] = ['type' => $kind, 'target' => $target, 'required' => $ownerOnly ? 'owner' : $required, 'allowed' => $ownerOnly ? $role === null : TeamRoles::satisfies($role, $required)];
        };
        if ($request->filled('tool')) {
            $check('tool', (string) $request->input('tool'), TeamRoles::requiredForTool((string) $request->input('tool')), TeamRoles::OWNER_ONLY_TOOLS);
        }
        if ($request->filled('api_path')) {
            $safe = in_array(strtoupper((string) $request->input('method', 'GET')), ['GET', 'HEAD', 'OPTIONS'], true);
            $path = ltrim(preg_replace('#^/?(api/v1/)?#', '', (string) $request->input('api_path')), '/');
            $check('api_path', $path, TeamRoles::requiredForApiPath($path, $safe), TeamRoles::OWNER_ONLY_API);
        }
        if ($request->filled('route')) {
            $check('route', (string) $request->input('route'), TeamRoles::requiredForRouteName((string) $request->input('route')), TeamRoles::OWNER_ONLY_WEB);
        }

        return $this->success($out);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return $this->success(null, 'Token revoked.');
    }

    public function tokens(Request $request)
    {
        $tokens = $request->user()->tokens()->get(['id', 'name', 'abilities', 'last_used_at', 'created_at']);

        return $this->success($tokens);
    }

    public function createToken(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'abilities' => 'nullable|array',
        ]);

        $token = $request->user()->createToken(
            $data['name'],
            $data['abilities'] ?? ['*']
        );

        return $this->success([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
        ], 'Token created.', 201);
    }

    public function revokeToken(Request $request, int $tokenId)
    {
        $deleted = $request->user()->tokens()->where('id', $tokenId)->delete();

        if (!$deleted) {
            return $this->error('Token not found.', 404);
        }

        return $this->success(null, 'Token revoked.');
    }

    private function formatUser($user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'username' => $user->username,
            'role' => $user->role,
            'ai_enabled' => $user->ai_enabled,
            'ai_mode' => $user->ai_mode,
            'ai_model' => $user->ai_model,
            'ai_temperature' => $user->ai_temperature,
            'ai_max_tokens' => $user->ai_max_tokens,
            'ai_system_prompt' => $user->ai_system_prompt,
            'ai_business_hours_only' => $user->ai_business_hours_only,
        ];
    }
}

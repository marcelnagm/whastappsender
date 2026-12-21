<?php

namespace App\Http\Controllers\Api;

use App\Services\Team\AccessProfiles;
use App\Services\Team\TeamRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Custom access profiles of the account. */
class AccessProfilesController extends ApiController
{
    public function __construct(private AccessProfiles $svc)
    {
    }

    public function index()
    {
        return $this->success(['profiles' => $this->svc->list(Auth::id()), 'available_permissions' => TeamRoles::assignable()]);
    }

    public function store(Request $request)
    {
        $p = $this->svc->create(Auth::user(), $request->only(['name', 'permissions']));

        return $this->success(['id' => $p->id, 'role' => 'profile:' . $p->id, 'name' => $p->name, 'permissions' => $p->permissions], '', 201);
    }

    public function update(Request $request, int $id)
    {
        $p = $this->svc->update(Auth::user(), $id, $request->only(['name', 'permissions']));

        return $this->success(['id' => $p->id, 'role' => 'profile:' . $p->id, 'name' => $p->name, 'permissions' => $p->permissions]);
    }

    public function destroy(int $id)
    {
        $this->svc->delete(Auth::user(), $id);

        return $this->success(['deleted' => true]);
    }
}

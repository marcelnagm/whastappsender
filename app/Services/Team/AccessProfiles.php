<?php

namespace App\Services\Team;

use App\Models\AccessProfile;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Custom access profiles: the owner picks which permissions a profile holds and gives it to team members. */
class AccessProfiles
{
    public function list(int $owner): array
    {
        $uses = User::where('parent_user_id', $owner)->where('team_role', 'like', 'profile:%')->pluck('team_role')->countBy();

        return AccessProfile::where('user_id', $owner)->orderBy('name')->get()
            ->map(fn (AccessProfile $p) => ['id' => $p->id, 'role' => 'profile:' . $p->id, 'name' => $p->name, 'permissions' => $p->permissions, 'members' => (int) ($uses['profile:' . $p->id] ?? 0)])->all();
    }

    private function rules(int $owner, ?int $ignore = null): array
    {
        return ['name' => ['required', 'string', 'min:2', 'max:60', Rule::unique('access_profiles', 'name')->where('user_id', $owner)->ignore($ignore)],
            'permissions' => 'required|array|min:1|max:30', 'permissions.*' => ['string', Rule::in(TeamRoles::assignable())]];
    }

    public function create(User $owner, array $data): AccessProfile
    {
        abort_if($owner->isMember(), 403, 'Only the account owner has a team.');
        $d = Validator::make($data, $this->rules($owner->id))->validate();

        return AccessProfile::create(['user_id' => $owner->id, 'name' => trim($d['name']), 'permissions' => array_values(array_unique($d['permissions']))]);
    }

    public function update(User $owner, int $id, array $data): AccessProfile
    {
        $p = AccessProfile::where('user_id', $owner->id)->findOrFail($id);
        $d = Validator::make($data + ['name' => $p->name, 'permissions' => $p->permissions], $this->rules($owner->id, $p->id))->validate();
        $p->update(['name' => trim($d['name']), 'permissions' => array_values(array_unique($d['permissions']))]);
        // members of the profile keep their session but lose API tokens whose scope may have changed
        User::where('parent_user_id', $owner->id)->where('team_role', 'profile:' . $p->id)->get()->each(fn (User $m) => $m->tokens()->delete());

        return $p;
    }

    /** A profile in use cannot be deleted: its members would lose all access without anyone noticing. */
    public function delete(User $owner, int $id): void
    {
        $p = AccessProfile::where('user_id', $owner->id)->findOrFail($id);
        if (User::where('parent_user_id', $owner->id)->where('team_role', 'profile:' . $p->id)->exists()) {
            throw ValidationException::withMessages(['profile' => __('This profile is still given to team members. Change their role first.')]);
        }
        $p->delete();
    }
}

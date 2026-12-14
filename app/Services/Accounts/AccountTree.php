<?php

namespace App\Services\Accounts;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;

/** Parent / subsidiary structure of companies and the buying role of each person (decision maker, influencer...). */
class AccountTree
{
    public const ROLES = ['decision_maker', 'influencer', 'champion', 'user', 'blocker', 'finance'];
    public const MAX_DEPTH = 5;

    public function setParent(Company $c, ?int $parentId): Company
    {
        if ($parentId === null) {
            $c->update(['parent_id' => null]);

            return $c;
        }
        abort_if($parentId === (int) $c->id, 422, __('A company cannot be its own parent.'));
        $parent = Company::where('user_id', $c->user_id)->findOrFail($parentId);

        // no cycles and a sane depth: walk up from the new parent
        $depth = 1;
        for ($p = $parent; $p; $p = $p->parent_id ? Company::where('user_id', $c->user_id)->find($p->parent_id) : null) {
            abort_if((int) $p->id === (int) $c->id, 422, __('This would create a loop in the company structure.'));
            abort_if(++$depth > self::MAX_DEPTH, 422, __('The company structure is limited to :n levels.', ['n' => self::MAX_DEPTH]));
        }
        $c->update(['parent_id' => $parent->id]);

        return $c;
    }

    /** @return int[] the company and every company below it */
    public function subtreeIds(Company $c): array
    {
        $ids = [(int) $c->id];
        $level = [(int) $c->id];
        for ($i = 0; $i < self::MAX_DEPTH && $level; $i++) {
            $level = Company::where('user_id', $c->user_id)->whereIn('parent_id', $level)->pluck('id')->map(fn ($x) => (int) $x)->all();
            $ids = array_merge($ids, $level);
        }

        return array_values(array_unique($ids));
    }

    public function tree(Company $c, int $depth = 0): array
    {
        $children = Company::where('user_id', $c->user_id)->where('parent_id', $c->id)->orderBy('name')->get();
        $own = fn (array $ids) => Deal::where('user_id', $c->user_id)->whereIn('company_id', $ids);

        $node = [
            'id' => $c->id, 'name' => $c->name, 'parent_id' => $c->parent_id,
            'contacts' => Contact::where('user_id', $c->user_id)->where('company_id', $c->id)->orderBy('name')->get(['id', 'name', 'contact', 'buying_role'])->all(),
            'open_value' => (float) $own([$c->id])->where('status', 'open')->sum('value'),
            'won_value' => (float) $own([$c->id])->where('status', 'won')->sum('value'),
        ];
        $node['children'] = $depth < self::MAX_DEPTH ? $children->map(fn ($ch) => $this->tree($ch, $depth + 1))->all() : [];
        // roll-up of the whole branch
        $all = $this->subtreeIds($c);
        $node['group_open_value'] = (float) $own($all)->where('status', 'open')->sum('value');
        $node['group_won_value'] = (float) $own($all)->where('status', 'won')->sum('value');

        return $node;
    }

    public function setRole(Contact $contact, ?string $role): Contact
    {
        abort_if($role !== null && !in_array($role, self::ROLES, true), 422, __('Unknown buying role.'));
        $contact->update(['buying_role' => $role]);

        return $contact;
    }
}

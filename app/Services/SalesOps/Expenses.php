<?php

namespace App\Services\SalesOps;

use App\Models\Deal;
use App\Models\Expense;
use App\Models\User;

/** Sales expenses: anyone on the team records them, an administrator approves or rejects. */
class Expenses
{
    public const CATEGORIES = ['travel', 'meals', 'lodging', 'material', 'other'];

    public function add(int $userId, User $actor, array $input): Expense
    {
        $d = validator($input, ['category' => 'required|in:' . implode(',', self::CATEGORIES), 'amount' => 'required|numeric|min:0.01|max:9999999', 'spent_on' => 'required|date|before_or_equal:tomorrow',
            'note' => 'nullable|string|max:300', 'deal_id' => 'nullable|integer'])->validate();
        abort_if(!empty($d['deal_id']) && !Deal::where('user_id', $userId)->whereKey($d['deal_id'])->exists(), 422, __('Deal not found.'));

        return Expense::create($d + ['user_id' => $userId, 'created_by' => $actor->id, 'status' => 'pending'])->fresh();
    }

    public function decide(int $userId, User $actor, int $id, bool $approve): Expense
    {
        $e = Expense::where('user_id', $userId)->findOrFail($id);
        abort_if($e->created_by === $actor->id && $actor->id !== $userId, 422, __('Someone else must approve your expense.'));
        abort_unless(Expense::whereKey($id)->where('status', 'pending')->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $actor->id, 'decided_at' => now()]), 422, __('This expense was already decided.'));

        return $e->fresh();
    }

    /** Team members without the administrator permission only see their own. */
    public function list(int $userId, ?int $onlyBy = null): array
    {
        $rows = Expense::where('user_id', $userId)->when($onlyBy, fn ($q) => $q->where('created_by', $onlyBy))->latest('id')->limit(200)->get();
        $names = User::whereIn('id', $rows->pluck('created_by'))->pluck('name', 'id');

        return $rows->map(fn ($e) => ['id' => $e->id, 'by' => $names[$e->created_by] ?? null, 'category' => $e->category, 'amount' => $e->amount,
            'spent_on' => $e->spent_on->toDateString(), 'note' => $e->note, 'deal_id' => $e->deal_id, 'status' => $e->status])->all();
    }
}

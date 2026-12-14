<?php

namespace App\Http\Controllers\Api;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Contract;
use App\Models\CustomObject;
use App\Models\CustomRecord;
use App\Models\Deal;
use App\Models\FieldPermission;
use App\Services\Accounts\AccountTree;
use App\Services\Accounts\Contracts;
use App\Services\Calendar\CalendarFeed;
use App\Services\Objects\CustomObjects;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Account structure, contracts, custom objects, field visibility and the calendar feed. */
class AccountsController extends ApiController
{
    // ---- account tree

    public function companyTree(AccountTree $t, int $company)
    {
        return $this->success($t->tree(Company::where('user_id', Auth::id())->findOrFail($company)));
    }

    public function setCompanyParent(Request $r, AccountTree $t, int $company)
    {
        $d = $r->validate(['parent_id' => 'nullable|integer']);

        return $this->success($t->setParent(Company::where('user_id', Auth::id())->findOrFail($company), $d['parent_id'] ?? null));
    }

    public function setBuyingRole(Request $r, AccountTree $t, int $contact)
    {
        $d = $r->validate(['role' => 'nullable|string|max:20']);

        return $this->success($t->setRole(Contact::where('user_id', Auth::id())->findOrFail($contact), $d['role'] ?? null)->only(['id', 'name', 'buying_role']));
    }

    // ---- contracts

    private function contractRow(Contract $c, Contracts $s): array
    {
        return $c->toArray() + ['sign_url' => $s->url($c), 'intact' => $c->status === 'signed' ? $s->intact($c) : null];
    }

    public function contracts(Request $r, Contracts $s)
    {
        $rows = Contract::where('user_id', Auth::id())->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))->latest('id')->limit(100)->get();

        return $this->success(['contracts' => $rows->map(fn ($c) => $this->contractRow($c, $s))->all()]);
    }

    public function createContract(Request $r, Contracts $s)
    {
        $d = $r->validate([
            'deal_id' => 'required|integer', 'title' => 'nullable|string|max:200', 'body' => 'nullable|string|max:50000', 'total' => 'nullable|numeric|min:0',
            'starts_on' => 'nullable|date', 'term_months' => 'nullable|integer|min:1|max:120', 'auto_renew' => 'nullable|boolean', 'adjustment_pct' => 'nullable|numeric|min:0|max:100',
            'notice_days' => 'nullable|integer|min:0|max:365',
        ]);
        $deal = Deal::where('user_id', Auth::id())->findOrFail($d['deal_id']);

        return $this->success($this->contractRow($s->createFromDeal(Auth::user(), $deal, $d, Auth::user()), $s), 'Created.', 201);
    }

    public function contract(Contracts $s, int $contract)
    {
        return $this->success($this->contractRow(Contract::where('user_id', Auth::id())->findOrFail($contract), $s));
    }

    public function sendContract(Contracts $s, int $contract)
    {
        return $this->success($this->contractRow($s->send(Contract::where('user_id', Auth::id())->findOrFail($contract)), $s));
    }

    public function cancelContract(Contracts $s, int $contract)
    {
        return $this->success($this->contractRow($s->cancel(Contract::where('user_id', Auth::id())->findOrFail($contract)), $s));
    }

    // ---- custom objects

    public function objects()
    {
        return $this->success(['objects' => CustomObject::where('user_id', Auth::id())->orderBy('name')->get()]);
    }

    public function defineObject(Request $r, CustomObjects $o)
    {
        $d = $r->validate(['key' => 'required|string|max:40', 'name' => 'required|string|max:80', 'fields' => 'required|array|min:1']);
        $existing = CustomObject::where('user_id', Auth::id())->where('key', $d['key'])->first();

        return $this->success($o->define((int) Auth::id(), $d['key'], $d['name'], $d['fields'], $existing), $existing ? 'Updated.' : 'Created.', $existing ? 200 : 201);
    }

    public function deleteObject(string $key)
    {
        $o = CustomObject::where('user_id', Auth::id())->where('key', $key)->firstOrFail();
        CustomRecord::where('object_id', $o->id)->delete();
        FieldPermission::where('user_id', Auth::id())->where('entity', 'custom:' . $key)->delete();
        $o->delete();

        return $this->success(['key' => $key]);
    }

    private function recordRow(CustomRecord $rec, CustomObject $o, CustomObjects $svc): array
    {
        return ['id' => $rec->id, 'object' => $o->key, 'title' => $rec->title, 'contact_id' => $rec->contact_id, 'company_id' => $rec->company_id,
            'data' => $svc->filter((array) $rec->data, 'custom:' . $o->key, \App\Services\Team\TeamContext::actor(request())), 'created_at' => $rec->created_at];
    }

    public function records(Request $r, CustomObjects $svc, string $key)
    {
        $o = CustomObject::where('user_id', Auth::id())->where('key', $key)->firstOrFail();
        $rows = CustomRecord::where('object_id', $o->id)->when($r->filled('contact_id'), fn ($q) => $q->where('contact_id', (int) $r->input('contact_id')))->latest('id')->limit(200)->get();

        return $this->success(['object' => $o->key, 'records' => $rows->map(fn ($x) => $this->recordRow($x, $o, $svc))->all()]);
    }

    private function refs(array $d): void
    {
        if (!empty($d['contact_id'])) {
            Contact::where('user_id', Auth::id())->findOrFail($d['contact_id']);
        }
        if (!empty($d['company_id'])) {
            Company::where('user_id', Auth::id())->findOrFail($d['company_id']);
        }
    }

    public function createRecord(Request $r, CustomObjects $svc, string $key)
    {
        $o = CustomObject::where('user_id', Auth::id())->where('key', $key)->firstOrFail();
        $d = $r->validate(['title' => 'nullable|string|max:200', 'data' => 'required|array', 'contact_id' => 'nullable|integer', 'company_id' => 'nullable|integer']);
        $this->refs($d);

        return $this->success($this->recordRow($svc->saveRecord($o, $d), $o, $svc), 'Created.', 201);
    }

    public function updateRecord(Request $r, CustomObjects $svc, int $record)
    {
        $rec = CustomRecord::where('user_id', Auth::id())->findOrFail($record);
        $o = CustomObject::findOrFail($rec->object_id);
        $d = $r->validate(['title' => 'nullable|string|max:200', 'data' => 'sometimes|array', 'contact_id' => 'nullable|integer', 'company_id' => 'nullable|integer']);
        $this->refs($d);
        $d['data'] = array_merge((array) $rec->data, (array) ($d['data'] ?? []));

        return $this->success($this->recordRow($svc->saveRecord($o, $d, $rec), $o, $svc));
    }

    public function deleteRecord(int $record)
    {
        CustomRecord::where('user_id', Auth::id())->findOrFail($record)->delete();

        return $this->success(['id' => $record]);
    }

    // ---- field visibility

    public function fieldPermissions()
    {
        return $this->success(['permissions' => FieldPermission::where('user_id', Auth::id())->orderBy('entity')->orderBy('field')->get()]);
    }

    public function setFieldPermission(Request $r, CustomObjects $svc)
    {
        $d = $r->validate(['entity' => 'required|string|max:60', 'field' => 'required|string|max:60', 'hidden_for' => 'present|array', 'hidden_for.*' => 'in:admin,approver,creator,sender,agent,analyst']);
        abort_unless(str_starts_with($d['entity'], 'custom:'), 422, __('Field visibility works on custom objects (entity custom:<key>).'));
        $o = CustomObject::where('user_id', Auth::id())->where('key', substr($d['entity'], 7))->firstOrFail();
        abort_unless(collect($o->fields)->contains('key', $d['field']), 422, __('Unknown field.'));
        $p = $svc->hide((int) Auth::id(), $d['entity'], $d['field'], $d['hidden_for']);

        return $this->success($p ?? ['entity' => $d['entity'], 'field' => $d['field'], 'hidden_for' => []]);
    }

    // ---- calendar

    public function calendarFeed(Request $r, CalendarFeed $c)
    {
        return $this->success(['url' => $c->url(Auth::user(), $r->boolean('rotate')), 'contains' => ['tasks', 'bookings', 'expected closes']]);
    }
}

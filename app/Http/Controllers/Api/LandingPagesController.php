<?php

namespace App\Http\Controllers\Api;

use App\Models\LandingPage;
use App\Services\Landing\LandingPages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Landing pages of the account and their statistics. */
class LandingPagesController extends ApiController
{
    public function __construct(private LandingPages $svc)
    {
    }

    private function find(int $id): LandingPage
    {
        return LandingPage::where('user_id', Auth::id())->findOrFail($id);
    }

    public function index()
    {
        return $this->success(['pages' => LandingPage::where('user_id', Auth::id())->orderByDesc('id')->limit(200)->get()->map(fn ($p) => $this->svc->present($p))->all()]);
    }

    public function show(int $id)
    {
        return $this->success($this->svc->present($this->find($id)));
    }

    public function store(Request $request)
    {
        return $this->success($this->svc->present($this->svc->create(Auth::user(), $request->only(['name', 'slug', 'headline', 'subheadline', 'body', 'image_url', 'accent_color', 'contact_form_id', 'active']))), '', 201);
    }

    public function update(Request $request, int $id)
    {
        return $this->success($this->svc->present($this->svc->update(Auth::user(), $this->find($id), $request->only(['name', 'slug', 'headline', 'subheadline', 'body', 'image_url', 'accent_color', 'contact_form_id', 'active']))));
    }

    public function destroy(int $id)
    {
        $this->find($id)->delete();

        return $this->success(['deleted' => true]);
    }

    public function stats(Request $request, int $id)
    {
        return $this->success($this->svc->stats($this->find($id), (int) ($request->query('days') ?: 30)));
    }
}

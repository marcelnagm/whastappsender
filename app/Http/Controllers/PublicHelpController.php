<?php

namespace App\Http\Controllers;

use App\Models\HelpCenter;
use App\Models\KbArticle;
use Illuminate\Http\Request;

/** The public help center: no sign-in, read only. */
class PublicHelpController extends Controller
{
    public function index(Request $request, string $slug)
    {
        $center = $this->center($slug);
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $articles = $this->articles($center)->when($q !== '', function ($query) use ($q) {
            foreach (array_slice(preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY), 0, 5) as $word) {
                $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $word) . '%';
                $query->where(fn ($x) => $x->where('title', 'like', $like)->orWhere('body', 'like', $like)->orWhere('keywords', 'like', $like));
            }
        })->orderByDesc('views')->orderBy('title')->paginate(30)->withQueryString();

        return view('help.public', compact('center', 'articles', 'q') + ['article' => null]);
    }

    public function show(string $slug, int $article)
    {
        $center = $this->center($slug);
        $article = $this->articles($center)->findOrFail($article);
        KbArticle::whereKey($article->id)->toBase()->increment('views');

        return view('help.public', compact('center', 'article') + ['articles' => null, 'q' => '']);
    }

    private function center(string $slug): HelpCenter
    {
        return HelpCenter::where('slug', $slug)->where('enabled', true)->firstOrFail();
    }

    private function articles(HelpCenter $c)
    {
        return KbArticle::where('user_id', $c->user_id)->where('active', true)->where('public', true);
    }
}

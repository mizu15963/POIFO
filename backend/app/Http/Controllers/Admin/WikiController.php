<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Wiki\SpecWiki;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A26 仕様 wiki（機能仕様 9.6）。docs/specs/ の文書を章ごとに見る・検索する。編集はしない。
 */
class WikiController extends Controller
{
    public function __construct(private SpecWiki $wiki) {}

    public function index(Request $request): View
    {
        $q = $request->query('q');
        $query = is_string($q) ? mb_substr(trim($q), 0, 100) : '';

        return view('admin.wiki.index', [
            'wiki' => $this->wiki,
            'documents' => $this->wiki->documents(),
            'query' => $query,
            'results' => $query === '' ? [] : $this->wiki->search($query),
        ]);
    }

    public function show(string $document, string $chapter = '0'): View
    {
        $documents = $this->wiki->documents();
        abort_unless(isset($documents[$document]), 404);
        $chapters = $this->wiki->chapters($document);
        abort_unless(isset($chapters[$chapter]), 404);

        $keys = array_map(strval(...), array_keys($chapters));
        $position = (int) array_search($chapter, $keys, true);

        return view('admin.wiki.show', [
            'document' => $document,
            'title' => $documents[$document]['title'],
            'chapters' => $chapters,
            'chapter' => $chapters[$chapter],
            'content' => $this->wiki->render($document, $chapter),
            'previous' => $position > 0 ? $chapters[$keys[$position - 1]] : null,
            'next' => isset($keys[$position + 1]) ? $chapters[$keys[$position + 1]] : null,
        ]);
    }
}

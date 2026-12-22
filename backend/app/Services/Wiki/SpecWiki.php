<?php

namespace App\Services\Wiki;

use Illuminate\Support\HtmlString;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\StringContainerHelper;

/**
 * 仕様 wiki（機能仕様 9.6）。リポジトリの docs/specs/ の Markdown を、章ごとのページにして管理画面で見せる。
 *
 * 文書を写して持つと食い違うので、同じファイルをそのまま読む。デプロイのときに docs/specs/ を resources/specs/ に
 * 同梱する（deploy-backend.yml）。ローカルとテストではリポジトリの docs/specs/ を直接読む。
 */
class SpecWiki
{
    /** 載せる文書。URL の名前 => ファイル・表示名・説明 */
    public const DOCUMENTS = [
        'functional' => ['file' => 'functional-spec.md', 'title' => '機能仕様', 'description' => '会員・案件・ポイント・交換・イベントなどのルール'],
        'screen' => ['file' => 'screen-spec.md', 'title' => '画面仕様', 'description' => '会員サイトと管理画面の、画面ごとの表示と操作'],
        'database' => ['file' => 'database.md', 'title' => 'テーブル定義', 'description' => 'データベースの表と列'],
        'help' => ['file' => 'help-faq.md', 'title' => 'ヘルプの改修案', 'description' => 'よくある質問の作り直しの案（まだ実装していない）'],
    ];

    private const REPOSITORY_DOCS_URL = 'https://github.com/mizu15963/poifo/blob/main/';

    /** @var array<string, array<string, array{key: string, title: string, markdown: string, headings: list<array{level: int, title: string, slug: string}>}>> */
    private array $chapters = [];

    /**
     * 読める文書だけを返す（過去のコミットに戻したときなど、ファイルがないこともある）
     *
     * @return array<string, array{file: string, title: string, description: string}>
     */
    public function documents(): array
    {
        return array_filter(self::DOCUMENTS, fn (array $document) => is_file($this->path($document['file'])));
    }

    /**
     * 文書を「## 」の見出しで章に分ける。最初の見出しより前は「0」（はじめに）。
     * 章の URL は見出しの番号（「## 4. 案件」なら 4）。番号のない文書は上からの順番。
     *
     * @return array<string, array{key: string, title: string, markdown: string, headings: list<array{level: int, title: string, slug: string}>}>
     */
    public function chapters(string $document): array
    {
        if (isset($this->chapters[$document])) {
            return $this->chapters[$document];
        }

        $chapters = ['0' => ['key' => '0', 'title' => 'はじめに', 'markdown' => '', 'headings' => []]];
        $current = '0';
        foreach ($this->lines((string) file_get_contents($this->path(self::DOCUMENTS[$document]['file']))) as [$line, $level, $title]) {
            if ($level === 2) {
                $current = preg_match('/^(\d+)\./', $title, $m) ? $m[1] : (string) count($chapters);
                $chapters[$current] = ['key' => $current, 'title' => $title, 'markdown' => '', 'headings' => []];
            }
            // 文書名（# ）は画面の見出しに出すので本文からは外す
            if ($level !== 1) {
                $chapters[$current]['markdown'] .= $line."\n";
            }
            if ($level !== null) {
                $chapters[$current]['headings'][] = ['level' => $level, 'title' => $title, 'slug' => self::slug($title)];
            }
        }

        return $this->chapters[$document] = $chapters;
    }

    /** 章の本文を HTML にする。文書の中の HTML は文字として出す */
    public function render(string $document, string $chapter): HtmlString
    {
        $environment = new Environment(['html_input' => 'escape', 'allow_unsafe_links' => false]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new GithubFlavoredMarkdownExtension);
        $environment->addEventListener(DocumentParsedEvent::class, function (DocumentParsedEvent $event) use ($document) {
            foreach ($event->getDocument()->iterator() as $node) {
                if ($node instanceof Heading) {
                    $node->data->set('attributes/id', self::slug(StringContainerHelper::getChildText($node)));
                } elseif ($node instanceof Link) {
                    $url = $this->resolveLink($document, $node->getUrl());
                    $node->setUrl($url);
                    if (! str_starts_with($url, route('admin.wiki.index'))) {
                        $node->data->set('attributes/target', '_blank');
                        $node->data->set('attributes/rel', 'noopener');
                    }
                }
            }
        });

        return new HtmlString((string) (new MarkdownConverter($environment))->convert($this->chapters($document)[$chapter]['markdown']));
    }

    /**
     * すべての語を含む節（### まで）を探す
     *
     * @return list<array{document: string, chapter: string, chapterTitle: string, title: string, slug: string, excerpt: HtmlString}>
     */
    public function search(string $query): array
    {
        $words = preg_split('/\s+/u', self::fold($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return [];
        }

        $results = [];
        foreach (array_keys($this->documents()) as $document) {
            foreach ($this->chapters($document) as $chapter) {
                foreach ($this->sections($chapter) as $section) {
                    $text = self::plain($section['text']);
                    $haystack = self::fold($section['title'].' '.$text);
                    foreach ($words as $word) {
                        if (! str_contains($haystack, $word)) {
                            continue 2;
                        }
                    }
                    $results[] = [
                        'document' => $document,
                        'chapter' => $chapter['key'],
                        'chapterTitle' => $chapter['title'],
                        'title' => $section['title'],
                        'slug' => $section['slug'],
                        'excerpt' => self::excerpt($text, $words),
                    ];
                }
            }
        }

        return $results;
    }

    /** GitHub の見出しのリンクと同じ規則（文書の中のリンクを GitHub と wiki の両方で使えるように） */
    public static function slug(string $heading): string
    {
        $slug = preg_replace('/[^\p{L}\p{M}\p{N}\p{Pc} -]+/u', '', mb_strtolower(trim($heading)));

        return str_replace(' ', '-', (string) $slug);
    }

    private function path(string $file): string
    {
        $bundled = resource_path('specs');

        return (is_dir($bundled) ? $bundled : base_path('../docs/specs')).'/'.$file;
    }

    /**
     * 1行ずつ、見出しならその段と文字を付けて返す。コードの囲み（```）の中の「#」は見出しにしない
     *
     * @return iterable<array{string, int|null, string}>
     */
    private function lines(string $markdown): iterable
    {
        $fenced = false;
        foreach (explode("\n", rtrim(str_replace("\r\n", "\n", $markdown))) as $line) {
            if (str_starts_with(ltrim($line), '```')) {
                $fenced = ! $fenced;
            }
            if (! $fenced && preg_match('/^(#{1,6}) +(.+?)\s*$/u', $line, $m)) {
                yield [$line, strlen($m[1]), self::plain($m[2])];
            } else {
                yield [$line, null, ''];
            }
        }
    }

    /**
     * @param  array{title: string, markdown: string}  $chapter
     * @return list<array{title: string, slug: string, text: string}>
     */
    private function sections(array $chapter): array
    {
        $sections = [['title' => $chapter['title'], 'slug' => '', 'text' => '']];
        foreach ($this->lines($chapter['markdown']) as [$line, $level, $title]) {
            if ($level === 3) {
                $sections[] = ['title' => $title, 'slug' => self::slug($title), 'text' => ''];
            } elseif ($level !== 2) {
                $sections[array_key_last($sections)]['text'] .= $line."\n";
            }
        }

        return $sections;
    }

    /** wiki にある文書へのリンクは wiki の章へ、リポジトリのほかの文書は GitHub へ、サイトのページはサイトへ */
    private function resolveLink(string $document, string $url): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '/')) {
            return rtrim((string) config('poifo.front_url'), '/').$url;
        }

        [$file, $fragment] = array_pad(explode('#', $url, 2), 2, '');
        $target = $file === '' ? $document : array_search($file, array_map(fn (array $d) => $d['file'], self::DOCUMENTS), true);
        if ($target !== false && isset($this->documents()[$target])) {
            return $this->chapterUrl($target, rawurldecode($fragment));
        }

        $parts = ['docs', 'specs'];
        foreach (explode('/', $file) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.') {
                $parts[] = $part;
            }
        }

        return self::REPOSITORY_DOCS_URL.implode('/', $parts).($fragment === '' ? '' : '#'.$fragment);
    }

    /** 見出しのある章のページ。見出しが見つからなければ文書の先頭 */
    private function chapterUrl(string $document, string $slug): string
    {
        foreach ($this->chapters($document) as $key => $chapter) {
            if ($slug !== '' && in_array($slug, array_column($chapter['headings'], 'slug'), true)) {
                return route('admin.wiki.show', [$document, $key]).'#'.$slug;
            }
        }

        return route('admin.wiki.show', [$document, '0']);
    }

    /** 検索結果と目次に出すため、Markdown の記号を外す */
    private static function plain(string $markdown): string
    {
        $text = preg_replace(['/\[([^\]]*)\]\([^)]*\)/u', '/^\s*\|?[\s:|-]+\|\s*$/mu', '/^\s*(?:[-*]|#+)\s+/mu', '/`|\*\*|~~/', '/\|/'], ['$1', '', '', '', ' '], $markdown);

        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }

    /** 大文字・小文字、全角・半角の英数字の違いを無視する（1文字ずつの対応を保つので、抜き出す位置がずれない） */
    private static function fold(string $text): string
    {
        return mb_strtolower(mb_convert_kana($text, 'rns'));
    }

    /** @param  list<string>  $words */
    private static function excerpt(string $text, array $words): HtmlString
    {
        $folded = self::fold($text);
        $positions = array_filter(array_map(fn (string $word) => mb_strpos($folded, $word), $words), is_int(...));
        $start = max(0, ($positions === [] ? 0 : min($positions)) - 40);
        $excerpt = mb_substr($text, $start, 160);

        // 目印を付けてからエスケープすると壊れるので、語で区切った1片ずつをエスケープする
        $pattern = '/('.implode('|', array_map(fn (string $word) => preg_quote($word, '/'), $words)).')/iu';
        $html = '';
        foreach (preg_split($pattern, $excerpt, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $piece) {
            $html .= $i % 2 === 1 ? '<mark>'.e($piece).'</mark>' : e($piece);
        }

        return new HtmlString(($start > 0 ? '…' : '').$html.(mb_strlen($text) > $start + 160 ? '…' : ''));
    }
}

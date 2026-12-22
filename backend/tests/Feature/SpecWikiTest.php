<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Services\Wiki\SpecWiki;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// 仕様 wiki（機能仕様 9.6）。docs/specs/ の実際の文書を読んで確かめる
class SpecWikiTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_and_api_host_cannot_open_the_wiki(): void
    {
        $this->asAdminHost()->get('/wiki')->assertRedirect(route('admin.login'));
        $this->asAdminHost()->get('/wiki/functional/4')->assertRedirect(route('admin.login'));
        $this->asApiHost()->get('/wiki')->assertNotFound();
    }

    public function test_staff_can_read_the_index_and_a_chapter(): void
    {
        $this->actingAs(Admin::factory()->create(), 'admin');

        $this->asAdminHost()->get('/wiki')->assertOk()
            ->assertSee('機能仕様')->assertSee('画面仕様')->assertSee('テーブル定義')
            ->assertSee(route('admin.wiki.show', ['functional', '4']));
        $this->asAdminHost()->get('/wiki/functional/5')->assertOk()
            ->assertSee('id="51-台帳"', false)
            ->assertDontSee('### 5.1');
        $this->asAdminHost()->get('/wiki/functional/999')->assertNotFound();
        $this->asAdminHost()->get('/wiki/unknown')->assertNotFound();
        // 文書の名前に決めたもの以外は渡せない
        $this->asAdminHost()->get('/wiki/..%2F..%2F.env')->assertNotFound();
    }

    #[DataProvider('documents')]
    public function test_every_chapter_renders_and_every_link_between_specs_resolves(string $document): void
    {
        $wiki = app(SpecWiki::class);
        $path = base_path('../docs/specs/'.SpecWiki::DOCUMENTS[$document]['file']);

        // 章に分けても本文が落ちない（文書名の1行だけ外す）
        $joined = implode('', array_column($wiki->chapters($document), 'markdown'));
        $this->assertSame(
            trim((string) preg_replace('/^# .+\n/', '', (string) file_get_contents($path))),
            trim($joined),
        );

        // リンク先の見出しがあること（見出しを変えてリンクが切れたらここで気づく）
        preg_match_all('/\]\(([a-z-]+\.md)?#([^)]+)\)/', $joined, $links, PREG_SET_ORDER);
        foreach ($links as [$link, $file, $slug]) {
            $target = $file === '' ? $document : array_search($file, array_map(fn ($d) => $d['file'], SpecWiki::DOCUMENTS), true);
            $slugs = array_merge(...array_map(fn ($c) => array_column($c['headings'], 'slug'), array_values($wiki->chapters($target))));
            $this->assertContains($slug, $slugs, "{$document} のリンク {$link} の見出しがありません");
        }

        // 目次の見出しと本文の id がそろっている
        foreach ($wiki->chapters($document) as $key => $chapter) {
            $html = (string) $wiki->render($document, (string) $key);
            foreach ($chapter['headings'] as $heading) {
                if ($heading['level'] > 1) {
                    $this->assertStringContainsString('id="'.$heading['slug'].'"', $html);
                }
            }
        }
    }

    public static function documents(): array
    {
        return array_map(fn (string $name) => [$name], array_combine(array_keys(SpecWiki::DOCUMENTS), array_keys(SpecWiki::DOCUMENTS)));
    }

    public function test_links_open_the_right_place(): void
    {
        config(['poifo.front_url' => 'https://poifo.test']);
        $wiki = app(SpecWiki::class);

        $this->assertStringContainsString('href="'.route('admin.wiki.show', ['functional', '14']), (string) $wiki->render('functional', '0'));
        $this->assertStringContainsString('href="'.route('admin.wiki.show', ['screen', '0']).'"', (string) $wiki->render('functional', '0'));
        $this->assertStringContainsString('href="https://github.com/mizu15963/poifo/blob/main/backend/README.md"', (string) $wiki->render('functional', '0'));
        // <domain> のような書き方がタグとして消えない
        $this->assertStringContainsString('&lt;domain&gt;', (string) $wiki->render('functional', '2'));
    }

    public function test_search_finds_sections_and_escapes_the_query(): void
    {
        $this->actingAs(Admin::factory()->create(), 'admin');

        $this->asAdminHost()->get('/wiki?q='.urlencode('有効期限　１８０日'))->assertOk()
            ->assertSee('5.3 ポイントの有効期限')
            ->assertSee('<mark>有効期限</mark>', false);
        $this->asAdminHost()->get('/wiki?q='.urlencode('<script>alert(1)</script>'))->assertOk()
            ->assertSee('0件')
            ->assertDontSee('<script>alert(1)', false);
        $this->asAdminHost()->get('/wiki?q[]=x')->assertOk();
    }
}

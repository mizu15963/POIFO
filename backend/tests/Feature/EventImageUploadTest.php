<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 管理画面でイベントの画像をアップロードする（フロントの S3 バケットの media/。2026-11-29 yamada さん）
class EventImageUploadTest extends TestCase
{
    use RefreshDatabase;

    private function form(array $attrs = []): array
    {
        return $attrs + [
            'title' => '画像つきイベント', 'starts_at' => now()->addDays(2)->format('Y-m-d\TH:i'), 'status' => 'draft',
            'reward_points' => 0, 'sort_order' => 0,
        ];
    }

    private function admin(): static
    {
        return $this->actingAs(Admin::factory()->create(), 'admin')->asAdminHost();
    }

    public function test_uploaded_image_goes_to_media_with_an_unguessable_name(): void
    {
        Storage::fake('media');
        config(['filesystems.disks.media.bucket' => 'poifo-front-test', 'poifo.media.public_url' => 'https://poifo.example']);

        $this->admin()->post('/events', $this->form([
            'thumbnail_file' => UploadedFile::fake()->image('my-photo.png', 1600, 900),
            'thumbnail_url' => 'https://example.com/old.png',
        ]))->assertRedirect();

        $event = Event::firstWhere('title', '画像つきイベント');
        $this->assertMatchesRegularExpression('#^https://poifo\.example/media/events/[0-9a-f]{32}\.png$#', $event->thumbnail_url);
        Storage::disk('media')->assertExists('events/'.basename($event->thumbnail_url));
        $this->assertStringNotContainsString('my-photo', $event->thumbnail_url);
    }

    public function test_non_images_and_large_files_are_rejected(): void
    {
        Storage::fake('media');
        config(['filesystems.disks.media.bucket' => 'poifo-front-test', 'poifo.media.public_url' => 'https://poifo.example']);

        $this->admin()->post('/events', $this->form(['thumbnail_file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')]))
            ->assertSessionHasErrors('thumbnail_file');
        $this->admin()->post('/events', $this->form(['thumbnail_file' => UploadedFile::fake()->image('big.jpg')->size(4000)]))
            ->assertSessionHasErrors('thumbnail_file');
        $this->admin()->post('/events', $this->form(['thumbnail_file' => UploadedFile::fake()->image('a.svg')]))
            ->assertSessionHasErrors('thumbnail_file');
        $this->assertSame(0, Event::count());
        $this->assertSame([], Storage::disk('media')->allFiles());
    }

    public function test_upload_is_refused_when_the_media_bucket_is_not_set(): void
    {
        Storage::fake('media');
        config(['filesystems.disks.media.bucket' => null]);

        $this->admin()->post('/events', $this->form(['thumbnail_file' => UploadedFile::fake()->image('a.png')]))
            ->assertSessionHasErrors(['thumbnail_file' => '画像のアップロード先が設定されていません。サムネイル URL を入れてください。']);
        $this->assertSame(0, Event::count());
    }
}

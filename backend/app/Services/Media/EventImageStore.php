<?php

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * 管理画面でアップロードしたイベントの画像を、フロントの S3 バケットの media/ に置く（2026-11-29 yamada さん）。
 * API サーバはローカルに状態を持たないので、サーバのディスクに残さず S3 に直接置く（disk 'media'、config/filesystems.php）。
 * フロントと同じ CloudFront から https://<domain>/media/... で配信する。
 */
class EventImageStore
{
    /** 受け付ける画像の種類（拡張子は中身から決める） */
    public const MIMES = ['jpg', 'jpeg', 'png', 'webp'];

    /** 大きさの上限（KB） */
    public const MAX_KB = 3072;

    public function isConfigured(): bool
    {
        return filled(config('filesystems.disks.media.bucket')) && filled(config('poifo.media.public_url'));
    }

    /** 保存して、サイトから読む URL を返す */
    public function store(UploadedFile $file): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('media disk is not configured');
        }

        // 推測されない名前にする（連番や元のファイル名は使わない）。拡張子はファイルの中身から決める
        $ext = $file->guessExtension() === 'jpeg' ? 'jpg' : $file->guessExtension();
        $name = bin2hex(random_bytes(16)).'.'.$ext;

        // 名前は毎回変わるので、長くキャッシュしてよい
        $path = Storage::disk('media')->putFileAs('events', $file, $name, [
            'ContentType' => $file->getMimeType(),
            'CacheControl' => 'public, max-age=31536000, immutable',
        ]);
        if ($path === false) {
            throw new RuntimeException('failed to upload the image');
        }

        return rtrim((string) config('poifo.media.public_url'), '/').'/media/'.$path;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * メンテナンスの予定（機能仕様 9.5）。終了予定を過ぎていないものを「今の予定」として扱う（同時に1件だけ）。
 */
class MaintenanceSchedule extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'campaigns_stop_at' => 'datetime',
        ];
    }

    /** 終了予定を過ぎていない予定（なければ null） */
    public static function current(): ?self
    {
        return self::query()->where('ends_at', '>', now())->orderBy('starts_at')->first();
    }

    /** 案件への遷移を止める時刻を過ぎ、まだ終了予定を過ぎていないか */
    public function campaignsStopped(): bool
    {
        return now()->gte($this->campaigns_stop_at) && now()->lt($this->ends_at);
    }

    /** 今の予定で案件への遷移を止めている最中か */
    public static function campaignsStoppedNow(): bool
    {
        return (bool) self::current()?->campaignsStopped();
    }
}

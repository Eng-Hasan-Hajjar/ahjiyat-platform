<?php

namespace App\Models\Cinematic;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PLM-6 - خانة صورة مقارنة (يمين/يسار) لمشهد تفاعل «compare»: مرجع وسيط مستقل عن منطق المشهد (لا يدخل logic_hash).
 * الكتابة عبر CinematicAuthoringService::setCompareImage فقط ($guarded=['*']).
 */
class CinematicSceneCompareSlot extends Model
{
    public const SIDE_RIGHT = 'right';

    public const SIDE_LEFT = 'left';

    public const SIDES = [self::SIDE_RIGHT, self::SIDE_LEFT];

    protected $table = 'cinematic_scene_compare_slots';

    protected $guarded = ['*'];

    public function scene(): BelongsTo
    {
        return $this->belongsTo(CinematicScene::class, 'scene_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(CinematicMediaAsset::class, 'asset_id');
    }
}

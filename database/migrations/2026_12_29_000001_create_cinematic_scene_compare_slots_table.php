<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| PLM-6 - صورتا المقارنة (يمين/يسار) لمشاهد تفاعل «compare»: جدول مستقل يربط المشهد بملفي مكتبة الوسائط.
|
|  جدول جديد كليًا (لا تعديل ولا إعادة تسمية لأي جدول قائم — عقد COMPAT محفوظ): الاستعلام عنه اختياري،
|  ومشهد بلا صفوف هنا يعمل بوضع الصورة المفردة (poster) كما كان تمامًا.
|  المرجعان «وسائط» لا منطق: لا يدخلان logic_hash، فتبديلهما لا يؤثر في حمل تقدّم اللاعبين بين النسخ.
|  حذف المشهد يحذف خاناته (CASCADE)؛ سحب ملف المكتبة/حذفه يصفّر المرجع (SET NULL) فلا يُكسر مشهد منشور.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cinematic_scene_compare_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scene_id')->constrained('cinematic_scenes')->cascadeOnDelete();
            $table->string('side', 8);
            $table->foreignId('asset_id')->nullable()->constrained('cinematic_media_assets')->nullOnDelete();
            $table->timestamps();

            $table->unique(['scene_id', 'side'], 'cinematic_compare_slot_unique');
            $table->index('asset_id', 'cinematic_compare_slot_asset_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cinematic_scene_compare_slots');
    }
};

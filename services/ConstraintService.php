<?php
declare(strict_types=1);
final class ConstraintService
{
    public static function analyze(array $existing, array $metrics): array
    {
        $restrictions=[]; $restricted=0.0; $block=(float)($existing['blockAreaM2']??0);
        if (($existing['publicBuildingCount']??0)>0) {$restrictions[]='Pertahankan fasilitas publik eksisting'; $restricted += (float)$existing['buildingAreaM2'];}
        if (($metrics['railway']??10000) < 120) {$restrictions[]='Lindungi koridor rel/stasiun'; $restricted += $block*.15;}
        if (($metrics['water']??10000) < 80) {$restrictions[]='Tidak membangun pada sempadan sungai'; $restricted += $block*.25;}
        if (($metrics['safe']??1) < .35) {$restrictions[]='Batasi bangunan baru pada area rawan genangan'; $restricted += $block*.20;}
        $restricted=min($block,$restricted); return ['developable'=>$block>$restricted+BUILDING_MIN_AREA_M2,'developableAreaM2'=>round(max(0,$block-$restricted),1),'restrictedAreaM2'=>round($restricted,1),'restrictions'=>$restrictions];
    }
}

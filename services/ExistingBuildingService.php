<?php
declare(strict_types=1);

/** Analisis ringan footprint bangunan per blok tanpa PostGIS. */
final class ExistingBuildingService
{
    public static function analyze(array $cell, array $features): array
    {
        $cellBox = self::bbox($cell['geometry'] ?? []); $inside = []; $areas = ['residential'=>0,'commercial'=>0,'industrial'=>0,'public'=>0,'other'=>0];
        if (!$cellBox) return self::empty();
        foreach ($features as $feature) {
            $geometry = $feature['geometry'] ?? [];
            if (!self::overlaps($cellBox, self::bbox($geometry))) continue;
            $center = self::centroid($geometry);
            if (!$center || !self::pointInGeometry($center[0], $center[1], $cell['geometry'] ?? [])) continue;
            $use = self::use($feature['properties'] ?? []); $area = max(BUILDING_MIN_AREA_M2, self::area($geometry));
            $areas[$use] += $area; $inside[] = $feature;
        }
        $blockArea = max(1.0, self::area($cell['geometry'] ?? [])); $buildingArea = array_sum($areas);
        arsort($areas); $dominant = array_key_first($areas) ?: 'other';
        return ['buildingCount'=>count($inside),'buildingAreaM2'=>round($buildingArea,1),'blockAreaM2'=>round($blockArea,1),'builtUpRatio'=>round(min(1,$buildingArea/$blockArea),4),'vacantAreaM2'=>round(max(0,$blockArea-$buildingArea),1),'residentialBuildingCount'=>self::countUse($inside,'residential'),'commercialBuildingCount'=>self::countUse($inside,'commercial'),'industrialBuildingCount'=>self::countUse($inside,'industrial'),'publicBuildingCount'=>self::countUse($inside,'public'),'dominantExistingUse'=>$dominant,'features'=>$inside];
    }
    public static function empty(): array { return ['buildingCount'=>0,'buildingAreaM2'=>0,'blockAreaM2'=>0,'builtUpRatio'=>0,'vacantAreaM2'=>0,'residentialBuildingCount'=>0,'commercialBuildingCount'=>0,'industrialBuildingCount'=>0,'publicBuildingCount'=>0,'dominantExistingUse'=>'vacant','features'=>[]]; }
    public static function use(array $p): string {
        if (!empty($p['amenity']) || !empty($p['healthcare']) || in_array(($p['building'] ?? ''), ['school','hospital','civic','public'], true)) return 'public';
        if (!empty($p['shop']) || !empty($p['office']) || in_array(($p['building'] ?? ''), ['retail','commercial'], true)) return 'commercial';
        if (!empty($p['industrial']) || in_array(($p['building'] ?? ''), ['industrial','warehouse'], true)) return 'industrial';
        return in_array(($p['building'] ?? ''), ['house','residential','apartments','detached','yes'], true) ? 'residential' : 'other';
    }
    private static function countUse(array $features, string $use): int { return count(array_filter($features, fn($f) => self::use($f['properties'] ?? []) === $use)); }
    public static function bbox(array $geometry): ?array { $points=[]; self::points($geometry['coordinates'] ?? [],$points); if (!$points) return null; return [min(array_column($points,0)),min(array_column($points,1)),max(array_column($points,0)),max(array_column($points,1))]; }
    private static function overlaps(?array $a, ?array $b): bool { return $a && $b && $a[0] <= $b[2] && $a[2] >= $b[0] && $a[1] <= $b[3] && $a[3] >= $b[1]; }
    private static function points(array $v, array &$out): void { if (count($v)===2 && is_numeric($v[0]) && is_numeric($v[1])) {$out[]=$v; return;} foreach($v as $x) if(is_array($x)) self::points($x,$out); }
    private static function centroid(array $g): ?array { $p=[]; self::points($g['coordinates']??[],$p); if(!$p)return null; return [array_sum(array_column($p,0))/count($p),array_sum(array_column($p,1))/count($p)]; }
    private static function pointInGeometry(float $x,float $y,array $g): bool { $polys=($g['type']??'')==='Polygon'?[$g['coordinates']]:($g['coordinates']??[]); foreach($polys as $poly) if(self::inRing($x,$y,$poly[0]??[])) return true; return false; }
    private static function inRing(float $x,float $y,array $ring): bool { $in=false; for($i=0,$j=count($ring)-1;$i<count($ring);$j=$i++){[$xi,$yi]=$ring[$i];[$xj,$yj]=$ring[$j];if((($yi>$y)!==($yj>$y))&&$x<($xj-$xi)*($y-$yi)/(($yj-$yi)?:1e-12)+$xi)$in=!$in;} return $in; }
    public static function area(array $g): float { $rings=[]; $collect=function($v) use (&$collect,&$rings){if(isset($v[0][0])&&is_numeric($v[0][0])){$rings[]=$v;return;}foreach($v as $x)if(is_array($x))$collect($x);};$collect($g['coordinates']??[]);$sum=0;foreach($rings as $r){$a=0;for($i=0;$i<count($r)-1;$i++)$a+=$r[$i][0]*$r[$i+1][1]-$r[$i+1][0]*$r[$i][1];$sum+=abs($a)/2;}return $sum*111320*111320*cos(deg2rad(-3.3)); }
}

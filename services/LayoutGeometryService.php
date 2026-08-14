<?php
declare(strict_types=1);
final class LayoutGeometryService
{
    public static function generate(array $existing, array $constraints): array
    {
        // Geometri eksisting benar-benar berasal dari OSM. Massa baru, RTH, dan
        // akses dibuat di browser setelah blok/koridor jalan dipilih agar tetap
        // mengikuti geometri area studi yang pengguna gambar.
        $features=$existing['features']??[];
        return ['existing_buildings'=>['type'=>'FeatureCollection','features'=>$features],'retained_buildings'=>['type'=>'FeatureCollection','features'=>$features],'new_buildings'=>['type'=>'FeatureCollection','features'=>[]],'green_spaces'=>['type'=>'FeatureCollection','features'=>[]],'retention_areas'=>['type'=>'FeatureCollection','features'=>[]],'internal_roads'=>['type'=>'FeatureCollection','features'=>[]]];
    }
}

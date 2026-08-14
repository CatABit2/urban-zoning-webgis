<?php
declare(strict_types=1);
final class ScenarioService
{
    public static function create(string $zone, array $existing, array $constraints): array
    {
        $built=(float)($existing['builtUpRatio']??0); $retainBase=$built>.45?70:55;
        return [
            'conservative'=>['id'=>'conservative','name'=>'Konservatif','retainExistingPercent'=>max(75,$retainBase+15),'newDevelopmentPercent'=>10,'greenSpacePercent'=>15,'description'=>'Memaksimalkan bangunan eksisting dan peningkatan layanan dasar.'],
            'balanced'=>['id'=>'balanced','name'=>'Seimbang','retainExistingPercent'=>$retainBase,'newDevelopmentPercent'=>max(10,30-$retainBase/4),'greenSpacePercent'=>max(15,100-$retainBase-max(10,30-$retainBase/4)),'description'=>'Menata aset eksisting sambil mengisi lahan layak bangun secara terbatas.'],
            'intensive'=>['id'=>'intensive','name'=>'Intensif','retainExistingPercent'=>max(40,$retainBase-20),'newDevelopmentPercent'=>35,'greenSpacePercent'=>25,'description'=>'Konsolidasi dan pembangunan baru hanya pada lahan yang tidak dibatasi.'],
        ];
    }
}

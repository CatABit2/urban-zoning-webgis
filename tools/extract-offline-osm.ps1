param(
    [string]$PbfPath = "$PSScriptRoot\..\data\osm_banjarmasin\kalimantan.osm.pbf",
    [string]$Ogr2ogrPath = ""
)

$ErrorActionPreference = 'Stop'
$output = Join-Path $PSScriptRoot '..\data\osm_banjarmasin'
if (-not (Test-Path $PbfPath)) { throw "File PBF tidak ditemukan: $PbfPath" }
if (-not $Ogr2ogrPath) {
    $command = Get-Command ogr2ogr.exe -ErrorAction SilentlyContinue
    if ($command) { $Ogr2ogrPath = $command.Source }
}
if (-not $Ogr2ogrPath -or -not (Test-Path $Ogr2ogrPath)) {
    throw 'ogr2ogr.exe tidak ditemukan. Instal QGIS, lalu jalankan kembali dari QGIS OSGeo4W Shell atau isi parameter -Ogr2ogrPath.'
}

# Batas kerja Banjarmasin dan sekitarnya: west south east north.
# -spat menyaring fitur sejak proses pembacaan PBF. Ini lebih hemat daripada
# mengekspor seluruh Kalimantan lalu memotong geometri di tahap akhir.
$spatialFilter = @('-spat', '114.45', '-3.47', '114.80', '-3.15')
function Export-GeoJson([string]$name, [string]$layer, [string]$where, [bool]$optional = $false) {
    $target = Join-Path $output "$name.geojson"
    # Driver GeoJSON tidak mendukung DeleteLayer saat -overwrite. Hapus hanya file hasil
    # ekspor sebelumnya agar ogr2ogr dapat membuat FeatureCollection baru dengan bersih.
    if (Test-Path $target) { Remove-Item -LiteralPath $target -Force }
    & $Ogr2ogrPath -f GeoJSON -t_srs EPSG:4326 -lco COORDINATE_PRECISION=6 @spatialFilter -where $where $target $PbfPath $layer
    if ($LASTEXITCODE -ne 0) {
        if ($optional) { Write-Warning "Layer opsional $name tidak tersedia dan dilewati."; return }
        throw "Gagal mengekspor $name.geojson"
    }
    Write-Host "Selesai: $target"
}

Export-GeoJson 'roads' 'lines' "highway IN ('motorway','trunk','primary','secondary','tertiary','residential','unclassified','living_street')"
# Label disimpan sebagai file kecil terpisah agar peta PMTiles tetap offline
# tetapi nama jalan/POI dapat dirender tanpa menunggu Overpass.
Export-GeoJson 'road_labels' 'lines' "highway IS NOT NULL" $true
Export-GeoJson 'railways' 'lines' "railway IN ('rail','light_rail','subway','tram')" $true
Export-GeoJson 'stations' 'points' "railway IN ('station','halt')" $true
Export-GeoJson 'buildings' 'multipolygons' "building IS NOT NULL"
Export-GeoJson 'bridges' 'lines' "other_tags LIKE '%bridge%'" $true
Export-GeoJson 'activity' 'multipolygons' "landuse IN ('residential','commercial','industrial')"
Export-GeoJson 'facilities' 'points' "amenity IS NOT NULL" $true
Export-GeoJson 'facilities_area' 'multipolygons' "amenity IS NOT NULL" $true
Export-GeoJson 'places' 'points' "place IS NOT NULL AND name IS NOT NULL" $true
Export-GeoJson 'poi_labels' 'points' "1=1" $true
Export-GeoJson 'logistics' 'multipolygons' "landuse = 'industrial' OR man_made IN ('works','warehouse')" $true
Export-GeoJson 'water' 'multipolygons' "natural = 'water'" $true
Export-GeoJson 'waterways' 'lines' "waterway IN ('river','stream','canal','drain')" $true

Write-Host 'Data offline siap. Buka ulang aplikasi dan jalankan analisis.'

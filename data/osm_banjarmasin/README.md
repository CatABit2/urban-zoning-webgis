# Data OSM Offline Banjarmasin

Jika file `roads.geojson` ada di folder ini, aplikasi otomatis memakai data lokal dan tidak memanggil Overpass API.

Simpan hasil ekspor GeoJSON Banjarmasin dengan nama berikut:

- `roads.geojson` - wajib; LineString jalan primer, trunk, sekunder, atau tersier.
- `buildings.geojson` - hasil footprint bangunan mentah. Simpan sebagai arsip/layer QGIS, tetapi aplikasi PHP **tidak membacanya** karena ukurannya bisa sangat besar. Footprint bangunan tetap ditampilkan oleh `kalimantan.pmtiles`.
- `building_density.geojson` - opsional dan harus ringan (titik/centroid bangunan), bila ingin menambahkan skor kepadatan bangunan ke analisis.
- `bridges.geojson` - opsional; titik/garis jembatan.
- `activity.geojson` - opsional; polygon/titik perumahan, komersial, dan industri.
- `facilities.geojson` - opsional; sekolah, rumah sakit, pasar, dan fasilitas umum.
- `logistics.geojson` - opsional; pelabuhan, gudang, terminal, atau kawasan industri.
- `water.geojson` - opsional; polygon sungai dan badan air. Pada peta akan ditampilkan sebagai kategori biru **Sungai & Badan Air**, bukan zonasi pembangunan.

Semua file harus berupa `FeatureCollection` GeoJSON dengan koordinat WGS84 (longitude, latitude).

## Mengubah PBF Kalimantan menjadi data Banjarmasin

Simpan file unduhan sebagai `kalimantan.osm.pbf` di folder ini. File PBF tidak dibaca langsung oleh PHP saat analisis agar server Laragon tidak kehabisan memori; file tersebut diekspor sekali menjadi GeoJSON.

1. Instal QGIS (termasuk `ogr2ogr.exe`).
2. Buka **OSGeo4W Shell** dari menu QGIS.
3. Jalankan:

```powershell
cd C:\laragon\www\urban-zoning-webgis
powershell -ExecutionPolicy Bypass -File tools\extract-offline-osm.ps1
```

Setelah selesai tersedia `roads.geojson`, `buildings.geojson`, `facilities.geojson`, dan layer pendukung lain. Saat `roads.geojson` sudah ada, aplikasi otomatis menggunakan data offline dan tidak menghubungi Overpass. Tidak perlu menghapus atau mengekspor ulang `buildings.geojson` untuk menjalankan aplikasi.

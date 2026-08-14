<?php
declare(strict_types=1);

final class UrbanLayoutService
{
    /**
     * AHP sudah memilih zonasi sebelum method ini dipanggil. Method ini hanya
     * menentukan strategi penataan; ia sengaja tidak mengembalikan field zoning.
     */
    public static function generate(string $recommendedZone, array $existing, array $constraints, array $developableGeometry): array
    {
        $public = (int)($existing['publicBuildingCount'] ?? 0);
        $dominant = (string)($existing['dominantExistingUse'] ?? 'vacant');
        $restricted = $constraints['restrictions'] ?? [];
        if ($public > 0) return self::strategy('Fasilitas Publik Eksisting', 'Bangunan utama dipertahankan', 85, 0, 15, 'Sekolah/layanan eksisting dipertahankan. Pengembangan hanya berupa akses aman, halaman resapan, lapangan, dan pohon peneduh.', $restricted);
        if ($recommendedZone === 'RTH & Retensi Air') return self::strategy('RTH / Retensi Air', 'Tanpa bangunan baru', 0, 10, 90, 'Kolam retensi, bioswale, taman aktif, dan jalur inspeksi ditempatkan pada daratan yang tidak dibangun.', $restricted);
        if ($recommendedZone === 'Fasilitas Publik') return self::strategy('Pusat Fasilitas Publik', '4-8 lantai', 45, 35, 20, 'Massa layanan publik dipusatkan dengan akses drop-off, plaza resapan, dan peneduh.', $restricted);
        if ($recommendedZone === 'Industri & Logistik') return self::strategy('Industri & Logistik', '1-4 lantai', 45, 35, 20, 'Gudang/produksi mengikuti jalan logistik; buffer hijau memisahkan penggunaan lain.', $restricted);
        if ($recommendedZone === 'Komersial & Mixed-use') return self::strategy('Koridor Komersial', '5-10 lantai', $dominant==='commercial'?65:45, 35, 20, 'Fungsi aktif diarahkan pada frontage jalan; bangunan baru mengisi lahan kosong yang layak.', $restricted);
        if ($recommendedZone === 'Hunian Menengah / Vertikal') return self::strategy('Hunian Menengah Terencana', '4-8 lantai', 55, 25, 20, 'Blok hunian mengikuti jalan eksisting dengan taman komunal dan akses darurat.', $restricted);
        return self::strategy($dominant==='residential' ? 'Peremajaan Permukiman & Drainase' : 'Hunian Rendah Terencana', '1-3 lantai', 70, 15, 15, 'Hunian eksisting dipertahankan; pembangunan baru terbatas pada bidang kosong dengan drainase dan RTH lingkungan.', $restricted);
    }
    private static function strategy(string $category, string $height, int $retain, int $new, int $green, string $reason, array $restrictions): array
    {
        return ['strategy'=>$category,'category'=>$category,'height'=>$height,'retainExistingPercent'=>$retain,'newDevelopmentPercent'=>$new,'greenSpacePercent'=>$green,'allocation'=>"Pertahankan {$retain}%, pembangunan baru {$new}%, ruang hijau/retensi {$green}%",'roadPattern'=>'mengikuti jalan eksisting dan akses internal','buildingForm'=>'massa mengikuti bidang lahan yang layak','openSpace'=>'RTH, retensi, dan koridor resapan','infrastructure'=>['akses internal','drainase','jalur pejalan kaki'],'reason'=>$reason,'restrictions'=>$restrictions];
    }
    public static function recommend(array $zoneRecommendation, array $scores, array $metrics): array
    {
        $built = min(((float)($metrics['buildingDensity'] ?? 0)) / 35, 1);
        // Pada mode PBF offline footprint bangunan tampil lewat PMTiles agar PHP
        // tidak memuat GeoJSON berukuran besar. Kepadatan aktivitas menjadi proxy
        // yang aman untuk tetap membedakan blok kota yang sudah berkembang.
        $developed = (bool)($metrics['buildingDataAvailable'] ?? false)
            || (float)($metrics['activityDensity'] ?? 0) >= 6;
        $road = (float)$scores['akses_jalan']; $facility = (float)$scores['fasilitas_publik'];
        $safe = (float)$scores['keamanan_lingkungan'];
        $logistics = (float)$scores['akses_logistik'];
        $water = (float)($metrics['water'] ?? 10000);
        $railway = (float)($metrics['railway'] ?? 10000);
        $residentialExisting = (int)($metrics['residentialDensity'] ?? 0);
        $commercialExisting = (int)($metrics['commercialDensity'] ?? 0);
        $industrialExisting = (int)($metrics['industrialDensity'] ?? 0);
        $facilityExisting = (int)($metrics['facilityExisting'] ?? 0);
        $baseZone = $zoneRecommendation['zone'];

        // Rel dan stasiun adalah aset eksisting: tidak boleh diganti menjadi RTH.
        // Pengendalian genangan hanya ditempatkan pada plaza, parkir resapan, dan
        // sempadan sisi koridor, tanpa mengganggu jalur atau bangunan stasiun.
        if ($railway < 120) return self::layout('Fasilitas Publik', 'Koridor Kereta Api & Stasiun Eksisting', 'Aset eksisting dipertahankan', 'Koridor rel/stasiun 45%, plaza dan akses 25%, retensi tepi/parkir resapan 15%, RTH buffer 15%', ['akses stasiun','drainase rel','plaza resapan','buffer hijau'], 'Terdapat koridor kereta api atau stasiun eksisting. Jalur rel dan bangunan stasiun dipertahankan; retensi hanya ditempatkan pada ruang terbuka di sisi aset.');
        if ($facilityExisting > 0) return self::layout('Fasilitas Publik', 'Fasilitas Publik Eksisting', 'Bangunan utama dipertahankan', 'Bangunan layanan 55%, halaman/plaza resapan 15%, RTH peneduh 15%, akses dan drop-off 15%', ['akses aman','trotoar','drainase halaman','pohon peneduh'], 'Sekolah, layanan kesehatan, pasar, atau fasilitas publik eksisting terdeteksi pada blok ini. Bangunan utama dipertahankan; retensi hanya berupa bioswale atau plaza resapan di halaman yang tersedia.');
        // Sungai sendiri dipetakan sebagai kategori biru. RTH hanya untuk daratan yang benar-benar rawan.
        if ($safe < 0.30) return self::layout('RTH & Retensi Air', 'RTH / Retensi Air', 'Tanpa bangunan baru', 'Retensi air 45%, RTH 35%, jalur inspeksi 20%', ['drainase primer','kolam retensi','ruang terbuka hijau'], 'Area daratan memiliki risiko genangan/lingkungan sangat tinggi.');
        if ($water < 70 && $safe < 0.45) return self::layout('RTH & Retensi Air', 'Sempadan Sungai & Retensi', 'Bangunan terbatas 15%', 'Bangunan terbatas 15%, sempadan hijau 45%, jalur inspeksi 20%, retensi 20%', ['jalur inspeksi sungai','tanggul hijau','drainase','ruang publik tepi air'], 'Daratan sangat dekat badan air dan perlu sempadan hijau serta pengendalian limpasan.');
        if ($industrialExisting > 0 || ($baseZone === 'Industri' && $logistics >= 0.75 && $road >= 0.55 && $facility < 0.72)) return self::layout('Industri & Logistik', 'Industri & Logistik', '1-4 lantai', 'Gudang/produksi 55%, sirkulasi truk 25%, buffer hijau 20%', ['jalan logistik','buffer hijau','utilitas dan drainase'], 'Kegiatan industri eksisting atau konektivitas logistik yang kuat mendukung fungsi industri dan pergudangan.');
        if ($residentialExisting > $commercialExisting && $residentialExisting > 0 && $facility < 0.84) return self::layout('Hunian & Permukiman', 'Peremajaan Permukiman & Drainase', '1-3 lantai', 'Hunian eksisting 60%, RTH/retensi 20%, jalan-drainase 20%', ['drainase lingkungan','jalan lingkungan','TPS 3R','ruang terbuka lingkungan'], 'Dominasi perumahan eksisting dipertahankan; prioritasnya penataan layanan dan pengurangan genangan.');
        if ($developed && $built >= 0.65 && $safe < 0.68) return self::layout('Hunian & Permukiman', 'Peremajaan Permukiman & Drainase', '1-3 lantai', 'Hunian tertata 55%, RTH/retensi 20%, jalan-drainase 25%', ['drainase lingkungan','jalan lingkungan','TPS 3R','ruang terbuka lingkungan'], 'Kepadatan eksisting tinggi sehingga prioritasnya adalah penataan kampung dan layanan dasar.');
        if ($facility >= 0.80 && $road >= 0.55 && $safe >= 0.60) return self::layout('Fasilitas Publik', 'Pusat Fasilitas Publik', '4-8 lantai', 'Fasilitas publik 35%, hunian/kantor 25%, RTH 20%, sirkulasi 20%', ['halte/angkutan umum','trotoar','parkir bersama','drainase kawasan'], 'Kedekatan dengan fasilitas publik mendukung pusat pelayanan skala kawasan.');
        if (($commercialExisting > 0 || ($baseZone === 'Komersial' && $road >= 0.84 && $facility >= 0.72 && $residentialExisting === 0)) && $safe >= 0.58) return self::layout('Komersial & Mixed-use', 'Koridor Komersial', '5-10 lantai', 'Perdagangan/jasa 45%, hunian/kantor 20%, RTH 15%, pedestrian-parkir 20%', ['trotoar aktif','parkir bersama','simpang jalan','drainase'], 'Kegiatan komersial eksisting atau simpul jalan-fasilitas yang sangat kuat mendukung koridor perdagangan dan jasa.');
        if ($commercialExisting > 0 && $road >= 0.78 && $facility >= 0.70 && $safe >= 0.60 && $developed && $built < 0.65) return self::layout('Komersial & Mixed-use', 'Mixed-use High-rise', '12-25 lantai', 'Podium komersial 25%, tower 35%, RTH 20%, pedestrian/parkir 20%', ['pedestrian','parkir bersama','simpang jalan','drainase kawasan'], 'Simpul komersial eksisting dengan akses tinggi mendukung kepadatan vertikal dan fungsi campuran.');
        if ($developed && $built >= 0.45 && $road >= 0.55 && $facility >= 0.45 && $safe >= 0.60) return self::layout('Hunian Menengah / Vertikal', 'Hunian Vertikal Kepadatan Tinggi', '8-15 lantai', 'Hunian vertikal 45%, fasilitas 15%, RTH 20%, sirkulasi 20%', ['angkutan umum','trotoar','parkir bersama','drainase'], 'Kepadatan eksisting dan akses layanan mendukung konsolidasi hunian vertikal.');
        if ($commercialExisting > 0 && $road >= 0.62 && $facility >= 0.50) return self::layout('Komersial & Mixed-use', 'Mixed-use Skala Menengah', '5-10 lantai', 'Komersial lantai dasar 20%, hunian/kantor 45%, RTH 20%, sirkulasi 15%', ['trotoar','parkir bersama','jalan kolektor','drainase'], 'Kegiatan komersial eksisting dapat ditingkatkan secara campuran tanpa menyebar ke semua blok.');
        if ($built >= 0.35) return self::layout('Hunian & Permukiman', 'Hunian Rendah Eksisting', '1-3 lantai', 'Hunian 60%, RTH 20%, jalan/drainase 20%', ['jalan lingkungan','drainase','ruang terbuka lingkungan'], 'Kepadatan bangunan eksisting perlu ditata melalui peningkatan layanan dasar.');
        if ($baseZone === 'Tidak Direkomendasikan') return self::layout('Hunian & Permukiman', 'Cadangan Pengembangan Terbatas', '2-5 lantai', 'RTH 35%, pengembangan bertahap 35%, jalan-drainase 30%', ['drainase','akses jalan','ruang terbuka hijau'], 'Skor kelayakan saat ini belum cukup kuat; pengembangan perlu dilakukan bertahap.');
        return self::layout('Hunian Menengah / Vertikal', 'Hunian Menengah Terencana', '4-8 lantai', 'Hunian 50%, fasilitas 10%, RTH 20%, sirkulasi 20%', ['jalan akses','drainase','fasilitas lingkungan'], 'Lahan memiliki peluang pengembangan hunian dengan kepadatan menengah.');
    }

    private static function layout(string $zoning, string $category, string $height, string $allocation, array $infrastructure, string $reason): array
    {
        [$roadPattern, $buildingForm, $openSpace] = match ($category) {
            'RTH / Retensi Air' => ['jalur inspeksi di tepi retensi', 'tidak ada bangunan baru', 'kolam retensi dan RTH aktif'],
            'Sempadan Sungai & Retensi' => ['jalur inspeksi sungai dan akses darurat', 'bangunan mundur dari sempadan', 'taman tepi air dan buffer hijau'],
            'Koridor Kereta Api & Stasiun Eksisting' => ['akses stasiun dan jalur servis terpisah dari rel', 'rel serta bangunan stasiun dipertahankan', 'plaza resapan, bioswale, dan buffer hijau di sisi koridor'],
            'Industri & Logistik' => ['jalan lingkar truk dengan pintu masuk terpisah', 'gudang/produksi berderet dengan loading bay', 'buffer hijau minimum 20%'],
            'Peremajaan Permukiman & Drainase' => ['pelebaran jalan lingkungan dan akses pemadam', 'rumah eksisting ditata per klaster', 'RTH lingkungan serta drainase terbuka'],
            'Pusat Fasilitas Publik' => ['jalan akses bersama, halte, dan area drop-off', 'massa fasilitas publik di tengah blok', 'plaza publik dan pohon peneduh'],
            'Fasilitas Publik Eksisting' => ['akses pejalan kaki, drop-off, dan jalur pemadam', 'bangunan sekolah/layanan eksisting dipertahankan', 'halaman resapan, lapangan, dan pohon peneduh'],
            'Koridor Komersial' => ['jalan kolektor dengan trotoar aktif', 'ruko/kantor menghadap koridor jalan', 'parkir bersama di belakang bangunan'],
            'Mixed-use High-rise' => ['jalan perimeter dan akses servis terpisah', 'podium aktif dengan tower di bagian tengah', 'plaza, pedestrian, dan RTH podium'],
            'Hunian Vertikal Kepadatan Tinggi' => ['jalan loop, jalur pejalan kaki, dan drop-off', 'blok apartemen/rumah susun berorientasi ruang terbuka', 'taman komunal dan lapangan'],
            'Mixed-use Skala Menengah' => ['jalan kolektor dan pedestrian internal', 'bangunan 5-10 lantai di tepi jalan', 'halaman tengah sebagai RTH/parkir'],
            'Hunian Rendah Eksisting' => ['jalan lingkungan dan drainase diperbaiki', 'rumah eksisting dipertahankan dan ditata', 'RTH lingkungan di titik kosong'],
            'Cadangan Pengembangan Terbatas' => ['akses bertahap mengikuti jalan eksisting', 'bangunan rendah dengan kepadatan terbatas', 'RTH dan drainase disiapkan lebih dahulu'],
            default => ['jalan akses lingkungan dan pedestrian', 'blok hunian menengah berorientasi jalan', 'taman lingkungan dan fasilitas warga'],
        };
        return compact('zoning', 'category', 'height', 'allocation', 'infrastructure', 'reason', 'roadPattern', 'buildingForm', 'openSpace');
    }
}

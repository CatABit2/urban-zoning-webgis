<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/HttpClient.php';

/** Membuat brief desain; keputusan zonasi dan geometri tetap dikendalikan aplikasi. */
final class AiPlanningService
{
    private const ZONES = ['Hunian & Permukiman', 'Hunian Menengah / Vertikal', 'Komersial & Mixed-use', 'Industri & Logistik', 'Fasilitas Publik', 'RTH & Retensi Air'];

    /**
     * Review dilakukan setelah AHP. AI boleh mengoreksi rekomendasi awal hanya
     * dengan alasan aset/kondisi eksisting yang dikirim oleh aplikasi.
     */
    // GANTI method reviewZoning() dengan versi ini:

public function reviewZoning(array $zone, array $importantPlaces, array $protectedCorridors, string $scenario, array $studyContext = []): array
{
    $key = appEnv('GEMINI_API_KEY');
    if ($key === '') throw new RuntimeException('GEMINI_API_KEY belum ditemukan. Buat file .env di folder proyek.');
    
    $properties = $zone['properties'] ?? [];
    $current = (string)($properties['zone'] ?? 'Hunian & Permukiman');
    $existing = $properties['existing'] ?? [];
    $constraints = $properties['constraints'] ?? [];
    $project = $properties['project'] ?? []; 

    // TAMBAHAN: hitung luas block, supaya AI tahu skala sebelum memutuskan
    $areaM2 = round($this->area($zone['geometry'] ?? []));
    $areaHektar = round($areaM2 / 10000, 2);

    $context = [
        'ahp_recommendation' => $current,
        'ahp_infrastructure_priority' => $project['project'] ?? 'Belum ada prioritas',
        'layout_initial' => $properties['layout']['category'] ?? '',
        'scenario' => $scenario,
        'block_area_m2' => $areaM2,           // BARU
        'block_area_hektar' => $areaHektar,   // BARU
        'important_places_in_zone' => array_slice(array_values(array_filter($importantPlaces, 'is_array')), 0, 20),
        'protected_transport_corridors' => array_slice(array_values(array_filter($protectedCorridors, 'is_array')), 0, 20),
        'study_area_context' => $this->studyContext($studyContext),
        'existing_summary' => [
            'building_count' => $existing['buildingCount'] ?? 0,
            'public_building_count' => $existing['publicBuildingCount'] ?? 0,
            'dominant_use' => $existing['dominantExistingUse'] ?? 'unknown',
        ],
        'locked_constraints' => $constraints['restrictions'] ?? [],
    ];
    
    // GANTI seluruh instruksi landmark dengan versi yang MEMPERTIMBANGKAN PROPORSI:
    $prompt = "Anda meninjau hasil zonasi AHP satu blok kota. AHP adalah rekomendasi awal, tetapi Anda boleh mengganti zona jika ada alasan kuat dari aset eksisting.\n"
        . "ATURAN LANDMARK & RUANG PUBLIK (PROPORSIONAL, BUKAN MUTLAK): Lihat 'block_area_hektar' untuk tahu skala block ini. Jika di dalam 'important_places_in_zone' ada fasilitas publik/landmark besar, PERTIMBANGKAN dulu proporsinya:\n"
        . "  - Kalau block KECIL (di bawah ~1 hektar) dan SEBAGIAN BESAR isinya memang aset publik itu → ubah ke 'Fasilitas Publik' atau 'RTH & Retensi Air'.\n"
        . "  - Kalau block BESAR (lebih dari beberapa hektar) dan aset publik itu cuma SEBAGIAN KECIL dari block (dikelilingi banyak fungsi lain seperti permukiman padat, ruko, dst berdasarkan 'existing_summary.building_count' dan 'dominant_use') → JANGAN ubah seluruh block jadi Fasilitas Publik. Zona tetap ikuti fungsi DOMINAN di block tersebut; cukup catat aset itu di 'protected_assets' supaya tetap dilindungi tanpa mengubah kategori zonasi seluruh block.\n"
        . "  - Prinsipnya: kategori zonasi harus mencerminkan fungsi yang MENDOMINASI luasan block, bukan aset tunggal yang kebetulan ada di dalamnya.\n"
        . "PRIORITAS INFRASTRUKTUR (PENTING): Perhatikan data 'ahp_infrastructure_priority'. Jika area ini sangat membutuhkan drainase, jalan, atau jembatan, pastikan rumusan 'development_rule' (aturan pengembangan) Anda mendukung kelancaran proyek infrastruktur tersebut! dan jelaskan seperti apa infrastruktur yang dibutuhkan.\n"
        . "Pilih tepat satu dari zona di daftar ini: " . implode(', ', self::ZONES) . ". Keluarkan JSON saja.\nDATA:\n"
        . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        
    $schema = ['type'=>'OBJECT','properties'=>[
        'recommended_zone'=>['type'=>'STRING','enum'=>self::ZONES],
        'changed'=>['type'=>'BOOLEAN'],
        'reason'=>['type'=>'STRING'],
        'protected_assets'=>['type'=>'ARRAY','items'=>['type'=>'STRING']],
        'development_rule'=>['type'=>'STRING'],
    ],'required'=>['recommended_zone','changed','reason','protected_assets','development_rule']];
    
    $response = $this->call($key, $prompt, $schema);
    $text = $response['candidates'][0]['content']['parts'][0]['text'] ?? '';
    
    $cleanText = trim(str_replace(['```json', '```'], '', $text));
    $review = json_decode($cleanText, true);
    
    if (!is_array($review)) {
        throw new RuntimeException("Gemini mengembalikan format yang bukan JSON. Jawaban mentah AI: " . $cleanText);
    }
    
    $recZone = $review['recommended_zone'] ?? '';
    if (!in_array($recZone, self::ZONES, true)) {
        throw new RuntimeException("AI menjawab dengan nama zona yang salah: '{$recZone}'. Harus salah satu dari daftar resmi.");
    }
    
    return [
        'source'=>'gemini', 'base_zone'=>$current, 'recommended_zone'=>$review['recommended_zone'],
        'changed'=>$review['recommended_zone'] !== $current,
        'reason'=>mb_substr(trim((string)($review['reason'] ?? '')),0,420),
        'protected_assets'=>array_slice(array_map(fn($value)=>mb_substr(trim((string)$value),0,120), $review['protected_assets'] ?? []),0,10),
        'development_rule'=>mb_substr(trim((string)($review['development_rule'] ?? '')),0,260),
    ];
}

    public function design(array $zone, string $scenario, array $review = [], array $importantPlaces = [], array $protectedCorridors = [], array $studyContext = []): array
    {
        $key = appEnv('GEMINI_API_KEY');
        if ($key === '') throw new RuntimeException('GEMINI_API_KEY belum ditemukan. Buat file .env di folder proyek.');
        
        $properties = $zone['properties'] ?? [];
        $area = $this->area($zone['geometry'] ?? []);
        if ($area <= 0) throw new InvalidArgumentException('Geometri zona AI tidak valid.');

        $finalZone = (string)($properties['zone'] ?? 'Tidak diketahui');
        if (!in_array($finalZone, self::ZONES, true)) throw new InvalidArgumentException('Hasil review zonasi tidak valid.');
        if (($review['recommended_zone'] ?? $finalZone) !== $finalZone) throw new InvalidArgumentException('Brief harus memakai zona hasil review AI yang sama.');
        
        // AMBIL DATA PRIORITAS INFRASTRUKTUR DARI AHP
        $project = $properties['project'] ?? []; 

        $locked = [
            'zone' => $finalZone,
            'infrastructure_priority' => $project['project'] ?? 'Belum ada prioritas',
            'layout_category' => $properties['layout']['category'] ?? '',
            'scenario' => $scenario,
            'area_m2' => round($area),
            'existing' => $properties['existing'] ?? [],
            'constraints' => $properties['constraints'] ?? [],
            'zoning_review' => [
                'recommended_zone' => $review['recommended_zone'] ?? $finalZone,
                'reason' => $review['reason'] ?? '',
                'protected_assets' => array_slice(array_values(array_filter($review['protected_assets'] ?? [], 'is_scalar')), 0, 12),
                'development_rule' => $review['development_rule'] ?? '',
            ],
            'important_places_in_zone' => array_slice(array_values(array_filter($importantPlaces, 'is_array')), 0, 20),
            'protected_transport_corridors' => array_slice(array_values(array_filter($protectedCorridors, 'is_array')), 0, 20),
            'study_area_context' => $this->studyContext($studyContext),
        ];
        
        $prompt = "Anda adalah Lead Urban Designer dan Arsitek visioner. Buat satu BRIEF DESAIN TAPAK yang terintegrasi untuk zona yang SUDAH DITENTUKAN AHP.\n"
            . "GAYA BAHASA (SANGAT PENTING): Gunakan bahasa Indonesia arsitektural yang luwes, persuasif, naratif, dan profesional seperti sedang presentasi (pitching) ke klien. HINDARI gaya bahasa birokrasi, kaku, atau seperti robot. Gunakan kata kerja aktif yang menggugah (misal: 'Menyulap tapak ini...', 'Merajut konektivitas...', dll).\n"
            . "PRIORITAS INFRASTRUKTUR (WAJIB DIANALISIS): Tapak ini direkomendasikan memiliki infrastruktur prioritas berupa: '" . ($project['project'] ?? 'Belum ada prioritas') . "'. Anda WAJIB menjadikan isu infrastruktur ini sebagai tulang punggung desain. Ceritakan secara elegan di dalam 'summary' bagaimana infrastruktur ini menyelesaikan masalah kawasan, dan letakkan langkah fisiknya di bagian 'implementation_steps'.\n"
            . "Zona final berasal dari REVIEW ZONASI AI. Anda WAJIB membaca 'study_area_context.neighboring_zones' — itu daftar block yang SECARA GEOGRAFIS bersebelahan langsung dengan tapak ini. Rancang tapak supaya fungsinya nyambung logis dengan tetangga tersebut (contoh: kalau tetangga utara sudah 'Industri & Logistik', beri buffer/RTH di sisi itu; kalau tetangga adalah 'Hunian & Permukiman' padat, jangan taruh fungsi bising di sisi yang berbatasan). Jangan mengulang fungsi dominan yang sudah dipenuhi oleh block tetangga kecuali memang saling melengkapi.\n"
            . "ATURAN UTAMA: Rancang area ini sebagai SATU KESATUAN TAPAK (Single Unified Site) yang natural. JANGAN memecah zona menjadi wilayah administratif.\n"
            . "ATURAN ALOKASI RUANG: Pada area 'Hunian', JUMLAH TOTAL (AKUMULASI) persentase elemen air (drainase, kolam, retensi, bioswale) MAKSIMAL 15%. Sisa porsinya berikan ke hunian dan sirkulasi.\n"
            . "INSIGHT DESAIN: Pada field 'summary', tuliskan VISI ARSITEKTUR yang memukau dan solutif. Ceritakan dengan mengalir bagaimana bangunan, ruang terbuka, akses jalan dan infrastruktur prioritas menyatu secara harmonis.\n"
            . "PROGRAM RUANG: Isi 'program' dengan ELEMEN FISIK. Pada 'purpose', jelaskan BENTUK FISIK dan PENGALAMAN RUANG-nya dengan narasi menarik.\n"
            . "DETAIL BANGUNAN (WAJIB): Buat array 'buildings_detail' berisi daftar gedung utama di zona ini. Tentukan 'name', 'type' (facility, commerce, industrial, atau building), 'length', 'width', dan 'floors'.\n"
            . "Tentukan site_structure secara konkret (pilih pola: courtyard, linear, cluster, atau edge_active) dan jelaskan seperti apa pola yang dipilih.\n"
            . "Aturan keras: JANGAN mendesain di atas badan air, jalan primer, atau menabrak bangunan eksisting (pertahankan aset penting). Jangan buat GeoJSON.\n"
            . "Keluarkan JSON saja. Total share_area semua program harus pas 100.\nDATA ZONA:\n"
            . json_encode($locked, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            
        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'title' => ['type' => 'STRING'],
                'summary' => ['type' => 'STRING'],
                'program' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => [
                    'name' => ['type' => 'STRING'], 'share_area' => ['type' => 'NUMBER'], 'purpose' => ['type' => 'STRING'], 'building_height' => ['type' => 'STRING'],
                ], 'required' => ['name','share_area','purpose','building_height']]],
                
                'buildings_detail' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => [
                    'name' => ['type' => 'STRING'],
                    'type' => ['type' => 'STRING', 'enum' => ['facility', 'commerce', 'industrial', 'building']],
                    'length' => ['type' => 'NUMBER'],
                    'width' => ['type' => 'NUMBER'],
                    'floors' => ['type' => 'INTEGER']
                ], 'required' => ['name', 'type', 'length', 'width', 'floors']]],

                'site_structure' => ['type' => 'OBJECT', 'properties' => [
                    'building_pattern' => ['type' => 'STRING', 'enum' => ['courtyard','linear','cluster','edge_active']],
                    'main_mass_position' => ['type' => 'STRING'],
                    'open_space_position' => ['type' => 'STRING'],
                    'pedestrian_network' => ['type' => 'STRING'],
                ], 'required' => ['building_pattern','main_mass_position','open_space_position','pedestrian_network']],
                'circulation' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                'water_strategy' => ['type' => 'STRING'],
                'existing_asset_strategy' => ['type' => 'STRING'],
                'implementation_steps' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
            ],
            'required' => ['title','summary','program','buildings_detail','site_structure','circulation','water_strategy','existing_asset_strategy','implementation_steps'],
        ];
        
        $response = $this->call($key, $prompt, $schema);
        $text = $response['candidates'][0]['content']['parts'][0]['text'] ?? '';
        
        $cleanText = trim(str_replace(['```json', '```'], '', $text));
        $plan = json_decode($cleanText, true);
        
        if (!is_array($plan)) throw new RuntimeException("Gemini tidak menghasilkan format desain yang valid. Jawaban mentah: " . $cleanText);
        return $this->validate($plan, $locked);
    }

    private function call(string $key, string $prompt, array $schema): array
    {
        $model = appEnv('GEMINI_MODEL', 'gemini-2.5-flash');
        if ($model === 'gemini-3.5-flash') $model = 'gemini-2.5-flash';
        $url = GEMINI_API_BASE . '/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($key);
        
        $prompt .= "\nFORMAT JSON WAJIB (tanpa markdown atau teks tambahan):\n" . json_encode($schema, JSON_UNESCAPED_UNICODE);
        return HttpClient::postJson($url, [
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'generationConfig' => [
                'temperature' => 0.4, // Dinaikkan agar bahasa AI luwes
                'responseMimeType' => 'application/json',
                'maxOutputTokens' => 4096 
            ],
        ]);
    }

    private function validate(array $plan, array $locked): array
    {
        $items = array_slice(array_filter($plan['program'] ?? [], 'is_array'), 0, 7);
        $total = array_sum(array_map(fn(array $item) => max(0, (float)($item['share_area'] ?? 0)), $items));
        
        if (count($items) < 2 || $total < 90 || $total > 110) throw new RuntimeException('Program desain AI tidak seimbang; coba lagi.');
        
        foreach ($items as &$item) {
            $item['name'] = mb_substr(trim((string)($item['name'] ?? 'Elemen Ruang')), 0, 100);
            $item['share_area'] = round(max(0, (float)$item['share_area']) / $total * 100, 1);
            $item['purpose'] = mb_substr(trim((string)($item['purpose'] ?? '')), 0, 500); 
            $item['building_height'] = mb_substr(trim((string)($item['building_height'] ?? '-')), 0, 80);
        }
        unset($item);
        
        $this->validateProgramForZone($items, (string)$locked['zone']);
        return [
            'source' => 'gemini', 'locked_zone' => $locked['zone'], 'area_m2' => $locked['area_m2'],
            'title' => mb_substr(trim((string)($plan['title'] ?? 'Desain tapak AI')), 0, 100),
            'summary' => mb_substr(trim((string)($plan['summary'] ?? '')), 0, 1200), // Limit diperbesar agar cerita visi tidak terpotong
            'program' => $items,
            
            'buildings_detail' => array_map(function($b) {
                return [
                    'name' => mb_substr(trim((string)($b['name'] ?? 'Gedung Utama')), 0, 100),
                    'type' => in_array($b['type'] ?? '', ['facility','commerce','industrial','building'], true) ? $b['type'] : 'building',
                    'length' => max(5, (float)($b['length'] ?? 20)),
                    'width' => max(5, (float)($b['width'] ?? 20)),
                    'floors' => max(1, (int)($b['floors'] ?? 1)),
                ];
            }, $plan['buildings_detail'] ?? []),

            'site_structure' => [
                'building_pattern' => in_array($plan['site_structure']['building_pattern'] ?? '', ['courtyard','linear','cluster','edge_active'], true) ? $plan['site_structure']['building_pattern'] : 'edge_active',
                'main_mass_position' => mb_substr(trim((string)($plan['site_structure']['main_mass_position'] ?? 'Mengikuti akses jalan eksisting.')), 0, 250),
                'open_space_position' => mb_substr(trim((string)($plan['site_structure']['open_space_position'] ?? 'Di sisi tapak yang aman dari akses utama.')), 0, 250),
                'pedestrian_network' => mb_substr(trim((string)($plan['site_structure']['pedestrian_network'] ?? 'Jalur pejalan kaki menghubungkan setiap program ruang.')), 0, 250),
            ],
            'circulation' => array_slice(array_map(fn($v) => mb_substr(trim((string)$v),0,250), $plan['circulation'] ?? []), 0, 5),
            'water_strategy' => mb_substr(trim((string)($plan['water_strategy'] ?? '')), 0, 350),
            'existing_asset_strategy' => mb_substr(trim((string)($plan['existing_asset_strategy'] ?? '')), 0, 350),
            'implementation_steps' => array_slice(array_map(fn($v) => mb_substr(trim((string)$v),0,250), $plan['implementation_steps'] ?? []), 0, 6),
        ];
    }

    private function validateProgramForZone(array $items, string $zone): void
    {
        $shareFor = static function (array $keys) use ($items): float {
            $sum = 0.0;
            foreach ($items as $item) {
                $name = mb_strtolower((string)($item['name'] ?? ''));
                foreach ($keys as $key) {
                    if (str_contains($name, $key)) { $sum += (float)($item['share_area'] ?? 0); break; }
                }
            }
            return $sum;
        };
        
        $retention = $shareFor(['retensi', 'kolam', 'bioswale', 'resapan', 'drainase']);
        
        if ($zone === 'Fasilitas Publik') {
            if ($retention > 30.1) {
                throw new RuntimeException("Brief AI terlalu banyak area air/retensi ({$retention}%). Coba klik tombol buat ulang brief.");
            }
        }
        
        if (in_array($zone, ['Hunian & Permukiman', 'Hunian Menengah / Vertikal'], true) && $retention > 15.1) {
            throw new RuntimeException('Brief AI tidak selaras dengan zona hunian; retensi tidak boleh menjadi fungsi utama.');
        }
    }

    // GANTI private method studyContext() di AiPlanningService.php dengan versi ini:
// (tambahan: meneruskan neighboring_zones yang sekarang dikirim dari JS)

private function studyContext(array $context): array
{
    return [
        'planning_principle' => mb_substr((string)($context['planning_principle'] ?? ''), 0, 350), // limit dinaikkan karena kalimatnya lebih panjang sekarang
        'area_program' => array_slice(array_values(array_filter($context['area_program'] ?? [], 'is_array')), 0, 10),
        'confirmed_reviews' => array_slice(array_values(array_filter($context['confirmed_reviews'] ?? [], 'is_array')), 0, 16),
        'neighboring_zones' => array_slice(array_values(array_filter($context['neighboring_zones'] ?? [], 'is_array')), 0, 12), // BARU
    ];
}

    private function area(array $geometry): float
    {
        $ring = $geometry['coordinates'][0] ?? [];
        if (($geometry['type'] ?? '') === 'MultiPolygon') $ring = $geometry['coordinates'][0][0] ?? [];
        if (count($ring) < 4) return 0;
        $sum = 0.0;
        foreach ($ring as $index => $point) {
            if ($index === count($ring) - 1) break;
            $next = $ring[$index + 1];
            $sum += ((float)$point[0] * (float)$next[1]) - ((float)$next[0] * (float)$point[1]);
        }
        return abs($sum) * 0.5 * 111_320 * 110_540;
    }
}
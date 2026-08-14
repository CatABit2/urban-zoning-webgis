-- Buat database dan gunakan
CREATE DATABASE IF NOT EXISTS zonasikota CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE zonasikota;

-- 1. TABEL MASTER KRITERIA & ZONA
CREATE TABLE criteria (
  id INT AUTO_INCREMENT PRIMARY KEY, 
  code VARCHAR(50) UNIQUE NOT NULL, 
  name VARCHAR(100) NOT NULL
);

CREATE TABLE zone_types (
  id INT AUTO_INCREMENT PRIMARY KEY, 
  code VARCHAR(50) UNIQUE NOT NULL, 
  name VARCHAR(100) NOT NULL
);

CREATE TABLE ahp_pairwise (
  zone_type_id INT NOT NULL, 
  criterion_left_id INT NOT NULL, 
  criterion_right_id INT NOT NULL, 
  value DECIMAL(8,4) NOT NULL,
  PRIMARY KEY(zone_type_id, criterion_left_id, criterion_right_id),
  FOREIGN KEY(zone_type_id) REFERENCES zone_types(id), 
  FOREIGN KEY(criterion_left_id) REFERENCES criteria(id), 
  FOREIGN KEY(criterion_right_id) REFERENCES criteria(id)
);

-- 2. TABEL HASIL ANALISIS (Sudah memuat seluruh kolom update v4 & v5)
CREATE TABLE analysis_runs (
  id INT AUTO_INCREMENT PRIMARY KEY, 
  grid_size_m INT NOT NULL, 
  bbox_json JSON NOT NULL, 
  osm_summary_json JSON NOT NULL, 
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE analysis_cells (
  id BIGINT AUTO_INCREMENT PRIMARY KEY, 
  analysis_run_id INT NOT NULL, 
  row_no INT NOT NULL, 
  col_no INT NOT NULL, 
  latitude DECIMAL(10,7) NOT NULL, 
  longitude DECIMAL(10,7) NOT NULL,
  elevation_m DECIMAL(8,2) NOT NULL, 
  scores_json JSON NOT NULL, 
  metrics_json JSON NOT NULL, 
  existing_condition_json LONGTEXT NULL, 
  constraints_json LONGTEXT NULL, 
  scenario_json LONGTEXT NULL, 
  recommendation_json JSON NOT NULL, 
  project_json JSON NULL, 
  layout_json JSON NULL, 
  layout_geometry_json LONGTEXT NULL, 
  geometry_json JSON NOT NULL,
  FOREIGN KEY(analysis_run_id) REFERENCES analysis_runs(id) ON DELETE CASCADE, 
  INDEX(analysis_run_id)
);

-- 3. TABEL AREA STUDI & BANGUNAN EKSISTING (Dari Update v4 & v5)
CREATE TABLE study_areas (
  id INT AUTO_INCREMENT PRIMARY KEY, 
  name VARCHAR(100) NOT NULL UNIQUE, 
  geometry_json JSON NOT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE existing_buildings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  osm_id VARCHAR(64) NULL,
  building_type VARCHAR(100) NULL,
  building_use VARCHAR(100) NULL,
  geometry_json LONGTEXT NOT NULL,
  source VARCHAR(50) NOT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_existing_buildings_osm_id (osm_id)
);

-- 4. TABEL PENYIMPANAN DESAIN AI (Dari Update v6)
CREATE TABLE design_layouts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  zone_id INT NOT NULL,
  scenario VARCHAR(50) NOT NULL, 
  geometry_features LONGTEXT NOT NULL,
  design_brief LONGTEXT NULL, 
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY unik_zone_scenario (zone_id, scenario),
  INDEX idx_created (created_at)
);

CREATE TABLE design_layout_history (
  id INT AUTO_INCREMENT PRIMARY KEY,
  design_layout_id INT NOT NULL,
  zone_id INT NOT NULL,
  scenario VARCHAR(50) NOT NULL,
  ai_model VARCHAR(50), 
  ai_version VARCHAR(20),
  generation_time_seconds FLOAT,
  token_estimate INT, 
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (design_layout_id) REFERENCES design_layouts(id) ON DELETE CASCADE,
  INDEX idx_zone (zone_id)
);

-- 5. INSERT DATA DEFAULT
INSERT INTO criteria (id, code, name) VALUES
(1,'akses_jalan','Akses Jalan'),
(2,'akses_logistik','Akses Logistik'),
(3,'fasilitas_publik','Fasilitas Publik'),
(4,'kondisi_topografi','Kondisi Topografi'),
(5,'keamanan_lingkungan','Keamanan Lingkungan');

INSERT INTO zone_types (id, code, name) VALUES 
(1,'Perumahan','Perumahan'),
(2,'Komersial','Komersial'),
(3,'Industri','Industri'),
(4,'Fasilitas Publik','Fasilitas Publik'),
(5,'RTH','RTH & Retensi Air');

-- Matriks konsisten. Nilai dibentuk dari rasio bobot awal dan dapat diganti pada menu Atur Bobot AHP.
INSERT INTO ahp_pairwise (zone_type_id,criterion_left_id,criterion_right_id,value) VALUES
(1,1,2,3.6000),(1,1,3,0.5625),(1,1,4,1.2000),(1,1,5,0.6000),(1,2,3,0.1563),(1,2,4,0.3333),(1,2,5,0.1667),(1,3,4,2.1333),(1,3,5,1.0667),(1,4,5,0.5000),
(2,1,2,1.1429),(2,1,3,1.2800),(2,1,4,4.0000),(2,1,5,4.5714),(2,2,3,1.1200),(2,2,4,3.5000),(2,2,5,4.0000),(2,3,4,3.1250),(2,3,5,3.5714),(2,4,5,1.1429),
(3,1,2,0.5556),(3,1,3,5.0000),(3,1,4,2.5000),(3,1,5,1.6667),(3,2,3,9.0000),(3,2,4,4.5000),(3,2,5,3.0000),(3,3,4,0.5000),(3,3,5,0.3333),(3,4,5,0.6667);

-- Menyalin bobot komersial untuk Fasilitas Publik
INSERT INTO ahp_pairwise (zone_type_id,criterion_left_id,criterion_right_id,value)
SELECT 4,criterion_left_id,criterion_right_id,value FROM ahp_pairwise WHERE zone_type_id=2;

-- Menyalin bobot perumahan untuk RTH & Retensi Air
INSERT INTO ahp_pairwise (zone_type_id,criterion_left_id,criterion_right_id,value)
SELECT 5,criterion_left_id,criterion_right_id,value FROM ahp_pairwise WHERE zone_type_id=1;
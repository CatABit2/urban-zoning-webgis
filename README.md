# ZonasiKota — Urban Zoning Decision Support System

**A web-based GIS application for automated urban planning analysis using Analytical Hierarchy Process (AHP) + AI-powered design generation.**

![Status](https://img.shields.io/badge/status-stable-brightgreen) ![License](https://img.shields.io/badge/license-MIT-blue) ![PHP](https://img.shields.io/badge/php-7.4%2B-777) ![JavaScript](https://img.shields.io/badge/javascript-ES6%2B-yellow)

---

## 📍 What is ZonasiKota?

An integrated spatial decision-support system that analyzes urban land and recommends optimal zoning. Instead of manual planning, the system:

1. **Extracts urban context** from OpenStreetMap (roads, buildings, water bodies)
2. **Generates planning blocks** using 400m grid cells
3. **Scores each block** using AHP (Analytical Hierarchy Process) — weighted multi-criteria analysis
4. **Produces zoning recommendations** (residential, commercial, industrial, public facilities, green space)
5. **Generates design briefs** using AI (Gemini API) — detailed building program + urban patterns
6. **Visualizes results** in 2D maps (Leaflet) + 3D massing (Three.js)
7. **Supports multi-scenario** modeling (balanced / conservative / intensive development)

**Use case:** City planners, architecture students, urban researchers, or civil servants who need data-driven zoning recommendations.

---

## ✨ Key Features

- **Automated Spatial Analysis**
  - OSM data extraction (Overpass API + Nominatim)
  - Grid-based urban block generation (400m cells)
  - Multi-criteria weighted scoring (AHP algorithm)

- **AI-Powered Design**
  - Gemini API integration for conceptual design briefs
  - Structured JSON output: program ruang, building patterns, site structure
  - Multiple design patterns: courtyard, linear, cluster, edge-active

- **Multi-Layer Visualization**
  - Interactive Leaflet maps (2D)
  - 3D massing viewer (Three.js)
  - Toggle between zonasi, layout, dan infrastruktur priority views

- **Scenario Planning**
  - Balanced scenario (mixed-use development)
  - Conservative scenario (minimal density, preservation-focused)
  - Intensive scenario (maximum growth, high-rise prioritized)

- **Offline-First**
  - PMTiles support for offline basemaps
  - Caching strategy for API responses
  - Graceful degradation when internet unavailable

---

## 🏗️ Tech Stack

| Component | Technology |
|-----------|------------|
| **Backend** | PHP 7.4+ / MySQL 5.7+ |
| **Frontend** | Vanilla JavaScript (ES6+) |
| **Maps & GIS** | Leaflet, MapLibre GL, Turf.js |
| **3D Visualization** | Three.js |
| **AI & APIs** | Google Gemini API, OpenStreetMap (Overpass/Nominatim), Open-Meteo |
| **Server** | Apache/Nginx with PHP-FPM |
| **Version Control** | Git |

---

## 🚀 Quick Start

### Prerequisites
- PHP 7.4+ (tested on 8.1)
- MySQL 5.7+ or MariaDB
- Composer (optional)

### Installation

1. **Clone & Setup**
   ```bash
   git clone https://github.com/CatABit2/urban-zoning-webgis.git
   cd urban-zoning-webgis
   ```

2. **Environment Configuration**
   ```bash
   cp .env.example .env
   # Edit .env and set GEMINI_API_KEY from https://ai.google.dev
   ```

3. **Database Setup**
   ```bash
   mysql -u root -p
   CREATE DATABASE zonasikota;
   SOURCE database.sql;
   ```

4. **Start Server**
   ```bash
   php -S localhost:8000
   # Open http://localhost:8000
   ```

---

## 🗺️ Using Different Maps & Regions

### **Option 1: Online Mode — OpenStreetMap (Default)**

✅ **Works immediately, covers any city worldwide**

1. Open app → Sidebar: "Sumber peta dasar"
2. Select **Online — OpenStreetMap**
3. Draw study area anywhere (Jakarta, Bandung, Surabaya, Bangkok, Singapore, etc.)
4. Click "Jalankan Analisis"

**Pros:**
- Zero setup — works instantly
- Covers entire world
- Always latest OSM data

**Cons:**
- Slower than offline (depends on internet)
- Overpass API rate limit: 1 request/sec (OK for most cases)
- Large areas (>100 km²) may timeout

---

### **Option 2: Offline Mode — PMTiles**

✅ **Fast, local processing, no internet needed**

#### **Kalimantan (Already Included)**

File sudah ada di `data/basemap/kalimantan.pmtiles` (117MB) — siap pakai!

```
Sidebar → "Sumber peta dasar" → Select "Offline — Kalimantan PMTiles"
```

#### **Advanced: Extract Custom OSM Data (Windows)**

For developers who want to rebuild offline OSM data from scratch:

**Requirements:**
- QGIS 3.4+ installed (for ogr2ogr tool)
- PBF file (OpenStreetMap data, ~158MB for Kalimantan)
- PowerShell 5.0+

**Script Location:** `tools/extract-offline-osm.ps1`

**What it extracts:**
- Roads (motorway, trunk, primary, secondary, residential)
- Railways & stations
- Buildings (75MB of data for Banjarmasin area!)
- Water bodies & waterways
- Facilities & POI (points of interest)
- Bridges, logistics areas

**Usage:**
```powershell
# Run from QGIS OSGeo4W Shell or specify ogr2ogr path:
.\tools\extract-offline-osm.ps1 -Ogr2ogrPath "C:\Program Files\QGIS 3.34.12\bin\ogr2ogr.exe"

# Or if ogr2ogr is in PATH:
.\tools\extract-offline-osm.ps1
```

Output files go to `data/osm_banjarmasin/`:
- `roads.geojson` (6.6M)
- `buildings.geojson` (75M)
- `water.geojson`, `waterways.geojson`
- `facilities.geojson`, `poi_labels.geojson`
- etc.

**Why this is useful:**
- Extracts only Banjarmasin area (not entire Kalimantan)
- Spatial filter at read-time (efficient, reduces processing)
- Can be used for vector tile generation or further GIS analysis
- Shows understanding of OSM data pipelines

#### **For Other Regions (Jawa, Sumatera, Papua, Indonesia, etc.)**

**Step 1: Download PMTiles**
- Go to [BBBike Extract](https://extract.bbbike.org/)
- Select region:
  - Pulau Jawa (Jakarta, Bandung, Semarang, Surabaya, Yogyakarta)
  - Pulau Sumatera (Medan, Palembang, Banda Aceh)
  - Pulau Sulawesi (Makassar, Manado)
  - Pulau Papua (Jayapura)
  - Nusa Tenggara (Denpasar)
  - Entire Indonesia
- Format: Select **"PMTiles"**
- Download (~200MB-1.2GB depending on region)

**Step 2: Copy to Project**
```bash
# Example: Adding Jawa
cp ~/Downloads/jawa.pmtiles ./data/basemap/jawa.pmtiles

# Example: Adding Sumatera
cp ~/Downloads/sumatera.pmtiles ./data/basemap/sumatera.pmtiles

# Example: Entire Indonesia
cp ~/Downloads/indonesia.pmtiles ./data/basemap/indonesia.pmtiles
```

**Step 3: Update app.js to Use New Map**

Edit `assets/js/app.js`, line 3:

```javascript
// Change from:
const offlinePmtilesUrl = 'data/basemap/kalimantan.pmtiles';

// To (example: Jawa):
const offlinePmtilesUrl = 'data/basemap/jawa.pmtiles';

// Or (example: Indonesia):
const offlinePmtilesUrl = 'data/basemap/indonesia.pmtiles';
```

**Step 4: Use in App**
- Restart app
- Sidebar → "Sumber peta dasar" → Select "Offline"
- Draw and analyze

**Pros:**
- ⚡ Very fast (local, no network)
- Perfect for presentations
- No rate limits

**Cons:**
- Requires download (~10-30 min depending on region size)
- High disk space (multiple regions = several GB)
- Need to manually edit app.js each time

---

### **Summary: Online vs Offline**

| Mode | Speed | Setup | Best For |
|------|-------|-------|----------|
| **Online (OSM)** | Medium | 0 min | Quick testing, any city, worldwide |
| **Offline (PMTiles)** | ⚡ Fast | 10 min | Production, presentations, specific city |

**Start with Online mode** (click "Online — OpenStreetMap" and go). Switch to Offline if you need speed or will use repeatedly.

---

## 📖 How It Works

1. **Draw study area** on map
2. **Gemini generates design briefs** with building program + patterns
3. **System visualizes 2D maps + 3D massing**
4. **Compare scenarios** (balanced/conservative/intensive)

---

## 🎓 Key Technologies Explained

- **AHP (Analytical Hierarchy Process):** Multi-criteria decision-making algorithm for zone recommendations
- **Grid-Based Analysis:** 400m cells analyze urban context systematically
- **Gemini API:** AI generates semantic design specs (not drawings — descriptions)
- **Turf.js:** Spatial geometry operations (polygon intersection, scaling, simplification)

---

## 📄 License

MIT License — see [LICENSE](LICENSE)

---

## 👨‍💻 Author

M. Aldi Ripandi | [@CatABit2](https://github.com/CatABit2)
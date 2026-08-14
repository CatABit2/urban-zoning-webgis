## Local Development Setup

### Requirements
- PHP 7.4+ (tested on 8.1)
- MySQL 5.7+
- Node.js (optional, untuk bundle/build)

### Steps
1. `.env` file dengan:
   - API_KEY
   - DB credentials
   - OSM/Overpass API limits (opsional)

2. Database:
```sql
   CREATE DATABASE zonasikota CHARACTER SET utf8mb4;
   mysql zonasikota < database.sql
```

3. Run:
```bash
   php -S localhost:8000
   # Buka http://localhost:8000
```

### Offline Mode (PMTiles)
Download dari BBBike (region: Kalimantan)
Simpan ke `data/kalimantan.pmtiles`
Pilih "Offline" di UI
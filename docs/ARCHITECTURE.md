## System Architecture

### Data Flow
1. User menggambar area studi → polygon
2. OSM/Overpass query → extract jalan, bangunan, air
3. Grid generation (400m cells) dari batas
4. AHP scoring → zonasi rekomendasi per grid
5. AI design brief → program ruang + pattern
6. Visualization → Leaflet (2D) + Three.js (3D)

### Key Services
- OsmService: Nominatim + Overpass queries, caching
- SpatialScorer: AHP weighting, multi-criteria analysis
- AiPlanningService: Gemini API integration, design spec generation
- UrbanLayoutService: Grid + zone assembly

### DB Schema (simplified)
- grids: cell geometries + scoring results
- zones: classification + recommendations
- design_layouts: AI-generated design specs per zone
- weights: AHP criteria weights (user-configurable)
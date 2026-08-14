const map = L.map('map').setView([-3.32, 114.59], 12);
const onlineLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {attribution: '&copy; OpenStreetMap contributors'});
const offlinePmtilesUrl = 'data/basemap/kalimantan.pmtiles';
let offlineLayer = null;
onlineLayer.addTo(map);

const zoneColors = {
  'Hunian & Permukiman':'#84cc16', 'Hunian Menengah / Vertikal':'#facc15',
  'Komersial & Mixed-use':'#f97316', 'Industri & Logistik':'#7c3aed',
  'Fasilitas Publik':'#0ea5e9', 'RTH & Retensi Air':'#16a34a'
};
const projectColors = {'Peningkatan Akses Jalan':'#ef4444','Jembatan / Konektivitas Sungai':'#14b8a6','Drainase / Penanganan Genangan':'#0ea5e9','Belum Ada Prioritas Proyek':'#64748b'};
const layoutColors = {'Hunian Rendah Eksisting':'#84cc16','Hunian Rendah Terencana':'#84cc16','Hunian Menengah Terencana':'#facc15','Hunian Vertikal Kepadatan Tinggi':'#eab308','Koridor Komersial':'#f97316','Mixed-use Skala Menengah':'#fb923c','Mixed-use High-rise':'#e11d48','Pusat Fasilitas Publik':'#0ea5e9','Fasilitas Publik Eksisting':'#0ea5e9','Koridor Kereta Api & Stasiun Eksisting':'#334155','Industri & Logistik':'#7c3aed','Peremajaan Permukiman & Drainase':'#65a30d','Cadangan Pengembangan Terbatas':'#94a3b8','Sempadan Sungai & Retensi':'#22c55e','RTH / Retensi Air':'#16a34a'};

let resultLayer, layoutUseLayer, layoutGuideLayer, boundaryLayer, studyLayer, roadLayer, waterLayer, railLayer, buildingLayer, labelLayer, offlineLabelLayer, latestData, studyBoundary = null;
let offlineLabelFeatures = [], labelRefreshTimer = null;
const aiCacheStorageKey = 'zonasikota-ai-zone-cache-v3';
let aiZoneCache = (() => { try { return JSON.parse(localStorage.getItem(aiCacheStorageKey) || '{}'); } catch { return {}; } })();

const drawnItems = new L.FeatureGroup().addTo(map);

const drawControl = new L.Control.Draw({
    position: 'bottomleft',
    draw:{polygon:{allowIntersection:false,showArea:true},polyline:false,rectangle:false,circle:false,marker:false,circlemarker:false},
    edit:{featureGroup:drawnItems,remove:true}
});
map.addControl(drawControl);

const loading = document.querySelector('#loading'), info = document.querySelector('#info'), modeSelect = document.querySelector('#mapMode'), sourceSelect = document.querySelector('#mapSource'), scenarioSelect = document.querySelector('#scenarioMode'), existingToggle = document.querySelector('#showExistingBuildings');

// ============================================================================
// MESIN PEMOTONG ORIGINAL (ANALISA STABIL)
// ============================================================================
const intersectPolygons = (first, second) => {
    try { return turf.intersect(turf.featureCollection([first, second])); } 
    catch { try { return turf.intersect(first, second); } catch { return null; } }
};
const differencePolygons = (first, second) => {
    try { return turf.difference(turf.featureCollection([first, second])); } 
    catch { try { return turf.difference(first, second); } catch { return null; } }
};

function getLargestPolygon(feature) {
    if (!feature) return null;
    if (feature.type === 'Feature' && feature.geometry && feature.geometry.type === 'Polygon') return feature;
    try {
        const flats = turf.flatten(feature).features;
        if (flats.length > 0) {
            flats.sort((a,b) => turf.area(b) - turf.area(a));
            return flats[0];
        }
    } catch(e) {}
    return feature;
}

function seededRandom(str) {
    let h = 2166136261 >>> 0;
    for (let i = 0; i < str.length; i++) {
        h = Math.imul(h ^ str.charCodeAt(i), 16777619);
    }
    return (h >>> 0) / 4294967296; 
}

function waterToArea(feature) {
  const type = feature?.geometry?.type || '';
  if (['Polygon','MultiPolygon'].includes(type)) return feature;
  if (['LineString','MultiLineString'].includes(type)) {
    const kind = feature.properties?.waterway || '';
    const width = kind === 'river' ? 5 : kind === 'canal' ? 4 : kind === 'drain' ? 2 : 2;
    try { return turf.buffer(feature, width, {units:'meters'}); } catch { return null; }
  }
  return null;
}

function offlineStyle() {
  return {version:8, sources:{kalimantan:{type:'vector',url:`pmtiles://${offlinePmtilesUrl}`,attribution:'© OpenStreetMap contributors'}}, layers:[
    {id:'background',type:'background',paint:{'background-color':'#f8fafc'}},
    {id:'land',type:'fill',source:'kalimantan','source-layer':'land',paint:{'fill-color':'#f2efe4'}},
    {id:'water',type:'fill',source:'kalimantan','source-layer':'water_polygons',paint:{'fill-color':'#b9e3f4'}},
    {id:'water-lines',type:'line',source:'kalimantan','source-layer':'water_lines',paint:{'line-color':'#79c9e8','line-width':1.2}},
    {id:'buildings',type:'fill',source:'kalimantan','source-layer':'buildings',minzoom:12,paint:{'fill-color':'#d7d3ca','fill-outline-color':'#c7c1b7'}},
    {id:'minor-roads',type:'line',source:'kalimantan','source-layer':'street_polygons',minzoom:11,paint:{'line-color':'#ffffff','line-width':1.4}},
    {id:'roads',type:'line',source:'kalimantan','source-layer':'streets',minzoom:13,paint:{'line-color':'#e9a55d','line-width':2.2}},
    {id:'boundaries',type:'line',source:'kalimantan','source-layer':'boundaries',paint:{'line-color':'#94a3b8','line-width':1}}
  ]};
}

function setMapSource(source) {
  const offline = source === 'offline';
  if (offline) {
    if (map.hasLayer(onlineLayer)) map.removeLayer(onlineLayer);
    if (!offlineLayer) {
      if (!window.maplibregl || !window.pmtiles || !L.maplibreGL) {
        alert('Komponen peta offline tidak termuat. Pastikan folder assets/vendor ikut disalin.');
        sourceSelect.value = 'online'; return;
      }
      const protocol = new pmtiles.Protocol();
      maplibregl.addProtocol('pmtiles', protocol.tile);
      offlineLayer = L.maplibreGL({style:offlineStyle(), interactive:false});
      offlineLayer.on('error', () => alert('Peta offline tidak dapat dibuka. Salin kalimantan.pmtiles ke data/basemap/ pada folder proyek.'));
    }
    offlineLayer.addTo(map);
  } else {
    if (offlineLayer && map.hasLayer(offlineLayer)) map.removeLayer(offlineLayer);
    onlineLayer.addTo(map);
  }
  localStorage.setItem('zonasikota-map-source', source);
  loadOfflineLabels(source);
  map.invalidateSize();
}

async function loadOfflineLabels(source) {
  if (offlineLabelLayer) { map.removeLayer(offlineLabelLayer); offlineLabelLayer = undefined; }
  offlineLabelFeatures = [];
  if (source !== 'offline') return;
  try {
    const files = ['road_labels.geojson','poi_labels.geojson','roads.geojson','facilities.geojson','facilities_area.geojson','places.geojson'];
    const responses = await Promise.all(files.map(file => fetch(`data/osm_banjarmasin/${file}`).then(response => response.ok ? response.json() : null).catch(() => null)));
    if (sourceSelect.value !== 'offline') return;
    const labels = [];
    responses.forEach((data, index) => (data?.features || []).forEach(feature => {
      const name = offlineFeatureName(feature.properties || '');
      if (!name) return;
      try {
        const point = feature.geometry?.type === 'Point' ? feature : turf.centroid(feature);
        const kind = index === 0 || index === 2 ? 'road' : index === 5 ? 'place' : 'facility';
        labels.push({...point,properties:{name,kind}});
      } catch {}
    }));
    offlineLabelFeatures = labels;
    refreshOfflineLabels();
  } catch {}
}

function offlineFeatureName(properties) {
  const direct = String(properties?.name || '').trim();
  if (direct) return direct;
  const tags = String(properties?.other_tags || properties?.all_tags || '');
  const match = tags.match(/"name"\s*=>\s*"([^"]+)"/);
  return match ? match[1].trim() : '';
}

function refreshOfflineLabels() {
  if (sourceSelect.value !== 'offline') return;
  if (offlineLabelLayer) { map.removeLayer(offlineLabelLayer); offlineLabelLayer = undefined; }
  const zoom = map.getZoom();
  if (zoom < 13 || !offlineLabelFeatures.length) return;
  const bounds = map.getBounds();
  const labels = offlineLabelFeatures.filter(feature => {
    const coords = feature.geometry?.coordinates || [];
    if (!bounds.contains([coords[1], coords[0]])) return false;
    const kind = feature.properties?.kind || 'road';
    return zoom >= 15 || kind === 'road' || kind === 'place';
  });
  offlineLabelLayer = renderOfflineLabels(labels, null, zoom >= 15 ? 70 : 35).addTo(map);
}

map.on(L.Draw.Event.CREATED, event => { drawnItems.clearLayers(); drawnItems.addLayer(event.layer); studyBoundary = event.layer.toGeoJSON(); info.innerHTML = '<h2>Area studi siap</h2><p class="status">Klik Simpan Area Studi, lalu jalankan analisis.</p>'; });
map.on(L.Draw.Event.EDITED, event => event.layers.eachLayer(layer => studyBoundary = layer.toGeoJSON()));
map.on(L.Draw.Event.DELETED, () => { studyBoundary = null; clearAiHistory(); });

function showStudyBoundary(boundary) {
  drawnItems.clearLayers(); studyBoundary = boundary;
  if (!boundary) return;
  studyLayer = L.geoJSON(boundary, {style:{color:'#111827',weight:2,fillOpacity:.06}}).addTo(drawnItems);
  map.fitBounds(studyLayer.getBounds());
}

function legend(mode) {
  const rows = mode === 'project'
    ? [['road-project','Peningkatan Akses Jalan'],['bridge-project','Jembatan / Konektivitas Sungai'],['drainage-project','Drainase / Penanganan Genangan'],['not-recommended','Belum ada prioritas']]
    : mode === 'layout'
      ? [['use-building','Bangunan / hunian'],['use-commerce','Komersial / fasilitas'],['use-green','RTH / buffer hijau'],['use-retention','Retensi / plaza resapan'],['use-circulation','Sirkulasi / jalan'],['railway-existing','Rel/stasiun eksisting']]
    : [['housing','Hunian & permukiman'],['middle-rise','Hunian menengah / vertikal'],['commercial','Komersial & mixed-use'],['industrial','Industri & logistik'],['public-facility','Fasilitas publik'],['green-retention','RTH & retensi air'],['river-zone','Sungai & badan air (eksisting)'],['railway-existing','Koridor kereta/stasiun (eksisting)']];
  document.querySelector('#legend').innerHTML = `<h2>Legenda ${mode === 'project' ? 'infrastruktur' : mode === 'layout' ? 'tata letak' : 'zonasi'}</h2><ul class="legend">${rows.map(([css,label])=>`<li><i class="${css}"></i>${label}</li>`).join('')}</ul>`;
}

function render(data) {
  map.closePopup();
  latestData = data;
  if (resultLayer) map.removeLayer(resultLayer); if (layoutUseLayer) map.removeLayer(layoutUseLayer); if (layoutGuideLayer) map.removeLayer(layoutGuideLayer); if (boundaryLayer) map.removeLayer(boundaryLayer);
  if (roadLayer) map.removeLayer(roadLayer); if (waterLayer) map.removeLayer(waterLayer); if (railLayer) map.removeLayer(railLayer); if (buildingLayer) map.removeLayer(buildingLayer); if (labelLayer) map.removeLayer(labelLayer);
  
  const boundary = data.boundary;
  const mode = modeSelect.value;
  const waterCutFeatures = (data.water?.features || []).map(feature => {
    try { const area = waterToArea(feature); return area ? intersectPolygons(area, boundary) : null; } catch { return null; }
  }).filter(Boolean);
  const waterFeatures = mergeWaterFeatures(waterCutFeatures);
  const features = data.feature_collection.features.map(feature => {
    if (!boundary || !window.turf) return feature;
    let clipped = intersectPolygons(feature, boundary);
    waterCutFeatures.forEach(water => { try { if (clipped && turf.booleanIntersects(clipped, water)) clipped = differencePolygons(clipped, water); } catch {} });
    return clipped ? {...feature, geometry: clipped.geometry} : null;
  }).filter(Boolean);

  latestData.clipped_features = features; 

  const roadsInStudy = (data.roads?.features || []).filter(feature => {
    try { return turf.booleanIntersects(feature, boundary); } catch { return false; }
  });
  const railwaysInStudy = (data.railways?.features || []).filter(feature => {
    try { return turf.booleanIntersects(feature, boundary); } catch { return false; }
  });

  resultLayer = L.geoJSON({type:'FeatureCollection',features}, {
    style: f => ({color:mode === 'layout' ? '#ffffff' : '#fff',weight:1,fillColor:mode === 'project' ? projectColors[f.properties.project?.project] : mode === 'layout' ? layoutColors[f.properties.layout?.category] : zoneColors[f.properties.zone] || '#64748b',fillOpacity:mode === 'layout' ? .22 : .65}),
    onEachFeature: (f, layer) => {
      layer.on('click', () => mode === 'layout' ? showFocusedLayout(f, roadsInStudy, waterFeatures) : showZoneInfo(f.properties, mode));
    }
  }).addTo(map);
  
  if (waterFeatures.length) {
    waterLayer = L.geoJSON({type:'FeatureCollection',features:waterFeatures}, {style: feature => ({color:'#0284c7',weight:.65,fillColor:'#38bdf8',fillOpacity:sourceSelect.value === 'offline' ? .82 : .62}),interactive:true})
      .on('click', () => showMapAssetInfo('Sungai & badan air eksisting', 'Badan air dilindungi. Sistem tidak menempatkan bangunan, jalan baru, atau zonasi terbangun di atas area ini.')).addTo(map);
  }
  if (railwaysInStudy.length) {
    railLayer = L.geoJSON({type:'FeatureCollection',features:railwaysInStudy}, {style:{color:'#334155',weight:4,opacity:.95,dashArray:'7 4'},interactive:true})
      .on('click', () => showMapAssetInfo('Koridor rel/stasiun eksisting', 'Aset transportasi dipertahankan. Pengembangan hanya boleh berada di sisi koridor, tidak di atas rel atau stasiun.')).addTo(map);
  }
  if (boundary) boundaryLayer = L.geoJSON(boundary, {style:{color:'#0f172a',weight:2,fill:false,interactive:false}}).addTo(map);
  if (sourceSelect.value === 'offline' && !offlineLabelLayer && data.labels?.features?.length) labelLayer = renderOfflineLabels(data.labels.features, boundary).addTo(map);
  if (mode === 'project' && data.roads?.features?.length) {
    const projectBlocks = features.filter(f => f.properties.project?.project === 'Peningkatan Akses Jalan');
    const selectedRoads = roadsInStudy.filter(road => projectBlocks.some(block => turf.booleanIntersects(road, block)));
    roadLayer = L.geoJSON({type:'FeatureCollection',features:selectedRoads}, {style:{color:'#dc2626',weight:4,opacity:.9}}).addTo(map);
  }
  if (mode === 'layout') {
    if (roadsInStudy.length) roadLayer = L.geoJSON({type:'FeatureCollection',features:roadsInStudy}, {style:{color:'#334155',weight:1.4,opacity:.72}, interactive: false}).addTo(map);
    if (existingToggle.checked && data.buildings?.features?.length) buildingLayer = L.geoJSON(data.buildings, {style:{color:'#475569',weight:.7,fillColor:'#94a3b8',fillOpacity:.78},interactive:false}).addTo(map);
  }
  if (features.length) map.fitBounds(resultLayer.getBounds());
  const values = features.reduce((all,f) => { const key = mode === 'project' ? f.properties.project?.project : mode === 'layout' ? f.properties.layout?.category : f.properties.zone; all[key]=(all[key]||0)+1; return all; },{});
  const layoutHint = mode === 'layout' ? `<p class="status">Skenario ${scenarioSelect.options[scenarioSelect.selectedIndex].text}. Klik satu polygon untuk melihat desain tapaknya.</p>` : '';
  
  const batchButtonHtml = mode === 'layout' ? `<button id="batchAiButton" style="margin-top:15px; width:100%; background:#1e293b; color:white; border-radius:6px; padding:10px; cursor:pointer; font-weight:bold; border:none;" type="button">🤖 Proses AI Semua Zona (Otomatis)</button><button id="stopBatchButton" style="display:none; margin-top:10px; width:100%; background:#ef4444; color:white; border-radius:6px; padding:10px; cursor:pointer; font-weight:bold; border:none;" type="button">⏹ Hentikan Proses AI</button>` : '';

  info.innerHTML = `<h2>Hasil analisis</h2><p class="status">${features.length} grid berhasil dianalisis.</p>${layoutHint}${batchButtonHtml}<div style="margin-top:15px;">${Object.entries(values).map(([k,v])=>`<p style="margin:2px 0;"><b>${k}</b>: ${v} grid</p>`).join('')}</div>`;
  
  document.querySelector('#batchAiButton')?.addEventListener('click', processAllAiZones);
  document.querySelector('#stopBatchButton')?.addEventListener('click', () => { window.isBatchProcessing = false; });
  
  legend(mode);
  renderAiHistory();
}

function renderOfflineLabels(features, boundary, limit = 115) {
  const layer = L.layerGroup(), seen = new Set();
  const order = {place:0,facility:1,road:2};
  features.sort((a,b) => (order[a.properties?.kind] ?? 9) - (order[b.properties?.kind] ?? 9)).forEach(feature => {
    const name = offlineFeatureName(feature.properties || {}); const kind = feature.properties?.kind || 'road';
    if (!name || !feature.geometry?.coordinates || seen.has(`${kind}:${name}`)) return;
    try { if (boundary && !turf.booleanPointInPolygon(feature, boundary)) return; } catch { return; }
    seen.add(`${kind}:${name}`);
    if (seen.size > limit) return;
    L.marker([feature.geometry.coordinates[1],feature.geometry.coordinates[0]], {interactive:false,keyboard:false,icon:L.divIcon({className:`offline-label offline-label-${kind}`,html:name,iconSize:null})}).addTo(layer);
  });
  return layer;
}

function mergeWaterFeatures(features) {
  const merged = [];
  features.forEach(feature => {
    let current = feature;
    for (let index = merged.length - 1; index >= 0 && current; index--) {
      try {
        if (!turf.booleanIntersects(merged[index], current)) continue;
        const union = turf.union(turf.featureCollection([merged[index], current]));
        if (union) { merged[index] = union; current = null; }
      } catch {}
    }
    if (current) merged.push(current);
  });
  return merged;
}

function showFocusedLayout(zone, roads = [], waterAreas = []) {
  map.closePopup();
  const cached = aiZoneCache[zoneCacheKey(zone)];
  const hasCurrentBrief = Boolean(cached?.brief && cached?.review && cached.brief.review_key === aiReviewKey(cached.review));
  if (cached?.review) applyAiReview(zone, cached.review, cached.layout);
  if (layoutUseLayer) map.removeLayer(layoutUseLayer);
  if (layoutGuideLayer) map.removeLayer(layoutGuideLayer);
  
  const group = L.featureGroup();
  const frame = L.geoJSON(zone, {style:{color:'#1e293b',weight:2,fill:false,interactive:false,dashArray:'5 5'}});
  const designFeatures = createLayoutUses([zone], roads, waterAreas);
  
  designFeatures.sort((a,b) => {
      const order = { 'land': 1, 'green_area': 2, 'retention': 3, 'plaza': 4, 'building': 5, 'tree': 6 };
      return (order[a.properties.form] || 0) - (order[b.properties.form] || 0);
  });

  const lots = L.geoJSON({type:'FeatureCollection',features:designFeatures}, {
    style: feature => {
      const p = feature.properties;
      if (p.form === 'tree') return {color:'#558b2f',weight:1,fillColor:p.color,fillOpacity:0.9}; 
      if (p.form === 'building') return {color:'#334155',weight:1.2,fillColor:'#ffffff',fillOpacity:1}; 
      if (p.form === 'plaza') return {color:'#94a3b8',weight:1,fillColor:'#cbd5e1',fillOpacity:0.95}; 
      if (p.form === 'retention') return {color:'#38bdf8',weight:1,fillColor:p.color,fillOpacity:0.85}; 
      if (p.form === 'green_area') return {color:'#86efac',weight:1,fillColor:p.color,fillOpacity:0.85}; 
      return {color:'transparent',weight:0,fillColor:p.color,fillOpacity:1}; 
    },
    onEachFeature: (feature, layer) => {
        if (feature.properties.form === 'land' || feature.properties.form === 'tree') {
            if (layer.options) layer.options.interactive = false; 
        } else {
            layer.bindTooltip(feature.properties.use, {sticky:true}).on('click', () => showLayoutElementInfo(feature.properties));
        }
    }
  });
  
  group.addLayer(frame); group.addLayer(lots); group.addTo(map); layoutUseLayer = group;
  try {
      const svgPane = map.getPanes().overlayPane.querySelector('svg');
      if (svgPane) svgPane.style.filter = 'drop-shadow(2px 4px 6px rgba(0,0,0,0.25))';
  } catch(e) {}

  const scenario = zone.properties.scenarios?.[scenarioSelect.value];
  info.innerHTML = `<h2>Desain tapak zona</h2><p class="status">${zone.properties.layout?.category || zone.properties.zone}</p><p><b>${scenario?.name || 'Seimbang'}:</b> ${scenario?.description || 'Penataan mengikuti aset.'}</p><button id="aiZoneButton" class="secondary" type="button">${cached?.review ? 'Tampilkan review zonasi AI tersimpan' : 'Tinjau zonasi dengan AI'}</button><button id="aiLayoutButton" class="secondary" type="button">${hasCurrentBrief ? 'Tampilkan brief desain AI tersimpan' : 'Buat brief desain AI yang terhubung'}</button><div id="aiPlanResult"></div>`;
  document.querySelector('#aiZoneButton')?.addEventListener('click', () => requestAiZoneReview(zone));
  document.querySelector('#aiLayoutButton')?.addEventListener('click', () => requestAiLayout(zone));
}

function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[char]));
}

async function requestAiLayout(zone) {
  const button = document.querySelector('#aiLayoutButton');
  const result = document.querySelector('#aiPlanResult');
  if (!button || !result) return;
  const cacheKey = zoneCacheKey(zone), cached = aiZoneCache[cacheKey];
  if (!cached?.review) {
    result.innerHTML = '<p class="status">Tinjau zonasi dengan AI terlebih dahulu. Brief desain akan memakai zona hasil review tersebut.</p>';
    return;
  }
  const reviewKey = aiReviewKey(cached.review);
  if (cached?.brief && cached.brief.review_key === reviewKey) { renderAiBrief(cached.brief, result); return; }
  button.disabled = true; button.textContent = 'Menyusun brief AI…';
  try {
    const data = await fetch('api/ai-layout.php', {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({zone,scenario:scenarioSelect.value,review:cached.review,important_places:placesInZone(zone),protected_corridors:corridorsInZone(zone),study_context:studyContext(zone)})}).then(json);
    const plan = data.plan;
    plan.review_key = reviewKey;
    applyAiBrief(zone, plan);
    aiZoneCache[cacheKey] = {...(cached || {}), brief:plan, layout:zone.properties.layout, updatedAt:new Date().toISOString(), zoneName:zone.properties.zone}; saveAiCache();
    const roads = (latestData?.roads?.features || []).filter(road => { try { return turf.booleanIntersects(road, latestData.boundary); } catch { return false; } });
    const water = mergeWaterFeatures((latestData?.water?.features || []).map(waterToArea).filter(Boolean));
    showFocusedLayout(zone, roads, water);
    renderAiBrief(plan, document.querySelector('#aiPlanResult')); renderAiHistory();
  } catch (error) {
    result.innerHTML = `<p class="status">${escapeHtml(error.message)}</p>`;
  } finally { button.disabled = false; button.textContent = 'Buat ulang brief desain AI'; }
}

function aiReviewKey(review) {
  return `design-v2|${review?.recommended_zone || ''}|${review?.reason || ''}|${(review?.protected_assets || []).join('|')}`;
}

function renderAiBrief(plan, target) {
  const structure = plan.site_structure || {};
  target.innerHTML = `<div class="ai-plan"><h3>${escapeHtml(plan.title)}</h3><p>${escapeHtml(plan.summary)}</p><h4>Struktur tapak</h4><p><b>Pola massa:</b> ${escapeHtml(structure.building_pattern || '-')}<br><b>Massa utama:</b> ${escapeHtml(structure.main_mass_position || '-')}<br><b>Ruang terbuka:</b> ${escapeHtml(structure.open_space_position || '-')}<br><b>Jalur pejalan kaki:</b> ${escapeHtml(structure.pedestrian_network || '-')}</p><h4>Program ruang</h4><ul>${plan.program.map(item => `<li><b>${escapeHtml(item.name)}</b> — ${Number(item.share_area).toFixed(1)}%<br><small>${escapeHtml(item.purpose)} · ${escapeHtml(item.building_height)}</small></li>`).join('')}</ul><h4>Sirkulasi & air</h4><p>${plan.circulation.map(escapeHtml).join(' · ') || '-'}<br>${escapeHtml(plan.water_strategy)}</p><h4>Aset eksisting</h4><p>${escapeHtml(plan.existing_asset_strategy)}</p><h4>Tahapan</h4><ol>${plan.implementation_steps.map(step => `<li>${escapeHtml(step)}</li>`).join('')}</ol></div>`;
}

function placesInZone(zone) {
  const labels = [...(latestData?.labels?.features || []), ...(sourceSelect.value === 'offline' ? offlineLabelFeatures : [])];
  const seen = new Set();
  return labels.filter(feature => {
    try { return turf.booleanPointInPolygon(feature, zone); } catch { return false; }
  }).map(feature => ({name:offlineFeatureName(feature.properties || {}),kind:feature.properties?.kind || 'place'})).filter(place => {
    const key = `${place.kind}:${place.name}`.toLowerCase(); if (!place.name || seen.has(key)) return false; seen.add(key); return true;
  }).slice(0, 20);
}

function corridorsInZone(zone) {
  return (latestData?.roads?.features || []).filter(road => {
    try { return turf.booleanIntersects(road, zone); } catch { return false; }
  }).slice(0, 20).map(road => ({
    name:offlineFeatureName(road.properties || {}) || 'Jalan tanpa nama',
    highway:road.properties?.highway || 'road',
  }));
}

// GANTI fungsi studyContext() di app.js dengan versi ini:
// (tambahan: neighboring_zones — daftar zona yang SECARA GEOMETRIS bersinggungan
// langsung dengan zona yang sedang di-review, bukan cuma statistik agregat)

function studyContext(selectedZone) {
  const summary = {};
  const reviewed = [];
  const neighbors = [];

  (latestData?.feature_collection?.features || []).forEach(feature => {
    const name = feature.properties?.zone || 'Belum ditentukan';
    const entry = summary[name] || (summary[name] = {zone:name, blocks:0, area_m2:0, public_buildings:0});
    entry.blocks += 1;
    try { entry.area_m2 += Math.round(turf.area(feature)); } catch {}
    entry.public_buildings += Number(feature.properties?.existing?.publicBuildingCount || 0);

    if (feature !== selectedZone && feature.properties?.ai_review) {
      reviewed.push({zone:feature.properties.ai_review.recommended_zone, reason:feature.properties.ai_review.reason || '', protected_assets:feature.properties.ai_review.protected_assets || []});
    }

    // BARU: cek apakah block ini benar-benar bersebelahan (bertetangga langsung)
    // dengan zona yang sedang di-review, pakai buffer kecil (5m) untuk toleransi celah jalan tipis.
    if (feature !== selectedZone) {
      try {
        const buffered = turf.buffer(selectedZone, 5, { units: 'meters' });
        if (turf.booleanIntersects(buffered, feature)) {
          neighbors.push({
            zone: feature.properties?.zone || 'Belum ditentukan',
            layout_category: feature.properties?.layout?.category || null,
            recommended_zone: feature.properties?.ai_review?.recommended_zone || null,
            dominant_use: feature.properties?.existing?.dominantExistingUse || 'unknown',
            building_count: Number(feature.properties?.existing?.buildingCount || 0)
          });
        }
      } catch {}
    }
  });

  return {
    area_program: Object.values(summary).sort((a,b) => b.area_m2 - a.area_m2).slice(0,10),
    confirmed_reviews: reviewed.slice(0,16),
    neighboring_zones: neighbors.slice(0, 12), // BARU
    planning_principle: 'Setiap zona harus saling melengkapi dalam satu area studi; jangan mengulang fungsi dominan bila kebutuhan tersebut sudah dipenuhi blok lain. Pertimbangkan neighboring_zones untuk transisi fungsi yang logis (misal: jangan taruh industri langsung menempel permukiman padat tanpa buffer).'
  };
}

async function requestAiZoneReview(zone) {
  const button = document.querySelector('#aiZoneButton');
  const result = document.querySelector('#aiPlanResult');
  if (!button || !result) return;
  const cacheKey = zoneCacheKey(zone), cached = aiZoneCache[cacheKey];
  if (cached?.review) { applyAiReview(zone, cached.review, cached.layout); showAiReview(cached.review, result); return; }
  button.disabled = true; button.textContent = 'AI sedang meninjau aset…';
  try {
    const data = await fetch('api/ai-zone-review.php', {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({zone,scenario:scenarioSelect.value,important_places:placesInZone(zone),protected_corridors:corridorsInZone(zone),study_context:studyContext(zone)})}).then(json);
    const review = data.review;
    applyAiReview(zone, review, data.layout);
    const nextCache = {...(cached || {}), review, layout:data.layout, updatedAt:new Date().toISOString(), zoneName:review.recommended_zone};
    delete nextCache.brief;
    aiZoneCache[cacheKey] = nextCache; saveAiCache(); renderAiHistory();
    resultLayer?.eachLayer(layer => {
      if (layer.feature !== zone) return;
      layer.setStyle({fillColor: layoutColors[data.layout?.category] || zoneColors[review.recommended_zone] || '#64748b'});
    });
    const selectedRoads = (latestData?.roads?.features || []).filter(road => { try { return turf.booleanIntersects(road, latestData.boundary); } catch { return false; } });
    const selectedWater = mergeWaterFeatures((latestData?.water?.features || []).map(waterToArea).filter(Boolean));
    showFocusedLayout(zone, selectedRoads, selectedWater);
    const selectedResult = document.querySelector('#aiPlanResult');
    if (selectedResult) showAiReview(review, selectedResult);
  } catch (error) { result.innerHTML = `<p class="status">${escapeHtml(error.message)}</p>`; }
  finally { button.disabled = false; button.textContent = 'Tinjau ulang zonasi dengan AI'; }
}

function applyAiReview(zone, review, layout) {
  zone.properties.base_zone = review.base_zone; zone.properties.zone = review.recommended_zone; zone.properties.layout = layout || zone.properties.layout; zone.properties.ai_review = review;
}

function applyAiBrief(zone, brief) {
  const layout = zone.properties.layout || (zone.properties.layout = {});
  layout.aiProgram = (brief.program || []).map(item => ({
    use:item.name, key:aiProgramKey(item.name, zone.properties.zone), share:Number(item.share_area) || 0,
    note:`${item.purpose} Ketinggian: ${item.building_height}.`, floors: parseInt(item.building_height) || null
  })).filter(item => item.share > 0);
  layout.reason = brief.summary || layout.reason;
  layout.aiTitle = brief.title || 'Desain AI';
  layout.aiBuildingPattern = brief.site_structure?.building_pattern || 'edge_active';
  layout.aiBuildings = brief.buildings_detail || null;
}

function aiProgramKey(name, zoneName) {
  const text = String(name || '').toLowerCase();
  if (/kolam|retensi|bioswale|resapan|drainase/.test(text)) return 'retention';
  if (/taman|rth|hijau|buffer|vegetasi|lapangan/.test(text)) return 'green';
  if (/jalan|akses|trotoar|pedestrian|parkir|sirkulasi|drop.?off/.test(text)) return 'circulation';
  if (/gudang|produksi|logistik|industri/.test(text)) return 'industrial';
  if (/sekolah|masjid|klinik|rumah sakit|fasilitas|layanan|pasar|stasiun/.test(text)) return 'facility';
  if (/toko|ruko|komersial|podium|kantor|jasa/.test(text)) return 'commerce';
  if (zoneName === 'Industri & Logistik') return 'industrial';
  if (zoneName === 'Komersial & Mixed-use') return 'commerce';
  if (zoneName === 'Fasilitas Publik') return 'facility';
  if (zoneName === 'RTH & Retensi Air') return 'green';
  return 'building';
}

function showAiReview(review, target) {
  target.innerHTML = `<div class="ai-plan"><h3>Review zonasi AI</h3><p><b>${escapeHtml(review.base_zone)}</b> → <b>${escapeHtml(review.recommended_zone)}</b></p><p>${escapeHtml(review.reason)}</p><p><b>Aset yang dipertahankan:</b> ${review.protected_assets.map(escapeHtml).join(', ') || 'Tidak ada aset bernama yang terdeteksi.'}</p><p><b>Aturan pengembangan:</b> ${escapeHtml(review.development_rule)}</p></div>`;
}

function zoneCacheKey(zone) {
  const originalAHPZone = zone.properties.base_zone || zone.properties.zone || '';
  const input = JSON.stringify(zone.geometry || {}) + originalAHPZone; 
  
  let hash = 2166136261;
  for (let index = 0; index < input.length; index++) { 
      hash ^= input.charCodeAt(index); 
      hash = Math.imul(hash, 16777619); 
  }
  return `z${(hash >>> 0).toString(36)}`;
}

function saveAiCache() {
  const entries = Object.entries(aiZoneCache).sort((a,b) => String(b[1].updatedAt || '').localeCompare(String(a[1].updatedAt || ''))).slice(0,80);
  aiZoneCache = Object.fromEntries(entries); localStorage.setItem(aiCacheStorageKey, JSON.stringify(aiZoneCache));
}

function renderAiHistory() {
  const holder = document.querySelector('#aiHistory'); if (!holder) return;
  const entries = Object.entries(aiZoneCache).sort((a,b) => String(b[1].updatedAt || '').localeCompare(String(a[1].updatedAt || ''))).slice(0,12);
  if (!entries.length) { holder.innerHTML = '<h2>Riwayat AI</h2><p class="map-note">Belum ada review atau brief AI untuk zona ini.</p>'; return; }
  holder.innerHTML = `<h2>Riwayat AI</h2><button id="clearAiHistoryButton" class="secondary history-clear" type="button">Hapus riwayat AI</button>${entries.map(([key,entry]) => `<button class="history-item" type="button" data-ai-zone="${key}">${escapeHtml(entry.zoneName || entry.review?.recommended_zone || 'Zona')}<small>${entry.review ? 'Review zonasi' : ''}${entry.review && entry.brief ? ' · ' : ''}${entry.brief ? 'Brief desain' : ''}</small></button>`).join('')}`;
  holder.querySelectorAll('[data-ai-zone]').forEach(button => button.addEventListener('click', () => openAiHistory(button.dataset.aiZone)));
  holder.querySelector('#clearAiHistoryButton')?.addEventListener('click', () => {
    if (confirm('Hapus seluruh riwayat review dan brief AI untuk area studi ini?')) clearAiHistory();
  });
}

function clearAiHistory() {
  aiZoneCache = {};
  localStorage.removeItem(aiCacheStorageKey);
  renderAiHistory();
  const result = document.querySelector('#aiPlanResult');
  if (result) result.innerHTML = '';
}

function openAiHistory(cacheKey) {
  const zone = (latestData?.feature_collection?.features || []).find(feature => zoneCacheKey(feature) === cacheKey);
  const entry = aiZoneCache[cacheKey]; if (!zone || !entry) return;
  if (entry.review) applyAiReview(zone, entry.review, entry.layout);
  if (entry.brief) applyAiBrief(zone, entry.brief);
  const roads = (latestData?.roads?.features || []).filter(road => { try { return turf.booleanIntersects(road, latestData.boundary); } catch { return false; } });
  const water = mergeWaterFeatures((latestData?.water?.features || []).map(waterToArea).filter(Boolean));
  showFocusedLayout(zone, roads, water);
  const result = document.querySelector('#aiPlanResult');
  if (result && entry.review) showAiReview(entry.review, result);
  if (result && entry.brief) { const briefBox = document.createElement('div'); renderAiBrief(entry.brief, briefBox); result.append(...briefBox.childNodes); }
}

function createAccessRoads(zone, designFeatures, roads, waterAreas = []) {
  const access = [];
  const destinations = designFeatures.filter(feature => ['building','plaza'].includes(feature.properties.form)).slice(0, 10);
  const candidates = roads.filter(road => { try { return turf.booleanIntersects(zone, road); } catch { return false; } });
  
  const roadPool = candidates.length > 0 ? candidates : roads;

  destinations.forEach(feature => {
    const center = turf.centroid(feature);
    let nearest = null;
    roadPool.forEach(road => {
      try {
        const point = turf.nearestPointOnLine(road, center, {units:'meters'});
        const distance = turf.distance(center, point, {units:'meters'});
        if (!nearest || distance < nearest.distance) nearest = {point, distance};
      } catch {}
    });
    
    if (nearest && nearest.distance <= 450) {
      const line = turf.lineString([center.geometry.coordinates, nearest.point.geometry.coordinates], {type: 'Akses Utama'});
      access.push(line);
    }
  });
  return access;
}

let massingMap = null;

function openMassing3D() {
  if (!latestData?.feature_collection?.features?.length) return alert('Jalankan analisis terlebih dahulu.');
  const panel = document.querySelector('#map3dPanel'); panel.classList.remove('hidden');
  if (massingMap) { massingMap.remove(); massingMap = null; }
  const boundary = latestData.boundary;
  const center = turf.centroid(boundary).geometry.coordinates;
  const source = sourceSelect.value;
  const style = source === 'offline' ? offlineStyle() : {version:8,sources:{osm:{type:'raster',tiles:['https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png'],tileSize:256,attribution:'© OpenStreetMap contributors'}},layers:[{id:'osm',type:'raster',source:'osm'}]};
  
  massingMap = new maplibregl.Map({container:'map3d',style,center,zoom:15,pitch:58,bearing:-22,antialias:true});
  massingMap.addControl(new maplibregl.NavigationControl());
  
  massingMap.on('load', () => {
    const roads = latestData.roads?.features || [];
    const water = mergeWaterFeatures((latestData.water?.features || []).map(waterToArea).filter(Boolean));
    const blocks = latestData.clipped_features || latestData.feature_collection.features;
    
    blocks.forEach(b => {
        const cached = aiZoneCache[zoneCacheKey(b)];
        if (cached?.review) applyAiReview(b, cached.review, cached.layout);
        if (cached?.brief) applyAiBrief(b, cached.brief);
    });

    const layout = createLayoutUses(blocks, roads, water);
    
    let existingRaw = latestData.buildings?.features || [];
    if (!existingToggle.checked) {
        existingRaw = [];
    } else {
        const aiDesignedBlocks = blocks.filter(b => b.properties.layout?.aiProgram);
        if (aiDesignedBlocks.length > 0) {
            existingRaw = existingRaw.filter(bldg => {
                try {
                    const pt = turf.centroid(bldg);
                    for (const block of aiDesignedBlocks) {
                        if (turf.booleanPointInPolygon(pt, block) || turf.booleanIntersects(bldg, block)) return false; 
                    }
                } catch(e) {}
                return true;
            });
        }
    }
    
    const existing = existingRaw.map(feature => ({...feature,properties:{...feature.properties,color:'#cbd5e1',height:existingHeight(feature),base:0}}));
    
    const ground = layout.filter(f => f.properties.form === 'land').map(f => ({...f,properties:{...f.properties,height:0.1,base:0}}));
    const retention = layout.filter(f => f.properties.form === 'retention').map(f => ({...f,properties:{...f.properties,height:0.2,base:0.1}}));
    const greenAreas = layout.filter(f => f.properties.form === 'green_area').map(f => ({...f,properties:{...f.properties,height:0.3,base:0.1}}));
    const plazas = layout.filter(f => f.properties.form === 'plaza').map(f => ({...f,properties:{...f.properties,height:0.25,base:0.1}}));
    
    const trees = layout.filter(f => f.properties.form === 'tree').map(f => ({...f,properties:{...f.properties,height: 4 + Math.random()*4, base:0.3}}));
    const buildings = layout.filter(f => f.properties.form === 'building').map(f => ({...f,properties:{...f.properties,height:massingHeight(f),base:0.3}}));
    
    massingMap.addSource('zone-ground',{type:'geojson',data:{type:'FeatureCollection',features:ground}});
    massingMap.addLayer({id:'zone-ground',type:'fill-extrusion',source:'zone-ground',paint:{'fill-extrusion-color':['get','color'],'fill-extrusion-height':['get','height'],'fill-extrusion-base':['get','base'],'fill-extrusion-opacity':.40}});
    
    massingMap.addSource('zone-retention',{type:'geojson',data:{type:'FeatureCollection',features:retention}});
    massingMap.addLayer({id:'zone-retention',type:'fill-extrusion',source:'zone-retention',paint:{'fill-extrusion-color':['get','color'],'fill-extrusion-height':['get','height'],'fill-extrusion-base':['get','base'],'fill-extrusion-opacity':.75}});
    
    massingMap.addSource('zone-green',{type:'geojson',data:{type:'FeatureCollection',features:greenAreas}});
    massingMap.addLayer({id:'zone-green',type:'fill-extrusion',source:'zone-green',paint:{'fill-extrusion-color':['get','color'],'fill-extrusion-height':['get','height'],'fill-extrusion-base':['get','base'],'fill-extrusion-opacity':.85}});
    
    massingMap.addSource('zone-plaza',{type:'geojson',data:{type:'FeatureCollection',features:plazas}});
    massingMap.addLayer({id:'zone-plaza',type:'fill-extrusion',source:'zone-plaza',paint:{'fill-extrusion-color':['get','color'],'fill-extrusion-height':['get','height'],'fill-extrusion-base':['get','base'],'fill-extrusion-opacity':.90}});
    
    massingMap.addSource('existing-buildings',{type:'geojson',data:{type:'FeatureCollection',features:existing}});
    massingMap.addLayer({id:'existing-buildings',type:'fill-extrusion',source:'existing-buildings',paint:{'fill-extrusion-color':['get','color'],'fill-extrusion-height':['get','height'],'fill-extrusion-base':['get','base'],'fill-extrusion-opacity':.92}});
    
    massingMap.addSource('zone-buildings',{type:'geojson',data:{type:'FeatureCollection',features:buildings}});
    massingMap.addLayer({id:'zone-buildings',type:'fill-extrusion',source:'zone-buildings',paint:{'fill-extrusion-color':['get','color'],'fill-extrusion-height':['get','height'],'fill-extrusion-base':['get','base'],'fill-extrusion-opacity':.95}});
    
    massingMap.addSource('zone-tree',{type:'geojson',data:{type:'FeatureCollection',features:trees}});
    massingMap.addLayer({id:'zone-tree',type:'fill-extrusion',source:'zone-tree',paint:{'fill-extrusion-color':['get','color'],'fill-extrusion-height':['get','height'],'fill-extrusion-base':['get','base'],'fill-extrusion-opacity':0.95}});
    
    massingMap.addSource('zone-road',{type:'geojson',data:{type:'FeatureCollection',features:roads}});
    massingMap.addLayer({id:'zone-road',type:'line',source:'zone-road',paint:{'line-color':'#f8fafc','line-width':2.8,'line-opacity':.95}});
    
    massingMap.addSource('zone-water',{type:'geojson',data:{type:'FeatureCollection',features:water}});
    massingMap.addLayer({id:'zone-water',type:'fill',source:'zone-water',paint:{'fill-color':'#38bdf8','fill-opacity':.45}});
    
    massingMap.on('click','zone-buildings', event => { const p=event.features?.[0]?.properties; if(p)new maplibregl.Popup().setLngLat(event.lngLat).setHTML(`<b>${p.use}</b><br>${p.parent}<br>${p.note}`).addTo(massingMap); });
  });
}

function massingHeight(feature) {
  if (feature.properties.floors) return Math.max(4, feature.properties.floors * 3.8); 
  
  const key = feature.properties.key; const category = feature.properties.parent || '';
  if (key === 'industrial') return 14;
  if (key === 'commerce') return category.includes('High-rise') ? 58 : 24;
  if (key === 'facility') return 20;
  if (category.includes('Vertikal')) return 42;
  return 10;
}

function existingHeight(feature) {
  const levels = Number(feature.properties?.['building:levels'] || feature.properties?.levels || 0);
  return levels > 0 ? Math.min(90, Math.max(5, levels * 3.5)) : 8;
}

function layoutProgram(layout = {}) {
  if (Array.isArray(layout.aiProgram) && layout.aiProgram.length >= 2) return layout.aiProgram;
  const category = layout.category || '';
  if (category.includes('Kereta Api')) return [{use:'Bangunan stasiun / aset rel',key:'rail',share:45,note:'Aset transportasi dipertahankan.'},{use:'Plaza dan parkir resapan',key:'retention',share:20,note:'Menampung limpasan tanpa mengganggu rel.'},{use:'Akses stasiun',key:'circulation',share:20,note:'Drop-off dan jalur servis.'},{use:'Buffer hijau',key:'green',share:15,note:'Bioswale dan peneduh sisi koridor.'}];
  if (category.includes('Fasilitas Publik Eksisting')) return [{use:'Bangunan sekolah / layanan eksisting',key:'facility',share:55,note:'Bangunan utama dipertahankan; hanya akses dan halaman yang ditata.'},{use:'Halaman resapan / drop-off',key:'retention',share:15,note:'Bioswale dan perkerasan berpori pada halaman, bukan di atas bangunan.'},{use:'Lapangan / taman peneduh',key:'green',share:15,note:'Lapangan kegiatan, pohon peneduh, dan ruang tunggu.'},{use:'Akses aman pejalan kaki',key:'circulation',share:15,note:'Trotoar, akses pemadam, dan jalur servis.'}];
  if (category.includes('RTH') || category.includes('Sempadan')) return [{use:'Kolam retensi',key:'retention',share:45,note:'Tampungan limpasan.'},{use:'RTH aktif',key:'green',share:35,note:'Vegetasi dan ruang publik.'},{use:'Jalur inspeksi',key:'circulation',share:20,note:'Akses darurat dan pemeliharaan.'}];
  if (category.includes('Industri')) return [{use:'Gudang / produksi 1-4 lantai',key:'industrial',share:55,note:'Kegiatan industri dan logistik.'},{use:'Sirkulasi truk',key:'circulation',share:25,note:'Akses logistik terpisah.'},{use:'Buffer hijau',key:'green',share:20,note:'Pemisah terhadap area sekitar.'}];
  if (category.includes('Komersial') || category.includes('Mixed-use')) return [{use:'Ruko / podium komersial 2-5 lantai',key:'commerce',share:45,note:'Toko, jasa, dan ruang aktif tepi jalan.'},{use:'Kantor atau hunian di atas podium',key:'building',share:20,note:'Bangunan campuran.'},{use:'RTH / plaza',key:'green',share:15,note:'Ruang terbuka untuk pengguna.'},{use:'Pedestrian dan parkir',key:'circulation',share:20,note:'Sirkulasi internal.'}];
  if (category.includes('Fasilitas Publik')) return [{use:'Bangunan fasilitas publik 2-6 lantai',key:'facility',share:60,note:'Sekolah, puskesmas, layanan warga, atau fasilitas publik yang dipertahankan/dikembangkan.'},{use:'Plaza berpori dan halaman resapan',key:'retention',share:10,note:'Halaman terbuka untuk resapan, bukan kolam retensi besar.'},{use:'RTH dan lapangan kegiatan',key:'green',share:20,note:'Peneduh, lapangan, serta ruang publik.'},{use:'Akses / drop-off',key:'circulation',share:10,note:'Sirkulasi layanan dan akses darurat.'}];
  if (category.includes('Vertikal')) return [{use:'Tower hunian / rusun 8-15 lantai',key:'building',share:45,note:'Tower/rusun berorientasi ruang terbuka.'},{use:'Fasilitas warga',key:'facility',share:15,note:'Fasilitas harian.'},{use:'Taman komunal',key:'green',share:20,note:'Ruang terbuka bersama.'},{use:'Jalan loop / drop-off',key:'circulation',share:20,note:'Akses darurat dan servis.'}];
  return [{use:'Rumah / bangunan eksisting 1-3 lantai',key:'building',share:60,note:'Bangunan dipertahankan dan ditata.'},{use:'RTH lingkungan',key:'green',share:20,note:'Taman serta resapan setempat.'},{use:'Jalan dan drainase',key:'circulation',share:20,note:'Akses dan utilitas lingkungan.'}];
}

function moduleRectangle(center, widthM, heightM) {
  const [lon, lat] = center;
  const [x1, y1] = offsetLonLat(lon, lat, -widthM / 2, -heightM / 2);
  const [x2, y2] = offsetLonLat(lon, lat, widthM / 2, heightM / 2);
  return turf.polygon([[[x1, y1], [x2, y1], [x2, y2], [x1, y2], [x1, y1]]]);
}

function metersPerDegreeLon(atLat) { return 111320 * Math.cos(atLat * Math.PI / 180); }
const METERS_PER_DEGREE_LAT = 110540;

function offsetLonLat(lon, lat, dxMeters, dyMeters) {
  return [lon + dxMeters / metersPerDegreeLon(lat), lat + dyMeters / METERS_PER_DEGREE_LAT];
}

function sliceGeometry(parcel, items) {
  if (!parcel) return [];
  let targetParcel = parcel;
  try {
    let fixed = turf.buffer(parcel, 0, {units: 'meters'});
    if (fixed && turf.area(fixed) > 10) targetParcel = fixed;
  } catch(e){}

  if (items.length <= 1) return [{geometry: targetParcel, item: items[0]}];
  const shareTotal = items.reduce((sum, item) => sum + Math.max(0, item.share), 0) || 100;
  const [west, south, east, north] = turf.bbox(targetParcel);
  const horizontal = (east - west) >= (north - south);
  let cursor = horizontal ? west : south;
  const totalDist = horizontal ? (east - west) : (north - south);

  return items.map((item, index) => {
    const fraction = (Math.max(0, item.share) / shareTotal) || 0.1;
    const end = index === items.length - 1 ? (horizontal ? east : north) : cursor + (totalDist * fraction);
    const box = horizontal
      ? turf.polygon([[[cursor,south],[end,south],[end,north],[cursor,north],[cursor,south]]])
      : turf.polygon([[[west,cursor],[east,cursor],[east,end],[west,end],[west,cursor]]]);
    cursor = end;
    
    try { 
        let clipped = intersectPolygons(targetParcel, box);
        if (clipped) {
            let largest = getLargestPolygon(clipped);
            if (largest) return {geometry: largest.geometry || largest, item};
        }
    } catch(e) {}
    return {geometry: box, item};
  }).filter(Boolean);
}

function recursiveSplit(poly, maxArea) {
    if (!poly) return [];
    let area;
    try { area = turf.area(poly); } catch(e) { return []; }
    if (area <= maxArea) return [poly];
    
    let bbox;
    try { bbox = turf.bbox(poly); } catch(e) { return []; }
    
    const w = turf.distance([bbox[0], bbox[1]], [bbox[2], bbox[1]], {units: 'meters'});
    const h = turf.distance([bbox[0], bbox[1]], [bbox[0], bbox[3]], {units: 'meters'});
    
    const midX = (bbox[0] + bbox[2]) / 2;
    const midY = (bbox[1] + bbox[3]) / 2;
    
    let b1, b2;
    if (w > h) {
        b1 = turf.polygon([[[bbox[0], bbox[1]], [midX, bbox[1]], [midX, bbox[3]], [bbox[0], bbox[3]], [bbox[0], bbox[1]]]]);
        b2 = turf.polygon([[[midX, bbox[1]], [bbox[2], bbox[1]], [bbox[2], bbox[3]], [midX, bbox[3]], [midX, bbox[1]]]]);
    } else {
        b1 = turf.polygon([[[bbox[0], bbox[1]], [bbox[2], bbox[1]], [bbox[2], midY], [bbox[0], midY], [bbox[0], bbox[1]]]]);
        b2 = turf.polygon([[[bbox[0], midY], [bbox[2], midY], [bbox[2], bbox[3]], [bbox[0], bbox[3]], [bbox[0], midY]]]);
    }
    
    let res = [];
    try { 
        const p1 = intersectPolygons(poly, b1); 
        if (p1 && turf.area(p1) > 20) res.push(...recursiveSplit(p1, maxArea)); 
    } catch(e){}
    try { 
        const p2 = intersectPolygons(poly, b2); 
        if (p2 && turf.area(p2) > 20) res.push(...recursiveSplit(p2, maxArea)); 
    } catch(e){}
    
    return res.length > 0 ? res : [poly];
}

function applySetback(poly, distanceMeters, fallbackScale) {
    try {
        let buf = turf.buffer(poly, -distanceMeters, {units: 'meters'});
        if (buf && turf.area(buf) > 20) return buf;
    } catch(e) {}
    try {
        return turf.transformScale(poly, fallbackScale, {origin: 'centroid'});
    } catch(e) {
        return poly;
    }
}

function scatterTrees(parcel, parent) {
  const trees = [];
  try {
    const area = turf.area(parcel);
    if (area < 20) return [];
    
    const grid = turf.pointGrid(turf.bbox(parcel), 12, {units: 'meters', mask: parcel});
    if (grid && grid.features) {
        grid.features.forEach(pt => {
            const coord = pt.geometry.coordinates;
            const str = JSON.stringify(coord);
            const rand = seededRandom(str);
            
            if (rand > 0.45) { 
                const treeRadius = 2 + (rand * 2.5);
                trees.push({
                  ...turf.circle(pt, treeRadius, {units: 'meters', steps: 8}),
                  properties: { use: 'Pohon', key: 'green', color: '#8bc34a', form: 'tree', note: 'Vegetasi Peneduh', parent }
                });
            }
        });
    }
  } catch(e) {}
  return trees;
}

function pushBuildingSafe(uses, geometryFeature, propsBase) {
    const geom = geometryFeature.geometry || geometryFeature;
    if (!geom) return false;
    const candidate = { type: 'Feature', geometry: geom };
    const overlaps = uses.some(u => {
        if (u.properties.form !== 'building') return false;
        if (u.properties.parent !== propsBase.parent) return false;
        try { return turf.booleanIntersects(candidate, u); } catch { return false; }
    });
    if (overlaps) return false;
    uses.push({ ...candidate, properties: propsBase });
    return true;
}

// ============================================================================
// FIX LAYOUT: PERBAIKAN AKURASI KLASTER, GEDUNG AI, & FALLBACK ANTI-LEMBAP
// ============================================================================
function createLayoutUses(zones, roads = [], waterAreas = []) {
  const uses = [];
  
  zones.forEach(zone => {
    try { 
      const layout = zone.properties.layout || {};
      const program = (Array.isArray(layout.aiProgram) && layout.aiProgram.length > 0) 
        ? layout.aiProgram : layoutProgram(layout);

      let land = zone;
      
      const safeIntersects = (f1, f2) => {
          try { return turf.booleanIntersects(f1, f2); } 
          catch { return intersectPolygons(f1, f2) !== null; }
      };

      const masks = [
        ...waterAreas.filter(area => safeIntersects(zone, area)),
        ...roads.filter(road => safeIntersects(road, zone))
                .map(road => { try { return turf.buffer(road, roadExclusionWidth(road), {units:'meters'}); } catch { return null; } })
      ].filter(Boolean);

      masks.slice(0,120).forEach(mask => {
        try { 
            const cut = differencePolygons(land, mask); 
            if (cut && turf.area(cut) > 10) land = cut; 
        } catch {}
      });

      if (!land) return; 

      // PERBAIKAN: KONDISIONAL SIMPLIFY HANYA PADA LAHAN KAWASAN RAKSASA (> 30.000 m2)
      // Mencegah kerusakan vertek dan error silent pada lahan kecil/sempit
      try { 
        if (turf.area(land) > 30000) {
          land = turf.simplify(land, { tolerance: 0.00001, highQuality: true }); 
        }
        let cleanedLand = turf.cleanCoords(land);
        if (cleanedLand && turf.area(cleanedLand) > 10) land = cleanedLand;
      } catch {}

      let parcels = [];
      try {
          parcels = turf.flatten(land).features.filter(parcel => {
              try { return turf.area(parcel) > 250; } catch { return false; }
          }).sort((a,b) => turf.area(b) - turf.area(a));
      } catch(e) {
          if (land.geometry) parcels = [land]; 
      }

      const parent = layout.aiTitle || layout.category || zone.properties.zone || 'Kawasan';

      parcels.forEach((parcel, parcelIndex) => {
        uses.push({ type: 'Feature', geometry: parcel.geometry, properties: { use: 'Lahan Dasar', key: 'base_land', color: '#eef3d8', form: 'land', note: '', parent } });

        let activeLand = parcel;

        // 1. BUAT JALAN POROS UTAMA KAWASAN (Spine Road)
        if (roads.length > 0 && turf.area(parcel) > 4000) {
            let centroid = turf.centroid(parcel).geometry.coordinates;
            let nearestP = null;
            let minDist = Infinity;
            
            roads.forEach(r => {
                try {
                    let p = turf.nearestPointOnLine(r, turf.point(centroid));
                    let d = turf.distance(turf.point(centroid), p, {units: 'meters'});
                    if(d < minDist && d > 5) { minDist = d; nearestP = p.geometry.coordinates; }
                } catch(e){}
            });
            
            if (nearestP && minDist < 300) {
                let dx = centroid[0] - nearestP[0];
                let dy = centroid[1] - nearestP[1];
                let endP = [centroid[0] + dx * 0.4, centroid[1] + dy * 0.4]; 
                
                try {
                    let accessLine = turf.lineString([nearestP, endP]);
                    let mainRoadPoly = turf.buffer(accessLine, 5, {units: 'meters'}); 
                    let roadClipped = intersectPolygons(mainRoadPoly, activeLand);
                    
                    if (roadClipped) {
                        uses.push({ type: 'Feature', geometry: roadClipped.geometry, properties: { use: 'Jalan Poros Utama', key: 'circulation', color: '#cbd5e1', form: 'plaza', note: 'Akses membelah kawasan.', parent } });
                        let leftover = differencePolygons(activeLand, roadClipped);
                        if (leftover) activeLand = getLargestPolygon(leftover) || activeLand; 
                    }
                } catch(e){}
            }
        }

        // 2. BANGUN GEDUNG IKONIK AI DI DALAM TANAH SISA
        if (layout.aiBuildings && layout.aiBuildings.length > 0 && parcelIndex === 0) {
            let bColors = { 'facility': '#e0f2fe', 'commerce': '#ffedd5', 'industrial': '#f1f5f9', 'building': '#ffffff' };
            let placedCenters = []; 

            layout.aiBuildings.forEach((bldg, bi) => {
                try {
                    if (!activeLand) return;

                    let pieces = [];
                    try { pieces = turf.flatten(activeLand).features.sort((a,b) => turf.area(b) - turf.area(a)); }
                    catch(e) { pieces = [activeLand]; }

                    let targetPiece = pieces[0];
                    if (!targetPiece) return;

                    let center = turf.pointOnFeature(targetPiece).geometry.coordinates;

                    // w, l HARUS dideklarasikan sebelum dipakai di minClearance
                    let w = bldg.width || 20;
                    let l = bldg.length || 30;

                    const minClearance = (Math.max(w, l) / 2) + 5;
                    const tooClose = placedCenters.some(c => {
                        try { return turf.distance(turf.point(c.pos), turf.point(center), {units:'meters'}) < (c.clearance + minClearance); } catch { return false; }
                    });
                    if (tooClose) {
                        const angle = (bi * 137.5) % 360;
                        const dist = 22 + bi * 12;
                        center = offsetLonLat(center[0], center[1], dist * Math.cos(angle * Math.PI/180), dist * Math.sin(angle * Math.PI/180));
                    }

                    let rect = moduleRectangle(center, w, l);
                    let finalShape = intersectPolygons(rect, targetPiece);
                    if (!finalShape) return;

                    const placed = pushBuildingSafe(uses, finalShape, {
                        use: bldg.name, key: bldg.type || 'building', color: bColors[bldg.type] || '#ffffff',
                        form: 'building', note: `Desain AI: ${bldg.floors} Lantai.`, parent, floors: bldg.floors
                    });
                    if (!placed) return; // gagal tempatkan (numpuk gedung lain), skip gedung ini

                    placedCenters.push({ pos: center, clearance: minClearance });

                    let yardBuf = turf.buffer(finalShape, 8, {units: 'meters'});
                    let yard = differencePolygons(intersectPolygons(yardBuf, targetPiece), finalShape);
                    if (yard) uses.push({ type: 'Feature', geometry: yard.geometry, properties: { use: 'Plaza & Parkir ' + bldg.name, key: 'circulation', color: '#cbd5e1', form: 'plaza', note: 'Area sirkulasi gedung.', parent } });

                    const leftover = differencePolygons(activeLand, yardBuf);
                    if (leftover) {
                        activeLand = getLargestPolygon(leftover) || activeLand;
                    } else {
                        console.warn('Gagal subtract activeLand setelah gedung', bldg.name);
                        try {
                            const cleaned = turf.buffer(activeLand, 0, {units:'meters'});
                            const retry = differencePolygons(cleaned, yardBuf);
                            if (retry) activeLand = getLargestPolygon(retry) || activeLand;
                        } catch {}
                    }

                } catch (e) {
                    console.warn('Gagal menempatkan 1 gedung AI:', e);
                }
            });
        }

        if (!activeLand) activeLand = parcel;

        // 3. IRIS SISA TANAH BERDASARKAN PERSENTASE PROGRAM AI
        try {
            let cores = [];
            let supports = { green: 10, retention: 5, circulation: 15 }; 
            
            program.forEach(item => {
                const key = item.key || aiProgramKey(item.use || item.name || '', zone.properties.zone);
                if (['green', 'retention', 'circulation'].includes(key)) {
                    supports[key] = Number(item.share ?? item.share_area ?? 0);
                } else {
                    let floors = item.floors || null;
                    if (!floors && layout.aiBuildings) {
                        const match = layout.aiBuildings.find(b => b.type === key || (item.name && b.name && item.name.toLowerCase().includes(b.name.toLowerCase())));
                        if (match) floors = match.floors;
                    }
                    cores.push({...item, key, floors});
                }
            });
            
            if (cores.length === 0) cores.push({use: 'Bangunan Utama', key: 'building', share: 60, floors: 2});

            let slices = sliceGeometry(activeLand, cores);

            // FALLBACK ANTI-SILENT-FAIL: Jika slicing menghasilkan array kosong,
            // buatkan potongan fallback proporsional agar komponen AI (RTH, Kolam, Gedung) TIDAK HILANG SILENTLY!
            if (!slices || slices.length === 0) {
                slices = cores.map((item) => {
                    const scaleFactor = Math.max(0.3, Math.min(0.9, (item.share / 100) * 1.5));
                    const scaled = turf.transformScale(activeLand, scaleFactor, {origin: 'centroid'});
                    return { geometry: scaled.geometry || scaled, item };
                });
            }

            slices.forEach(({geometry, item}) => {
                const sliceFeat = { type: 'Feature', geometry };
                
                let lotSize = 350; 
                if (item.key === 'commerce' || item.key === 'facility') lotSize = 1200; 
                if (item.key === 'industrial') lotSize = 2500; 
                if (layout.category && layout.category.includes('Vertikal')) lotSize = 2000; 
                
                const superBlocks = recursiveSplit(sliceFeat, lotSize * 5); 
                
                superBlocks.forEach(sb => {
                    const sbShrunk = applySetback(sb, 3.5, 0.85); 
                    
                    try {
                        const road = differencePolygons(sb, sbShrunk);
                        if (road) uses.push({ type: 'Feature', geometry: road.geometry, properties: { use: 'Jalan Lingkungan', key: 'circulation', color: '#cbd5e1', form: 'plaza', note: 'Akses sirkulasi blok.', parent } });
                    } catch(e){}
                    
                    const lots = recursiveSplit(sbShrunk, lotSize);
                    
                    const probGreen = supports.green / 100; 
                    const probWater = supports.retention / 100;
                    
                    lots.forEach((lot) => {
                        try {
                            // DETERMINISTIK SEEDED RANDOM (Permanen Terkunci)
                            const coordStr = JSON.stringify(turf.centroid(lot).geometry.coordinates);
                            const rand = seededRandom(coordStr);
                            
                            if (rand < probWater) {
                                const pond = applySetback(lot, 2, 0.8);
                                uses.push({ type: 'Feature', geometry: pond.geometry, properties: { use: 'Kolam Retensi Mikro', key: 'retention', color: '#7dd3fc', form: 'retention', note: 'Terdistribusi dalam klaster.', parent } });
                                uses.push({ type: 'Feature', geometry: lot.geometry, properties: { use: 'Sabuk Hijau', key: 'green', color: '#c5e1a5', form: 'green_area', note: '', parent } });
                            } else if (rand < probWater + probGreen) {
                                uses.push({ type: 'Feature', geometry: lot.geometry, properties: { use: 'Taman Warga', key: 'green', color: '#c5e1a5', form: 'green_area', note: 'Ruang komunal penunjang.', parent } });
                                scatterTrees(lot, parent).forEach(t => uses.push(t));
                            } else {
                                const bldg = applySetback(lot, 2.5, 0.70); 
                                const placed = pushBuildingSafe(uses, bldg, { use: item.use || item.name, key: item.key, color: '#ffffff', form: 'building', note: item.note || item.purpose, parent, floors: item.floors || (lotSize < 600 ? 2 : 4) });
                                if (placed) {
                                    try {
                                        const yard = differencePolygons(lot, bldg);
                                        if (yard) uses.push({ type: 'Feature', geometry: yard.geometry, properties: { use: 'Pekarangan', key: 'base_land', color: '#eef3d8', form: 'land', note: 'Sempadan bangunan.', parent } });
                                    } catch(e){}
                                } else {
                                    uses.push({ type: 'Feature', geometry: lot.geometry, properties: { use: 'Sabuk Hijau', key: 'green', color: '#c5e1a5', form: 'green_area', note: 'Lot berimpit dengan bangunan lain, dialihkan jadi RTH.', parent } });
                                }
                            }
                        } catch(e) {
                            console.warn('Gagal memproses 1 kavling:', e);
                        }
                    });
                });
            });
        } catch (err) {
            console.warn('Gagal menyusun jalan lingkungan/RTH/retensi untuk 1 zona.', err);
        }
      });
    } catch (err) {
      console.warn("Melewati 1 zona untuk 3D karena error:", err);
    }
  });
  return uses;
}

// ============================================================================

function popup(p) {
  const scoreRows = Object.entries(p.scores).map(([k,v])=>`<dt>${k.replaceAll('_',' ')}</dt><dd>${(v*100).toFixed(1)}%</dd>`).join('');
  const project = p.project || {}; const projectText = project.project ? `<p><b>Usulan:</b> ${project.project}<br><b>Skor proyek:</b> ${(project.score*100).toFixed(1)}%<br>${project.reason}</p>` : '';
  const layout = p.layout || {}; const layoutText = layout.category ? `<p><b>Kategori zonasi:</b> ${p.zone}<br><b>Layout:</b> ${layout.category}<br><b>Ketinggian:</b> ${layout.height}<br><b>Alokasi:</b> ${layout.allocation}<br><b>Pola jalan:</b> ${layout.roadPattern || '-'}<br><b>Bentuk bangunan:</b> ${layout.buildingForm || '-'}<br><b>Ruang terbuka:</b> ${layout.openSpace || '-'}<br><b>Infrastruktur:</b> ${(layout.infrastructure || []).join(', ')}<br>${layout.reason}</p><b>Contoh desain konseptual</b>${designPreview(p.zone, layout.category)}` : '';
  const existing = p.existing || {}; const existingText = existing.buildingCount !== undefined ? `<p><b>Kondisi eksisting:</b> ${existing.buildingCount} bangunan · terbangun ${(Number(existing.builtUpRatio || 0) * 100).toFixed(1)}%<br><b>Fungsi dominan:</b> ${existing.dominantExistingUse || '-'}<br><b>Fasilitas publik terdeteksi:</b> ${existing.publicBuildingCount || 0}</p>` : '';
  const constraints = p.constraints?.restrictions?.length ? `<p><b>Batasan:</b><br>${p.constraints.restrictions.map(item => `• ${item}`).join('<br>')}</p>` : '';
  const baseZoneText = p.base_zone ? `<p><b>Arah AHP:</b> ${p.base_zone}</p>` : '';
  return `<div class="popup"><h3>${p.zone}</h3>${baseZoneText}<p>Skor AHP: <b>${(p.score*100).toFixed(1)}%</b></p>${existingText}${constraints}${layoutText}${projectText}<dl>${scoreRows}</dl></div>`;
}

function showZoneInfo(properties, mode) {
  const layout = properties.layout || {};
  const project = properties.project || {};
  const review = properties.ai_review;
  const zoneText = mode === 'project' ? (project.project || 'Belum ada prioritas proyek') : (properties.zone || '-');
  const score = Number(mode === 'project' ? project.score : properties.score || 0);
  const lines = mode === 'project'
    ? `<p><b>Usulan:</b> ${escapeHtml(project.project || 'Belum ada prioritas')}<br>${escapeHtml(project.reason || '')}</p>`
    : `<p><b>Layout:</b> ${escapeHtml(layout.category || '-')}<br><b>Kondisi:</b> ${escapeHtml(layout.reason || '')}</p><p><b>Bangunan eksisting:</b> ${Number(properties.existing?.buildingCount || 0)} · <b>Fasilitas publik:</b> ${Number(properties.existing?.publicBuildingCount || 0)}</p>${review ? `<p><b>Review AI:</b> ${escapeHtml(review.base_zone)} → ${escapeHtml(review.recommended_zone)}<br>${escapeHtml(review.reason || '')}</p>` : ''}`;
  info.innerHTML = `<h2>Informasi zona</h2><p class="status">${escapeHtml(zoneText)}</p><p>Skor: <b>${(score * 100).toFixed(1)}%</b></p>${lines}<p class="map-note">Pilih tampilan Layout Zona untuk melihat dan mengatur desain tapaknya.</p>`;
}

function showLayoutElementInfo(properties) {
  const result = document.querySelector('#aiPlanResult');
  if (!result) return;
  result.innerHTML = `<div class="ai-plan"><h3>${escapeHtml(properties.use)}</h3><p><b>${escapeHtml(properties.parent)}</b></p><p>${escapeHtml(properties.note)}</p></div>`;
}

function showMapAssetInfo(title, text) {
  const result = document.querySelector('#aiPlanResult');
  if (!result) return;
  result.innerHTML = `<div class="ai-plan"><h3>${escapeHtml(title)}</h3><p>${escapeHtml(text)}</p></div>`;
}

function designPreview(zone, category = '') {
  const type = category.includes('Kereta Api') ? 'transport' : zone === 'Industri & Logistik' ? 'industrial' : zone === 'Fasilitas Publik' ? 'public' : zone === 'RTH & Retensi Air' ? 'green' : zone === 'Komersial & Mixed-use' ? 'mixed' : zone === 'Hunian Menengah / Vertikal' ? 'vertical' : 'housing';
  return `<div class="mini-design ${type}-design"><i class="road"></i><i class="building"></i><i class="building"></i><i class="building"></i><i class="green"></i>${type === 'public' ? '<i class="plaza"></i>' : ''}${type === 'green' || type === 'transport' ? '<i class="water"></i>' : ''}<i class="green"></i></div>`;
}

async function json(response) {
  const raw = await response.text();
  let data;
  try { data = JSON.parse(raw); }
  catch {
    const detail = raw.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
    const endpoint = new URL(response.url).pathname;
    throw Error(`API ${endpoint} mengirim error server: ${detail.slice(0, 900) || 'Respons bukan JSON.'}`);
  }
  if (!response.ok || data.error) throw Error(data.error || 'Permintaan gagal.');
  return data;
}

async function saveStudyArea() {
  if (!studyBoundary) return alert('Gambar polygon area studi terlebih dahulu.');
  try { const data=await fetch('api/study-area.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({boundary:studyBoundary})}).then(json); showStudyBoundary(data.boundary); alert(data.message); }
  catch(error) { alert(error.message); }
}

function clearAnalysisView() {
  map.closePopup();
  [resultLayer, layoutUseLayer, layoutGuideLayer, boundaryLayer, roadLayer, waterLayer, railLayer, buildingLayer, labelLayer].forEach(layer => { if (layer && map.hasLayer(layer)) map.removeLayer(layer); });
  resultLayer = layoutUseLayer = layoutGuideLayer = boundaryLayer = roadLayer = waterLayer = railLayer = buildingLayer = labelLayer = undefined;
  latestData = null;
  if (massingMap) { massingMap.remove(); massingMap = null; }
  document.querySelector('#map3dPanel').classList.add('hidden');
  info.innerHTML = '<h2>Hasil</h2><p>Area studi dan hasil analisis telah dihapus.</p>';
}

async function clearStudyArea() {
  if (!confirm('Hapus area studi yang tersimpan?')) return;
  clearAiHistory();
  try {
    const data=await fetch('api/study-area.php',{method:'DELETE'}).then(json);
    drawnItems.clearLayers(); studyBoundary=null; clearAnalysisView();
    alert(`${data.message} Riwayat review dan brief AI juga dihapus.`);
  }
  catch(error) { alert(error.message); }
}

async function requestAnalysis() {
  if (!studyBoundary) return alert('Gambar dan simpan area studi manual terlebih dahulu.');
  loading.classList.remove('hidden'); document.querySelector('#analyzeButton').disabled = true;
  try {
    const dataSource = sourceSelect.value;
    const network = await fetch('api/road-network.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({boundary:studyBoundary,data_source:dataSource})}).then(json);
    const planningUnits = createPlanningBlocks(network.roads, studyBoundary, network.water);
    if (!planningUnits.features.length) throw Error('Blok perencanaan belum terbentuk. Perbesar area studi agar mencakup jaringan jalan yang lebih lengkap.');
    const data=await fetch('api/analyze.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({grid_size:1000,boundary:studyBoundary,planning_units:planningUnits,data_source:dataSource})}).then(json);
    data.roads = network.roads; data.railways = network.railways; data.water = network.water; data.labels = network.labels || data.labels;
    if (!data.buildings?.features?.length) data.buildings = network.buildings;
    render(data);
  }
  catch(error) { alert(error.message); } finally { loading.classList.add('hidden'); document.querySelector('#analyzeButton').disabled = false; }
}

function createPlanningBlocks(roads, boundary, water = null) {
  const boundaryLine = turf.polygonToLine(boundary);
  const boundaryFeatures = boundaryLine.type === 'FeatureCollection' ? boundaryLine.features : [boundaryLine];
  const linework = turf.featureCollection([...roads.features, ...boundaryFeatures]);
  const rawBlocks = turf.polygonize(linework);
  const waterAreas = (water?.features || []).map(waterToArea).filter(Boolean);
  
  let dryParts = [];
  if (rawBlocks && rawBlocks.features && rawBlocks.features.length > 0) {
      dryParts = rawBlocks.features.map(block => {
        let dry = intersectPolygons(block, boundary);
        waterAreas.forEach(area => { try { if (dry && turf.booleanIntersects(dry, area)) dry = differencePolygons(dry, area); } catch {} });
        return dry ? turf.flatten(dry).features : [];
      }).flat();
  }

  let blocks = dryParts
    .filter(block => { const area=turf.area(block); return area >= 8000 && area <= 1500000; })
    .sort((a,b)=>turf.area(b)-turf.area(a)).slice(0,400);

  if (!blocks.length) {
      console.warn("Polygonize ketat gagal, beralih ke mode fallback...");
      const fallback = createRoadBasedFallback(roads, boundary, waterAreas);
      
      if (fallback && fallback.features && fallback.features.length > 0) {
          blocks = fallback.features;
      } else {
          let wholeBlock = boundary;
          waterAreas.forEach(area => { 
              try { if (wholeBlock && turf.booleanIntersects(wholeBlock, area)) wholeBlock = differencePolygons(wholeBlock, area); } catch {} 
          });
          blocks = wholeBlock ? turf.flatten(wholeBlock).features : [boundary];
      }
  }

  try {
    let remainder = boundary;
    waterAreas.forEach(area => { try { if (remainder && turf.booleanIntersects(remainder, area)) remainder = differencePolygons(remainder, area); } catch {} });
    blocks.forEach(block => { if (remainder) remainder = differencePolygons(remainder, block); });
    const remainderParts = remainder ? turf.flatten(remainder).features.filter(part => turf.area(part) >= 8000) : [];
    return turf.featureCollection([...blocks, ...remainderParts]);
  } catch (error) {
    return turf.featureCollection(blocks);
  }
}

function roadExclusionWidth(road) {
  const type = String(road.properties?.highway || '').toLowerCase();
  if (type === 'motorway') return 35;
  if (type === 'trunk') return 25;
  if (type === 'primary') return 20;
  if (type === 'secondary') return 15;
  if (type === 'tertiary') return 12;
  return 7;
}

function createRoadBasedFallback(roads, boundary, waterAreas) {
  const seeds = [];
  for (const road of roads.features || []) {
    if (!road.geometry || !['LineString','MultiLineString'].includes(road.geometry.type)) continue;
    const point = turf.centroid(road);
    if (!turf.booleanPointInPolygon(point, boundary)) continue;
    if (seeds.some(existing => turf.distance(existing, point, {units:'kilometers'}) < .45)) continue;
    seeds.push(point);
    if (seeds.length >= 70) break;
  }
  if (seeds.length < 3) return turf.featureCollection([boundary]);
  const units = turf.voronoi(turf.featureCollection(seeds), {bbox:turf.bbox(boundary)});
  const blocks = (units?.features || []).map(unit => intersectPolygons(unit, boundary)).filter(Boolean)
    .filter(block => !waterAreas.some(area => turf.booleanPointInPolygon(turf.centroid(block), area)))
    .filter(block => turf.area(block) >= 8000)
    .sort((a,b) => turf.area(b) - turf.area(a)).slice(0,70);
  return turf.featureCollection(blocks.length ? blocks : [boundary]);
}

document.querySelector('#saveAreaButton').addEventListener('click',saveStudyArea);
document.querySelector('#clearAreaButton').addEventListener('click',clearStudyArea);
document.querySelector('#analyzeButton').addEventListener('click',requestAnalysis);
modeSelect.addEventListener('change',()=>latestData && render(latestData));
scenarioSelect.addEventListener('change',()=>latestData && render(latestData));
existingToggle.addEventListener('change',()=>latestData && render(latestData));
document.querySelector('#open3dButton').addEventListener('click',openMassing3D);
document.querySelector('#close3dButton').addEventListener('click',()=>{ if(massingMap){massingMap.remove();massingMap=null;} document.querySelector('#map3dPanel').classList.add('hidden'); });

const sidebarToggle = document.querySelector('#sidebarToggle');
function setSidebarCollapsed(collapsed) {
  document.body.classList.toggle('sidebar-collapsed', collapsed);
  sidebarToggle.textContent = collapsed ? '☰ Buka panel' : '× Tutup panel';
  sidebarToggle.setAttribute('aria-label', collapsed ? 'Buka panel' : 'Tutup panel');
  localStorage.setItem('zonasikota-sidebar-collapsed', collapsed ? '1' : '0');
  setTimeout(() => map.invalidateSize(), 180);
}
sidebarToggle.addEventListener('click', () => setSidebarCollapsed(!document.body.classList.contains('sidebar-collapsed')));
setSidebarCollapsed(localStorage.getItem('zonasikota-sidebar-collapsed') === '1');

sourceSelect.value = localStorage.getItem('zonasikota-map-source') || 'online';
setMapSource(sourceSelect.value);
sourceSelect.addEventListener('change', event => setMapSource(event.target.value));

map.on('zoomend moveend', () => {
  clearTimeout(labelRefreshTimer);
  labelRefreshTimer = setTimeout(refreshOfflineLabels, 120);
});

fetch('api/study-area.php').then(json).then(data=>{if(data.boundary) showStudyBoundary(data.boundary)}).catch(()=>{});
fetch('api/latest-analysis.php').then(json).then(data=>{if(data.run) render(data)}).catch(()=>{});

window.isBatchProcessing = false;

async function processAllAiZones() {
  if (!latestData?.feature_collection?.features?.length) return;
  if (window.isBatchProcessing) return;

  const blocks = latestData.feature_collection.features;
  
  const pendingBlocks = blocks.filter(b => {
    const cached = aiZoneCache[zoneCacheKey(b)];
    return !(cached?.review && cached?.brief);
  });

  if (pendingBlocks.length === 0) return alert('Keren! Semua zona di area studi ini sudah memiliki desain AI yang lengkap.');
  if (!confirm(`Terdapat ${pendingBlocks.length} zona yang akan dirancang oleh AI.\n\nSistem akan memprosesnya satu per satu dengan jeda waktu agar API Gemini tidak memblokir koneksi. Peta akan berubah warna secara otomatis. Lanjutkan?`)) return;

  window.isBatchProcessing = true;
  const btnBatch = document.querySelector('#batchAiButton');
  const btnStop = document.querySelector('#stopBatchButton');
  
  if (btnBatch) btnBatch.style.display = 'none';
  if (btnStop) btnStop.style.display = 'block';

  for (let i = 0; i < pendingBlocks.length; i++) {
    if (!window.isBatchProcessing) {
        alert('🤖 Autopilot dihentikan manual oleh pengguna.');
        break;
    }
    
    const zone = pendingBlocks[i];
    if (btnStop) btnStop.textContent = `⏹ Hentikan (Memproses ${i + 1} dari ${pendingBlocks.length} zona...)`;

    try {
      const cacheKey = zoneCacheKey(zone);
      let cached = aiZoneCache[cacheKey] || {};

      if (!cached.review) {
        const reviewData = await fetch('api/ai-zone-review.php', {
          method: 'POST', headers: {'Content-Type': 'application/json'},
          body: JSON.stringify({ zone, scenario: scenarioSelect.value, important_places: placesInZone(zone), protected_corridors: corridorsInZone(zone), study_context: studyContext(zone) })
        }).then(json);
        
        applyAiReview(zone, reviewData.review, reviewData.layout);
        cached = { ...cached, review: reviewData.review, layout: reviewData.layout, updatedAt: new Date().toISOString(), zoneName: reviewData.review.recommended_zone };
        aiZoneCache[cacheKey] = cached;
        saveAiCache();

        resultLayer?.eachLayer(layer => {
          if (layer.feature === zone) {
              layer.setStyle({fillColor: layoutColors[reviewData.layout?.category] || zoneColors[reviewData.review.recommended_zone] || '#64748b'});
          }
        });
        
        await new Promise(r => setTimeout(r, 2000));
      }

      if (!cached.brief) {
        const layoutData = await fetch('api/ai-layout.php', {
          method: 'POST', headers: {'Content-Type': 'application/json'},
          body: JSON.stringify({ zone, scenario: scenarioSelect.value, review: cached.review, important_places: placesInZone(zone), protected_corridors: corridorsInZone(zone), study_context: studyContext(zone) })
        }).then(json);
        
        const plan = layoutData.plan;
        plan.review_key = aiReviewKey(cached.review);
        applyAiBrief(zone, plan);
        
        aiZoneCache[cacheKey] = { ...cached, brief: plan, layout: zone.properties.layout, updatedAt: new Date().toISOString() };
        saveAiCache();
      }

      await new Promise(r => setTimeout(r, 5000)); 

    } catch (error) {
      console.warn('Gagal memproses satu zona, mungkin AI butuh istirahat:', error);
      await new Promise(r => setTimeout(r, 10000));
    }
  }

  window.isBatchProcessing = false;
  renderAiHistory();
  if (btnStop) btnStop.style.display = 'none';
  if (btnBatch) {
      btnBatch.style.display = 'block';
      btnBatch.textContent = '✅ Generate AI Selesai!';
      setTimeout(() => { btnBatch.textContent = '🤖 Proses AI Semua Zona (Otomatis)'; }, 4000);
  }
}
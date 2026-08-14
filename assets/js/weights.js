let model;
const zoneSelect = document.querySelector('#zone'), pairsEl = document.querySelector('#pairs'), message = document.querySelector('#message');
function zoneId(){return +zoneSelect.value}
function render(){
  const zone = zoneId(); const relevant = model.pairs.filter(p=>+p.zone_type_id===zone);
  pairsEl.innerHTML = relevant.map(p=>{const left=model.criteria.find(c=>+c.id===+p.criterion_left_id);const right=model.criteria.find(c=>+c.id===+p.criterion_right_id);return `<tr><td>${left.name}</td><td><input required min="0.111111" max="9" step="any" type="number" value="${p.value}" data-left="${left.id}" data-right="${right.id}"></td><td>${right.name}</td></tr>`}).join('');
  const current = model.weights[model.zones.find(z=>+z.id===zone).code];
  message.textContent = 'Bobot aktif: ' + Object.entries(current).map(([k,v])=>`${k} ${(v*100).toFixed(1)}%`).join(' · ');
}
async function readJson(response) {
  const raw = await response.text();
  let data;
  try { data = JSON.parse(raw); } catch { throw Error(raw || 'Respons server bukan JSON. Pastikan database.sql sudah diimpor.'); }
  if (!response.ok || data.error) throw Error(data.error || 'Permintaan gagal.');
  return data;
}
fetch('api/weights.php')
  .then(readJson)
  .then(data=>{
    if (!Array.isArray(data.zones) || data.zones.length === 0) throw Error('Tabel zone_types kosong. Impor ulang database.sql.');
    model=data; zoneSelect.innerHTML=data.zones.map(z=>`<option value="${z.id}">${z.name}</option>`).join(''); render();
  })
  .catch(error=>message.textContent=error.message);
zoneSelect.addEventListener('change',render);
document.querySelector('#weightForm').addEventListener('submit',async e=>{
  e.preventDefault(); message.textContent='Memeriksa konsistensi…';
  try {
    const pairs=[...pairsEl.querySelectorAll('input')].map(i=>({left:+i.dataset.left,right:+i.dataset.right,value:+i.value}));
    const data=await fetch('api/weights.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({zone_type_id:zoneId(),pairs})}).then(readJson);
    model.weights=data.weights; message.textContent=data.message;
  } catch(error) { message.textContent=error.message; }
});

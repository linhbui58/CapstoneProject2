<?php

require_once __DIR__ . '/campaign_validation.php';

$db = getApplicationDB();

$statusFilter = trim((string)($_GET['status'] ?? ''));
$campaignFilter = (int)($_GET['campaign_id'] ?? 0);
if (!in_array($statusFilter, campaignAllowedStatuses(), true)) {
    $statusFilter = '';
}
if ($campaignFilter < 0) {
    $campaignFilter = 0;
}

$campaignStmt = $db->prepare("
    SELECT c.id,c.title,c.status,c.location_name,c.latitude,c.longitude,c.target_amount,c.raised_amount,
           COALESCE(u.update_count,0) AS update_count
    FROM campaigns c
    LEFT JOIN (
        SELECT campaign_id,COUNT(*) AS update_count
        FROM campaign_updates
        WHERE is_published=1
        GROUP BY campaign_id
    ) u ON u.campaign_id=c.id
    WHERE c.latitude IS NOT NULL AND c.longitude IS NOT NULL
      AND c.latitude BETWEEN -90 AND 90 AND c.longitude BETWEEN -180 AND 180
      AND c.location_name IS NOT NULL AND TRIM(c.location_name) <> ''
      AND (? = '' OR c.status = ?)
      AND (? = 0 OR c.id = ?)
    ORDER BY c.status ASC,c.title ASC
");
if (!$campaignStmt
    || !$campaignStmt->bind_param('ssii', $statusFilter, $statusFilter, $campaignFilter, $campaignFilter)
    || !$campaignStmt->execute()) {
    throw new RuntimeException('Unable to load campaigns for the impact map: ' . ($campaignStmt ? $campaignStmt->error : $db->error));
}
$campaignsRes = $campaignStmt->get_result();
$markers = [];
if ($campaignsRes) {
    while ($row=$campaignsRes->fetch_assoc()) $markers[]=$row;
}
$campaignStmt->close();

$campaignOptions = $db->query("SELECT id,title,status FROM campaigns ORDER BY title ASC");
?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
<style>
.impact-map-layout{display:grid;grid-template-columns:minmax(0,1fr) 300px;gap:16px;}
.impact-map-canvas{height:520px;border-radius:14px;border:1px solid #dde6ef;overflow:hidden;background:#eef3f7;}
.impact-map-side{border:1px solid #e1e8ef;border-radius:14px;background:#fff;padding:14px;max-height:520px;overflow:auto;}
.impact-map-item{border:1px solid #edf1f5;border-radius:10px;padding:10px;margin-bottom:8px;cursor:pointer;}
.impact-map-item:hover{border-color:#b9cce0;background:#f8fbfd;}
@media(max-width:767.98px){.impact-map-layout{grid-template-columns:1fr}.impact-map-canvas{height:420px}.impact-map-side{max-height:none}}
</style>

<div class="d-flex align-items-flex-start justify-content-between flex-wrap gap-2 mb-3">
    <div>
        <h1 class="h4 fw-bold mb-1"><i class="bi bi-geo-alt-fill text-primary me-2"></i>Impact Map</h1>
        <p class="small text-muted mb-0">Markers use campaign location values stored in the database.</p>
    </div>
    <form method="GET" class="d-flex gap-2 flex-wrap">
        <select name="status" class="form-select form-select-sm" aria-label="Filter campaign status">
            <option value="">All statuses</option>
            <?php foreach(['active'=>'Active','completed'=>'Completed','draft'=>'Draft','closed'=>'Closed'] as $key=>$label): ?>
                <option value="<?= $key ?>" <?= $statusFilter==$key?'selected':'' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select>
        <select name="campaign_id" class="form-select form-select-sm" aria-label="Filter campaign">
            <option value="0">All campaigns</option>
            <?php if($campaignOptions) while($c=$campaignOptions->fetch_assoc()): ?>
                <option value="<?= (int)$c['id'] ?>" <?= $campaignFilter==(int)$c['id']?'selected':'' ?>><?= htmlspecialchars($c['title'],ENT_QUOTES,'UTF-8') ?></option>
            <?php endwhile; ?>
        </select>
        <button class="btn btn-sm btn-primary">Filter</button>
    </form>
</div>

<div class="alert alert-info py-2 small">
    <strong>Location transparency:</strong> Campaigns without a real location name or coordinates are not plotted. No coordinates are guessed.
</div>

<div class="impact-map-layout">
    <div id="impactMap" class="impact-map-canvas"></div>
    <aside class="impact-map-side">
        <div class="fw-bold small mb-2"><?= count($markers) ?> located campaign(s)</div>
        <?php if(empty($markers)): ?>
            <div class="text-muted small py-4 text-center">No campaigns have verified coordinates in the database.</div>
        <?php else: foreach($markers as $marker): ?>
            <div class="impact-map-item" data-map-id="<?= (int)$marker['id'] ?>">
                <div class="fw-bold small"><?= htmlspecialchars($marker['title'],ENT_QUOTES,'UTF-8') ?></div>
                <div class="text-muted" style="font-size:.68rem;"><i class="bi bi-geo-alt me-1"></i><?= htmlspecialchars($marker['location_name'] ?: 'Location name unavailable',ENT_QUOTES,'UTF-8') ?></div>
                <div class="d-flex justify-content-between mt-2" style="font-size:.68rem;">
                    <span><?= ucfirst($marker['status']) ?></span>
                    <span><?= (int)$marker['update_count'] ?> activity update(s)</span>
                </div>
            </div>
        <?php endforeach; endif; ?>
    </aside>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script>
(function(){
    const map=document.getElementById('impactMap');
    const markers=<?= json_encode(array_map(static function($m){return [
        'id'=>(int)$m['id'],'title'=>$m['title'],'status'=>$m['status'],
        'location'=>$m['location_name'] ?: 'Location name unavailable',
        'latitude'=>(float)$m['latitude'],'longitude'=>(float)$m['longitude'],
        'target'=>(float)$m['target_amount'],'raised'=>(float)$m['raised_amount'],'updates'=>(int)$m['update_count']
    ];},$markers),JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    if(typeof L==='undefined'){map.innerHTML='<div class="p-4 text-center text-muted small">Map library could not be loaded.</div>';return;}
    const leaflet=L.map(map);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{attribution:'&copy; OpenStreetMap contributors',maxZoom:19}).addTo(leaflet);
    const layer=L.featureGroup().addTo(leaflet);
    const items=new Map();
    markers.forEach(function(m){
        const marker=L.marker([m.latitude,m.longitude]).addTo(layer);
        const pct=m.target>0?Math.round((m.raised/m.target)*1000)/10:0;
        const popup=document.createElement('div');
        const title=document.createElement('strong');
        title.textContent=m.title;
        popup.appendChild(title);
        [
            m.location,
            'Status: '+m.status,
            'Raised: '+new Intl.NumberFormat('vi-VN').format(m.raised)+' VND ('+pct+'%)',
            'Activity updates: '+m.updates
        ].forEach(function(text){
            popup.appendChild(document.createElement('br'));
            popup.appendChild(document.createTextNode(text));
        });
        marker.bindPopup(popup);
        items.set(m.id,marker);
    });
    if(markers.length){leaflet.fitBounds(layer.getBounds().pad(0.25));}else{leaflet.setView([16.047079,108.206230],5);}
    document.querySelectorAll('.impact-map-item').forEach(function(item){
        item.addEventListener('click',function(){
            const marker=items.get(Number(item.dataset.mapId));
            if(marker){leaflet.setView(marker.getLatLng(),10);marker.openPopup();}
        });
    });
})();
</script>

<?php
use App\Controllers\Admin\SetController;
use App\Services\Catalog\SetService;

$active = 'sets';
$id = $id ?? null;
$set = $set ?? [];
$parts = $parts ?? [];
$images = $images ?? [];
$success = $success ?? null;
$error = $error ?? null;
$title = $id ? 'Edit set' : 'New set';
$v = static fn(string $k): string => e((string) ($set[$k] ?? ''));
$partsJson = array_map(static fn($p) => [
    'id' => (int) $p['product_id'], 'name' => $p['name'], 'sku' => $p['sku'],
    'price' => $p['price'] !== null ? (float) $p['price'] : null,
    'label' => $p['part_label'] ?? '', 'position' => $p['position'] ?? '',
    'out' => isset($p['buyable']) && !$p['buyable'],
], $parts);

include __DIR__ . '/../partials/header.php';
?>
<div class="pagehead">
  <div><div class="crumbs">Catalog <i data-lucide="chevron-right"></i> <a href="<?= route('admin.sets.index') ?>">Scenario sets</a> <i data-lucide="chevron-right"></i> <?= $id ? e((string) $set['name']) : 'New' ?></div><h1><?= e($title) ?><span style="color:#dca71f">.</span></h1></div>
  <div class="flex gap-2">
    <a class="btn" href="<?= route('admin.sets.index') ?>">Back to sets</a>
    <?php if ($id): ?><button type="button" class="btn danger" data-del="<?= e(route('admin.sets.delete', ['id' => $id])) ?>" data-del-name="<?= $v('name') ?>"><i data-lucide="trash-2" style="width:16px"></i>Delete</button><?php endif; ?>
  </div>
</div>

<form method="post" enctype="multipart/form-data" action="<?= $id ? route('admin.sets.update', ['id' => $id]) : route('admin.sets.store') ?>" id="setForm" class="stack">
  <?= csrf_field() ?>

  <div class="card">
    <div class="card-h"><div><div class="eyebrow">1 · Details</div><h3>Name and status</h3></div></div>
    <div class="stack">
      <div class="grid2">
        <div class="field"><label>Set name *</label><input name="name" required maxlength="150" value="<?= $v('name') ?>" placeholder="e.g. Sea Scenario"></div>
        <div class="field"><label>Link (slug)</label><input name="slug" maxlength="170" value="<?= $v('slug') ?>" placeholder="made from the name"></div>
      </div>
      <div class="grid2">
        <div class="field"><label>Status</label><select name="status"><?php foreach (SetService::STATUSES as $k => $l): ?><option value="<?= $k ?>"<?= ($set['status'] ?? 'draft') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Meta title <span class="muted" style="font-weight:600">(optional)</span></label><input name="meta_title" maxlength="160" value="<?= $v('meta_title') ?>"></div>
      </div>
      <div class="field"><label>Description <span class="muted" style="font-weight:600">(optional)</span></label><textarea name="description" rows="3" placeholder="What the full scene shows and how the parts sit together"><?= $v('description') ?></textarea></div>
      <div class="field"><label>Meta description <span class="muted" style="font-weight:600">(optional)</span></label><input name="meta_description" maxlength="300" value="<?= $v('meta_description') ?>"></div>
    </div>
  </div>

  <div class="card">
    <div class="card-h"><div><div class="eyebrow">2 · Parts</div><h3>The boxes that make the picture</h3><p class="text-xs muted mt-1"><?= SetService::MIN_PARTS ?>–<?= SetService::MAX_PARTS ?> parts, in order from the first box to the last. A product can be in one set only.</p></div><span class="text-xs muted" id="partCount"></span></div>
    <p class="text-xs muted" style="margin-bottom:10px">Only one part is listed in the shop: the first one, unless you pick another. Customers choose the other parts on its page. Applies while the set and all its parts are active.</p>
    <input type="hidden" name="shown_product_id" id="shownPart" value="<?= $v('shown_product_id') ?>">
    <div class="field" style="position:relative">
      <label class="search-in"><i data-lucide="search"></i><input id="partSearch" placeholder="Search products by name or SKU to add a part…" autocomplete="off" data-url="<?= e(route('admin.orders.lookup.products')) ?>"></label>
      <div id="partHits" class="card hidden" style="position:absolute;z-index:20;left:0;right:0;top:100%;padding:6px;max-height:320px;overflow:auto"></div>
    </div>
    <div class="tablewrap" style="margin-top:12px">
      <table class="data" id="partTable">
        <thead><tr><th>#</th><th>Product</th><th>Show in shop</th><th>Part label</th><th>Position</th><th>Price</th><th></th></tr></thead>
        <tbody></tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-h"><div><div class="eyebrow">3 · Pricing</div><h3>Full set price</h3><p class="text-xs muted mt-1">A single part always costs its own price. The set price applies only when the bag holds every part.</p></div></div>
    <div class="grid2">
      <div class="field"><label>Parts' total (live)</label><input id="partsTotal" readonly></div>
      <div class="field"><label>Set price <span class="muted" style="font-weight:600">(optional)</span></label><input name="set_price" id="setPrice" inputmode="decimal" value="<?= $v('set_price') ?>" placeholder="leave empty for no set discount"></div>
    </div>
    <p class="hint" id="saving"></p>
  </div>

  <div class="card">
    <div class="card-h"><div><div class="eyebrow">4 · Images</div><h3>Full-scene pictures</h3><p class="text-xs muted mt-1">Each part's own design stays on its product. A new file replaces the one shown.</p></div></div>
    <div class="grid2">
      <?php foreach (SetController::IMAGES as $input => [$role, $label, $hint]): $img = $images[$role] ?? null; ?>
      <div class="field">
        <label><?= e($label) ?></label>
        <?php if ($img && $img['thumb_url']): ?><img src="<?= e((string) $img['thumb_url']) ?>" alt="" style="width:100%;max-height:140px;object-fit:cover;border-radius:12px;margin-bottom:6px"><?php endif; ?>
        <input type="file" name="<?= $input ?>" accept="image/*">
        <small class="muted text-xs"><?= e($hint) ?></small>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="flex gap-2" style="justify-content:flex-end">
    <a class="btn" href="<?= route('admin.sets.index') ?>">Cancel</a>
    <button class="btn gold" type="submit"><i data-lucide="check" style="width:16px"></i><?= $id ? 'Save changes' : 'Create set' ?></button>
  </div>
</form>

<script>window.MS_SET_PARTS = <?= json_encode($partsJson, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>; window.MS_SET_POSITIONS = <?= json_encode(SetService::POSITIONS) ?>;</script>
<?php
$scripts = <<<'JS'
<script>
(function(){
  var parts=window.MS_SET_PARTS||[],POS=window.MS_SET_POSITIONS||{},MAX=6;
  var body=document.querySelector('#partTable tbody'),search=document.getElementById('partSearch'),hits=document.getElementById('partHits');
  var esc=function(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});};
  var inr=function(n){return '₹'+Number(n||0).toLocaleString('en-IN',{maximumFractionDigits:2});};
  var shownIn=document.getElementById('shownPart');
  function shownId(){var c=+shownIn.value;return parts.some(function(p){return p.id===c;})?c:(parts[0]||{}).id;}
  function render(){
    body.innerHTML=parts.length?parts.map(function(p,i){
      var opts='<option value="">—</option>'+Object.keys(POS).map(function(k){return '<option value="'+k+'"'+(p.position===k?' selected':'')+'>'+esc(POS[k])+'</option>';}).join('');
      return '<tr><td>'+(i+1)+'</td><td><input type="hidden" name="part_id[]" value="'+p.id+'"><b>'+esc(p.name)+'</b><small class="block muted text-xs">'+esc(p.sku)+(p.out?' · <span style="color:#b3483a">out of stock</span>':'')+'</small></td>'
        +'<td><label class="checkline"><input type="radio" name="shown_pick" value="'+p.id+'"'+(p.id===shownId()?' checked':'')+'> '+(p.id===shownId()?'Shown':'Hidden')+'</label></td>'
        +'<td><input name="part_label[]" maxlength="80" value="'+esc(p.label)+'" placeholder="e.g. Fishes" data-i="'+i+'" data-k="label"></td>'
        +'<td><select name="part_position[]" data-i="'+i+'" data-k="position">'+opts+'</select></td>'
        +'<td>'+(p.price==null?'<span class="muted">no price</span>':inr(p.price))+'</td>'
        +'<td><span class="row-actions"><button type="button" class="iconbtn" title="Move up" data-mv="'+i+'" data-d="-1"><i data-lucide="arrow-up"></i></button><button type="button" class="iconbtn" title="Move down" data-mv="'+i+'" data-d="1"><i data-lucide="arrow-down"></i></button><button type="button" class="iconbtn danger" title="Remove" data-rm="'+i+'"><i data-lucide="x"></i></button></span></td></tr>';
    }).join(''):'<tr><td colspan="7" class="muted" style="text-align:center;padding:24px">No parts yet — search above to add the first box.</td></tr>';
    document.getElementById('partCount').textContent=parts.length+' of '+MAX+' parts';
    if(window.lucide)lucide.createIcons();
    totals();
  }
  function totals(){
    var t=parts.reduce(function(s,p){return s+(p.price||0);},0),sp=parseFloat(document.getElementById('setPrice').value),out=document.getElementById('saving');
    document.getElementById('partsTotal').value=inr(t);
    if(isNaN(sp)){out.textContent='No set price: the parts are sold at their own prices only.';out.style.color='';}
    else if(sp>t){out.textContent='The set price is above the parts\' total — it will be rejected.';out.style.color='#b3483a';}
    else{out.textContent='Full set saves '+inr(t-sp)+' ('+(t?Math.round((t-sp)/t*100):0)+'%).';out.style.color='#267a55';}
  }
  body.addEventListener('input',function(e){var d=e.target.dataset;if(d.k)parts[+d.i][d.k]=e.target.value;});
  body.addEventListener('change',function(e){if(e.target.name==='shown_pick'){shownIn.value=e.target.value;render();return;}var d=e.target.dataset;if(d.k)parts[+d.i][d.k]=e.target.value;});
  body.addEventListener('click',function(e){
    var b=e.target.closest('button');if(!b)return;
    if(b.dataset.rm!=null){parts.splice(+b.dataset.rm,1);render();}
    if(b.dataset.mv!=null){var i=+b.dataset.mv,j=i+(+b.dataset.d);if(j<0||j>=parts.length)return;var x=parts[i];parts[i]=parts[j];parts[j]=x;render();}
  });
  document.getElementById('setPrice').addEventListener('input',totals);
  var timer;
  search.addEventListener('input',function(){
    clearTimeout(timer);var q=search.value.trim();if(q.length<2){hits.classList.add('hidden');return;}
    timer=setTimeout(function(){
      fetch(search.dataset.url+'?q='+encodeURIComponent(q),{headers:{'Accept':'application/json'}}).then(function(r){return r.json();}).then(function(j){
        var items=(j.items||[]).filter(function(it){return !parts.some(function(p){return p.id===it.id;});});
        hits.innerHTML=items.length?items.map(function(it){return '<button type="button" class="btn" style="display:flex;width:100%;justify-content:space-between;margin-bottom:4px" data-add=\''+esc(JSON.stringify({id:it.id,name:it.name,sku:it.sku,price:it.price,out:it.stock_low}))+'\'><span><b>'+esc(it.name)+'</b> <small class="muted">'+esc(it.sku)+'</small></span><span>'+(it.price==null?'':inr(it.price))+'</span></button>';}).join(''):'<p class="muted text-xs" style="padding:8px">No matching products.</p>';
        hits.classList.remove('hidden');
      });
    },250);
  });
  hits.addEventListener('click',function(e){
    var b=e.target.closest('[data-add]');if(!b)return;
    if(parts.length>=MAX){alert('A set can have at most '+MAX+' parts.');return;}
    var p=JSON.parse(b.dataset.add);p.label='';p.position='';parts.push(p);
    search.value='';hits.classList.add('hidden');render();
  });
  document.addEventListener('click',function(e){if(!hits.contains(e.target)&&e.target!==search)hits.classList.add('hidden');});
  msBindDelete();
  render();
})();
</script>
JS;
include __DIR__ . '/../partials/footer.php';
?>

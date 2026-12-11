(() => {
  'use strict';
  const $ = (s,root=document) => root.querySelector(s);
  const $$ = (s,root=document) => [...root.querySelectorAll(s)];
  let csrf = '';
  let orders = [];
  const api = action => `api/admin.php?action=${encodeURIComponent(action)}`;
  const escapeHTML = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const dateTime = value => { try { return new Date(value).toLocaleString(); }catch{return String(value)} };
  function showDashboard(visible) {$('#dashboard').classList.toggle('hidden',!visible);$('#login-panel').classList.toggle('hidden',visible);}
  async function request(action,options={}) {
    const res = await fetch(api(action),{credentials:'same-origin',...options});
    let result;
    try {result=await res.json();}catch{throw new Error('The server is not returning JSON. Check that your web host supports PHP.');}
    if(!res.ok || !result.ok)throw new Error(result.error||'Unexpected server error.');
    return result;
  }
  async function loadOrders() {
    $('#admin-feedback').textContent='Refreshing requests…';
    try {
      const result=await request('orders');
      orders=result.orders||[];
      renderOrders();
      $('#admin-feedback').textContent=`Last refreshed ${new Date().toLocaleTimeString()}`;
    }catch(err){$('#admin-feedback').textContent=err.message;if(/sign in/i.test(err.message))showDashboard(false)}
  }
  function linkFor(order,kind) {return `api/admin.php?action=download&id=${encodeURIComponent(order.id)}&file=${encodeURIComponent(kind)}`;}
  function renderOrders() {
    $('#order-count').textContent=orders.length;
    $('#stat-all').textContent=orders.length;
    $('#stat-new').textContent=orders.filter(r=>r.status==='new').length;
    $('#stat-progress').textContent=orders.filter(r=>['reviewing','quoted','approved'].includes(r.status)).length;
    $('#stat-done').textContent=orders.filter(r=>r.status==='completed').length;
    const search=$('#order-search').value.trim().toLowerCase();
    const filter=$('#status-filter').value;
    const filtered=orders.filter(o=>(filter==='all'||o.status===filter)&&[o.id,o.customer?.name,o.customer?.email,o.design?.type].some(v=>String(v||'').toLowerCase().includes(search)));
    const list=$('#order-list');
    if(!filtered.length){list.innerHTML='<div class="empty"><strong>No matching requests yet ♡</strong>New custom sticker submissions will appear here.</div>';return;}
    list.innerHTML=filtered.map(o=>{
      const c=o.customer||{},d=o.design||{},f=o.files||{};
      const opt=['new','reviewing','quoted','approved','completed','cancelled'].map(v=>`<option value="${v}" ${v===o.status?'selected':''}>${v.charAt(0).toUpperCase()+v.slice(1)}</option>`).join('');
      const item = (key,value)=>`<dt>${key}</dt><dd>${escapeHTML(value??'—')||'—'}</dd>`;
      return `<article class="order-card" data-order-id="${escapeHTML(o.id)}"><div class="order-head"><div class="order-head-main"><h3>${escapeHTML(c.name)}</h3><div class="order-meta">${escapeHTML(o.id)} · ${escapeHTML(dateTime(o.createdAt))} · ${escapeHTML(d.type)}</div></div><div class="order-head-right"><span class="order-status ${escapeHTML(o.status)}">${escapeHTML(o.status)}</span><button type="button" class="expand-button" aria-expanded="false">Details ↓</button></div></div>
      <div class="order-body hidden"><div class="order-details"><div class="detail-group"><h4>Customer</h4><dl>${item('Name',c.name)}${item('Email',c.email)}${item('Phone',c.phone)}${item('Needed by',c.neededBy)}${item('Delivery',d.fulfillment)}${item('Pickup',d.showPickup)}</dl><p class="order-notes"><a href="mailto:${encodeURIComponent(c.email)}?subject=${encodeURIComponent('Your StickerHaven request '+o.id)}" class="text-link">Email this customer ↗</a></p></div><div class="detail-group"><h4>Sticker details</h4><dl>${item('Type',d.type)}${item('Shape',d.shape)}${item('Size (in)',d.size)}${item('Quantity',d.quantity)}${item('Finish',d.finish)}${item('Weather resistant',d.weatherResistantRequested?'Requested':'No')}${item('Text',d.overlayText)}${item('Text style',d.textStyle)}${item('Text color',d.textColor)}${item('Text size',d.textSize)}${item('Image zoom',d.artworkZoom+'%')}${item('Image rotation',d.artworkRotation+'°')}</dl></div></div><p class="order-notes"><strong>Customer notes:</strong> ${escapeHTML(d.notes||'None')}</p><div class="order-controls"><label for="status-${escapeHTML(o.id)}">Status:</label><select id="status-${escapeHTML(o.id)}" class="status-select">${opt}</select><button type="button" class="save-status">Save status</button>${f.artwork?`<a class="download-link" href="${linkFor(o,'artwork')}">Download artwork ↓</a>`:''}${f.mockup?`<a class="download-link" href="${linkFor(o,'mockup')}">Download preview ↓</a>`:''}</div></div></article>`;
    }).join('');
    $$('.expand-button',list).forEach(button=>button.addEventListener('click',()=>{
      const body=$('.order-body',button.closest('.order-card'));
      const expanded=body.classList.toggle('hidden')===false;
      button.setAttribute('aria-expanded',String(expanded));button.textContent=expanded?'Hide details ↑':'Details ↓';
    }));
    $$('.save-status',list).forEach(button=>button.addEventListener('click',async()=>{
      const card=button.closest('.order-card');
      const id=card.dataset.orderId,status=$('.status-select',card).value;
      const data=new FormData();data.append('csrf',csrf);data.append('id',id);data.append('status',status);
      button.disabled=true;button.textContent='Saving…';
      try {await request('update',{method:'POST',body:data});const o=orders.find(o=>o.id===id);if(o)o.status=status;renderOrders();$('#admin-feedback').textContent=`Updated ${id} to ${status}.`}
      catch(err){button.disabled=false;button.textContent='Save status';$('#admin-feedback').textContent=err.message;}
    }));
  }
  async function loadShows() {
    try {
      const result=await request('shows');
      const target=$('#events-list');
      const shows=(result.shows||[]).sort((a,b)=>a.date.localeCompare(b.date));
      if(!shows.length){target.innerHTML='<div class="empty">No dates added yet. Add your next real craft show below.</div>';return;}
      target.innerHTML=shows.map(e=>`<div class="event-item" data-event-id="${escapeHTML(e.id)}"><div><strong>${escapeHTML(e.title)}</strong><small>${escapeHTML(e.date)} ${escapeHTML(e.startTime||'')}${e.endTime?' – '+escapeHTML(e.endTime):''} · ${escapeHTML([e.venue,e.city].filter(Boolean).join(', '))}</small>${e.notes?`<small>${escapeHTML(e.notes)}</small>`:''}</div><button type="button" class="delete-show">Remove date</button></div>`).join('');
      $$('.delete-show',target).forEach(button=>button.addEventListener('click',async()=>{
        const id=button.closest('.event-item').dataset.eventId;
        if(!confirm('Remove this event from the public website?'))return;
        const data=new FormData();data.append('csrf',csrf);data.append('id',id);
        try{await request('delete-show',{method:'POST',body:data});await loadShows();}
        catch(err){$('#event-feedback').textContent=err.message;}
      }));
    }catch(err){$('#event-feedback').textContent=err.message;}
  }
  $('#event-form').addEventListener('submit',async e=>{
    e.preventDefault();const data=new FormData(e.target);data.append('csrf',csrf);
    $('#event-feedback').textContent='Saving show date…';
    try{await request('save-show',{method:'POST',body:data});e.target.reset();$('#event-feedback').textContent='Show added to the website.';await loadShows();}
    catch(err){$('#event-feedback').textContent=err.message;}
  });
  $('#login-form').addEventListener('submit',async e=>{
    e.preventDefault();$('#login-error').textContent='';
    const button=$('#login-form button');button.disabled=true;button.textContent='Signing in…';
    try {const result=await request('login',{method:'POST',body:new FormData(e.target)});csrf=result.csrf;showDashboard(true);await Promise.all([loadOrders(),loadShows()]);}
    catch(err){$('#login-error').textContent=err.message;}
    finally{button.disabled=false;button.textContent='Sign in to my orders ↗';}
  });
  $('#logout').addEventListener('click',async()=>{
    const data=new FormData();data.append('csrf',csrf);
    try{await request('logout',{method:'POST',body:data});csrf='';orders=[];showDashboard(false);}catch(err){$('#admin-feedback').textContent=err.message;}
  });
  $('#refresh-orders').addEventListener('click',loadOrders);
  $('#status-filter').addEventListener('change',renderOrders);
  $('#order-search').addEventListener('input',renderOrders);
  $('#password-form').addEventListener('submit',async e=>{
    e.preventDefault();const data=new FormData(e.target);data.append('csrf',csrf);
    try {await request('password',{method:'POST',body:data});$('#password-feedback').textContent='Password changed. Keep it somewhere secure.';e.target.reset();}
    catch(err){$('#password-feedback').textContent=err.message;}
  });
  request('session').then(result=>{csrf=result.csrf;showDashboard(true);loadOrders();loadShows()}).catch(()=>showDashboard(false));
})();

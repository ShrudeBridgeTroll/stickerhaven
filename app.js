(() => {
  'use strict';
  const $ = (s, root = document) => root.querySelector(s);
  const $$ = (s, root = document) => [...root.querySelectorAll(s)];
  const form = $('#custom-order-form');
  const previewImg = $('#uploaded-preview');
  const placeholder = $('#placeholder-art');
  const previewText = $('#preview-overlay-text');
  const fileInput = $('#artwork');
  const fileZone = $('#upload-zone');
  const msg = $('#form-feedback');
  const fileRemove = $('#remove-file');
  let fileURL = null;
  let fileForSubmit = null;
  let toastTimer;
  const textFonts = { handwritten: "italic 500", classic: '500', bold: '700' };

  $('#copyright-year').textContent = new Date().getFullYear();
  const menuButton = $('#menu-toggle');
  const menu = $('#primary-nav');
  menuButton.addEventListener('click', () => {
    const opened = menu.classList.toggle('open');
    menuButton.setAttribute('aria-expanded', String(opened));
    menuButton.setAttribute('aria-label', opened ? 'Close menu' : 'Open menu');
  });
  $$('#primary-nav a').forEach(a => a.addEventListener('click', () => {
    menu.classList.remove('open');
    menuButton.setAttribute('aria-expanded', 'false');
  }));
  $$('.category-card').forEach(a => a.addEventListener('click', () => {
    const type = a.dataset.type;
    $('#design-type').value = type;
  }));

  function updateFile(file) {
    if (fileURL) URL.revokeObjectURL(fileURL);
    fileURL = null;
    fileForSubmit = null;
    previewImg.classList.add('hidden');
    placeholder.classList.remove('hidden');
    fileRemove.classList.add('hidden');
    if (!file) {
      $('#upload-title').textContent = 'Click or drop your artwork here';
      $('#upload-description').textContent = 'PNG, JPG, WEBP, or PDF • Up to 12 MB • Optional for text-only designs';
      syncPreview();
      return;
    }
    const validMime = ['image/png', 'image/jpeg', 'image/webp', 'application/pdf'];
    const validExt = /\.(png|jpe?g|webp|pdf)$/i;
    if (!validMime.includes(file.type) || !validExt.test(file.name)) {
      showFeedback('Please upload a PNG, JPG, WEBP or PDF file.', true);
      fileInput.value = '';
      return;
    }
    if (file.size > 12 * 1024 * 1024) {
      showFeedback('Artwork must be 12 MB or smaller.', true);
      fileInput.value = '';
      return;
    }
    fileForSubmit = file;
    $('#upload-title').textContent = file.name;
    $('#upload-description').textContent = `${(file.size / (1024 * 1024)).toFixed(2)} MB · Ready to include with your request`;
    fileRemove.classList.remove('hidden');
    if (file.type.startsWith('image/')) {
      fileURL = URL.createObjectURL(file);
      previewImg.src = fileURL;
      previewImg.classList.remove('hidden');
      placeholder.classList.add('hidden');
    } else {
      $('#upload-description').textContent += ' · PDF preview unavailable';
    }
    msg.textContent = '';
    syncPreview();
  }
  fileInput.addEventListener('change', () => updateFile(fileInput.files[0]));
  fileRemove.addEventListener('click', () => {
    fileInput.value = '';
    updateFile(null);
  });
  fileZone.addEventListener('dragover', e => { e.preventDefault(); fileZone.classList.add('dragging'); });
  fileZone.addEventListener('dragleave', () => fileZone.classList.remove('dragging'));
  fileZone.addEventListener('drop', e => {
    e.preventDefault();
    fileZone.classList.remove('dragging');
    if (e.dataTransfer.files.length) {
      const dt = new DataTransfer();
      dt.items.add(e.dataTransfer.files[0]);
      fileInput.files = dt.files;
      updateFile(e.dataTransfer.files[0]);
    }
  });
  fileZone.addEventListener('keydown', e => {
    if (e.target === fileZone && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); fileInput.click(); }
  });

  function syncPreview() {
    const shape = $('input[name="shape"]:checked').value;
    const finish = $('input[name="finish"]:checked').value;
    const size = $('#sticker-size').value;
    const qty = $('#sticker-quantity').value;
    const text = $('#overlay-text').value.trim();
    const font = $('#text-style').value;
    const color = $('#text-color').value;
    const textSize = Number($('#text-size').value);
    const zoom = Number($('#image-scale').value);
    const rotate = Number($('#image-rotate').value);
    const shapeClasses = { 'Die-cut': 'shape-diecut', Circle: 'shape-circle', Square: 'shape-square', Rounded: 'shape-rounded' };
    $('#sticker-preview').className = 'sticker-preview ' + shapeClasses[shape];
    previewImg.style.transform = `scale(${zoom / 100}) rotate(${rotate}deg)`;
    previewText.textContent = text;
    previewText.classList.toggle('hidden', !text);
    previewText.style.fontFamily = font === 'bold' ? 'Arial,sans-serif' : font === 'classic' ? 'Georgia,serif' : 'Georgia,serif';
    previewText.style.fontWeight = font === 'bold' ? '800' : '500';
    previewText.style.fontStyle = font === 'handwritten' ? 'italic' : 'normal';
    previewText.style.fontSize = `${Math.round(textSize * .58)}px`;
    previewText.style.color = color;
    $('#color-hex').textContent = color.toUpperCase();
    $('#text-size-value').textContent = textSize;
    $('#image-scale-value').textContent = `${zoom}%`;
    $('#image-rotate-value').textContent = `${rotate}°`;
    $('#summary-shape').textContent = shape;
    $('#summary-size').textContent = size === 'custom' ? 'Custom size' : `${size} × ${size} in`;
    $('#summary-finish').textContent = finish + ($('#weatherproof').checked ? ' + resistant' : '');
    $('#summary-quantity').textContent = qty === 'custom' ? 'Custom' : qty;
    const fulfilment = $('input[name="fulfillment"]:checked').value;
    $('#summary-fulfillment').textContent = fulfilment === 'Shipping' ? 'Shipping' : 'Show pickup';
    $('#pickup-detail').classList.toggle('hidden', fulfilment !== 'Local show pickup');
    const inner = $('#sticker-inner');
    inner.style.background = finish === 'Holographic' ? 'linear-gradient(130deg,#f4d4dd,#d1d7ed,#f2c9ac,#d0e4d4)' : finish === 'Glossy' ? '#f5d7c6' : '#efccb7';
  }
  $$('input[name="shape"],input[name="finish"],input[name="fulfillment"],#weatherproof').forEach(input => input.addEventListener('change', syncPreview));
  ['#sticker-size','#sticker-quantity','#text-style','#text-color','#text-size','#overlay-text','#image-scale','#image-rotate'].forEach(sel => {
    $(sel).addEventListener('input', syncPreview);
    $(sel).addEventListener('change', syncPreview);
  });
  syncPreview();

  // Upcoming craft markets are edited in the private owner dashboard.
  (async function loadShows() {
    try {
      const response = await fetch('api/shows.php', {credentials:'same-origin'});
      if (!response.ok) return;
      const result = await response.json();
      if (!result.ok || !Array.isArray(result.shows)) return;
      const today = new Date(); today.setHours(0,0,0,0);
      const upcoming = result.shows.filter(e => {
        const parts = String(e.date).split('-').map(Number);
        return parts.length === 3 && new Date(parts[0],parts[1]-1,parts[2]) >= today;
      }).sort((a,b)=>a.date.localeCompare(b.date)).slice(0,6);
      if (!upcoming.length) return;
      const target = $('#show-event-list');
      const datalist = $('#show-options');
      $('#show-status').textContent = `${upcoming.length} upcoming market ${upcoming.length===1?'date':'dates'} — come see us!`;
      function el(tag,cls,content){const item=document.createElement(tag);if(cls)item.className=cls;if(content)item.textContent=content;return item;}
      upcoming.forEach(event=>{
        const wrapper=el('div','show-event-card');
        const parts=event.date.split('-').map(Number);
        const date=new Date(parts[0],parts[1]-1,parts[2]).toLocaleDateString(undefined,{weekday:'short',month:'short',day:'numeric',year:'numeric'});
        wrapper.appendChild(el('strong','',event.title));
        wrapper.appendChild(el('span','',date+(event.startTime?` • ${event.startTime}`:'')+(event.endTime?`–${event.endTime}`:'')));
        wrapper.appendChild(el('small','',[event.venue,event.city].filter(Boolean).join(' · ')));
        if(event.notes)wrapper.appendChild(el('p','',event.notes));
        target.appendChild(wrapper);
        const option=document.createElement('option');option.value=event.title+(event.city?' — '+event.city:'');datalist.appendChild(option);
      });
    }catch { /* Site still works without the PHP server in static preview mode. */ }
  })();

  function showFeedback(message, isError) {
    msg.textContent = message;
    msg.className = 'form-feedback ' + (isError ? 'error' : 'success');
  }
  function makeMockupBlob() {
    return new Promise(resolve => {
      try {
        const canvas = document.createElement('canvas'); canvas.width = 540; canvas.height = 540;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#f1e4d5'; ctx.fillRect(0,0,540,540);
        ctx.save(); ctx.translate(270,255);
        const shape = $('input[name="shape"]:checked').value;
        ctx.fillStyle = '#fff';
        ctx.beginPath();
        if (shape === 'Circle') ctx.arc(0, 0, 191, 0, Math.PI * 2);
        else if (shape === 'Rounded') ctx.roundRect(-190,-190,380,380,42);
        else if (shape === 'Square') ctx.rect(-190,-190,380,380);
        else ctx.roundRect(-195,-195,390,390,115);
        ctx.fill(); ctx.clip();
        ctx.fillStyle = $('input[name="finish"]:checked').value === 'Holographic' ? '#d7d8ea' : '#edc9b0';
        ctx.fillRect(-185,-185,370,370);
        if (!previewImg.classList.contains('hidden') && previewImg.complete && previewImg.naturalWidth) {
          ctx.save();
          ctx.rotate(Number($('#image-rotate').value) * Math.PI / 180);
          const z = Number($('#image-scale').value) / 100;
          const iw = previewImg.naturalWidth, ih = previewImg.naturalHeight;
          const fit = Math.max(380 / iw, 380 / ih) * z;
          ctx.drawImage(previewImg, -iw*fit/2, -ih*fit/2, iw*fit, ih*fit);
          ctx.restore();
        } else {
          ctx.fillStyle='#80543e'; ctx.font='italic 32px Georgia'; ctx.textAlign='center';ctx.fillText('your happy',0,-7);ctx.fillText('little design',0,32);
        }
        const t=$('#overlay-text').value.trim();
        if(t){
          const font=$('#text-style').value;
          ctx.fillStyle=$('#text-color').value;ctx.textAlign='center';ctx.textBaseline='middle';
          const weight=font==='bold'?'bold ':'';const style=font==='handwritten'?'italic ':'';
          ctx.font=`${style}${weight}${Number($('#text-size').value)*1.15}px ${font==='bold'?'Arial':'Georgia'}`;
          const words=t.split(/\s+/);let lines=[],line='';
          words.forEach(w=>{let trial=(line?line+' ':'')+w;if(ctx.measureText(trial).width>320&&line){lines.push(line);line=w}else line=trial});if(line)lines.push(line);
          lines=lines.slice(0,4); const step=Number($('#text-size').value)*1.18;
          lines.forEach((str,i)=>ctx.fillText(str,0,(i-(lines.length-1)/2)*step,340));
        }
        ctx.restore();
        ctx.fillStyle='#705e51';ctx.font='16px Arial';ctx.textAlign='center';ctx.fillText('Illustrative mockup • StickerHaven',270,512);
        canvas.toBlob(blob=>resolve(blob),'image/png',.85);
      } catch(err) {resolve(null)}
    });
  }

  form.addEventListener('submit', async e => {
    e.preventDefault();
    const button = $('#submit-order');
    if (!form.reportValidity()) return;
    if (!fileForSubmit && !$('#overlay-text').value.trim()) {
      showFeedback('Please upload an image or enter text for your sticker.', true);
      $('#artwork').focus();return;
    }
    if (($('#sticker-size').value === 'custom' || $('#sticker-quantity').value === 'custom') && !$('#notes').value.trim()) {
      showFeedback('Please describe your custom size or quantity in the notes.', true);
      $('#notes').focus();return;
    }
    button.disabled=true;
    button.textContent='Sending your request…';
    showFeedback('Uploading your artwork and saving your request…', false);
    try {
      const data = new FormData(form);
      data.set('imageScale', $('#image-scale').value);
      data.set('imageRotate', $('#image-rotate').value);
      data.set('weatherproof', $('#weatherproof').checked ? 'yes' : 'no');
      if(fileForSubmit)data.set('artwork',fileForSubmit,fileForSubmit.name);else data.delete('artwork');
      const mockup = await makeMockupBlob();
      if(mockup)data.append('mockup',mockup,'mockup.png');
      const response=await fetch('api/order.php',{method:'POST',body:data,credentials:'same-origin'});
      const result=await response.json();
      if(!response.ok||!result.ok)throw new Error(result.error||'We could not send the request. Please try again.');
      showFeedback(`Thank you! Request ${result.orderId} was received. Save this number for reference. Lindsey can review it in her order dashboard and will reach out about the quote.`,false);
      $('#form-feedback').scrollIntoView({behavior:'smooth',block:'center'});
      button.textContent='Request received ✓';
      form.reset();
      fileForSubmit=null;fileInput.value='';updateFile(null);syncPreview();
      setTimeout(()=>{button.disabled=false;button.innerHTML='Send my custom request <span aria-hidden="true">↗</span>';},4000);
    }catch(error){
      showFeedback(`${error.message} If you are opening this site from your computer rather than a PHP web server, submission requires the PHP backend to be running.`,true);
      button.disabled=false;button.innerHTML='Send my custom request <span aria-hidden="true">↗</span>';
    }
  });
})();

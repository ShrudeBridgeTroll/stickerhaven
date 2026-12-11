/* StickerHaven Square Sandbox only. */
(() => {
  'use strict';
  if (new URLSearchParams(location.search).get('square_test') !== '1') return;
  const pay = document.getElementById('square-checkout');
  const feedback = document.getElementById('cart-feedback');
  if (!pay || !feedback) return;
  const panel = document.createElement('section');
  panel.className = 'sh-tax-panel';
  panel.innerHTML = `<p class="sh-tax-kicker">SANDBOX · Use fictional recipient details</p>
    <label>Delivery method<select id="square-fulfillment"><option value="shipping">Shipping — $4.99</option><option value="pickup">Local pickup — free (Oshkosh test rate)</option></select></label>
    <div class="sh-address">
      <label>Recipient name<input name="name" autocomplete="shipping name" maxlength="120" required></label>
      <label>Street address<input name="street" autocomplete="shipping address-line1" maxlength="120" required></label>
      <label>Apartment / unit (optional)<input name="unit" autocomplete="shipping address-line2" maxlength="120"></label>
      <label>City<input name="city" autocomplete="shipping address-level2" maxlength="120" required></label>
      <div class="sh-address-grid"><label>State<select name="state" autocomplete="shipping address-level1" required><option value="">Select</option></select></label><label>ZIP code<input name="zip" autocomplete="shipping postal-code" maxlength="10" required pattern="[0-9]{5}(-[0-9]{4})?"></label></div>
    </div><button type="button" class="sh-quote-button">Calculate order total</button>
    <div class="sh-quote-summary" aria-live="polite" hidden></div>`;
  pay.before(panel);
  const method = panel.querySelector('#square-fulfillment');
  const addr = panel.querySelector('.sh-address');
  const fields = [...addr.querySelectorAll('input,select')];
  const states = 'AL AK AZ AR CA CO CT DE DC FL GA HI ID IL IN IA KS KY LA ME MD MA MI MN MS MO MT NE NV NH NJ NM NY NC ND OH OK OR PA RI SC SD TN TX UT VT VA WA WV WI WY'.split(' ').sort();
  for (const state of states) addr.querySelector('[name=state]').add(new Option(state,state));
  const quoteButton = panel.querySelector('.sh-quote-button');
  const summary = panel.querySelector('.sh-quote-summary');
  let quoteKey = null, snapshot = null, busy = false;
  const money = cents => (cents/100).toLocaleString('en-US',{style:'currency',currency:'USD'});
  function current() {
    const cart = JSON.parse(localStorage.getItem('stickerhaven_cart_v1') || '[]');
    if (!Array.isArray(cart) || !cart.length) throw new Error('Add stickers to your cart first.');
    return {fulfillment:method.value, items:cart.map(({id,qty})=>({id,qty})), address:method.value==='shipping'?Object.fromEntries(fields.map(f=>[f.name,f.value.trim()])):null};
  }
  function invalidate() { quoteKey=null; snapshot=null; summary.hidden=true; pay.disabled=true; }
  function updateMethod() { addr.hidden=method.value!=='shipping'; fields.forEach(f=>f.disabled=addr.hidden); invalidate(); }
  method.addEventListener('change',updateMethod);
  addr.addEventListener('input',invalidate); addr.addEventListener('change',invalidate);
  document.addEventListener('stickerhaven:cart-changed',invalidate);
  window.addEventListener('storage',e=>{if(e.key==='stickerhaven_cart_v1')invalidate()});
  updateMethod(); pay.textContent='Continue to Square (test)';
  feedback.textContent='Calculate your shipping and sales tax before paying.';
  async function request(data) {
    const response=await fetch('api/create-checkout.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)});
    const result=await response.json();
    if(!response.ok||!result.ok) throw new Error(result.error||'Checkout unavailable.');
    return result;
  }
  quoteButton.onclick=async()=>{
    if(busy)return;
    invalidate(); feedback.textContent='';
    if(method.value==='shipping' && fields.some(f=>!f.reportValidity()))return;
    busy=true; quoteButton.disabled=true;
    try {
      const data=current(), key=JSON.stringify(data);
      const result=await request({...data,action:'quote'});
      if(JSON.stringify(current())!==key)throw new Error('Cart changed. Calculate again.');
      const q=result.quote;
      if(!q||!result.quoteKey)throw new Error('Invalid quote.');
      summary.replaceChildren();
      for(const [label,value] of [['Merchandise',money(q.subtotalCents)],['Shipping',money(q.shippingCents)],[`Sales tax (${q.taxRatePercent}%)`,money(q.taxCents)],['Total',money(q.totalCents)]]){
        const row=document.createElement('div'); const left=document.createElement('span'),right=document.createElement('strong'); left.textContent=label;right.textContent=value;row.append(left,right);summary.append(row);
      }
      summary.hidden=false; quoteKey=result.quoteKey; snapshot=key; pay.disabled=false;
      feedback.textContent='Test quote ready. Shipping address is saved by StickerHaven.';
    }catch(e){feedback.textContent=e.message;}finally{busy=false;quoteButton.disabled=false;}
  };
  pay.addEventListener('click',async()=>{
    if(busy||!quoteKey)return;
    busy=true;pay.disabled=true;quoteButton.disabled=true;
    try{
      const data=current(); if(JSON.stringify(data)!==snapshot)throw new Error('Cart changed. Calculate again.');
      const result=await request({...data,action:'checkout',quoteKey});
      if(JSON.stringify(current())!==snapshot)throw new Error('Cart changed. Calculate again.');
      const url=new URL(result.checkoutUrl);
      if(url.protocol!=='https:'||url.hostname!=='sandbox.square.link')throw new Error('Unexpected checkout address.');
      window.location.assign(url.href);
    }catch(e){invalidate();feedback.textContent=e.message;busy=false;quoteButton.disabled=false;}
  });
})();

/* Position Xero: /sign-up, card sign-up with Paystack subscriptions
   (owner, 2 December 2026: "when people pick a package it does the paystack
   thing, I dont want to have to chase after money each month ... have them
   sign a contract or something on the website and agree to terms and
   conditions etc").

   - ?package=minimum|standard|growth|full-house&billing=monthly|yearly
     preselects the choice.
   - Each package and billing is a Paystack plan (PLANS below). Paystack's
     inline popup starts the subscription with the plan code: the first
     payment now, then the same amount every month or year on that date.
     No card detail ever touches this site.
   - The agreement tick is required. Its acceptance (agreement version, the
     time, name, business) travels with the payment as Paystack metadata,
     and a copy goes to hello@ through /api/form.php, once when the visitor
     goes to pay (an abandoned sign-up is a lead) and once when Paystack
     confirms the payment.
   - Visitors shown US dollar prices (html.px-usd, set by the currency head
     snippet) see a WhatsApp route first: Paystack South Africa charges in
     rand only, and the owner's dollar prices are rand divided by 10.
   - After payment, "Send us your details" opens /get-started with the
     package, billing and contact details filled in (sessionStorage).
   - Until PAYSTACK_KEY is set, the pay button explains and offers WhatsApp.

   Prices: the special prices until 31 January 2027 (task T-91 changes them
   and the plan codes on 1 February: new plans, old subscribers keep theirs).
   Bump ?v= on public/sign-up.html when this file changes. */
(function () {
  var form = document.getElementById('suForm');
  if (!form) return;

  var PAYSTACK_KEY = 'pk_live_71984530968587caaff91fe7ecd96b26cfb99a7a'; /* public key (pk_live_...), safe to publish */
  var PLANS = {          /* Paystack plan codes (PLN_...) */
    'minimum-monthly': 'PLN_4uxy070to7csvsy', 'minimum-yearly': 'PLN_ah3gzdiz5xcjttx',
    'standard-monthly': 'PLN_xdwq81w9mlgg7uf', 'standard-yearly': 'PLN_lgrol5d8a132n0n',
    'growth-monthly': 'PLN_ali98syi1flve0r', 'growth-yearly': 'PLN_bcmorgx5vym6zmr',
    'full-house-monthly': 'PLN_55z2s2mp8kh2sbk', 'full-house-yearly': 'PLN_ozqf27z49whlm48'
  };
  var AGREEMENT = 'Subscription agreement v1 (2 December 2026)';
  var PKG = {
    'minimum': { name: 'Minimum', monthly: 499, yearly: 5489 },
    'standard': { name: 'Standard', monthly: 999, yearly: 10989 },
    'growth': { name: 'Growth', monthly: 1499, yearly: 16489 },
    'full-house': { name: 'Full House', monthly: 4999, yearly: 54989 }
  };
  var WA = 'https://wa.me/27662412155?text=';
  var FORMSUBMIT = '/api/form.php'; /* our own handler, public/api/form.php (FormSubmit went down 8 Dec 2026) */

  var sum = form.querySelector('[data-su-sum]');
  var err = form.querySelector('[data-su-error]');
  var pay = form.querySelector('[data-su-pay]');
  var done = document.getElementById('suDone');
  var usd = document.querySelector('[data-su-usd]');
  var busy = false;

  function rand(n) { return 'R' + String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
  function val(name) { var el = form.elements[name]; return el ? String(el.value || '').trim() : ''; }
  function picked(name) { var el = form.querySelector('input[name="' + name + '"]:checked'); return el ? el.value : ''; }
  function choice() {
    var slug = picked('package') || 'standard';
    var billing = picked('billing') === 'yearly' ? 'yearly' : 'monthly';
    var p = PKG[slug];
    return { slug: slug, billing: billing, name: p.name, amount: p[billing], plan: PLANS[slug + '-' + billing] || '' };
  }
  function setAll(sel, text) { var els = document.querySelectorAll(sel); for (var i = 0; i < els.length; i++) els[i].textContent = text; }
  function track(event, params) { if (typeof gtag === 'function') { try { gtag('event', event, params); } catch (e) {} } }
  function waText(c) { return WA + encodeURIComponent('Hi Position Xero, I\'d like to sign up for the ' + c.name + ' package, paid ' + c.billing + ' (' + rand(c.amount) + (c.billing === 'yearly' ? ' a year' : ' a month') + ').'); }

  /* ?package= and ?billing= preselect */
  try {
    var q = new URLSearchParams(window.location.search);
    var wantP = (q.get('package') || '').toLowerCase().replace(/[\s_+]+/g, '-');
    if (wantP === 'fullhouse') wantP = 'full-house';
    var wantB = (q.get('billing') || '').toLowerCase();
    var rp = PKG[wantP] && form.querySelector('input[name="package"][value="' + wantP + '"]');
    if (rp) rp.checked = true;
    var rb = (wantB === 'yearly' || wantB === 'monthly') && form.querySelector('input[name="billing"][value="' + wantB + '"]');
    if (rb) rb.checked = true;
  } catch (e) {}

  function update() {
    var c = choice();
    var each = c.billing === 'yearly' ? ' a year' : ' a month';
    for (var slug in PKG) setAll('[data-su-each="' + slug + '"]', rand(PKG[slug][c.billing]) + each);
    setAll('[data-su-today]', rand(c.amount));
    setAll('[data-su-charge]', rand(c.amount) + each);
    setAll('[data-su-late]', c.billing === 'yearly' ? 'or we add a free month to the end of your year' : 'or your first month is free');
    setAll('[data-su-then]', c.billing === 'yearly' ? 'the same once a year on the same date' : 'the same on the same date every month');
    if (sum) {
      sum.innerHTML = '';
      var b = document.createElement('strong');
      b.textContent = c.name + ', paid ' + c.billing + ':';
      sum.appendChild(b);
      sum.appendChild(document.createTextNode(' ' + rand(c.amount) + ' today, then ' + rand(c.amount) +
        (c.billing === 'yearly' ? ' once a year on the same date' : ' on the same date every month') + ' until you cancel.'));
    }
    var wa = document.querySelector('[data-su-usd-wa]');
    if (wa) wa.href = WA + encodeURIComponent('Hi Position Xero, I\'d like to sign up for the ' + c.name + ' package from outside South Africa.');
  }
  form.addEventListener('change', function (e) { if (e.target && (e.target.name === 'package' || e.target.name === 'billing')) update(); });
  update();

  /* outside South Africa: WhatsApp first, the rand form one tap away */
  if (usd && document.documentElement.classList.contains('px-usd')) {
    usd.hidden = false;
    form.hidden = true;
    var zar = usd.querySelector('[data-su-zar]');
    if (zar) zar.addEventListener('click', function () {
      try { localStorage.setItem('px-currency', 'zar'); } catch (e) {}
      document.documentElement.classList.remove('px-usd');
      document.documentElement.classList.add('px-zar');
      usd.hidden = true;
      form.hidden = false;
      var first = form.querySelector('input[name="package"]:checked') || form.querySelector('input');
      if (first) first.focus();
    });
  }

  function showError(text, c) {
    err.hidden = false;
    err.textContent = text + ' ';
    if (c) {
      var a = document.createElement('a');
      a.href = waText(c); a.target = '_blank'; a.rel = 'noopener';
      a.textContent = 'WhatsApp us to sign up';
      a.setAttribute('data-lead-location', 'sign-up-error');
      a.setAttribute('data-lead-package', c.name);
      err.appendChild(a);
      err.appendChild(document.createTextNode('.'));
    }
  }

  function record(kind, c, extra) {
    var data = {
      _subject: kind + ': ' + c.name + ' (' + c.billing + ') - ' + val('business'),
      _template: 'table',
      _captcha: 'false',
      'Status': kind,
      'Package': c.name + ', paid ' + c.billing + ' (' + rand(c.amount) + (c.billing === 'yearly' ? ' a year' : ' a month') + ')',
      'Business name': val('business'),
      'Name': val('name'),
      'Cell or WhatsApp': val('cell'),
      'email': val('email'),
      'Agreement': AGREEMENT + ' accepted by ticking the box',
      'Accepted at': acceptedAt,
      'Page': window.location.href
    };
    for (var k in extra) data[k] = extra[k];
    try {
      fetch(FORMSUBMIT, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(data), keepalive: true }).catch(function () {});
    } catch (e) {}
  }

  var acceptedAt = '';
  var popupJs = null;
  function loadPaystack(cb) {
    if (window.PaystackPop) return cb(true);
    if (!popupJs) {
      popupJs = document.createElement('script');
      popupJs.src = 'https://js.paystack.co/v2/inline.js';
      popupJs.async = true;
      document.head.appendChild(popupJs);
    }
    popupJs.addEventListener('load', function () { cb(!!window.PaystackPop); });
    popupJs.addEventListener('error', function () { cb(false); });
  }

  function setBusy(on) {
    busy = on;
    pay.classList.toggle('su-pay-busy', on);
    pay.setAttribute('aria-busy', on ? 'true' : 'false');
  }

  function paid(c, ref) {
    try {
      sessionStorage.setItem('px-signup', JSON.stringify({
        package: c.name, billing: c.billing === 'yearly' ? 'Yearly' : 'Monthly',
        business: val('business'), name: val('name'), cell: val('cell'), email: val('email'), ref: ref
      }));
    } catch (e) {}
    record('PAID sign-up', c, { 'Paystack reference': ref });
    track('purchase', { transaction_id: ref, currency: 'ZAR', value: c.amount, items: [{ item_id: c.slug + '-' + c.billing, item_name: c.name + ' (' + c.billing + ')', price: c.amount, quantity: 1 }] });
    form.hidden = true;
    done.hidden = false;
    var em = done.querySelector('[data-su-done-email]'); if (em) em.textContent = val('email');
    var rf = done.querySelector('[data-su-done-ref]'); if (rf) rf.textContent = ref || 'in your Paystack email';
    var next = done.querySelector('[data-su-next]');
    if (next) next.href = '/get-started?package=' + c.slug + '&billing=' + c.billing + '&signup=paid';
    done.focus();
    done.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (busy) return;
    err.hidden = true;
    var c = choice();
    if (!form.checkValidity()) {
      var bad = form.querySelector('input:invalid');
      showError(bad && bad.name === 'agree' ? 'Please tick the box to agree to the subscription agreement.' : 'Please fill in your business name, your name, your cell number and a valid email.');
      if (bad) bad.focus();
      return;
    }
    if (!PAYSTACK_KEY || !c.plan) {
      showError('Card sign-up opens very soon.', c);
      return;
    }
    acceptedAt = new Date().toISOString();
    record('Sign-up started (going to pay)', c, {});
    track('begin_checkout', { currency: 'ZAR', value: c.amount, items: [{ item_id: c.slug + '-' + c.billing, item_name: c.name + ' (' + c.billing + ')', price: c.amount, quantity: 1 }] });
    setBusy(true);
    var parts = val('name').split(/\s+/);
    loadPaystack(function (ok) {
      if (!ok) { setBusy(false); showError('The card window did not load. Check your connection and try again, or', c); return; }
      try {
        new window.PaystackPop().newTransaction({
          key: PAYSTACK_KEY,
          email: val('email'),
          planCode: c.plan,
          firstName: parts[0] || '',
          lastName: parts.slice(1).join(' '),
          phone: val('cell'),
          channels: ['card'],
          metadata: {
            business: val('business'), package: c.name, billing: c.billing, cell: val('cell'),
            agreement: AGREEMENT, accepted_at: acceptedAt, accepted_by: val('name'),
            custom_fields: [
              { display_name: 'Business', variable_name: 'business', value: val('business') },
              { display_name: 'Package', variable_name: 'package', value: c.name + ' (' + c.billing + ')' },
              { display_name: 'Cell', variable_name: 'cell', value: val('cell') },
              { display_name: 'Agreement', variable_name: 'agreement', value: AGREEMENT + ', accepted by ' + val('name') + ' at ' + acceptedAt }
            ]
          },
          onSuccess: function (t) { setBusy(false); paid(c, (t && (t.reference || t.trxref)) || ''); },
          onCancel: function () { setBusy(false); showError('Payment not finished, so nothing was charged. Your details are still here: try again, or', c); },
          onError: function () { setBusy(false); showError('Paystack could not start the payment. Try again in a minute, or', c); }
        });
      } catch (x) {
        setBusy(false);
        showError('Paystack could not start the payment. Try again in a minute, or', c);
      }
    });
  });
})();

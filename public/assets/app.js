(() => {
  const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => [...r.querySelectorAll(s)];
  // translations come from the server (window.BB_I18N); the English text is the key and the fallback
  const T = (k, p) => { let s = (window.BB_I18N && window.BB_I18N.s && window.BB_I18N.s[k]) || k; for (const x in (p || {})) s = s.split('{' + x + '}').join(p[x]); return s; };

  // mobile nav
  $('#burger')?.addEventListener('click', () => $('#nav').classList.toggle('open'));

  // product gallery: thumbnails swap the main picture, a click on the picture opens it full screen
  const main = $('.gal-main');
  if (main) {
    const thumbs = $$('.gal-th button');
    const srcs = thumbs.length ? thumbs.map(b => b.dataset.src) : $$('img', main).map(i => i.getAttribute('src'));
    const alt = $('img', main)?.alt || '';
    let cur = 0, box, big, count, startX = null;
    const clickable = () => {
      const on = !!$('img', main);
      main.classList.toggle('zoom', on);
      if (on) { main.tabIndex = 0; main.setAttribute('role', 'button'); main.setAttribute('aria-label', T('Enlarge image')); }
    };
    const pick = i => {
      cur = (i + srcs.length) % srcs.length;
      const im = new Image(); im.src = srcs[cur]; im.alt = alt; main.replaceChildren(im);
      thumbs.forEach((x, n) => x.classList.toggle('on', n === cur));
      clickable();
      if (box) { big.src = srcs[cur]; count.textContent = (cur + 1) + ' / ' + srcs.length; }
    };
    const build = () => {
      box = document.createElement('dialog'); box.className = 'lb';
      big = new Image(); big.alt = alt;
      count = document.createElement('span'); count.className = 'lb-n';
      const btn = (cls, text, label, fn) => {
        const b = document.createElement('button'); b.type = 'button'; b.className = cls; b.textContent = text; b.setAttribute('aria-label', T(label));
        b.addEventListener('click', fn); return b;
      };
      box.append(big, btn('lb-x', '×', 'Close', () => box.close()));
      if (srcs.length > 1) box.append(btn('lb-prev', '‹', 'Previous image', () => pick(cur - 1)), btn('lb-next', '›', 'Next image', () => pick(cur + 1)), count);
      box.addEventListener('click', e => { if (e.target === box) box.close(); });
      box.addEventListener('keydown', e => {
        if (srcs.length > 1 && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) { e.preventDefault(); pick(cur + (e.key === 'ArrowRight' ? 1 : -1)); }
      });
      box.addEventListener('touchstart', e => { startX = e.touches.length === 1 ? e.touches[0].clientX : null; }, { passive: true });
      box.addEventListener('touchend', e => {
        const dx = startX === null ? 0 : e.changedTouches[0].clientX - startX;
        if (srcs.length > 1 && Math.abs(dx) > 50) pick(cur + (dx < 0 ? 1 : -1));
      }, { passive: true });
      document.body.append(box);
    };
    const open = () => {
      const shown = $('img', main); if (!shown) return;
      if (!box) build();
      pick(Math.max(0, srcs.indexOf(shown.getAttribute('src'))));
      box.showModal();
    };
    main.addEventListener('click', open);
    main.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(); } });
    thumbs.forEach((b, n) => b.addEventListener('click', () => pick(n)));
    clickable();
  }

  // quantity steppers
  $$('.qty').forEach(q => {
    const i = $('input', q);
    $$('button', q).forEach(b => b.addEventListener('click', () => {
      i.value = Math.max(1, Math.min(+i.max || 999, (+i.value || 1) + (b.dataset.d === '+' ? 1 : -1)));
      i.dispatchEvent(new Event('change', { bubbles: true }));
    }));
  });
  $$('form[data-autosubmit] .qty input').forEach(i => i.addEventListener('change', () => i.form.submit()));

  // copy to clipboard
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-copy]');
    if (!b) return;
    const v = b.dataset.copy;
    (navigator.clipboard ? navigator.clipboard.writeText(v) : Promise.reject()).catch(() => {
      const t = document.createElement('textarea'); t.value = v; document.body.append(t); t.select(); document.execCommand('copy'); t.remove();
    });
    const old = b.innerHTML; b.textContent = T('Copied ✓'); setTimeout(() => b.innerHTML = old, 1400);
  });

  // repeaters
  $$('[data-repeat]').forEach(box => {
    const tpl = $('template', box), list = $('.ed-rep', box);
    $('[data-add]', box).addEventListener('click', () => list.append(tpl.content.cloneNode(true)));
    list.addEventListener('click', e => { if (e.target.closest('[data-del]')) e.target.closest('.rep-row').remove(); });
  });

  // image preview
  $$('input[type=file][data-preview]').forEach(f => f.addEventListener('change', () => {
    const box = $(f.dataset.preview); if (!box) return; box.innerHTML = '';
    [...f.files].slice(0, 12).forEach(file => { const im = new Image(); im.src = URL.createObjectURL(file); box.append(im); });
  }));

  // tabs (client side)
  $$('[data-tabs]').forEach(w => {
    const btns = $$('[data-tab]', w), panes = $$('[data-pane]', w);
    const show = n => { btns.forEach(b => b.classList.toggle('on', b.dataset.tab === n)); panes.forEach(p => p.hidden = p.dataset.pane !== n); const h = $('input[data-tabval]', w); if (h) h.value = n; };
    btns.forEach(b => b.addEventListener('click', () => show(b.dataset.tab)));
    show(w.dataset.tabs || btns[0]?.dataset.tab);
  });

  // formatted text editor (Site pages): the textarea stays as the field that is sent
  $$('[data-rich]').forEach(box => {
    const area = $('textarea', box), bar = $('.rich-bar', box), ed = document.createElement('div');
    ed.className = 'rich rich-ed'; ed.contentEditable = 'true'; ed.lang = area.lang;
    ed.setAttribute('role', 'textbox'); ed.setAttribute('aria-multiline', 'true'); ed.setAttribute('aria-label', area.getAttribute('aria-label'));
    ed.innerHTML = area.value;   // cleaned on the server
    ed.style.minHeight = area.rows * 1.6 + 'em';
    area.after(ed); area.hidden = true; bar.hidden = false;
    area.form.insertAdjacentHTML('beforeend', '<input type="hidden" name="rich" value="1">');
    document.execCommand('defaultParagraphSeparator', false, 'p');
    let range = null;
    const sync = () => { area.value = ed.innerHTML; };
    const keep = () => { const s = getSelection(); if (s.rangeCount && ed.contains(s.anchorNode)) range = s.getRangeAt(0).cloneRange(); };
    document.addEventListener('selectionchange', keep);
    bar.addEventListener('pointerdown', keep); bar.addEventListener('focusin', keep);   // before a menu takes the focus
    const run = (cmd, val) => {
      ed.focus();
      if (range) { const s = getSelection(); s.removeAllRanges(); s.addRange(range); }
      document.execCommand('styleWithCSS', false, false);
      document.execCommand('defaultParagraphSeparator', false, 'p');
      document.execCommand(cmd, false, val);
      if (cmd === 'removeFormat') { document.execCommand('formatBlock', false, 'p'); $$('span', ed).forEach(x => { if (getSelection().containsNode(x, true)) x.replaceWith(...x.childNodes); }); }
      // the browser marks sizes with <font size>: turn them into size classes
      $$('font[size]', ed).forEach(f => {
        const span = document.createElement('span'); span.className = 'fs-' + ({ 2: 's', 3: 'm', 5: 'l', 6: 'xl' }[f.getAttribute('size')] || 'm');
        $$('span', f).forEach(x => x.replaceWith(...x.childNodes));
        span.append(...f.childNodes); f.replaceWith(span); getSelection().selectAllChildren(span);
      });
      sync();
    };
    bar.addEventListener('mousedown', e => { if (e.target.closest('button')) e.preventDefault(); });
    bar.addEventListener('click', e => { const b = e.target.closest('[data-cmd]'); if (b) run(b.dataset.cmd); });
    $$('select', bar).forEach(s => s.addEventListener('change', () => { if (s.value) run('style' in s.dataset ? 'formatBlock' : 'fontSize', s.value); s.value = ''; }));
    // paste as plain text, so styles from other sites do not come along
    ed.addEventListener('paste', e => { e.preventDefault(); document.execCommand('insertText', false, e.clipboardData.getData('text/plain')); });
    ed.addEventListener('drop', e => e.preventDefault());
    ed.addEventListener('input', sync);
    area.form.addEventListener('submit', sync);
  });

  // My products: search, category and status filters, card / list view (the choice is remembered in this browser)
  $$('[data-plist]').forEach(box => {
    const q = $('[data-q]', box), cat = $('[data-cat]', box), status = $('[data-status]', box), list = $('[data-items]', box), none = $('[data-none]', box);
    const cards = $$('.pcard', list), views = $$('[data-view]', box);
    const norm = s => s.toLocaleLowerCase('ru-RU').replace(/ё/g, 'е');
    const filter = () => {
      const words = norm(q.value).split(/\s+/).filter(Boolean);
      let shown = 0;
      cards.forEach(c => {
        const text = norm(c.dataset.text);
        const ok = words.every(w => text.includes(w)) && (!cat.value || c.dataset.cat === cat.value) && (!status.value || c.dataset.status === status.value);
        c.hidden = !ok; if (ok) shown++;
      });
      none.hidden = shown > 0;
    };
    const view = name => {
      list.classList.toggle('plist-rows', name === 'list');
      views.forEach(b => { const on = b.dataset.view === name; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on); });
    };
    views.forEach(b => b.addEventListener('click', () => { view(b.dataset.view); try { localStorage.setItem('bb_products_view', b.dataset.view); } catch (e) {} }));
    q.addEventListener('input', filter); cat.addEventListener('change', filter); status.addEventListener('change', filter);
    let saved = null; try { saved = localStorage.getItem('bb_products_view'); } catch (e) {}
    view(saved === 'list' ? 'list' : 'cards');
    $('.plist-bar', box).hidden = false;
    filter();   // the browser may keep typed values after Back
  });

  // confirm
  document.addEventListener('submit', e => { const c = e.target.dataset.confirm; if (c && !confirm(c)) e.preventDefault(); });

  // set price = sum of ticked products
  const st = $('#set-total');
  if (st) {
    const boxes = $$('input[data-price]', st.closest('form'));
    const calc = () => { st.textContent = boxes.reduce((s, b) => s + (b.checked ? +b.dataset.price : 0), 0).toLocaleString('ru-RU') + ' ₽'; };
    boxes.forEach(b => b.addEventListener('change', calc)); calc();
  }

  // product form: show how the margin is split
  const sp = $('#split');
  if (sp) {
    const pr = $('#f-price'), pm = $('#f-promo'), out = $('#split-out'), pct = +sp.dataset.pct || 0;
    const f = n => Math.round(n).toLocaleString('ru-RU') + ' ₽';
    const calc = () => {
      const a = +pr.value || 0, b = +pm.value || 0;
      if (!a || !b || b >= a) { out.textContent = a ? T('Without a promo price the whole price goes to you.') : ''; return; }
      const m = a - b, fee = m * pct / 100;
      out.textContent = T('Direct sale: you receive {you} · platform {fee}. Via a blogger: you receive {promo} · blogger {blogger} · platform {fee}.', { you: f(a - fee), fee: f(fee), promo: f(b), blogger: f(m - fee) });
    };
    pr.addEventListener('input', calc); pm.addEventListener('input', calc); calc();
  }

  // toasts + in-place toggles (Watch later, Collect): no page jump
  const toast = (msg, type) => {
    let box = $('#toasts');
    if (!box) { box = document.createElement('div'); box.id = 'toasts'; box.setAttribute('aria-live', 'polite'); document.body.append(box); }
    const t = document.createElement('div'); t.className = 'toast ' + (type || ''); t.textContent = msg; box.append(t);
    requestAnimationFrame(() => t.classList.add('in'));
    setTimeout(() => { t.classList.remove('in'); setTimeout(() => t.remove(), 300); }, 2600);
  };
  document.addEventListener('submit', async e => {
    const f = e.target;
    if (!/\/do\/(wish|collect)$/.test(f.getAttribute('action') || '')) return;
    e.preventDefault();
    const btn = $('button', f); if (btn) btn.disabled = true;
    try {
      const r = await fetch(f.action, { method: 'POST', body: new FormData(f), headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' });
      if (r.status === 401) { location.href = '/login'; return; }
      if (!r.ok) { toast(T('Something went wrong. Please try again.'), 'bad'); return; }
      const j = await r.json();
      (j.msgs || []).forEach(([type, msg]) => toast(msg, type));
      const on = j.state && j.state.on;
      if (btn && j.state && typeof on === 'boolean') {
        btn.classList.toggle('on', on);
        if (f.action.endsWith('/collect')) btn.classList.toggle('dark', !on);
        const lbl = $('.lbl', btn); if (lbl && btn.dataset.on) lbl.textContent = on ? btn.dataset.on : btn.dataset.off;
      }
      if (j.state && typeof j.state.count === 'number') {
        const tool = $('.tool[href="/watch"]'); const old = tool && $('i', tool);
        if (tool) { if (j.state.count) { if (old) old.textContent = j.state.count; else tool.insertAdjacentHTML('beforeend', '<i>' + j.state.count + '</i>'); } else if (old) old.remove(); }
      }
    } catch (err) { f.submit(); }
    finally { if (btn) btn.disabled = false; }
  });

  // chat scroll
  const m = $('.msgs'); if (m) m.scrollTop = m.scrollHeight;
  // product importer: show the chosen file name; continue a running import by itself
  $$('input[type=file][data-pick]').forEach(i => i.addEventListener('change', () => { const t = $(i.dataset.pick); if (t) t.textContent = i.files[0] ? i.files[0].name : ''; }));
  $$('form[data-autorun]').forEach(f => setTimeout(() => f.submit(), 400));

})();

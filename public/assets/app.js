(() => {
    'use strict';
    const $ = (s, el = document) => el.querySelector(s);
    const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
    const store = {
        get(k) { try { return localStorage.getItem(k); } catch { return null; } },
        set(k, v) { try { localStorage.setItem(k, v); } catch { /* ignore */ } },
    };

    document.documentElement.classList.add('js');

    // --- Event log: filters apply as soon as they change -------------------
    const filters = $('#filters');
    if (filters) {
        const submit = () => {
            // Leave out empty fields so the URL only holds active filters.
            $$('select, input[type=search]', filters).forEach(el => { el.disabled = el.value === ''; });
            filters.submit();
        };
        $$('select, input[type=checkbox]', filters).forEach(el => el.addEventListener('change', submit));
        const search = $('input[type=search]', filters);
        let timer;
        search.addEventListener('input', () => {
            clearTimeout(timer);
            // A cleared search (also via the ✕ in the field) applies at once.
            timer = setTimeout(submit, search.value === '' ? 0 : 600);
        });
        search.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); clearTimeout(timer); submit(); } });
        if (search.value !== '' && document.activeElement === document.body && new URLSearchParams(location.search).has('q')) {
            // Keep typing after the page reloads for a search.
            search.focus();
            search.setSelectionRange(search.value.length, search.value.length);
        }
    }

    // --- Event log: live update -------------------------------------------
    const live = $('#live');
    if (live) {
        live.checked = store.get('sia.live') !== '0';
        live.addEventListener('change', () => store.set('sia.live', live.checked ? '1' : '0'));
        const lastId = Number(live.dataset.lastId || 0);
        const firstPage = !new URLSearchParams(location.search).get('page');
        setInterval(async () => {
            try {
                const r = await fetch('api.php' + (live.dataset.all ? '?all=1' : ''), { credentials: 'same-origin' });
                if (!r.ok) return;
                const j = await r.json();
                if (j.last_id > lastId && live.checked && firstPage) location.reload();
            } catch { /* offline */ }
        }, 5000);
    }

    // --- Transmitter: key handling ----------------------------------------
    const keyFormat = $('#key_format');
    const keyInput = $('#enc_key');
    if (keyFormat && keyInput) {
        const info = $('#key_info');
        const update = () => {
            const fmt = keyFormat.value;
            const k = keyInput.value.replace(/\s+/g, '');
            keyInput.disabled = fmt === 'none';
            let msg = '';
            if (fmt === 'hex') {
                const ok = /^[0-9a-fA-F]*$/.test(k) && [32, 48, 64].includes(k.length);
                msg = ok ? `OK – AES-${k.length * 4}` : `${k.length} characters – needs 32, 48 or 64 hex characters`;
            } else if (fmt === 'ascii') {
                const ok = [16, 24, 32].includes(keyInput.value.length);
                msg = ok ? `OK – AES-${keyInput.value.length * 8}` : `${keyInput.value.length} characters – needs 16, 24 or 32`;
            }
            info.textContent = msg;
        };
        keyFormat.addEventListener('change', update);
        keyInput.addEventListener('input', update);
        $('#key_toggle').addEventListener('click', () => {
            keyInput.type = keyInput.type === 'password' ? 'text' : 'password';
        });
        $$('#keygen button').forEach(b => b.addEventListener('click', () => {
            const bytes = Number(b.dataset.bits) / 8;
            const rnd = crypto.getRandomValues(new Uint8Array(bytes));
            let key;
            if (b.dataset.gen === 'hex') {
                key = Array.from(rnd, x => x.toString(16).padStart(2, '0')).join('').toUpperCase();
            } else {
                // Letters and digits only, so the key is easy to type into a panel.
                const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
                const out = [];
                while (out.length < bytes) {
                    const v = crypto.getRandomValues(new Uint8Array(1))[0];
                    if (v < 256 - (256 % chars.length)) out.push(chars[v % chars.length]);
                }
                key = out.join('');
            }
            keyFormat.value = b.dataset.gen;
            keyInput.disabled = false;
            keyInput.value = key;
            keyInput.type = 'text';
            update();
        }));
        update();
    }

    // --- Transmitter: show the code list of the selected profile -----------
    const profile = $('select[name=profile]');
    if (profile) {
        const showProfile = () => $$('.profile-codes').forEach(d => { d.hidden = d.dataset.profile !== profile.value; });
        profile.addEventListener('change', showProfile);
        showProfile();
        $$('.code-filter').forEach(f => f.addEventListener('input', () => {
            const q = f.value.trim().toLowerCase();
            $$('tbody tr', f.closest('details')).forEach(tr => {
                tr.hidden = q !== '' && !tr.textContent.toLowerCase().includes(q);
            });
        }));
    }

    // --- Transmitter: section rows ---------------------------------------
    $$('.add-row').forEach(btn => btn.addEventListener('click', () => {
        const tbody = $(`table.sections[data-kind="${btn.dataset.kind}"] tbody`);
        const last = tbody.lastElementChild;
        const row = last.cloneNode(true);
        $$('input', row).forEach(i => { i.value = ''; });
        const n = Number($('input.num', last).value);
        if (n) $('input.num', row).value = n + 1;
        tbody.appendChild(row);
        $('td:nth-child(2) input', row).focus();
    }));
    document.addEventListener('click', e => {
        const rm = e.target.closest('table.sections .rm');
        if (!rm) return;
        const tr = rm.closest('tr');
        if (tr.parentElement.children.length > 1) tr.remove();
        else $$('input', tr).forEach(i => { i.value = ''; });
    });

    // --- Rule: presets and action fields ---------------------------------
    const codes = $('#codes');
    if (codes) {
        const list = () => codes.value.split(/[\s,;]+/).map(s => s.trim().toUpperCase()).filter(Boolean);
        const boxes = $$('#presets input');
        const sync = () => {
            const cur = new Set(list());
            boxes.forEach(b => { b.checked = b.dataset.codes.split(',').every(c => cur.has(c)); });
        };
        boxes.forEach(b => b.addEventListener('change', () => {
            const preset = b.dataset.codes.split(',');
            let cur = list().filter(c => c !== '*' || b.checked === false);
            if (b.checked) preset.forEach(c => { if (!cur.includes(c)) cur.push(c); });
            else cur = cur.filter(c => !preset.includes(c));
            codes.value = cur.join(',');
            sync();
        }));
        codes.addEventListener('input', sync);
        sync();
    }
    const actionType = $('#action_type');
    if (actionType) {
        const show = () => $$('.action-fields').forEach(f => {
            const on = f.dataset.type === actionType.value;
            f.hidden = !on;
            $$('input, select, textarea', f).forEach(i => { i.disabled = !on; });
        });
        actionType.addEventListener('change', show);
        show();
        const prio = $('#po_priority');
        const emerg = () => $$('.emergency').forEach(el => { el.hidden = prio.value !== '2'; });
        prio.addEventListener('change', emerg);
        emerg();
    }
})();

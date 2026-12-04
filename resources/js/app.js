import '@fontsource-variable/inter';
import * as bootstrap from 'bootstrap';
import { Chart, LineController, LineElement, PointElement, LinearScale, CategoryScale, Tooltip, Legend, Filler } from 'chart.js';

Chart.register(LineController, LineElement, PointElement, LinearScale, CategoryScale, Tooltip, Legend, Filler);
window.bootstrap = bootstrap;

const body = document.body;
const safe = (fn) => { try { return fn(); } catch (e) { return null; } };

/* ---- Sidebar: collapsible on desktop, drawer on mobile ---- */
const mq = window.matchMedia('(max-width: 991.98px)');
if (safe(() => localStorage.getItem('sidebar') === 'collapsed') && !mq.matches) body.classList.add('sidebar-collapsed');
document.querySelectorAll('[data-sidebar-toggle]').forEach((btn) => {
    btn.addEventListener('click', () => {
        if (mq.matches) {
            const open = body.classList.toggle('sidebar-open');
            btn.setAttribute('aria-expanded', String(open));
        } else {
            const collapsed = body.classList.toggle('sidebar-collapsed');
            btn.setAttribute('aria-expanded', String(!collapsed));
            safe(() => localStorage.setItem('sidebar', collapsed ? 'collapsed' : 'expanded'));
        }
    });
});
document.querySelector('.app-backdrop')?.addEventListener('click', () => body.classList.remove('sidebar-open'));
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') body.classList.remove('sidebar-open'); });

/* ---- Client selector: remember selection via query string ---- */
document.querySelectorAll('[data-client-switch]').forEach((sel) => {
    sel.addEventListener('change', () => { window.location = sel.value; });
});

/* ---- Selects that navigate (no inline handlers: the CSP forbids them) ---- */
document.querySelectorAll('[data-nav-url]').forEach((sel) => {
    sel.addEventListener('change', () => { window.location = sel.dataset.navUrl + encodeURIComponent(sel.value); });
});
document.querySelectorAll('[data-select-on-click]').forEach((el) => {
    el.addEventListener('click', () => el.select());
});

/* ---- Confirmation modal for destructive/state-changing forms ---- */
const confirmEl = document.getElementById('confirmModal');
if (confirmEl) {
    const modal = bootstrap.Modal.getOrCreateInstance(confirmEl);
    let pending = null;
    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!form.matches('form[data-confirm]') || form.dataset.confirmed) return;
        e.preventDefault();
        pending = form;
        confirmEl.querySelector('[data-confirm-title]').textContent = form.dataset.confirmTitle || 'Please confirm';
        confirmEl.querySelector('[data-confirm-text]').textContent = form.dataset.confirm;
        const ok = confirmEl.querySelector('[data-confirm-ok]');
        ok.textContent = form.dataset.confirmButton || 'Confirm';
        ok.className = 'btn ' + (form.dataset.confirmVariant === 'danger' ? 'btn-danger' : 'btn-primary');
        modal.show();
    });
    confirmEl.querySelector('[data-confirm-ok]').addEventListener('click', () => {
        if (!pending) return;
        pending.dataset.confirmed = '1';
        modal.hide();
        pending.requestSubmit();
    });
}

/* ---- Loading state on submit buttons (prevents repeat submissions) ---- */
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (e.defaultPrevented || !(form instanceof HTMLFormElement)) return;
    const btn = e.submitter?.matches('[data-loading-text]') ? e.submitter : form.querySelector('[data-loading-text]');
    if (!btn || form.dataset.submitting) return;
    form.dataset.submitting = '1';
    btn.classList.add('is-loading');
    btn.setAttribute('aria-busy', 'true');
    btn.dataset.original = btn.innerHTML;
    btn.innerHTML = '<span class="spinner" aria-hidden="true"></span> ' + btn.dataset.loadingText;
    setTimeout(() => { btn.disabled = true; }, 0);
});
window.addEventListener('pageshow', (e) => {
    if (!e.persisted) return;
    document.querySelectorAll('form[data-submitting]').forEach((f) => {
        delete f.dataset.submitting;
        const b = document.querySelector('[data-loading-text][aria-busy]') || f.querySelector('[data-loading-text]');
        if (b) { b.disabled = false; b.classList.remove('is-loading'); if (b.dataset.original) b.innerHTML = b.dataset.original; }
    });
});

/* ---- Auto-submit filters ---- */
document.querySelectorAll('[data-autosubmit]').forEach((el) => el.addEventListener('change', () => el.form.requestSubmit()));

/* ---- Metric toggle for charts ---- */
const css = (v) => getComputedStyle(document.documentElement).getPropertyValue(v).trim();
document.querySelectorAll('canvas[data-line-chart]').forEach((canvas) => {
    const cfg = JSON.parse(canvas.dataset.lineChart);
    const colors = { current: css('--app-primary'), previous: css('--app-warning') };
    let metric = cfg.defaultMetric;
    const fmt = (v) => (metric === 'ctr' ? v.toFixed(2) + '%' : metric === 'position' ? v.toFixed(1) : Math.round(v).toLocaleString());
    const build = () => ({
        labels: cfg.labels,
        datasets: [
            { label: cfg.names.current, data: cfg.metrics[metric].current, borderColor: colors.current, backgroundColor: colors.current + '22', fill: true, tension: .35, borderWidth: 2.5, pointRadius: 3, pointHoverRadius: 5 },
            { label: cfg.names.previous, data: cfg.metrics[metric].previous, borderColor: colors.previous, backgroundColor: 'transparent', tension: .35, borderWidth: 2, borderDash: [5, 4], pointRadius: 2, pointHoverRadius: 4 },
        ],
    });
    const chart = new Chart(canvas, {
        type: 'line',
        data: build(),
        options: {
            responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { title: (items) => cfg.tooltips[items[0].dataIndex] ?? items[0].label, label: (c) => `${c.dataset.label}: ${c.parsed.y === null ? 'no data' : fmt(c.parsed.y)}` } },
            },
            scales: {
                x: { grid: { display: false }, ticks: { color: '#868d9c' } },
                y: { beginAtZero: metric !== 'position', reverse: false, grid: { color: '#eef0f3' }, ticks: { color: '#868d9c', callback: (v) => fmt(v) } },
            },
        },
    });
    document.querySelectorAll('[data-chart-metric]').forEach((b) => b.addEventListener('click', () => {
        metric = b.dataset.chartMetric;
        document.querySelectorAll('[data-chart-metric]').forEach((x) => { x.classList.toggle('active', x === b); x.setAttribute('aria-pressed', String(x === b)); });
        chart.data = build();
        chart.options.scales.y.beginAtZero = metric !== 'position';
        chart.update();
    }));
});

/* ---- Tooltips ---- */
document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((el) => new bootstrap.Tooltip(el));

/* ---- Auto-dismiss flash messages ---- */
document.querySelectorAll('[data-autodismiss]').forEach((el) => setTimeout(() => el.remove(), 6000));

/* ---- Period form: keep a seven-day window consistent and mirror values into the POST (fetch) form ---- */
const periodForm = document.querySelector('[data-period-form]');
if (periodForm) {
    const f = (n) => periodForm.elements[n];
    const addDays = (iso, n) => { const d = new Date(iso + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); };
    const mirror = () => {
        const target = document.getElementById('fetchForm');
        if (!target) return;
        ['search_type', 'current_start', 'current_end', 'previous_start', 'previous_end'].forEach((n) => { if (target.elements[n] && f(n)) target.elements[n].value = f(n).value; });
        if (target.elements.include_query_pages && f('include_query_pages')) target.elements.include_query_pages.value = f('include_query_pages').checked ? '1' : '0';
    };
    f('current_start')?.addEventListener('change', () => {
        const s = f('current_start').value;
        if (!s) return;
        f('current_end').value = addDays(s, 6);
        f('previous_end').value = addDays(s, -1);
        f('previous_start').value = addDays(s, -7);
        mirror();
    });
    f('previous_start')?.addEventListener('change', () => { const s = f('previous_start').value; if (s) f('previous_end').value = addDays(s, 6); mirror(); });
    periodForm.addEventListener('input', mirror);
    periodForm.addEventListener('change', mirror);
    mirror();
}

/* ---- Analysis runner: calls the server one real stage at a time and renders the real returned state ---- */
const runner = document.querySelector('[data-analysis-runner]');
if (runner && runner.dataset.autostart === '1') {
    const url = runner.dataset.advanceUrl;
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    const icons = { done: 'circle-check', partial: 'triangle-alert', failed: 'circle-alert', running: 'loader-circle', pending: 'circle-dot' };
    const hint = document.getElementById('runHint');
    const cont = document.getElementById('runContinue');
    const paint = (state) => {
        state.stages.forEach((s) => {
            const li = runner.querySelector(`[data-stage="${s.key}"]`);
            if (!li) return;
            li.className = 'stage stage--' + s.status;
            li.querySelector('[data-note]').textContent = s.note ?? (s.status === 'running' ? 'In progress…' : s.status === 'pending' ? 'Waiting' : '');
            li.querySelector('[data-time]').textContent = s.seconds !== null ? (s.seconds >= 60 ? Math.floor(s.seconds / 60) + 'm ' + (s.seconds % 60) + 's' : s.seconds + 's') : '';
        });
        const badge = document.querySelector('#runBadge .status-badge');
        if (badge) { badge.textContent = state.badge.label; badge.className = 'status-badge status-badge--' + state.badge.tone; }
        document.getElementById('sumOpp').textContent = state.opportunities;
        document.getElementById('sumTasks').textContent = state.tasks;
    };
    let busy = false;
    const loop = async () => {
        if (busy) return;
        busy = true; cont.hidden = true; hint.textContent = 'Working… keep this page open. Progress is saved after every stage.';
        try {
            for (let i = 0; i < 80; i++) {
                const res = await fetch(url, { method: 'POST', headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                if (!res.ok) throw new Error(res.status === 419 ? 'Your session expired. Reload the page and press Continue.' : res.status === 403 ? 'You are not allowed to run this analysis.' : 'The server returned an error (' + res.status + ').');
                const state = await res.json();
                paint(state);
                if (state.terminal) { window.location.reload(); return; }
                await new Promise((r) => setTimeout(r, state.stage === 'generating' ? 150 : 50));
            }
            throw new Error('The analysis is taking longer than expected.');
        } catch (e) {
            hint.textContent = (e && e.message ? e.message : 'The connection was interrupted.') + ' Nothing is lost; press Continue to resume.';
            cont.hidden = false;
        } finally { busy = false; }
    };
    cont?.addEventListener('click', loop);
    loop();
}

/* ---- Copy to clipboard (task details / protected link) ---- */
document.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-copy]');
    if (!btn) return;
    const text = btn.dataset.copy;
    const orig = btn.innerHTML;
    try {
        if (navigator.clipboard && window.isSecureContext) { await navigator.clipboard.writeText(text); }
        else { const ta = document.createElement('textarea'); ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0'; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); ta.remove(); }
        btn.textContent = 'Copied';
    } catch (err) { btn.textContent = 'Copy failed'; }
    setTimeout(() => { btn.innerHTML = orig; }, 1800);
});

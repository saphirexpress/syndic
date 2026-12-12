/* Tableau de bord : graphiques Chart.js + actualisation automatique depuis /dashboard/data (JavaScript natif). */
(function () {
    'use strict';
    var root = document.getElementById('dashboard');
    if (!root) return;

    var COLORS = { income: '#198754', expense: '#dc3545', balance: '#0d6efd', fixed: '#6f42c1', variable: '#fd7e14', rest: '#adb5bd' };
    var nf = new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    var money = function (v) { return nf.format(v) + ' DH'; };
    var charts = {};
    var REFRESH_MS = 60000;

    function upsert(id, config) {
        var canvas = document.getElementById(id);
        if (!canvas || typeof Chart === 'undefined') return;
        if (charts[id]) {                       // mise à jour sans recréer (pas de clignotement)
            charts[id].data = config.data;
            charts[id].update();
        } else {
            charts[id] = new Chart(canvas.getContext('2d'), config);
        }
    }

    var moneyAxis = { ticks: { callback: function (v) { return nf.format(v); } }, beginAtZero: true };
    var tooltipMoney = { callbacks: { label: function (c) { return (c.dataset.label ? c.dataset.label + ' : ' : (c.label + ' : ')) + money(c.parsed.y !== undefined ? c.parsed.y : c.parsed); } } };

    function renderCharts(c) {
        if (typeof Chart === 'undefined') { document.getElementById('chart-error').classList.remove('d-none'); return; }
        upsert('chart-flows', {
            type: 'bar',
            data: { labels: c.flows.labels, datasets: [
                { label: 'Recettes', data: c.flows.income, backgroundColor: COLORS.income },
                { label: 'Dépenses', data: c.flows.expense, backgroundColor: COLORS.expense }
            ] },
            options: { responsive: true, maintainAspectRatio: false, scales: { y: moneyAxis }, plugins: { tooltip: tooltipMoney } }
        });
        upsert('chart-split', {
            type: 'doughnut',
            data: { labels: c.split.labels, datasets: [{ data: c.split.values, backgroundColor: [COLORS.fixed, COLORS.variable] }] },
            options: { responsive: true, maintainAspectRatio: false, plugins: { tooltip: tooltipMoney, legend: { position: 'bottom' } } }
        });
        upsert('chart-balance', {
            type: 'line',
            data: { labels: c.balance.labels, datasets: [{ label: 'Solde', data: c.balance.values, borderColor: COLORS.balance,
                backgroundColor: 'rgba(13,110,253,.12)', fill: true, tension: 0.25, pointRadius: 3 }] },
            options: { responsive: true, maintainAspectRatio: false, scales: { y: { ticks: moneyAxis.ticks } }, plugins: { tooltip: tooltipMoney, legend: { display: false } } }
        });
        document.getElementById('contrib-title').textContent = c.contrib.title;
        upsert('chart-contrib', {
            type: 'bar',
            data: { labels: c.contrib.labels, datasets: [
                { label: 'Payé', data: c.contrib.paid, backgroundColor: COLORS.income },
                { label: 'Reste dû', data: c.contrib.remaining, backgroundColor: COLORS.expense }
            ] },
            options: { responsive: true, maintainAspectRatio: false, scales: { x: { stacked: true }, y: Object.assign({ stacked: true }, moneyAxis) },
                plugins: { tooltip: tooltipMoney, legend: { position: 'bottom' } } }
        });
    }

    function renderKpis(k) {
        document.querySelectorAll('[data-kpi]').forEach(function (el) {
            var v = k[el.dataset.kpi];
            if (v === undefined) return;
            el.textContent = el.dataset.fmt === 'int' ? String(v) : money(v);
        });
        var bar = document.getElementById('rate-bar');
        if (bar && k.rate !== undefined) bar.style.width = k.rate + '%';
    }

    function renderLatest(rows) {
        var body = document.getElementById('latest-body');
        body.textContent = '';
        if (!rows.length) {
            var tr0 = document.createElement('tr'), td0 = document.createElement('td');
            td0.colSpan = 5; td0.className = 'text-center text-muted'; td0.textContent = 'Aucune opération.';
            tr0.appendChild(td0); body.appendChild(tr0); return;
        }
        rows.forEach(function (r) {
            var tr = document.createElement('tr');
            [r.date, r.label, r.context].forEach(function (t) { var td = document.createElement('td'); td.textContent = t; tr.appendChild(td); });
            var tdType = document.createElement('td'), b = document.createElement('span');
            b.className = 'badge text-bg-' + (r.type === 'income' ? 'success' : 'danger');
            b.textContent = r.type === 'income' ? 'Entrée' : 'Sortie';
            tdType.appendChild(b); tr.appendChild(tdType);
            var tdAmt = document.createElement('td'); tdAmt.className = 'text-end'; tdAmt.textContent = money(r.amount); tr.appendChild(tdAmt);
            body.appendChild(tr);   // textContent partout : aucune injection HTML possible
        });
    }

    function renderMine(m) {
        if (!m) return;
        var badge = document.getElementById('mine-badge'), rem = document.getElementById('mine-remaining');
        if (badge) {
            badge.className = 'badge text-bg-' + (m.up_to_date ? 'success' : 'danger');
            badge.textContent = m.up_to_date ? 'À jour' : m.overdue_count + ' cotisation(s) en retard';
        }
        if (rem) rem.textContent = money(m.remaining);
    }

    var busy = false;
    function refresh() {
        if (busy) return;
        busy = true;
        fetch(root.dataset.url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' })
            .then(function (r) {
                if (r.status === 401 || r.redirected) { window.location.href = '/login'; throw new Error('session'); }
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function (d) {
                renderKpis(d.kpis); renderCharts(d.charts); renderLatest(d.latest); renderMine(d.mine);
                document.getElementById('period-label').textContent = d.period.label;
                document.getElementById('updated').textContent = 'Mis à jour à ' + new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
            })
            .catch(function () { /* silencieux : les chiffres rendus côté serveur restent affichés */ })
            .then(function () { busy = false; });
    }

    document.getElementById('refresh').addEventListener('click', refresh);
    // Les opérations se font sur d'autres pages : on actualise au retour sur l'onglet / la page et périodiquement.
    document.addEventListener('visibilitychange', function () { if (!document.hidden) refresh(); });
    window.addEventListener('pageshow', function (e) { if (e.persisted) refresh(); });
    setInterval(function () { if (!document.hidden) refresh(); }, REFRESH_MS);
    refresh();
})();

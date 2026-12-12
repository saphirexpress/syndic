// Formulaire de paiement : total réparti en direct, répartition automatique, anti double clic.
(function () {
    'use strict';
    var form = document.getElementById('payform');
    if (!form) return;
    var num = function (s) { var n = parseFloat(String(s).replace(/\s/g, '').replace(',', '.')); return isNaN(n) ? 0 : n; };
    var fmt = function (n) { return n.toFixed(2).replace('.', ','); };
    var allocs = form.querySelectorAll('.alloc');
    var total = function () {
        var cents = 0; allocs.forEach(function (i) { cents += Math.round(num(i.value) * 100); });
        document.getElementById('alloc_total').textContent = fmt(cents / 100);
    };
    allocs.forEach(function (i) { i.addEventListener('input', total); });
    document.getElementById('autofill').addEventListener('click', function () {
        var left = Math.round(num(document.getElementById('amount').value) * 100);
        allocs.forEach(function (i) {
            var rem = Math.round(num(i.dataset.remaining) * 100), put = Math.min(left, rem);
            i.value = put > 0 ? fmt(put / 100) : ''; left -= put;
        });
        total();
    });
    form.addEventListener('submit', function () { document.getElementById('submitbtn').disabled = true; });
    total();
})();

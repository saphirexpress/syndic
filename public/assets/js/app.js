// Comportements communs. Aucun script ni gestionnaire inline dans les pages (CSP : script-src 'self').
(function () {
    'use strict';

    // <select data-autosubmit> : envoie le formulaire dès que la valeur change.
    document.addEventListener('change', function (e) {
        var el = e.target;
        if (el && el.matches && el.matches('[data-autosubmit]') && el.form) el.form.submit();
    });

    // <form data-confirm="Question ?"> : demande une confirmation avant l'envoi.
    document.addEventListener('submit', function (e) {
        var msg = e.target && e.target.getAttribute && e.target.getAttribute('data-confirm');
        if (msg && !window.confirm(msg)) e.preventDefault();
    });

    // <button data-print> : imprime la page.
    document.addEventListener('click', function (e) {
        var el = e.target && e.target.closest ? e.target.closest('[data-print]') : null;
        if (el) window.print();
    });
})();

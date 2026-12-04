document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-electronic-summary]').forEach((panel) => {
        const form = panel.closest('form');
        if (!form) return;
        const content = panel.querySelector('[data-summary-content]');
        const pdfChoice = form.querySelector('[data-billing-pdf]');
        const updatePdfChoice = (decision) => {
            if (!pdfChoice) return;
            const checkbox = pdfChoice.querySelector('input');
            pdfChoice.hidden = !decision || (!checkbox.checked && !['information', 'unsupported', 'unavailable'].includes(decision));
            checkbox.disabled = pdfChoice.hidden;
        };
        if (pdfChoice && !pdfChoice.querySelector('input').checked) updatePdfChoice(null);
        let timer;
        let pending;
        let openGroups = new Set();
        const rememberOpenGroups = () => {
            const sections = content.querySelectorAll('details[data-summary-group]');
            if (sections.length) {
                openGroups = new Set(Array.from(sections).filter(section => section.open).map(section => section.dataset.summaryGroup));
            }
        };
        const refresh = async () => {
            clearTimeout(timer);
            rememberOpenGroups();
            pending?.abort();
            panel.hidden = false;
            const request = new AbortController();
            pending = request;
            content.textContent = 'Actualisation du récapitulatif…';
            const data = new FormData(form);
            data.delete('_method');
            if (panel.dataset.invoiceId) data.set('invoice_id', panel.dataset.invoiceId);
            try {
                const response = await fetch(panel.dataset.url, {
                    method: 'POST', body: data, signal: request.signal,
                    credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!response.ok || response.redirected) {
                    if (response.status === 422) {
                        const validation = await response.json();
                        throw new Error(`Erreur HTTP 422. ${Object.values(validation.errors ?? {}).flat().join(' ')}`);
                    }
                    throw new Error(response.redirected ? 'Session expirée ou accès redirigé.' : `Erreur HTTP ${response.status}.`);
                }
                const html = await response.text();
                if (!request.signal.aborted) {
                    content.innerHTML = html;
                    updatePdfChoice(content.querySelector('[data-billing-decision]')?.dataset.billingDecision);
                    content.querySelectorAll('details[data-summary-group]').forEach(section => {
                        section.open = openGroups.has(section.dataset.summaryGroup);
                    });
                }
            } catch (error) {
                if (!request.signal.aborted && error.name !== 'AbortError') {
                    content.textContent = `Récapitulatif indisponible. ${error.message} Vérifiez les informations saisies puis actualisez. Cet aperçu ne valide pas la facture ; les contrôles serveur restent appliqués à la finalisation.`;
                    updatePdfChoice('unavailable');
                }
            }
        };
        const schedule = () => {
            rememberOpenGroups();
            pending?.abort();
            clearTimeout(timer);
            panel.hidden = false;
            content.textContent = 'Actualisation du récapitulatif…';
            timer = setTimeout(refresh, 400);
        };
        form.addEventListener('input', schedule);
        form.addEventListener('change', schedule);
        form.addEventListener('click', (event) => {
            if (event.target.closest('#add-invoice-line, .remove-invoice-line')) schedule();
        });
        panel.querySelector('[data-summary-refresh]').addEventListener('click', refresh);
        window.addEventListener('focus', schedule);
        refresh();
    });
});

/**
 * Bouton « Ajouter aux contacts » de la lecture d'un message.
 *
 * Délégation d'événement : fonctionne aussi pour les boutons insérés après
 * coup dans le volet de lecture. Le jeton CSRF est lu dans
 * <meta name="csrf-token"> et envoyé dans l'en-tête X-CSRF-Token.
 *
 * Boutons attendus : <button data-add-contact data-email="…" data-name="…">.
 *
 * @see https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html
 */
(function () {
    'use strict';

    /** Libellés affichés selon la réponse de POST /api/contacts. */
    const RESULTS = {
        201: 'Ajouté aux contacts',
        409: 'Déjà dans vos contacts',
    };

    /**
     * Enregistre l'expéditeur dans le carnet et affiche le résultat sur le bouton.
     *
     * @param {HTMLButtonElement} button Bouton cliqué.
     */
    async function addContact(button) {
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const body = new FormData();
        body.append('email', button.dataset.email || '');
        body.append('name', button.dataset.name || '');
        button.disabled = true;
        try {
            const response = await fetch('/api/contacts', {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': token, Accept: 'application/json' },
            });
            const data = await response.json().catch(() => ({}));
            const label = RESULTS[response.status] || data.error || 'Ajout impossible';
            button.querySelector('.add-contact-label').textContent = label;
            button.disabled = response.status === 201 || response.status === 409;
        } catch (error) {
            button.querySelector('.add-contact-label').textContent = 'Ajout impossible';
            button.disabled = false;
        }
    }

    document.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-add-contact]');
        if (button) {
            addContact(button);
        }
    });
})();

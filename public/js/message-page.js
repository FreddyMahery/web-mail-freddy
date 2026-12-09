/**
 * Page d'un message en pleine page (/message/{uid}) : suppression.
 *
 * Le bouton porte data-uid et data-folder ; la requête DELETE envoie le jeton
 * CSRF dans l'en-tête X-CSRF-Token (voir app.js).
 */
(function () {
    'use strict';

    WebMail.on('deleteMessagePage', (button) => {
        if (!window.confirm('Êtes-vous sûr de vouloir supprimer ce message ?')) {
            return;
        }
        const url = '/message/' + encodeURIComponent(button.dataset.uid) + '?folder=' + encodeURIComponent(button.dataset.folder || 'INBOX');
        fetch(url, { method: 'DELETE', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': WebMail.csrf() } })
            .then((response) => response.json())
            .then((data) => {
                if (data.success) {
                    window.location.href = '/mailbox';
                } else {
                    window.alert('Erreur lors de la suppression : ' + (data.error || 'erreur inconnue'));
                }
            })
            .catch(() => window.alert('Erreur lors de la suppression.'));
    });
})();

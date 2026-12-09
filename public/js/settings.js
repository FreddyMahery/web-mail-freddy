/**
 * Page Paramètres : indicateur de robustesse du nouveau mot de passe.
 *
 * Mêmes règles que le serveur (PasswordPolicy), à titre indicatif seulement :
 * la vérification qui compte reste celle du serveur. La longueur minimale est
 * lue dans data-min-length, posé par le modèle depuis PasswordPolicy::MIN_LENGTH.
 *
 * @see https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html#implement-proper-password-strength-controls
 */
(function () {
    'use strict';

    const input = document.getElementById('new_password');
    const confirmInput = document.getElementById('confirm_password');
    if (!input || !confirmInput) {
        return;
    }
    const minLength = Number(input.dataset.minLength || 10);
    const bar = document.getElementById('strengthBar');
    const text = document.getElementById('forceMotDePasse');
    const match = document.getElementById('confirmationMotDePasse');
    const levels = [['Trop faible', 'weak'], ['Faible', 'weak'], ['Correct', 'fair'], ['Solide', 'good'], ['Très solide', 'strong']];

    /**
     * Note de 0 à 4 : longueur, variété des caractères, absence de « : ».
     *
     * @param {string} value Mot de passe saisi.
     * @returns {number}
     */
    function score(value) {
        const classes = [/[a-z]/, /[A-Z]/, /\d/, /[^a-zA-Z\d]/].filter((rule) => rule.test(value)).length;
        let points = 0;
        if (value.length >= minLength) points++;
        if (classes >= 3) points++;
        if (value.length >= 14) points++;
        if (classes === 4) points++;
        if (value.includes(':') || value.length < minLength || classes < 3) {
            points = Math.min(points, 1);
        }
        return points;
    }

    /** Met à jour la barre, le libellé et la confirmation. */
    function update() {
        const value = input.value;
        const [label, level] = levels[score(value)];
        // Largeur posée par le CSSOM (autorisé par la CSP, contrairement à style="…").
        bar.style.width = value ? ((score(value) + 1) * 20) + '%' : '0';
        bar.dataset.level = level;
        text.textContent = 'Robustesse : ' + (value ? label : '—');
        if (confirmInput.value) {
            const same = confirmInput.value === value;
            match.textContent = same ? 'Les deux mots de passe correspondent.' : 'Les deux mots de passe sont différents.';
            match.dataset.state = same ? 'ok' : 'ko';
        } else {
            match.textContent = '';
        }
    }

    input.addEventListener('input', update);
    confirmInput.addEventListener('input', update);
})();

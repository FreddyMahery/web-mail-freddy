/**
 * Page de connexion : bouton « afficher le mot de passe » et effet au focus.
 *
 * Code déplacé tel quel depuis le modèle login.html.twig : la CSP interdit
 * désormais les scripts intégrés à la page.
 */
// Attendre que le DOM soit chargé
document.addEventListener('DOMContentLoaded', function() {
    // Afficher/masquer le mot de passe
    const passwordField = document.getElementById('password');
    const toggleBtn = document.getElementById('togglePassword');
    const toggleIcon = document.getElementById('toggleIcon');

    if (toggleBtn && passwordField && toggleIcon) {
        toggleBtn.addEventListener('click', function(e) {
            e.preventDefault();

            if (passwordField.type === 'password') {
                passwordField.type = 'text';
                toggleIcon.className = 'fas fa-eye-slash';
                toggleBtn.title = 'Masquer le mot de passe';
                toggleBtn.setAttribute('aria-label', 'Masquer le mot de passe');
            } else {
                passwordField.type = 'password';
                toggleIcon.className = 'fas fa-eye';
                toggleBtn.title = 'Afficher le mot de passe';
                toggleBtn.setAttribute('aria-label', 'Afficher le mot de passe');
            }
        });
    }

    // Animation au focus des champs
    document.querySelectorAll('.form-control:not(.password-field .form-control)').forEach(field => {
        field.addEventListener('focus', function() {
            this.style.transform = 'scale(1.02)';
            this.style.transition = 'all 0.3s ease';
        });

        field.addEventListener('blur', function() {
            this.style.transform = 'scale(1)';
        });
    });
});

/**
 * Rédaction d'un message : éditeur Quill 2, Cc/Cci, pièces jointes, envoi et brouillon.
 *
 * Quill 2 remplace Quill 1.3.6 (alerte XSS CVE-2021-3163 sur 1.x). Le HTML
 * envoyé est obtenu par getSemanticHTML(), qui produit des listes <ul>/<ol>
 * standard au lieu du balisage interne de l'éditeur.
 * Sans Quill (script bloqué ou absent), la saisie se fait en texte simple.
 *
 * @see https://quilljs.com/docs/api API Quill 2
 * @see https://quilljs.com/docs/upgrading-to-2-0 Passage à Quill 2
 * @see https://nvd.nist.gov/vuln/detail/CVE-2021-3163 Alerte sur Quill 1.x
 */
(function () {
    'use strict';

    const form = document.getElementById('composeForm');
    const bodyField = document.getElementById('bodyField');
    const initial = document.getElementById('initialBody');
    const status = document.getElementById('composeStatus');
    const draft = { uid: Number(form.dataset.draftUid || 0), id: form.dataset.draftId || '' };

    /** @type {Quill|null} Éditeur enrichi, ou null en texte simple. */
    let quill = null;

    /**
     * Crée l'éditeur et y place le corps initial (réponse, transfert, brouillon).
     */
    function setupEditor() {
        const LIST_FORMATS = ['blockquote', 'indent', 'list'];
        if (typeof window.Quill === 'undefined') {
            document.getElementById('editor').hidden = true;
            bodyField.hidden = false;
            bodyField.value = initial.value;
            status.textContent = 'Éditeur enrichi indisponible : saisie en texte simple.';
            return;
        }
        quill = new window.Quill('#editor', {
            theme: 'snow',
            placeholder: 'Composez votre message...',
            modules: {
                toolbar: [
                    [{ header: [1, 2, 3, false] }],
                    ['bold', 'italic', 'underline', 'strike'],
                    [{ color: [] }, { background: [] }],
                    [{ list: 'ordered' }, { list: 'bullet' }],
                    [{ align: [] }],
                    ['link', 'image'],
                    ['clean'],
                ],
                // Par défaut, Tab insère une tabulation : le focus resterait piégé dans
                // l'éditeur (WCAG 2.1.2). Un gestionnaire qui renvoie true laisse le
                // navigateur passer au champ suivant ; même nom = remplace la liaison par défaut.
                // https://quilljs.com/docs/modules/keyboard
                keyboard: {
                    bindings: {
                        tab: { key: 'Tab', handler: () => true },
                        indent: { key: 'Tab', format: LIST_FORMATS, handler: () => true },
                        outdent: { key: 'Tab', shiftKey: true, format: LIST_FORMATS, handler: () => true },
                    },
                },
            },
        });
        if (initial.value) {
            if (initial.dataset.html === '1') {
                // HTML déjà assaini par le serveur ; Quill ne garde que les formats connus.
                quill.clipboard.dangerouslyPasteHTML(initial.value);
            } else {
                quill.setText(initial.value);
            }
        }
        // Nouveau message ou transfert : commencer par le destinataire ; réponse : par le texte.
        const toField = document.getElementById('toField');
        window.setTimeout(() => (toField.value.trim() === '' ? toField.focus() : quill.focus()), 100);
    }

    /**
     * Corps HTML à envoyer.
     *
     * @returns {string}
     */
    function bodyHtml() {
        if (quill) {
            return semanticHtml();
        }
        return WebMail.escape(bodyField.value).replace(/\n/g, '<br>');
    }

    /**
     * HTML standard de l'éditeur.
     *
     * Quill 2.0.3 écrit chaque espace en &nbsp; dans getSemanticHTML(), ce qui
     * empêcherait les lignes de se couper dans la messagerie du destinataire :
     * une espace simple entre deux caractères redevient une espace normale.
     *
     * @returns {string}
     * @see https://quilljs.com/docs/api#getsemantichtml getSemanticHTML()
     */
    function semanticHtml() {
        return quill.getSemanticHTML().replace(/(\S)&nbsp;(?=\S)/g, '$1 ');
    }

    /**
     * Texte brut du corps, pour savoir s'il est vide.
     *
     * @returns {string}
     */
    function bodyText() {
        return (quill ? quill.getText() : bodyField.value).trim();
    }

    /**
     * Valeur d'un champ du formulaire.
     *
     * @param {string} id
     * @returns {string}
     */
    function field(id) {
        return document.getElementById(id).value.trim();
    }

    /**
     * Remplace le contenu d'un bouton par une icône animée pendant une requête.
     *
     * @param {HTMLButtonElement} button
     * @param {string} label Texte affiché pendant l'attente.
     * @returns {function(): void} Rétablit le bouton.
     */
    function busy(button, label) {
        const original = button.innerHTML;
        button.disabled = true;
        button.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> ' + label;
        return () => {
            button.disabled = false;
            button.innerHTML = original;
        };
    }

    WebMail.on('toggleCcBcc', () => {
        ['ccRow', 'bccRow'].forEach((id) => {
            const row = document.getElementById(id);
            row.hidden = !row.hidden;
        });
    });

    WebMail.on('sendEmail', (button) => {
        const to = field('toField');
        if (!to) {
            window.alert('Veuillez saisir un destinataire');
            document.getElementById('toField').focus();
            return;
        }
        // Le dernier destinataire peut être suivi de « , » laissé par la saisie automatique.
        const addresses = to.split(',').map((part) => part.trim()).filter(Boolean);
        if (!addresses.every((address) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(address))) {
            window.alert("L'adresse email du destinataire est invalide");
            document.getElementById('toField').focus();
            return;
        }
        document.getElementById('toField').value = addresses.join(', ');
        if (!field('subjectField') && !window.confirm('Le sujet est vide. Voulez-vous envoyer quand même ?')) {
            document.getElementById('subjectField').focus();
            return;
        }
        if (bodyText().length < 2 && !window.confirm('Le message est vide. Voulez-vous envoyer quand même ?')) {
            (quill || bodyField).focus();
            return;
        }
        bodyField.value = bodyHtml();
        const restore = busy(button, 'Envoi en cours...');
        try {
            form.submit();
        } catch (error) {
            window.alert("Erreur lors de l'envoi du message");
            restore();
        }
    });

    WebMail.on('saveDraft', (button) => {
        const to = field('toField');
        const subject = field('subjectField');
        if (!to && !subject && !bodyText()) {
            window.alert('Le brouillon est vide');
            return;
        }
        const restore = busy(button, 'Sauvegarde...');
        fetch('/api/draft', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': WebMail.csrf() },
            body: JSON.stringify({
                to,
                cc: field('ccField'),
                bcc: field('bccField'),
                subject,
                body: quill ? semanticHtml() : bodyField.value,
                in_reply_to: document.getElementById('inReplyToField').value,
                references: document.getElementById('referencesField').value,
                draft_uid: draft.uid,
                draft_id: draft.id,
            }),
        })
            .then((response) => response.json())
            .then((data) => {
                restore();
                if (!data.success) {
                    window.alert('Erreur lors de la sauvegarde : ' + (data.error || 'erreur inconnue'));
                    return;
                }
                draft.uid = data.draft_uid;
                draft.id = data.draft_id;
                status.textContent = 'Brouillon sauvegardé dans Drafts.';
                window.alert('Brouillon sauvegardé avec succès');
            })
            .catch(() => {
                restore();
                window.alert('Erreur lors de la sauvegarde du brouillon');
            });
    });

    WebMail.on('discardDraft', () => {
        if (window.confirm('Voulez-vous vraiment supprimer ce brouillon ?')) {
            window.location.href = '/mailbox';
        }
    });

    /* Pièces jointes ---------------------------------------------------------- */

    /**
     * Taille lisible d'un fichier.
     *
     * @param {number} bytes
     * @returns {string}
     */
    function formatFileSize(bytes) {
        if (bytes < 1024) return bytes + ' o';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' Ko';
        return (bytes / (1024 * 1024)).toFixed(1) + ' Mo';
    }

    /**
     * Liste les fichiers choisis sous la zone de dépôt.
     *
     * @param {FileList} files
     */
    function listFiles(files) {
        const list = document.getElementById('attachmentList');
        Array.from(files).forEach((file) => {
            const item = document.createElement('div');
            item.className = 'attachment-item';
            const label = document.createElement('span');
            label.textContent = file.name + ' (' + formatFileSize(file.size) + ')';
            item.append(label);
            list.append(item);
        });
    }

    const fileInput = document.getElementById('fileInput');
    const dropZone = document.getElementById('dropZone');

    WebMail.on('pickFiles', (zone, event) => {
        if (event.target !== fileInput) {
            fileInput.click();
        }
    });
    WebMail.on('addFiles', (input) => listFiles(input.files));

    ['dragenter', 'dragover', 'dragleave', 'drop'].forEach((type) => {
        dropZone.addEventListener(type, (event) => {
            event.preventDefault();
            event.stopPropagation();
            dropZone.classList.toggle('drag-over', type === 'dragenter' || type === 'dragover');
        });
    });
    dropZone.addEventListener('drop', (event) => {
        // Les fichiers déposés rejoignent le champ envoyé avec le formulaire.
        fileInput.files = event.dataTransfer.files;
        listFiles(event.dataTransfer.files);
    });

    setupEditor();
})();

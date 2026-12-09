#!/bin/sh
# Messages d'exemple de la démo, déposés une seule fois (volume demo-mail vide).
# Contenu fictif ; les adresses @demo.test n'existent que dans la démo.
set -eu
MARKER=/var/mail/vhosts/.demo-seeded
[ -e "$MARKER" ] && exit 0

now=$(date -R)
msg() { # expéditeur, destinataire, sujet, identifiant, corps, [en-têtes supplémentaires]
    printf 'From: %s\nTo: %s\nSubject: %s\nDate: %s\nMessage-ID: <%s@demo.test>\nMIME-Version: 1.0\n%sContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\n\n%s\n' \
        "$1" "$2" "$3" "$now" "$4" "${6:-}" "$5"
}
ALICE='Alice Martin <alice@demo.test>'
BOB='Bob Durand <bob@demo.test>'

deliver() { # utilisateur, dossier, fichier
    doveadm mailbox create -u "$1" "$2" 2>/dev/null || true
    doveadm save -u "$1" -m "$2" < "$3"
}

tmp=$(mktemp -d)
msg "$ALICE" "$BOB" "Bienvenue dans l'équipe" "bienvenue" \
"Bonjour Bob,

Bienvenue ! Ton poste est prêt et tes accès sont actifs depuis ce matin.

--
Alice Martin
Responsable projet" > "$tmp/1.eml"

boundary="demo-budget"
cat > "$tmp/2.eml" <<MAIL
From: $ALICE
To: $BOB
Subject: Budget du trimestre
Date: $now
Message-ID: <budget@demo.test>
MIME-Version: 1.0
Content-Type: multipart/mixed; boundary="$boundary"

--$boundary
Content-Type: text/plain; charset=UTF-8
Content-Transfer-Encoding: 8bit

Bob,

Peux-tu relire les chiffres du budget avant vendredi ? Le tableau est joint.

Merci,
Alice
--$boundary
Content-Type: text/plain; charset=UTF-8; name="budget-T1.txt"
Content-Disposition: attachment; filename="budget-T1.txt"
Content-Transfer-Encoding: 8bit

Poste;Montant
Serveurs;1200
Licences;450
--$boundary--
MAIL

msg "$ALICE" "$BOB" "Réunion de lundi : ordre du jour" "reunion" \
"Bonjour Bob,

Voici l'ordre du jour de la réunion de lundi à 10 h, salle Atlas :
1. Bilan du sprint
2. Démo du webmail
3. Planning

Bonne journée,
Alice" > "$tmp/3.eml"

msg "$BOB" "$ALICE" "Question sur le déploiement" "deploiement" \
"Salut Alice,

Le déploiement de vendredi est-il toujours prévu à 18 h ?

Bob" > "$tmp/4.eml"

msg "$ALICE" "$BOB" "Re: Question sur le déploiement" "deploiement-reponse" \
"Oui, toujours à 18 h. Je t'envoie la check-list juste avant.

Alice" "In-Reply-To: <deploiement@demo.test>
References: <deploiement@demo.test>
" > "$tmp/5.eml"

# Fil « Budget » : réponse reliée par In-Reply-To/References (mode conversations).
msg "$ALICE" "$BOB" "Re: Budget du trimestre" "budget-correction" \
"Petite correction : le poste Licences passe à 480. Le reste ne change pas.

Alice" "In-Reply-To: <budget@demo.test>
References: <budget@demo.test>
" > "$tmp/6.eml"

# Sans en-têtes de fil : regroupé avec la réunion par le sujet (« Re: » + même sujet).
msg "$ALICE" "$BOB" "Re: Réunion de lundi : ordre du jour" "reunion-salle" \
"Changement de salle : la réunion aura lieu en salle Orion.

Alice" > "$tmp/7.eml"

for n in 1 2 3 5 6 7; do deliver bob@demo.test INBOX "$tmp/$n.eml"; deliver alice@demo.test Sent "$tmp/$n.eml"; done
deliver alice@demo.test INBOX "$tmp/4.eml"
deliver bob@demo.test Sent "$tmp/4.eml"
doveadm flags add -u alice@demo.test '\Seen' mailbox Sent ALL
doveadm flags add -u bob@demo.test '\Seen' mailbox Sent ALL
rm -rf "$tmp"
touch "$MARKER"

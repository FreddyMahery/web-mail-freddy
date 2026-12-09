# Construire le serveur mail du laboratoire

[Retour au README](../README.md). Procédure issue du support du 14 octobre 2026, pour une **nouvelle VM** : DNS, certificats, comptes, Postfix, Dovecot et tests. Ces commandes ne sont pas exécutées par le projet webmail. Pour connecter un serveur existant, suivre le README et comparer ses réglages.

Le parcours de base utilise Debian 12 et Dovecot 2.3. Une variante 2.4 est décrite séparément : choisir celle de la version réellement installée. `lab.test` et `192.0.2.10` sont des exemples locaux. LDAP n’est pas utilisé. Les exemples ont été contrôlés syntaxiquement lorsque les outils étaient disponibles ; une installation complète neuve n’a pas été réalisée pendant ce nettoyage.

```mermaid
flowchart TD
    A["VM et réseau stable"] --> B["BIND9 : noms et MX"]
    B --> C["Certificats et confiance"]
    C --> D["Comptes : Linux (PAM) ou virtuels"]
    D --> E["Postfix : livraison et soumission 587"]
    E --> F["Dovecot : IMAPS 993 et authentification"]
    F --> G["Tests DNS, TLS, envoi et réception"]
    G --> H["Connexion de WebMail Freddy : docs/installation.md"]
```

## Validation sur un serveur isolé le 17 octobre 2026

Un conteneur Postfix 3.7.11 / Dovecot 2.3.19.1 a permis de vérifier IMAPS, STARTTLS, AUTH, livraison locale et réception avec deux comptes fictifs. Le premier essai du webmail (commit `5b65e54`) avait donné 12 réussites et 6 échecs applicatifs. Après correction, la recette reproductible avec dossiers spéciaux non conventionnels réussit tous ses contrôles (33 aujourd’hui). Voir la [validation actuelle](maintenance.md#validation-reproductible). Ce test ne valide ni le DNS ni les certificats du serveur historique ; la procédure VM complète ci-dessous n’a pas été exécutée telle quelle.

## Validation obligatoire avant de brancher le webmail

Un serveur est « prêt pour l’interface » lorsque les contrôles ci-dessous réussissent **depuis la machine qui exécute PHP**, puis avec deux comptes de laboratoire. Un service `active` ou une bannière SMTP ne suffit pas à prouver la livraison et la lecture.

### Exemple de relevé sur une machine de laboratoire existante

| Contrôle | Résultat réel | Décision |
|---|---|---|
| Postfix, Dovecot, BIND et Apache | Services actifs | OK pour poursuivre le diagnostic |
| Écoute IMAP 993, SMTP 587 et 25 | Ports ouverts localement | OK sur cette machine ; tester aussi depuis un poste distant prévu |
| BIND local : `mail.exemple.test` | `192.0.2.20` | À corriger : l’interface Wi-Fi utilise en réalité `192.0.2.30` |
| Résolution système IPv4 | Inclut `192.0.2.30` et des interfaces Docker | Différente de BIND ; un succès local peut masquer la panne d’un autre poste |
| Certificat mail | Autosigné, CN `mail.exemple.test`, sans extension SAN | Réémettre avec SAN et installer la confiance |
| TLS 993 et STARTTLS 587 avec autorités système | Refus : certificat autosigné non reconnu | Bloquant pour une intégration qui vérifie les certificats |
| SMTP avant TLS | STARTTLS annoncé ; AUTH non annoncé | Cohérent avec `smtpd_tls_auth_only=yes` |
| SMTP après TLS, avec le certificat local explicitement approuvé pour le diagnostic | AUTH PLAIN et LOGIN annoncés | Mécanismes disponibles ; mot de passe non testé |
| Soumission 587 vers une destination externe sans AUTH | Réponse `554 5.7.1`, arrêt avant DATA | Refus attendu ; aucun message envoyé |
| IMAP avec le certificat local explicitement approuvé pour le diagnostic | CAPABILITY réussie, AUTH PLAIN/LOGIN disponibles | Service présent ; aucune boîte ouverte |
| Dovecot / Postfix | PAM + passwd, Maildir, socket `private/auth` déclaré pour postfix en 0660 | Configuration cohérente ; permission réelle du socket non inspectable sans droits administrateur |
| Comptes, dossiers, réception, copie Sent et échanges complets | Non testés | Validation encore nécessaire |
| Port 25 et relais | Plusieurs sous-réseaux présents dans `mynetworks` | Examiner les réseaux de confiance ; le test depuis localhost ne prouve pas le refus du relais pour un poste externe |

**Conclusion locale : intégration pas encore validée.** Corriger le DNS et les certificats, puis réaliser les tests authentifiés. Aucun réglage de BIND, Postfix ou Dovecot n’a été modifié pendant cet audit. L’approbation explicite du certificat existant a servi uniquement à interroger les protocoles, sans changer la confiance du système ni désactiver la vérification dans le diagnostic.

### A. Confirmer les réglages à associer

| Serveur mail | Application |
|---|---|
| Nom présent dans le certificat et résolu depuis PHP | `MAIL_IMAP_HOST` et `MAIL_SMTP_HOST` |
| IMAPS 993 activé | `MAIL_IMAP_PORT=993`, `MAIL_IMAP_SECURITY=ssl` |
| Soumission SMTP 587 avec STARTTLS et authentification | `MAIL_SMTP_PORT=587`, `MAIL_SMTP_SECURITY=starttls`, `MAIL_SMTP_AUTH=true` |
| Même identité autorisée pour IMAP et SMTP | Adresse complète saisie à la connexion |
| Compte système + PAM dans le laboratoire | Dovecot transforme l’adresse complète en nom de compte pour le domaine unique |
| Dossiers créés/abonnés | `INBOX` et dossiers annoncés `\Sent`, `\Drafts`, `\Trash` (ou noms fixés dans `.env`) |
| Suppression ciblée | Extension IMAP `UIDPLUS` nécessaire pour `UID EXPUNGE` |
| Taille SMTP et taille PHP suffisantes | Limites `message_size_limit`, `post_max_size`, `UPLOAD_MAX_SIZE` cohérentes |

Les sections d’installation plus bas donnent les fichiers complets du laboratoire. Pour un serveur existant, comparer les paramètres effectifs au lieu de remplacer tous ses fichiers.

### B. Corriger DNS et TLS avant les comptes

1. Choisir l’IP stable réellement conservée pour le serveur : réservation DHCP ou adresse fixe appropriée au réseau.
2. Dans la zone BIND du domaine, mettre les enregistrements `A` de mail et webmail sur les bonnes adresses ; incrémenter le numéro de série. Le MX doit pointer vers le nom mail, pas une IP.
3. Vérifier la zone avec `named-checkzone`, puis recharger BIND après succès. Faire utiliser le DNS local aux clients du laboratoire ; le fichier `/etc/hosts` d’une seule machine ne corrige pas le DNS de tous les postes.
4. Réémettre un certificat avec les SAN nécessaires, par exemple `mail.lab.test` et `webmail.lab.test` dans le TP, ou les noms réellement contrôlés. Suivre la section « Créer une autorité de certification » plus bas.
5. Installer le certificat public de la CA dans le magasin de confiance du serveur PHP et des clients ; garder sa clé privée hors de Git. Configurer Postfix et Dovecot pour lire le nouveau certificat et la clé, puis valider leurs configurations avant rechargement.
6. Refaire les contrôles stricts. Le code webmail vérifie maintenant la chaîne et le nom du certificat. Son éventuel succès ne remplace pas les contrôles indépendants depuis chaque poste prévu.

```bash
# Exemples du TP : remplacer les noms ensemble pour le serveur réel.
getent ahostsv4 mail.lab.test
dig @127.0.0.1 mail.lab.test A +short
dig @127.0.0.1 lab.test MX +short
openssl s_client -connect mail.lab.test:993 -servername mail.lab.test -verify_hostname mail.lab.test -verify_return_error -CApath /etc/ssl/certs </dev/null
openssl s_client -starttls smtp -connect mail.lab.test:587 -servername mail.lab.test -verify_hostname mail.lab.test -verify_return_error -CApath /etc/ssl/certs </dev/null
```

Attendus : IP voulue, MX cohérent et vérification TLS réussie sans option de contournement. La requête DNS `@127.0.0.1` s’exécute sur le serveur BIND ; depuis une autre machine, utiliser son adresse IP.

### C. Contrôler automatiquement depuis le projet

```bash
cd /chemin/vers/web-mail-freddy
composer check-mail
```

Le script `bin/check-mail.php` lit les noms, ports et modes dans `.env`, ainsi que `MAIL_TLS_CA_FILE` si une CA privée est configurée. Il vérifie la résolution IPv4, TLS avec les autorités reconnues par PHP, le dialogue IMAP et l’annonce AUTH SMTP quand elle est requise. Il ne demande aucun mot de passe, n’ouvre aucune boîte et n’envoie aucun courrier. Il renvoie un code non nul en cas d’échec. Le parcours automatique IMAP vise le mode `ssl` utilisé ici ; les variantes STARTTLS IMAP doivent être testées manuellement.

Un résultat positif signifie « transport et dialogue prêts », pas « intégration complète ». Le contrôle strict du serveur historique exécuté le 15 octobre échouait sur ses certificats IMAP et SMTP, ce qui confirme le blocage observé avec OpenSSL/Python.

### D. Contrôler les comptes et les dossiers côté serveur

Avec les droits administrateur sur le serveur mail et les comptes jetables du TP :

```bash
sudo doveconf -n
sudo postconf -n
sudo postconf -M submission/inet
sudo stat -c '%A %U %G %n' /var/spool/postfix/private/auth
sudo doveadm user alice@lab.test
sudo doveadm auth test alice@lab.test
sudo doveadm mailbox list -u alice
```

`doveadm auth test` sans mot de passe en argument demande sa saisie : ne pas écrire le secret dans l’historique shell ou dans Git. Attendus : le compte résout vers le bon UID/home, l’authentification réussit, les dossiers existent, et le socket est accessible à Postfix. Refaire avec Bob. Les sorties de configuration et d’administration peuvent contenir des informations privées : ne pas les publier brutes.

Ce test de mot de passe côté serveur ne remplace pas un login IMAP par le réseau. Connecter ensuite Alice et Bob dans un client IMAP indépendant comme Thunderbird, en vérifiant les certificats, pour confirmer l’accès aux dossiers avant de juger l’interface personnalisée.

### E. Tester SMTP AUTH, livraison et lecture

Une fois TLS corrigé, envoyer **un message de laboratoire** avec Swaks, installé sur la machine du webmail. La commande ci-dessous envoie réellement un mail au compte Bob du TP ; elle est à exécuter volontairement avec les comptes de test :

```bash
swaks --server mail.lab.test --port 587 --tls --tls-verify \
  --auth LOGIN --auth-user alice@lab.test --auth-password \
  --auth-hide-password --protect-prompt \
  --from alice@lab.test --to bob@lab.test \
  --header 'Subject: Validation serveur pour WebMail Freddy' \
  --body 'Message de laboratoire pour verifier la livraison.'
```

Le mot de passe est demandé, masqué dans la sortie d’authentification ; vérifier que le terminal masque aussi sa saisie. Attendus : authentification SMTP acceptée puis message accepté, généralement avec un identifiant de file. Lire le message depuis le compte Bob par IMAPS, puis répondre vers Alice. Ne pas confondre « accepté en file » et « reçu » : contrôler les deux côtés. Les options sont décrites dans la [documentation officielle Swaks](https://www.jetmore.org/john/code/swaks/latest/doc/ref.txt).

Enfin, reproduire le même échange dans WebMail Freddy. Comparer le contenu, la copie Sent, les brouillons et les pièces jointes avec le client indépendant. Si Thunderbird et Swaks réussissent mais l’interface échoue, examiner les défauts applicatifs de [maintenance.md](maintenance.md).

### F. Vérifier les refus attendus

Sur 587, tester sans authentification et arrêter avant le contenu :

```bash
swaks --server mail.lab.test --port 587 --tls --tls-verify \
  --from verification@lab.test --to verification@example.net --quit-after RCPT
```

Attendu : destinataire refusé, aucun DATA envoyé. Sur 25, effectuer aussi le test de relais vers un domaine externe depuis une machine **hors de `mynetworks`**. Un test depuis localhost ou un réseau explicitement autorisé ne prouve pas que le relais anonyme externe est fermé. Ne jamais ajouter tout un LAN à `mynetworks` uniquement pour faire passer un test ; privilégier la soumission authentifiée sur 587.

### Décision d’intégration

```mermaid
flowchart TD
    A["DNS cohérent depuis PHP et les postes"] --> B{"TLS strict accepté ?"}
    B -->|"Non"| C["Corriger nom, certificat, CA et refaire les tests"]
    B -->|"Oui"| D["Valider les deux comptes et leurs dossiers"]
    D --> E["Valider SMTP AUTH puis réception IMAPS"]
    E --> F["Valider le refus du relais anonyme"]
    F --> G["Connecter WebMail Freddy avec les mêmes paramètres"]
    G --> H["Comparer lecture, Sent, brouillons et pièces jointes"]
```

Le serveur est prêt pour l’assemblage lorsque A à F réussissent. L’application n’est validée que lorsque les scénarios G/H réussissent aussi et que les défauts de sécurité applicatifs sont traités. Conserver la date, les versions et les résultats sans mots de passe.

---

# 1 Comprendre le trajet d’un message

## Les composants et leurs responsabilités

| Composant | Responsabilité | Ce qu’il ne fait pas seul |
|---|---|---|
| DNS et BIND9 | Résoudre les noms et annoncer le serveur MX | Stocker ou transporter le courrier |
| Postfix | Accepter, router, mettre en file et livrer le courrier SMTP | Fournir une interface de lecture IMAP |
| Dovecot | Lire les boîtes par IMAP ou POP3 et authentifier | Fournir une page web |
| PAM et comptes Linux | Vérifier les mots de passe et identifier les utilisateurs | Remplacer le protocole SMTP |
| Maildir | Stocker chaque message dans un fichier | Authentifier les utilisateurs |
| Apache | Héberger les pages HTTP et HTTPS | Recevoir directement un message SMTP |
| PHP | Exécuter le code du webmail | Remplacer Postfix ou Dovecot |
| RainLoop ou Roundcube | Afficher les boîtes et soumettre les messages | Créer automatiquement les comptes Linux |
| Outlook ou Thunderbird | Client installé sur le poste utilisateur | Serveur mail ou webmail auto-hébergé |
| Certificats TLS | Prouver le nom du service et chiffrer les connexions | Garantir à eux seuls la délivrabilité Internet |

## Lecture et envoi

```mermaid
flowchart LR
    N["Navigateur"] -->|"HTTPS 443"| W["Apache, PHP, WebMail Freddy"]
    W -->|"IMAPS 993"| D["Dovecot"]
    W -->|"SMTP 587 STARTTLS"| P["Postfix"]
    C["Client de bureau"] -->|"IMAPS 993"| D
    C -->|"SMTP 587 STARTTLS"| P
    P -->|"Livraison locale"| M["Maildir"]
    M -->|"Lecture"| D
    P -->|"SMTP 25"| R["Serveur distant"]
```

Quand Alice envoie à Bob, le client remet le message à Postfix sur 587 après authentification. Si Bob appartient au domaine local, Postfix écrit dans sa boîte Maildir. Dovecot expose ensuite le message à Bob. Si Bob appartient à un autre domaine, Postfix détermine la destination par une table de transport ou par le MX DNS, puis contacte le serveur distant sur 25.

Le socket SASL permet à Postfix de demander à Dovecot de vérifier les identifiants. Il ne transporte pas les messages vers Maildir. Dans ce cours, la livraison locale est assurée par l’agent local de Postfix ; LMTP constitue une autre architecture, hors du parcours retenu ici.

IMAP synchronise dossiers, états et messages avec le serveur. POP3 est principalement un mécanisme de récupération ; les options du client peuvent supprimer les messages du serveur. IMAP est donc le choix du TP. Le dossier « Envoyés » est généralement alimenté par le client ou le webmail, pas automatiquement par Postfix.

## Les ports à connaître

| Port | Service | Usage dans le TP |
|---|---|---|
| UDP et TCP 53 | DNS | Réservé au LAN |
| TCP 25 | SMTP entre serveurs | Réception locale et échanges entre serveurs |
| TCP 587 | Submission | Envoi utilisateur avec authentification et STARTTLS |
| TCP 465 | Submission TLS implicite | Facultatif, non activé dans le modèle |
| TCP 993 | IMAPS | Lecture chiffrée dès la connexion |
| TCP 143 | IMAP avec STARTTLS possible | Désactivé dans le modèle pour simplifier |
| TCP 995 et 110 | POP3S et POP3 | Facultatifs |
| TCP 443 | HTTPS | Interface webmail |
| TCP 80 | HTTP | Redirection vers HTTPS |

# 2 Préparer un laboratoire cohérent

## Plan d’adressage de référence

Tous les exemples pédagogiques utilisent les valeurs suivantes. Les remplacer ensemble si le réseau est différent ; ne pas mélanger deux plans d’adressage.

| Élément | Valeur de laboratoire |
|---|---|
| Réseau | 192.0.2.0/24 |
| Passerelle illustrative | 192.0.2.1 |
| Serveur DNS et mail | 192.0.2.10 |
| Domaine de messagerie | lab.test |
| Nom SMTP et IMAP | mail.lab.test |
| Nom du webmail | webmail.lab.test |
| Nom DNS autoritatif | ns1.lab.test |
| Comptes | alice et bob |
| Adresses | alice@lab.test et bob@lab.test |
| Stockage | /home/alice/Maildir et /home/bob/Maildir |

Le suffixe .test est réservé aux essais. Ne pas publier ces adresses comme une messagerie Internet. Ne pas utiliser sur Internet un domaine dont on n’a pas réellement le contrôle. Éviter .local pour ce TP, car il est couramment traité par mDNS.

Prévoir une VM avec 2 processeurs virtuels, 2 à 4 Go de RAM et 25 Go de disque pour quelques comptes de test. C’est un dimensionnement de TP, pas une capacité garantie pour une entreprise. Garder de l’espace pour les pièces jointes, les index et les sauvegardes.

## Choisir le système

Le parcours historique correspond à Debian 12 et Dovecot 2.3. Une installation Debian 13 utilise Dovecot 2.4 : employer le chapitre dédié, pas les fichiers 2.3. La version réellement installée fait foi, même sur Ubuntu ou une autre distribution. Les versions de paquets peuvent évoluer ; conserver les sorties d’inventaire à chaque reconstruction. [S07, S08]

Sur Windows ou macOS, la méthode la plus homogène est une VM Debian : les services vivent dans Linux, et le navigateur ou Outlook reste sur le système hôte. Un réseau privé entre hôte et VM suffit pour le premier TP. Pour plusieurs postes, utiliser un adaptateur en pont ou un réseau de laboratoire routé, avec une IP stable. En NAT, la résolution DNS et les redirections TCP et UDP doivent être configurées explicitement ; un simple transfert du port web ne suffit pas.

# 3 Installer les outils et fixer l’identité

Sur une nouvelle VM Debian ou Ubuntu, installer les paquets de base. Les mises à jour et redémarrages nécessaires sont à planifier avant le TP.

```bash
sudo apt update
sudo apt install bind9 bind9-utils dnsutils postfix \
  dovecot-core dovecot-imapd apache2 libapache2-mod-php \
  php-cli php-imap php-mbstring php-xml php-curl php-zip \
  composer git unzip openssl ca-certificates swaks rsync
```

`php-imap` est requis par WebMail Freddy ; `composer` et `git` servent à reprendre le dépôt. Les paquets PHP de cette ligne ne sont pas nécessaires au rôle SMTP/IMAP pur. Sur Debian 12, les versions PHP se rapportent à 8.2 ; vérifier le PHP effectivement utilisé par Apache avant d’installer un module spécifique.

Dans l’assistant Postfix, choisir « Site Internet » pour disposer d’un serveur SMTP complet ; ce choix ne publie rien automatiquement sur Internet. Indiquer `lab.test` comme nom de courrier système. Si un autre MTA est déjà installé, examiner le conflit de paquets avant de poursuivre.

```bash
sudo hostnamectl set-hostname mail.lab.test
hostname -f
ip -brief address
ip route
postconf mail_version
sudo dovecot --version
named -v
apache2ctl -v
php -v
```

Attribuer 192.0.2.10 de façon persistante par réservation DHCP ou par le gestionnaire réseau de la distribution. Sur une VM administrée à distance, un changement d’IP peut couper la connexion. Ne pas écraser aveuglément un fichier Netplan ou NetworkManager existant.

Dans `/etc/hosts`, conserver localhost et ajouter une correspondance cohérente pour le serveur :

```text
127.0.0.1 localhost
192.0.2.10 mail.lab.test mail webmail.lab.test ns1.lab.test
```

Le fichier hosts permet une résolution locale des noms, mais ne crée aucun MX et ne configure pas les autres postes. Le TP DNS reste nécessaire. Synchroniser l’heure avec le service prévu par le système ; une date erronée fait échouer TLS.

Avant de modifier une installation existante, créer une copie datée de ses fichiers. Les commandes suivantes ne remplacent pas une sauvegarde des boîtes :

```bash
sudo install -d -m 700 /root/sauvegarde-avant-mail
sudo cp -a /etc/postfix /etc/dovecot /etc/bind \
  /etc/apache2 /root/sauvegarde-avant-mail/
```

# 4 Configurer le DNS avec BIND9

## Déclarer les zones

Dans `/etc/bind/named.conf.local`, ajouter les blocs suivants, sans dupliquer une zone déjà présente :

```conf
zone "lab.test" {
    type master;
    file "/etc/bind/db.lab.test";
};
zone "2.0.192.in-addr.arpa" {
    type master;
    file "/etc/bind/db.192.0.2";
};
```

Créer `/etc/bind/db.lab.test` :

```dns
$TTL 300
@ IN SOA ns1.lab.test. admin.lab.test. (
    2026101401 3600 900 1209600 300 )
@       IN NS ns1.lab.test.
@       IN MX 10 mail.lab.test.
@       IN A  192.0.2.10
ns1     IN A  192.0.2.10
mail    IN A  192.0.2.10
webmail IN A  192.0.2.10
```

Créer `/etc/bind/db.192.0.2` :

```dns
$TTL 300
@ IN SOA ns1.lab.test. admin.lab.test. (
    2026101401 3600 900 1209600 300 )
@  IN NS  ns1.lab.test.
10 IN PTR mail.lab.test.
```

A associe un nom à une adresse IPv4 ; AAAA fait de même pour IPv6. MX désigne un nom de serveur, pas une adresse IP. Le point final des noms absolus évite l’ajout automatique du suffixe de zone. SOA contient notamment le numéro de série : l’augmenter à chaque modification. PTR réalise la résolution inverse. Le PTR privé du TP ne configure pas le reverse DNS d’une future IP publique. [S01]

## Restreindre le service DNS au laboratoire

Adapter le bloc existant de `/etc/bind/named.conf.options` ; ne pas ajouter un deuxième bloc options :

```conf
acl "lan" {
    127.0.0.1;
    192.0.2.0/24;
};
options {
    directory "/var/cache/bind";
    listen-on { 127.0.0.1; 192.0.2.10; };
    listen-on-v6 { none; };
    allow-query { lan; };
    recursion yes;
    allow-recursion { lan; };
    allow-query-cache { lan; };
    allow-transfer { none; };
    dnssec-validation auto;
};
```

Ce modèle combine autorité sur la zone de TP et résolution récursive pour les clients du LAN. Pour résoudre Internet, BIND doit pouvoir joindre les serveurs DNS nécessaires, ou utiliser des forwarders autorisés par le réseau. En laboratoire sans accès Internet, les zones locales restent utilisables. Un DNS public autoritatif doit être conçu séparément avec récursion interdite au public. [S02]

```bash
sudo named-checkconf
sudo named-checkzone lab.test /etc/bind/db.lab.test
sudo named-checkzone 2.0.192.in-addr.arpa \
  /etc/bind/db.192.0.2
sudo systemctl enable --now named
sudo systemctl reload named

dig @192.0.2.10 lab.test MX +short
dig @192.0.2.10 mail.lab.test A +short
dig @192.0.2.10 -x 192.0.2.10 +short
```

Résultats attendus : `10 mail.lab.test.`, `192.0.2.10`, puis `mail.lab.test.`. Sur certaines distributions, le service est nommé bind9 ; confirmer avec `systemctl status named bind9`.

## Configurer les clients DNS

Dans les réglages réseau de chaque poste et du serveur, utiliser 192.0.2.10 comme DNS du laboratoire. Configurer cette valeur dans NetworkManager, Netplan, systemd-networkd ou DHCP selon le système. Ne pas simplement éditer resolv.conf s’il est généré automatiquement. Ne pas ajouter un DNS public comme « secours » en supposant qu’il connaîtra lab.test.

Sous Windows : paramètres de la carte réseau, IPv4, serveur DNS ; vérifier avec `Resolve-DnsName mail.lab.test -Server 192.0.2.10`. Sous macOS : Réglages Système, Réseau, détails de la connexion, DNS ; vérifier avec `dig @192.0.2.10 lab.test MX`. Sous Linux : vérifier à la fois `dig` et `getent hosts mail.lab.test`, car la résolution utilisée par les applications peut aussi consulter hosts et NSS.

# 5 Créer une autorité de certification de laboratoire

Pour lab.test, utiliser une autorité locale et l’installer comme autorité de confiance sur les postes. Un certificat auto-signé isolé avec seulement un CN ne constitue pas un modèle à reproduire : les noms de service doivent figurer dans les SAN. Ce chapitre utilise les commandes OpenSSL 3. La clé de l’autorité reste privée et ne doit jamais être copiée vers les clients. [S09]

Sur une machine d’administration du laboratoire, créer l’autorité. Dans ce TP monomachine, le dossier `/root/ca-lab` sert d’emplacement protégé ; en exploitation, conserver la clé de CA hors du serveur mail.

```bash
sudo -i
install -d -m 700 /root/ca-lab
cd /root/ca-lab
umask 077
openssl genrsa -out ca.key 4096
openssl req -x509 -new -sha256 -days 3650 \
  -key ca.key -out ca.crt -subj "/CN=CA Mail Laboratoire" \
  -addext "basicConstraints=critical,CA:TRUE" \
  -addext "keyUsage=critical,keyCertSign,cRLSign"
openssl genrsa -out mail.key 3072
openssl req -new -key mail.key -out mail.csr \
  -subj "/CN=mail.lab.test"
```

Toujours dans ce dossier, créer `mail.ext` :

```conf
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
subjectAltName=DNS:mail.lab.test,DNS:webmail.lab.test
```

Signer et installer le certificat :

```bash
openssl x509 -req -in mail.csr -CA ca.crt -CAkey ca.key \
  -CAcreateserial -out mail.crt -days 365 -sha256 \
  -extfile mail.ext
install -d -m 755 /etc/ssl/mail
install -m 600 mail.key /etc/ssl/mail/mail.key
install -m 644 mail.crt /etc/ssl/mail/mail.crt
install -m 644 ca.crt \
  /usr/local/share/ca-certificates/ca-mail-lab.crt
update-ca-certificates
openssl verify -CAfile ca.crt mail.crt
exit
```

La réponse attendue est `mail.crt: OK`. Distribuer uniquement `ca.crt` aux postes. Sous Windows, l’importer dans les autorités racines de confiance du magasin approprié ; sous macOS, utiliser Trousseaux d’accès et définir la confiance pour cette CA ; sous Linux Debian, copier vers `/usr/local/share/ca-certificates/` et exécuter update-ca-certificates. Thunderbird ou un navigateur peut utiliser un magasin distinct : vérifier sa confiance effective.

Sur RHEL, utiliser `/etc/pki/ca-trust/source/anchors/` et `update-ca-trust`. Vérifier ensuite le nom DNS ET la chaîne depuis le client. Ne pas désactiver durablement la validation du certificat pour contourner une mauvaise résolution DNS.

# 6 Créer les comptes et les boîtes

Le TP utilise des comptes Linux, comme le projet initial. Les adresses complètes alice@lab.test et bob@lab.test seront normalisées en alice et bob par Dovecot. Ce choix convient à un seul domaine ; il ne permet pas de séparer alice@domaine1 et alice@domaine2.

```bash
sudo adduser --disabled-password --gecos "Alice Mail" alice
sudo adduser --disabled-password --gecos "Bob Mail" bob
sudo passwd alice
sudo passwd bob
sudo usermod --shell /usr/sbin/nologin alice
sudo usermod --shell /usr/sbin/nologin bob
sudo install -d -m 700 -o alice -g alice \
  /home/alice/Maildir /home/alice/Maildir/cur \
  /home/alice/Maildir/new /home/alice/Maildir/tmp
sudo install -d -m 700 -o bob -g bob \
  /home/bob/Maildir /home/bob/Maildir/cur \
  /home/bob/Maildir/new /home/bob/Maildir/tmp
getent passwd alice bob
```

Les commandes passwd demandent les mots de passe sans les écrire dans l’historique. nologin interdit un shell interactif, mais certains profils PAM vérifient aussi le shell : si l’authentification mail est refusée, examiner `/etc/pam.d/dovecot` et les modules inclus avant de changer les droits. Ne jamais déverrouiller tous les comptes système pour résoudre un seul échec mail. [S05]

Maildir contient `new` pour les messages nouvellement livrés, `cur` pour les messages déjà pris en compte et `tmp` pour les écritures transitoires. Les index et états Dovecot accompagnent ces fichiers. Une boîte est une donnée utilisateur : ne pas lui donner le propriétaire www-data et ne pas la placer dans DocumentRoot.

Ajouter ou adapter dans `/etc/aliases` :

```text
postmaster: alice
root: alice
abuse: alice
```

Puis `sudo newaliases`. Ne pas supprimer les alias système utiles déjà présents. Les alias redirigent des destinataires ; ils ne créent pas de compte authentifiable.

## Option : comptes virtuels Dovecot (mot de passe modifiable depuis le webmail)

Avec des comptes Linux, le webmail ne peut pas changer un mot de passe : PAM appartient au système et seul l’administrateur le modifie (`PASSWORD_DRIVER=none`, valeur par défaut). Pour que chaque utilisateur change son mot de passe dans **Paramètres › Sécurité**, les boîtes doivent être des **utilisateurs virtuels** décrits dans un fichier `passwd-file` de Dovecot. C’est la configuration de la démo Docker (`docker/mail-demo/`), vérifiée de bout en bout par la recette.

À ne faire que sur un serveur de TP où l’on accepte de migrer les boîtes : les comptes virtuels remplacent l’authentification PAM pour le domaine concerné.

1. Un seul utilisateur système possède toutes les boîtes :

```bash
sudo groupadd --system --gid 5000 vmail
sudo useradd --system --uid 5000 --gid vmail --home-dir /var/mail/vhosts --shell /usr/sbin/nologin vmail
sudo install -d -m 750 -o vmail -g vmail /var/mail/vhosts
```

2. Le fichier des comptes contient une ligne par adresse, avec un hachage SHA512-CRYPT produit par `doveadm pw` (le mot de passe est demandé, il n’apparaît pas dans l’historique) :

```bash
sudo install -d -m 750 -o root -g www-data /etc/dovecot/webmail
echo "alice@lab.test:$(doveadm pw -s SHA512-CRYPT)::::::" | sudo tee /etc/dovecot/webmail/users >/dev/null
echo "bob@lab.test:$(doveadm pw -s SHA512-CRYPT)::::::" | sudo tee -a /etc/dovecot/webmail/users >/dev/null
sudo chown www-data:www-data /etc/dovecot/webmail/users
sudo chmod 600 /etc/dovecot/webmail/users
sudo chmod 770 /etc/dovecot/webmail
sudo chown www-data:www-data /etc/dovecot/webmail
```

Le compte qui exécute PHP (ici `www-data`) doit pouvoir **écrire dans le dossier** : le webmail écrit un fichier temporaire puis le renomme, sous verrou, pour qu’un changement interrompu ne corrompe jamais le fichier. Ce dossier ne contient que ce fichier ; il ne doit pas être sous le DocumentRoot.

3. Dans Dovecot (2.3), remplacer les blocs `passdb` et `userdb` PAM du chapitre 8 et ajouter LMTP :

```conf
protocols = imap lmtp
auth_default_realm = lab.test
first_valid_uid = 5000
passdb {
    driver = passwd-file
    args = scheme=SHA512-CRYPT username_format=%Lu /etc/dovecot/webmail/users
}
userdb {
    driver = static
    args = uid=vmail gid=vmail home=/var/mail/vhosts/%Ld/%Ln
}
service auth {
    # root lit le fichier des comptes, quel que soit son propriétaire
    user = root
    unix_listener /var/spool/postfix/private/auth {
        mode = 0660
        user = postfix
        group = postfix
    }
}
service lmtp {
    unix_listener /var/spool/postfix/private/dovecot-lmtp {
        mode = 0600
        user = postfix
        group = postfix
    }
}
```

`auth_default_realm` permet de se connecter avec « alice » seul, et `auth_username_format = %Ln` du chapitre 8 doit être retiré : avec des comptes virtuels, l’identifiant est l’adresse complète.

4. Dans Postfix, le domaine devient un domaine virtuel livré à Dovecot par LMTP, et il sort de `mydestination` :

```bash
sudo postconf -e 'mydestination = localhost'
sudo postconf -e 'virtual_mailbox_domains = lab.test'
sudo postconf -e 'virtual_transport = lmtp:unix:private/dovecot-lmtp'
sudo systemctl restart dovecot postfix
sudo doveadm auth test alice@lab.test
```

5. Dans le `.env` du webmail :

```dotenv
PASSWORD_DRIVER=dovecot-passwdfile
PASSWORD_PASSWDFILE_PATH=/etc/dovecot/webmail/users
MAIL_DEFAULT_DOMAIN=lab.test
```

Le webmail vérifie l’ancien mot de passe dans le fichier, applique la politique (10 caractères au moins, trois types de caractères, sans l’identifiant ni « : »), compte les échecs dans la limitation des tentatives, puis garde la session ouverte avec le nouveau mot de passe. Les messages déjà présents dans `~/Maildir` des comptes Linux ne sont pas déplacés automatiquement : les copier avec `doveadm sync` ou un client IMAP avant de basculer.

## Réglages du webmail liés aux comptes

| Situation | Réglage du webmail | Effet dans Paramètres › Sécurité |
|---|---|---|
| Comptes Linux (PAM), cas par défaut | `PASSWORD_DRIVER=none` | Formulaire remplacé par un message : le mot de passe se change sur le serveur (`sudo passwd alice`) |
| Utilisateurs virtuels `passwd-file` | `PASSWORD_DRIVER=dovecot-passwdfile` et `PASSWORD_PASSWDFILE_PATH` | Changement par l’utilisateur, ancien mot de passe exigé |

- **Domaine par défaut** : `MAIL_DEFAULT_DOMAIN=lab.test` complète un identifiant court ; « alice » devient `alice@lab.test` pour l’adresse d’expédition. Avec PAM et `%Ln`, Dovecot accepte « alice » comme « alice@lab.test ».
- **Dossiers spéciaux** : le webmail découvre Envoyés, Brouillons et Corbeille par les attributs IMAP SPECIAL-USE et crée ceux qui manquent. Sur un Dovecot Debian qui garde ses fichiers `conf.d`, déclarer ces dossiers dans `/etc/dovecot/conf.d/15-mailboxes.conf` (blocs `mailbox Sent { special_use = \Sent ; auto = subscribe }`, de même pour `Drafts` et `Trash`), puis `sudo doveadm reload`. Si le serveur ne les annonce pas, renseigner `MAIL_FOLDER_SENT`, `MAIL_FOLDER_DRAFTS` et `MAIL_FOLDER_TRASH` dans `.env`.
- **Certificat de laboratoire** : le webmail valide toujours la chaîne TLS et le nom du serveur. Avec la CA du chapitre 5, soit l’installer dans le magasin du système qui exécute PHP (`update-ca-certificates`), soit indiquer `MAIL_TLS_CA_FILE=/chemin/vers/ca.crt`. Ne jamais désactiver la vérification. Dans le conteneur Docker, monter le fichier et indiquer son chemin dans le conteneur (voir `compose.override.example.yaml`).
- **Contrôle** : `composer check-mail` vérifie DNS, ports et certificats avec ces réglages avant la première connexion.

## Pourquoi il n’y a pas d’inscription publique

Le webmail ne crée pas de comptes. Sur un serveur mail, une inscription ouverte permet à n’importe qui d’obtenir une adresse qui envoie au nom du domaine : spam, hameçonnage et mise sur liste noire de l’adresse IP. La création de comptes reste donc une tâche d’administration (`adduser` pour PAM, une ligne `doveadm pw` pour les utilisateurs virtuels).

Une inscription **sur invitation** serait envisageable seulement avec des utilisateurs virtuels : jeton à usage unique créé par l’administrateur, durée de validité courte, domaine imposé, politique de mot de passe, limitation des tentatives et quota d’envoi Postfix par compte. Elle n’est pas implémentée ; voir `PERSPECTIVES.md`.

# 7 Configurer Postfix

## Les fichiers

`main.cf` définit les paramètres globaux ; `master.cf` décrit les services et leurs surcharges. `transport` sert aux routes explicites, `aliases` aux destinataires locaux. Le fichier source d’une table hash et sa base compilée doivent rester cohérents.

Sur une installation neuve Debian, conserver les paramètres du paquet et définir les valeurs suivantes dans `/etc/postfix/main.cf`. Une directive doit avoir une valeur effective non ambiguë ; utiliser `postconf -n` pour vérifier le résultat.

```conf
myhostname = mail.lab.test
mydomain = lab.test
myorigin = $mydomain
mydestination = $myhostname, localhost.$mydomain, localhost, $mydomain
inet_interfaces = all
inet_protocols = ipv4
mynetworks = 127.0.0.0/8
home_mailbox = Maildir/
alias_maps = hash:/etc/aliases
alias_database = hash:/etc/aliases
local_recipient_maps = proxy:unix:passwd.byname $alias_maps
recipient_delimiter = +
relayhost =
smtpd_relay_restrictions = permit_mynetworks,
    permit_sasl_authenticated, reject_unauth_destination
smtpd_recipient_restrictions = reject_non_fqdn_recipient,
    reject_unlisted_recipient
smtpd_sasl_type = dovecot
smtpd_sasl_path = private/auth
smtpd_sasl_auth_enable = no
smtpd_sasl_security_options = noanonymous
smtpd_tls_auth_only = yes
smtpd_tls_cert_file = /etc/ssl/mail/mail.crt
smtpd_tls_key_file = /etc/ssl/mail/mail.key
smtpd_tls_security_level = may
smtp_tls_security_level = may
smtp_tls_CApath = /etc/ssl/certs
message_size_limit = 26214400
mailbox_size_limit = 0
```

La confiance sans authentification est limitée à localhost. Les clients du LAN doivent utiliser 587 et s’authentifier. Ne pas vider local_recipient_maps : les destinataires inexistants doivent être rejetés avant d’accepter leur message. Dans ce modèle, AUTH est désactivé globalement sur 25 et activé uniquement sur 587. `may` sur SMTP/25 permet STARTTLS sans imposer le chiffrement à tous les serveurs distants. [S03, S04]

`message_size_limit` limite le message complet à 25 Mio, pas la seule pièce jointe. L’encodage MIME augmente la taille d’un fichier ; limiter par exemple l’interface web à 15 Mio de pièces jointes. `mailbox_size_limit=0` n’active aucun quota Maildir.

Dans `/etc/postfix/master.cf`, conserver les services du paquet. Vérifier que smtp/inet est actif et ajouter ou modifier l’unique bloc submission :

```conf
submission inet n - y - - smtpd
  -o syslog_name=postfix/submission
  -o smtpd_tls_security_level=encrypt
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_sasl_type=dovecot
  -o smtpd_sasl_path=private/auth
  -o smtpd_relay_restrictions=permit_sasl_authenticated,reject
  -o smtpd_recipient_restrictions=permit_sasl_authenticated,reject
```

Les lignes `-o` commencent par un espace. Ce bloc suit le profil chroot Debian ; sur une autre distribution, conserver son choix chroot et adapter les chemins. Ne pas remplacer tout master.cf par ces seules lignes : pickup, cleanup et qmgr restent nécessaires. [S06]

```bash
postconf -a
sudo postfix check
postconf -n
postconf -M submission/inet
```

`postconf -a` doit inclure dovecot. Ne redémarrer la pile qu’après la configuration Dovecot du chapitre suivant. Si inet_interfaces ou inet_protocols change, préférer un redémarrage maîtrisé à un simple rechargement.

## Échanger avec un autre serveur de TP

Supposons un deuxième domaine `autre.test` sur 192.0.2.20. Ajouter dans `/etc/postfix/transport` :

```text
autre.test smtp:[192.0.2.20]:25
.autre.test smtp:[192.0.2.20]:25
```

```bash
sudo postmap /etc/postfix/transport
sudo postconf -e 'transport_maps = hash:/etc/postfix/transport'
postmap -q autre.test hash:/etc/postfix/transport
sudo systemctl reload postfix
```

L’autre serveur doit connaître ses propres destinataires et la route retour vers lab.test. Une transport_map ne transforme pas le domaine distant en domaine local et n’autorise pas un relais anonyme. Ne pas ajouter autre.test à mydestination. La configuration historique utilisait ce mécanisme pour dix domaines du LAN ; leurs valeurs exactes sont conservées dans les annexes d’audit.

# 8 Configurer Dovecot 2 3

Ce chapitre concerne exclusivement une version 2.3.x. Vérifier `dovecot --version`. Pour 2.4.x, utiliser le chapitre 9 à la place. Les deux variantes partagent Maildir, PAM et le socket SASL, mais pas toutes les directives.

## Une configuration minimale lisible

Sur une VM neuve, sauvegarder `/etc/dovecot/dovecot.conf`, puis utiliser le fichier autonome ci-dessous. Il ne contient pas d’inclusions : il ne doit pas être ajouté par-dessus les mêmes blocs de conf.d. Sur un serveur existant, traduire chaque changement dans les fichiers actifs plutôt que de remplacer sans analyse.

Fichier `/etc/dovecot/dovecot.conf` pour 2.3 :

```conf
protocols = imap
listen = *
mail_location = maildir:~/Maildir
first_valid_uid = 1000
auth_mechanisms = plain login
auth_username_format = %Ln
disable_plaintext_auth = yes
ssl = required
ssl_min_protocol = TLSv1.2
ssl_cert = </etc/ssl/mail/mail.crt
ssl_key = </etc/ssl/mail/mail.key
passdb {
    driver = pam
}
userdb {
    driver = passwd
}
namespace inbox {
    inbox = yes
    separator = /
    mailbox Drafts {
        auto = subscribe
        special_use = \Drafts
    }
    mailbox Sent {
        auto = subscribe
        special_use = \Sent
    }
    mailbox Trash {
        auto = subscribe
        special_use = \Trash
    }
    mailbox Junk {
        auto = subscribe
        special_use = \Junk
    }
}
service imap-login {
    inet_listener imap {
        port = 0
    }
    inet_listener imaps {
        port = 993
        ssl = yes
    }
}
service auth {
    unix_listener /var/spool/postfix/private/auth {
        mode = 0660
        user = postfix
        group = postfix
    }
}
```

`%Ln` retire le domaine et met le nom en minuscules. `first_valid_uid` évite d’utiliser les comptes système bas ; vérifier que les UID d’alice et bob sont bien supérieurs ou égaux à 1000. PLAIN et LOGIN sont des mécanismes d’authentification, pas des protocoles de chiffrement : TLS protège leur échange. Le socket UNIX est local et protégé par ses permissions. [S05, S06]

Conserver le fichier PAM `/etc/pam.d/dovecot` fourni par Debian. Pour une VM standard sans annuaire externe, son intégration aux règles communes ressemble à :

```conf
@include common-auth
@include common-account
@include common-session
```

Ne pas recopier des règles PAM Debian telles quelles sur RHEL ou FreeBSD. Inspecter les journaux si PAM refuse un compte nologin ou expiré ; une authentification PAM réussie et une résolution userdb correcte sont deux étapes distinctes.

```bash
sudo doveconf -n
sudo systemctl enable dovecot postfix
sudo systemctl restart dovecot
sudo postfix check
sudo systemctl restart postfix
sudo systemctl --no-pager status dovecot postfix
sudo ss -lntp
sudo doveadm user alice
sudo doveadm auth test alice
```

La dernière commande demande un mot de passe. Résultats attendus : compte trouvé, authentification réussie, écoute sur 993 et 587, socket SASL utilisable. Les variantes d’options de doveadm doivent être vérifiées avec `doveadm help auth` si le paquet diffère.

# 9 Adapter à Dovecot 2 4

La configuration 2.3 n’est pas directement compatible avec 2.4. Debian 13 fournit une branche 2.4 ; d’autres distributions peuvent changer de branche au cours de leur cycle. Les changements portent notamment sur les versions de configuration, les variables, les blocs nommés et les chemins SSL. [S07, S08]

Voici une variante autonome pour une installation neuve 2.4, reprenant le même TP. Les niveaux 2.4.0 indiquent la sémantique de configuration et de stockage choisie ; ne pas les augmenter arbitrairement lors d’une restauration. Valider avec le binaire effectivement installé.

```conf
dovecot_config_version = 2.4.0
dovecot_storage_version = 2.4.0
protocols {
    imap = yes
}
listen = *
mail_driver = maildir
mail_path = ~/Maildir
first_valid_uid = 1000
auth_mechanisms = plain login
auth_username_format = %{user | username | lower}
auth_allow_cleartext = no
ssl = required
ssl_min_protocol = TLSv1.2
ssl_server_cert_file = /etc/ssl/mail/mail.crt
ssl_server_key_file = /etc/ssl/mail/mail.key
passdb pam {
}
userdb passwd {
}
namespace inbox {
    inbox = yes
    separator = /
    mailbox Drafts {
        auto = subscribe
        special_use = \Drafts
    }
    mailbox Sent {
        auto = subscribe
        special_use = \Sent
    }
    mailbox Trash {
        auto = subscribe
        special_use = \Trash
    }
    mailbox Junk {
        auto = subscribe
        special_use = \Junk
    }
}
service imap-login {
    inet_listener imap {
        port = 0
    }
    inet_listener imaps {
        port = 993
        ssl = yes
    }
}
service auth {
    unix_listener /var/spool/postfix/private/auth {
        mode = 0660
        user = postfix
        group = postfix
    }
}
```

Les deux bases PAM et passwd conservent les comptes système. Les chemins de certificat 2.4 n’utilisent plus le préfixe `<` de l’ancienne syntaxe. Ce modèle doit remplacer le fichier autonome de 2.3 dans une nouvelle VM ; ne pas mélanger les deux variantes. Références de syntaxe : [S10, S11, S12].

```bash
sudo doveconf -n
sudo systemctl restart dovecot
sudo journalctl -u dovecot -n 40 --no-pager
sudo doveadm user alice
sudo doveadm auth test alice
```

Pour une migration réelle, conserver une copie des données et de la configuration, monter un environnement de test, convertir les réglages, valider les boîtes et prévoir un retour arrière. L’outil de conversion officiel aide mais ne garantit pas une conversion parfaite. Ne pas envoyer dans un convertisseur en ligne une configuration contenant des secrets. [S13]

# 10 Vérifier le serveur avant d’installer le webmail

Un webmail ajoute une couche. Vérifier d’abord DNS, TLS, SMTP, authentification et livraison locale ; sinon un écran d’erreur PHP masque souvent un problème plus simple.

## Tester TLS avec validation

Depuis un poste qui possède la CA du TP :

```bash
openssl s_client -connect mail.lab.test:993 \
  -servername mail.lab.test -verify_hostname mail.lab.test \
  -verify_return_error -CAfile ca.crt
```

La bannière doit annoncer Dovecot et la validation doit réussir. Taper `a LOGOUT` pour quitter sans authentification. Tester submission :

```bash
openssl s_client -starttls smtp -connect mail.lab.test:587 \
  -servername mail.lab.test -verify_hostname mail.lab.test \
  -verify_return_error -CAfile ca.crt
```

Taper `EHLO client.lab.test`, puis `QUIT`. Après STARTTLS, AUTH doit être proposé. Une négociation réussie avec vérification désactivée ne valide pas la confiance du certificat.

## Envoyer un vrai message de TP

Ce test envoie volontairement un courrier à un compte de laboratoire. Il n’a pas été exécuté lors de la rédaction du cours.

```bash
swaks --server mail.lab.test --port 587 --tls \
  --auth LOGIN --auth-user alice --auth-password \
  --from alice@lab.test --to bob@lab.test \
  --header 'Subject: TP livraison locale' \
  --body 'Message de validation Alice vers Bob'
```

Sans valeur après `--auth-password`, Swaks demande le secret interactivement ; confirmer ce comportement avec `swaks --help` sur la version utilisée. Ne jamais placer le vrai mot de passe dans une commande conservée dans le cours. Swaks sert au diagnostic SMTP ; le test OpenSSL précédent assure séparément la validation de confiance. [S14]

```bash
sudo postqueue -p
sudo journalctl -u postfix -u postfix@- --since '-10 min'
sudo doveadm mailbox status -u bob messages INBOX
```

Une réponse SMTP 250 signifie une acceptation à une étape donnée, pas nécessairement la lecture finale. Vérifier le journal de livraison et la présence dans la boîte. Les journaux peuvent aussi se trouver dans `/var/log/mail.log` si rsyslog est configuré.

## Vérifier les refus attendus

Depuis un autre poste du LAN, sans authentification et sans adresse incluse dans mynetworks :

```bash
swaks --server mail.lab.test --port 25 \
  --from visiteur@example.net --to personne@example.org \
  --quit-after RCPT
```

Le relais vers un domaine non local doit être refusé avant DATA. Ce test n’envoie aucun corps de message. Ne pas le faire uniquement depuis localhost, qui est explicitement autorisé. Tester aussi un destinataire local inexistant : il doit être rejeté. Le succès des tests négatifs fait partie de la recette, au même titre que l’envoi Alice vers Bob.


## Sources

[S01] [ISC — Exemples de configurations BIND](https://bind9.readthedocs.io/en/stable/chapter3.html)

[S02] [ISC — Référence des contrôles DNS](https://bind9.readthedocs.io/en/v9.18.1/reference.html)

[S03] [Postfix — Configuration de base](https://www.postfix.org/BASIC_CONFIGURATION_README.html)

[S04] [Postfix — Scénarios de configuration](https://www.postfix.org/STANDARD_CONFIGURATION_README.html)

[S05] [Dovecot 2.3 — Comptes système](https://doc.dovecot.org/2.3/configuration_manual/system_users/)

[S06] [Dovecot — SASL avec Postfix](https://doc.dovecot.org/2.3/configuration_manual/howto/postfix_and_dovecot_sasl/)

[S07] [Dovecot — Changements de 2.3 vers 2.4](https://doc.dovecot.org/2.4.0/installation/upgrade/2.3-to-2.4.html)

[S08] [Debian — Paquet Dovecot de la distribution stable](https://packages.debian.org/en/stable/mail/dovecot-core)

[S09] [OpenSSL — Création de demandes et certificats](https://docs.openssl.org/3.0/man1/openssl-req/)

[S10] [Dovecot 2.4 — Configuration initiale](https://doc.dovecot.org/2.4.0/core/config/guides/quick.html)

[S11] [Dovecot 2.4 — PAM](https://doc.dovecot.org/2.4.0/core/config/auth/databases/pam.html)

[S12] [Dovecot 2.4 — Base passwd](https://doc.dovecot.org/2.4.0/core/config/auth/databases/passwd.html)

[S13] [Dovecot — Convertisseur de configuration](https://dovecot.org/upgrader/)

[S14] [Swaks — Documentation de l’outil SMTP](https://www.jetmore.org/john/code/swaks/)

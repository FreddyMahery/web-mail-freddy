#!/bin/sh
# Démarrage de la démo : certificats et comptes recréés à chaque lancement.
# Le mot de passe « demo » est un mot de passe de DÉMONSTRATION uniquement.
set -eu
APP_UID="${APP_UID:-1000}"

# Autorité et certificat jetables pour mail.demo.test.
install -d -m 0755 /demo-certs
openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=WebMail Demo CA" \
    -addext "basicConstraints=critical,CA:TRUE" -addext "keyUsage=critical,keyCertSign,cRLSign" \
    -keyout /demo-certs/ca.key -out /demo-certs/ca.crt 2>/dev/null
openssl req -newkey rsa:2048 -nodes -subj "/CN=mail.demo.test" \
    -keyout /demo-certs/server.key -out /demo-certs/server.csr 2>/dev/null
# Extensions complètes : acceptées aussi par les clients TLS stricts (Python 3.13+, OpenSSL -x509_strict).
printf 'basicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:mail.demo.test\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid,issuer\n' > /demo-certs/san.ext
openssl x509 -req -in /demo-certs/server.csr -CA /demo-certs/ca.crt -CAkey /demo-certs/ca.key \
    -CAcreateserial -days 30 -extfile /demo-certs/san.ext -out /demo-certs/server.crt 2>/dev/null
rm -f /demo-certs/ca.key /demo-certs/server.csr /demo-certs/san.ext /demo-certs/ca.srl
chmod 0644 /demo-certs/ca.crt /demo-certs/server.crt
chmod 0600 /demo-certs/server.key

# Comptes virtuels : le webmail (UID $APP_UID) doit pouvoir réécrire ce fichier.
install -d -m 0700 -o "$APP_UID" /demo-auth
hash=$(doveadm pw -s SHA512-CRYPT -p demo)
{
    echo "alice@demo.test:${hash}::::::"
    echo "bob@demo.test:$(doveadm pw -s SHA512-CRYPT -p demo)::::::"
} > /demo-auth/users
chown "$APP_UID" /demo-auth/users
chmod 0600 /demo-auth/users
rm -f /demo-auth/users.lock

postconf -e 'myhostname = mail.demo.test'
postconf -e 'mydomain = demo.test'
postconf -e 'myorigin = $mydomain'
postconf -e 'mydestination = localhost'
postconf -e 'virtual_mailbox_domains = demo.test'
postconf -e 'virtual_transport = lmtp:unix:private/dovecot-lmtp'
postconf -e 'inet_interfaces = all'
postconf -e 'mynetworks = 127.0.0.0/8'
postconf -e 'default_transport = error:Démo : aucun envoi hors de demo.test'
postconf -e 'relay_transport = error:Démo : aucun envoi hors de demo.test'
postconf -e 'smtpd_sasl_type = dovecot'
postconf -e 'smtpd_sasl_path = private/auth'
postconf -e 'smtpd_tls_cert_file = /demo-certs/server.crt'
postconf -e 'smtpd_tls_key_file = /demo-certs/server.key'
postconf -e 'smtpd_relay_restrictions = permit_mynetworks, permit_sasl_authenticated, reject_unauth_destination'
postconf -e 'maillog_file = /dev/stdout'
if ! grep -q '^submission ' /etc/postfix/master.cf; then
    cat >> /etc/postfix/master.cf <<'SUBMISSION'
submission inet n - y - - smtpd
  -o syslog_name=postfix/submission
  -o smtpd_tls_security_level=encrypt
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_recipient_restrictions=permit_sasl_authenticated,reject
SUBMISSION
fi
newaliases
# Quelques échanges d'exemple au premier démarrage (doveadm a besoin du service auth).
if [ ! -e /var/mail/vhosts/.demo-seeded ]; then
    dovecot
    for _ in $(seq 1 50); do [ -S /run/dovecot/auth-userdb ] && break; sleep 0.1; done
    /demo/seed.sh
    doveadm stop
    while [ -e /run/dovecot/master.pid ] && kill -0 "$(cat /run/dovecot/master.pid)" 2>/dev/null; do sleep 0.1; done
fi
postfix start
exec dovecot -F

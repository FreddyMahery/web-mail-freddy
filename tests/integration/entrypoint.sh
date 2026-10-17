#!/bin/sh
set -eu
chpasswd < /lab-secrets/passwords
for name in alice bob; do
    install -d -m 700 -o "$name" -g "$name" "/home/$name/Maildir" "/home/$name/Maildir/cur" "/home/$name/Maildir/new" "/home/$name/Maildir/tmp"
    chown -R "$name:$name" "/home/$name/Maildir"
done
postconf -e 'myhostname = mail.lab.test'
postconf -e 'mydomain = lab.test'
postconf -e 'myorigin = $mydomain'
postconf -e 'mydestination = $myhostname, localhost.$mydomain, localhost, $mydomain'
postconf -e 'home_mailbox = Maildir/'
postconf -e 'inet_interfaces = all'
postconf -e 'mynetworks = 127.0.0.0/8'
postconf -e 'default_transport = error:External delivery disabled'
postconf -e 'relay_transport = error:External delivery disabled'
postconf -e 'smtpd_sasl_type = dovecot'
postconf -e 'smtpd_sasl_path = private/auth'
postconf -e 'smtpd_tls_cert_file = /lab-secrets/server.crt'
postconf -e 'smtpd_tls_key_file = /lab-secrets/server.key'
postconf -e 'smtpd_relay_restrictions = permit_mynetworks, permit_sasl_authenticated, reject_unauth_destination'
cat >> /etc/postfix/master.cf <<'SUBMISSION'
submission inet n - y - - smtpd
  -o syslog_name=postfix/submission
  -o smtpd_tls_security_level=encrypt
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_recipient_restrictions=permit_sasl_authenticated,reject
SUBMISSION
newaliases
postfix start
exec dovecot -F

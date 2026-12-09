# Serveur mail jetable de la démo : Postfix + Dovecot, utilisateurs virtuels
# (passwd-file), certificat généré au démarrage. Inspiré de tests/integration.
FROM debian:bookworm-slim
ENV DEBIAN_FRONTEND=noninteractive
RUN printf 'postfix postfix/main_mailer_type select Internet Site\npostfix postfix/mailname string demo.test\n' | debconf-set-selections \
    && apt-get update \
    && apt-get install -y --no-install-recommends postfix dovecot-imapd dovecot-lmtpd openssl ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && groupadd --gid 5000 vmail \
    && useradd --uid 5000 --gid vmail --home-dir /var/mail/vhosts --no-create-home --shell /usr/sbin/nologin vmail \
    && install -d -o vmail -g vmail -m 0750 /var/mail/vhosts
COPY dovecot.conf /etc/dovecot/dovecot.conf
COPY entrypoint.sh seed.sh /demo/
RUN chmod 755 /demo/entrypoint.sh /demo/seed.sh
EXPOSE 587 993
HEALTHCHECK --interval=3s --timeout=3s --retries=40 \
    CMD bash -c 'exec 3<>/dev/tcp/127.0.0.1/993 && exec 4<>/dev/tcp/127.0.0.1/587'
ENTRYPOINT ["/demo/entrypoint.sh"]

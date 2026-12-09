FROM debian:bookworm-slim
ENV DEBIAN_FRONTEND=noninteractive
RUN printf 'postfix postfix/main_mailer_type select Internet Site\npostfix postfix/mailname string lab.test\n' | debconf-set-selections \
    && apt-get update \
    && apt-get install -y --no-install-recommends postfix dovecot-imapd ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && useradd -m -s /bin/bash alice \
    && useradd -m -s /bin/bash bob \
    && install -d -o 5000 -g 5000 -m 0700 /home/carol
COPY dovecot.conf /etc/dovecot/dovecot.conf
COPY entrypoint.sh /lab/entrypoint.sh
RUN chmod 755 /lab/entrypoint.sh
EXPOSE 587 993
ENTRYPOINT ["/lab/entrypoint.sh"]

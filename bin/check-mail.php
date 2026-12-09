<?php
/** Diagnostic réseau sans identifiants, sans lecture de boîte et sans envoi. */
$root = dirname(__DIR__);
if (!is_file($root . '/vendor/autoload.php') || (!is_file($root . '/.env') && getenv('MAIL_IMAP_HOST') === false)) {
    fwrite(STDERR, "Exécuter composer install et créer .env avant ce contrôle.\n");
    exit(1);
}
require $root . '/vendor/autoload.php';
try {
    Dotenv\Dotenv::createImmutable($root)->safeLoad();
} catch (Throwable $e) {
    fwrite(STDERR, "Impossible de charger .env ; vérifier sa syntaxe et ses permissions.\n");
    exit(1);
}
function readSmtp($stream, int $expected): string {
    $reply = '';
    for ($i = 0; $i < 100; $i++) {
        $line = fgets($stream, 8192);
        if ($line === false) {
            throw new RuntimeException('Réponse SMTP absente ou délai dépassé.');
        }
        $reply .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') {
            if ((int)substr($line, 0, 3) !== $expected) {
                throw new RuntimeException('Code SMTP inattendu : ' . substr($line, 0, 3));
            }
            return $reply;
        }
    }
    throw new RuntimeException('Réponse SMTP trop longue.');
}
$errors = 0;
foreach (['IMAP', 'SMTP'] as $kind) {
    $stream = null;
    try {
        $host = $_ENV['MAIL_' . $kind . '_HOST'] ?? '';
        $port = filter_var($_ENV['MAIL_' . $kind . '_PORT'] ?? '', FILTER_VALIDATE_INT);
        $security = strtolower($_ENV['MAIL_' . $kind . '_SECURITY'] ?? '');
        if (!preg_match('/^[A-Za-z0-9.-]+$/D', $host) || !$port || $port < 1 || $port > 65535) {
            throw new RuntimeException('Nom IPv4/DNS ou port invalide dans .env.');
        }
        if ($kind === 'IMAP' && $security !== 'ssl') {
            throw new RuntimeException('Ce diagnostic IMAP couvre ssl/993 ; utiliser le test manuel STARTTLS pour un autre mode.');
        }
        if ($kind === 'SMTP' && !in_array($security, ['ssl', 'tls', 'starttls'], true)) {
            throw new RuntimeException('Ce diagnostic exige SMTP chiffré.');
        }
        if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !gethostbynamel($host)) {
            throw new RuntimeException('Résolution DNS IPv4 impossible.');
        }
        $sslOptions = [
            'verify_peer' => true, 'verify_peer_name' => true,
            'allow_self_signed' => false, 'peer_name' => $host,
            'SNI_enabled' => true
        ];
        $caFile = (string)($_ENV['MAIL_TLS_CA_FILE'] ?? '');
        if ($caFile !== '') {
            if (!is_file($caFile) || !is_readable($caFile)) {
                throw new RuntimeException('Autorité TLS configurée introuvable.');
            }
            $sslOptions['cafile'] = $caFile;
        }
        $context = stream_context_create(['ssl' => $sslOptions]);
        $scheme = $security === 'ssl' ? 'ssl' : 'tcp';
        $stream = @stream_socket_client("$scheme://$host:$port", $errno, $error, 5, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            throw new RuntimeException('Connexion ou validation TLS impossible ; vérifier DNS, port, certificat et CA.');
        }
        stream_set_timeout($stream, 5);
        if ($kind === 'SMTP') {
            readSmtp($stream, 220);
            fwrite($stream, "EHLO webmail-check.invalid\r\n");
            $features = readSmtp($stream, 250);
            if ($security !== 'ssl') {
                if (!preg_match('/^250[ -]STARTTLS\b/im', $features)) {
                    throw new RuntimeException('STARTTLS non annoncé.');
                }
                fwrite($stream, "STARTTLS\r\n");
                readSmtp($stream, 220);
                if (@stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new RuntimeException('Validation TLS échouée ; vérifier le certificat et la CA.');
                }
                fwrite($stream, "EHLO webmail-check.invalid\r\n");
                $features = readSmtp($stream, 250);
            }
            if (($_ENV['MAIL_SMTP_AUTH'] ?? 'true') === 'true' && !preg_match('/^250[ -]AUTH(?:[ =]|$)/im', $features)) {
                throw new RuntimeException('AUTH non annoncé après TLS.');
            }
            fwrite($stream, "QUIT\r\n");
        } else {
            $greeting = fgets($stream, 8192);
            if ($greeting === false || !preg_match('/^\* OK\b/i', $greeting)) {
                throw new RuntimeException('Bannière IMAP inattendue.');
            }
            fwrite($stream, "a1 CAPABILITY\r\n");
            $complete = false;
            for ($i = 0; $i < 100 && ($line = fgets($stream, 8192)) !== false; $i++) {
                if (preg_match('/^a1 OK\b/i', $line)) { $complete = true; break; }
                if (preg_match('/^a1 (NO|BAD)\b/i', $line)) { break; }
            }
            if (!$complete) { throw new RuntimeException('CAPABILITY IMAP non validée.'); }
            fwrite($stream, "a2 LOGOUT\r\n");
        }
        echo "$kind : DNS IPv4, connexion, TLS et dialogue protocolaire OK.\n";
    } catch (Throwable $e) {
        $errors++;
        fwrite(STDERR, "$kind : ÉCHEC — " . $e->getMessage() . "\n");
    } finally {
        if (is_resource($stream)) { fclose($stream); }
    }
}
echo "Identifiants, dossiers, livraison et refus de relais : à valider avec la recette du guide serveur.\n";
exit($errors === 0 ? 0 : 1);

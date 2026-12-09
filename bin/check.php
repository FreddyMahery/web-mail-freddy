<?php
/** Vérification locale sans connexion IMAP/SMTP ni lecture de .env. */
$root = dirname(__DIR__);
$errors = 0;
foreach (['imap', 'mbstring', 'openssl', 'fileinfo', 'pdo_sqlite'] as $extension) {
    if (!extension_loaded($extension)) {
        fwrite(STDERR, "Extension manquante : $extension\n");
        $errors++;
    }
}
$phpFiles = [];
foreach (['src', 'public', 'bin'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$directory", FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $phpFiles[] = $file->getPathname();
        }
    }
}
foreach ($phpFiles as $file) {
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $output, $status);
    if ($status !== 0) {
        fwrite(STDERR, implode("\n", $output) . "\n");
        $errors++;
    }
}
$templates = 0;
if (!is_file("$root/vendor/autoload.php")) {
    fwrite(STDERR, "Dépendances absentes : exécuter composer install.\n");
    $errors++;
} else {
    require "$root/vendor/autoload.php";
    $twig = new Twig\Environment(new Twig\Loader\FilesystemLoader("$root/templates"), ['cache' => false]);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/templates", FilesystemIterator::SKIP_DOTS)) as $file) {
        if (!str_ends_with($file->getFilename(), '.html.twig')) {
            continue;
        }
        $name = substr($file->getPathname(), strlen("$root/templates/"));
        try {
            $twig->load($name);
            $templates++;
        } catch (Throwable $exception) {
            fwrite(STDERR, "$name : " . $exception->getMessage() . "\n");
            $errors++;
        }
    }
}
printf("%d fichiers PHP contrôlés ; %d vues Twig chargées ; %d erreur(s).\n", count($phpFiles), $templates, $errors);
echo "Ce contrôle ne teste pas la connexion, l’envoi ni les opérations sur les messages.\n";
exit($errors === 0 ? 0 : 1);

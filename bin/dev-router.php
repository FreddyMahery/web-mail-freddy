<?php
// Routeur du serveur PHP intégré, réservé au développement local.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$asset = realpath(dirname(__DIR__) . '/public' . $path);
$public = realpath(dirname(__DIR__) . '/public');
if ($asset !== false && is_file($asset) && str_starts_with($asset, $public . DIRECTORY_SEPARATOR)) {
    return false;
}
require dirname(__DIR__) . '/public/index.php';

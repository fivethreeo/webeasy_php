<?php
declare(strict_types=1);

$install = '/home/ACCOUNT/webeasy-private';
$app = readlink("$install/current");
if ($app === false) {
    http_response_code(503);
    exit;
}
$path = explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0];
if ($path === '/api') {
    header('Location: /api/', true, 308);
    exit;
}
if (str_starts_with($path, '/api/')) {
    // CGI handlers may add a second internal redirect after mod_rewrite.
    $_SERVER['HTTP_AUTHORIZATION'] ??= $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    putenv('WEBEASY_API_PREFIX=api');
    require "$app/api/public/index.php";
    exit;
}
require "$app/api/PublicSite.php";
servePublicSite($path, $_SERVER['REQUEST_METHOD'] ?? '');

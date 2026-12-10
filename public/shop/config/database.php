<?php
// Reuse main ERP database and environment configuration
require_once __DIR__ . '/../../../config/database.php';

if (!defined('APP_ENV')) {
    define('APP_ENV', get_env_var('APP_ENV', 'production'));
}

if (!defined('ERP_BASE_URL')) {
    $erpEnvUrl = get_env_var('ERP_BASE_URL', '');
    if (!empty($erpEnvUrl)) {
        define('ERP_BASE_URL', $erpEnvUrl);
    } elseif (isset($_SERVER['HTTP_HOST'])) {
        $isHttps = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ||
                   (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
        $protocol = $isHttps ? 'https' : 'http';
        $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
        // Strip /public/shop or /shop suffix to resolve the ERP base URL
        $erpDir = preg_replace('#(/public)?/shop$#i', '', rtrim($scriptDir, '/'));
        define('ERP_BASE_URL', $protocol . '://' . $_SERVER['HTTP_HOST'] . $erpDir . '/');
    } else {
        define('ERP_BASE_URL', 'https://falcon.trycurtiss.com/');
    }
}

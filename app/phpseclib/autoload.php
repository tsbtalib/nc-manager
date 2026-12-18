<?php
/**
 * Minimal autoloader for phpseclib 3.x + ParagonIE (no Composer needed)
 */
spl_autoload_register(function ($class) {
    $prefix = 'phpseclib3\\';
    $baseDir = __DIR__ . '/';
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) === 0) {
        $relativeClass = substr($class, $len);
        $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';
        if (file_exists($file)) {
            require $file;
        }
        return;
    }
    $prefix2 = 'ParagonIE\\ConstantTime\\';
    $len2 = strlen($prefix2);
    if (strncmp($prefix2, $class, $len2) === 0) {
        $relativeClass = substr($class, $len2);
        $file = $baseDir . 'ParagonIE/ConstantTime/' . str_replace('\\', '/', $relativeClass) . '.php';
        if (file_exists($file)) {
            require $file;
        }
        return;
    }
});

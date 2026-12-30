<?php
// Find shared modules even when run-tests.php loaded them with -d extension=.
function findSqlsrvModules()
{
    $found = [];
    $pattern = '~(?:^|[\\\\/])(?:php_)?(pdo_sqlsrv|sqlsrv)[^\\\\/]*\.(?:so|dll)$~i';
    if (is_readable('/proc/self/maps')) {
        foreach (file('/proc/self/maps') as $line) {
            $fields = preg_split('/\s+/', trim($line), 6);
            $path = $fields[5] ?? '';
            if (preg_match($pattern, $path, $match) && is_file($path)) {
                $found[strtolower($match[1])] = $path;
            }
        }
    }

    $extensionDir = ini_get('extension_dir');
    $ini = php_ini_loaded_file();
    if (count($found) < 2 && $ini !== false) {
        foreach (file($ini) as $line) {
            if (preg_match('/^\s*extension\s*=\s*"?([^";\r\n]+)/i', $line, $match)) {
                $value = trim($match[1]);
                $path = is_file($value) ? $value : $extensionDir . DIRECTORY_SEPARATOR . $value;
                if (preg_match($pattern, $path, $match) && is_file($path)) {
                    $found[strtolower($match[1])] = $path;
                }
            }
        }
    }

    foreach (['sqlsrv', 'pdo_sqlsrv'] as $name) {
        foreach (["php_$name.dll", "$name.so"] as $file) {
            $path = $extensionDir . DIRECTORY_SEPARATOR . $file;
            if (!isset($found[$name]) && is_file($path)) {
                $found[$name] = $path;
            }
        }
    }
    return $found;
}

// pdo_sqlsrv needs PDO; return its module path when PDO is shared rather than built in.
function findSharedPdoModule()
{
    if (is_readable('/proc/self/maps')) {
        foreach (file('/proc/self/maps') as $line) {
            $fields = preg_split('/\s+/', trim($line), 6);
            $path = $fields[5] ?? '';
            if (preg_match('~(?:^|/)pdo\.so$~', $path) && is_file($path)) {
                return $path;
            }
        }
    }
    foreach (['pdo.so', 'php_pdo.dll'] as $file) {
        $path = ini_get('extension_dir') . DIRECTORY_SEPARATOR . $file;
        if (is_file($path)) {
            return $path;
        }
    }
    return null;
}

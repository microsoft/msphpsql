--TEST--
Microsoft\SqlServer\Json is available with either SQL Server extension and in either load order
--SKIPIF--
<?php
require 'json_input_modules.inc';
if (!extension_loaded('sqlsrv') || !extension_loaded('pdo_sqlsrv') ||
    !function_exists('proc_open') || count(findSqlsrvModules()) !== 2) {
    die('skip Both shared SQL Server extensions and proc_open are required');
}
?>
--FILE--
<?php
require 'json_input_modules.inc';
$modules = findSqlsrvModules();
$pdo = findSharedPdoModule();
$code = <<<'PHP'
use Microsoft\SqlServer\Json;

$loaded = array_values(array_intersect(get_loaded_extensions(), ['sqlsrv', 'pdo_sqlsrv']));
$class = new ReflectionClass(Json::class);
echo implode(' then ', $loaded), ': registered by ', $class->getExtensionName(), ', ', new Json(['a' => 1]), "\n";
PHP;

foreach ([['sqlsrv', 'pdo_sqlsrv'], ['pdo_sqlsrv', 'sqlsrv'], ['sqlsrv'], ['pdo_sqlsrv']] as $order) {
    $command = [PHP_BINARY, '-n', '-d', 'extension_dir=' . ini_get('extension_dir')];
    if ($pdo !== null && in_array('pdo_sqlsrv', $order)) {
        array_push($command, '-d', 'extension=' . $pdo);
    }
    foreach ($order as $extension) {
        array_push($command, '-d', 'extension=' . $modules[$extension]);
    }
    array_push($command, '-r', $code);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if ($process === false) {
        throw new RuntimeException('Failed to launch PHP');
    }
    echo stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (($exit = proc_close($process)) !== 0) {
        echo "PHP exited with code $exit\n";
    }
}
?>
--EXPECT--
sqlsrv then pdo_sqlsrv: registered by sqlsrv, {"a":1}
pdo_sqlsrv then sqlsrv: registered by pdo_sqlsrv, {"a":1}
sqlsrv: registered by sqlsrv, {"a":1}
pdo_sqlsrv: registered by pdo_sqlsrv, {"a":1}

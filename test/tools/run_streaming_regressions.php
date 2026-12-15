<?php
// Unlike the full suites, this focused gate requires every selected regression to pass, not skip.
if ($argc !== 3) {
    throw new InvalidArgumentException('Usage: php run_streaming_regressions.php <run-tests.php> <suite-directory>');
}

$runner = realpath($argv[1]);
$directory = realpath($argv[2]);
$suites = [
    'sqlsrv' => [
        'sqlsrv_1704_manual_tvp.phpt',
        'sqlsrv_1704_stream_parameters.phpt',
        'sqlsrv_1704_cancel_reexecute.phpt',
    ],
    'pdo_sqlsrv' => ['pdo_1704_tvp_streams.phpt'],
];
if ($runner === false || !is_file($runner) || $directory === false || !is_dir($directory)
    || !isset($suites[basename($directory)])) {
    throw new InvalidArgumentException('A readable PHPT runner and sqlsrv or pdo_sqlsrv suite directory are required');
}

$tests = [];
foreach ($suites[basename($directory)] as $name) {
    $path = realpath($directory . DIRECTORY_SEPARATOR . $name);
    if ($path === false || !is_file($path)) {
        throw new RuntimeException("Missing mandatory streaming regression: $name");
    }
    $tests[] = $path;
}

$report = tempnam(sys_get_temp_dir(), 'streaming-results-');
if ($report === false) {
    throw new RuntimeException('Cannot create streaming results report');
}

try {
    $ini = php_ini_loaded_file();
    $phpOptions = $ini === false ? ['-n'] : ['-c', $ini];
    $command = array_merge([PHP_BINARY], $phpOptions, [
        $runner, '-p', PHP_BINARY, '--no-color', '--show-diff', '--set-timeout', '60', '-W', $report,
    ], $tests);
    putenv('REPORT_EXIT_STATUS=1');
    putenv('NO_INTERACTION=1');
    putenv('TEST_PHP_EXECUTABLE=' . PHP_BINARY);
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $directory, null, ['bypass_shell' => true]);
    if ($process === false) {
        throw new RuntimeException('Cannot start the PHPT runner');
    }
    $status = proc_close($process);
    if ($status !== 0) {
        throw new RuntimeException("Streaming regression runner failed with exit code $status");
    }

    $results = file($report, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($results === false || count($results) !== count($tests)) {
        throw new RuntimeException('Incomplete streaming regression results');
    }
    $pending = array_fill_keys($tests, true);
    foreach ($results as $result) {
        if (!preg_match('/^PASSED\t(.+)$/D', $result, $match)) {
            throw new RuntimeException("Mandatory streaming regression did not pass: $result");
        }
        $path = realpath($match[1]);
        if ($path === false || !isset($pending[$path])) {
            throw new RuntimeException("Unexpected or duplicate streaming regression result: $result");
        }
        unset($pending[$path]);
    }
    echo "All mandatory streaming regressions passed\n";
} finally {
    unlink($report);
}

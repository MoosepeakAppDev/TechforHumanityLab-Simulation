<?php
// Runs every test script in its own PHP process. Usage: php tests/run.php [filter]
$filter = $argv[1] ?? '';
$failed = 0;
foreach (glob(__DIR__ . '/*.php') as $file) {
    if (in_array(basename($file), ['run.php', 'dev_server.php'], true) || ($filter !== '' && !str_contains(basename($file), $filter))) {
        continue;
    }
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $code);
    echo ($code === 0 ? 'PASS ' : 'FAIL ') . basename($file) . PHP_EOL;
    if ($code !== 0) {
        $failed++;
        echo '  ' . implode(PHP_EOL . '  ', array_slice($output, -15)) . PHP_EOL;
    }
}
exit($failed > 0 ? 1 : 0);

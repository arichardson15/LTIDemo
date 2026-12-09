<?php

$expectedCommand = $argv[1] ?? '';
if (! in_array($expectedCommand, ['queue:work', 'schedule:work'], true)) {
    exit(2);
}

foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $path) {
    $commandLine = @file_get_contents($path);
    if ($commandLine === false) {
        continue;
    }

    $arguments = explode("\0", rtrim($commandLine, "\0"));
    if (
        basename($arguments[0] ?? '') === 'php'
        && ($arguments[1] ?? null) === 'artisan'
        && ($arguments[2] ?? null) === $expectedCommand
    ) {
        exit(0);
    }
}

exit(1);

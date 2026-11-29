#!/usr/bin/env php
<?php

/**
 * carbure-secret.php
 *
 * Prints a bank credential encrypted by Carbure (#532). woob runs this command itself: a
 * setting written between backquotes in its file of the banks is a shell command whose
 * output is the value. The key comes from the environment of the woob process
 * (CARBURE_SECRET_KEY, or a secret file), never from the data volume: the clear value
 * only goes through the pipe to woob.
 *
 * The file of the banks does not hold the path of this tool: woob finds it in
 * CARBURE_SECRET_TOOL (set by Carbure before each run of woob), else as "carbure-secret"
 * on its PATH (a link in the Docker image), so that moving the installation breaks no bank.
 *
 * Usage: carbure-secret.php v1:<base64>
 * Exit codes: 0 (value printed), 1 (no key, or not the key of the value), 2 (the key
 * cannot be used: too short, unreadable file, no sodium extension)
 */

use Carbure\Lib\Secret;

require __DIR__ . '/../src/lib/Secret.php';

try {
    $value = Secret::decrypt((string)($argv[1] ?? ''));
    $problem = $value === null ? Secret::problem() : null;
} catch (Throwable $e) {
    fwrite(STDERR, "carbure-secret: " . $e->getMessage() . "\n");
    exit(2);
}
if ($problem !== null) {
    fwrite(STDERR, "carbure-secret: " . $problem['message'] . "\n");
    exit(2);
}
if ($value === null) {
    // No key, another key, or not a value encrypted by Carbure: never a partial output
    fwrite(STDERR, "carbure-secret: this value cannot be decrypted (check " . Secret::KEY . ")\n");
    exit(1);
}
echo $value, "\n";

<?php

// Reads settings from .env.
// Fails closed: if anything is missing or unsafe, the program stops with a clear error.
function load_config(string $path): array
{
    if (!is_readable($path)) {
        fail("$path not found. Copy .env.example to .env and fill it in.");
    }

    $config = parse_ini_file($path, false, INI_SCANNER_RAW);
    if ($config === false) {
        fail("$path could not be read. Check the KEY=value format.");
    }

    foreach (['DRIMIFY_BASE_URL', 'DRIMIFY_ID', 'DRIMIFY_SECRET'] as $key) {
        if (empty($config[$key])) {
            fail("$key is missing in $path.");
        }
    }

    if (!str_starts_with($config['DRIMIFY_BASE_URL'], 'https://')) {
        fail("DRIMIFY_BASE_URL must start with https://");
    }

    return $config;
}

// Prints an error (never the secret) and stops the program.
function fail(string $message): never
{
    fwrite(STDERR, "Error: $message\n");
    exit(1);
}

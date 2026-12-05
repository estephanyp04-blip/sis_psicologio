<?php
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

function login_clave_valida(mixed $clave): bool
{
    if (!is_string($clave)) {
        return false;
    }
    return mb_check_encoding($clave, 'UTF-8')
        && mb_strlen($clave, 'UTF-8') >= 8
        && strlen($clave) <= 72
        && strpos($clave, "\0") === false;
}

/**
 * Argon2id es el algoritmo fijado para las claves de esta aplicacion.
 * Los parametros siguen el minimo recomendado por OWASP (19 MiB, 2 pasadas, 1 hilo).
 */
function login_clave_algoritmo(): string
{
    if (!defined('PASSWORD_ARGON2ID') || !in_array('argon2id', password_algos(), true)) {
        throw new RuntimeException('PHP debe tener soporte Argon2id para autenticar y gestionar cuentas.');
    }
    return PASSWORD_ARGON2ID;
}

function login_clave_opciones(): array
{
    return ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1];
}

function login_clave_hash(string $clave): string
{
    return password_hash($clave, login_clave_algoritmo(), login_clave_opciones());
}

function login_clave_necesita_rehash(string $hash): bool
{
    return password_needs_rehash($hash, login_clave_algoritmo(), login_clave_opciones());
}

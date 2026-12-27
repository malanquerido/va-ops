<?php

declare(strict_types=1);

namespace VaAcars;

function field(array $source, string $name): string
{
    return is_string($source[$name] ?? null) ? $source[$name] : '';
}

function opsConfig(): Config
{
    static $config;
    if (!class_exists(Config::class, false)) {
        throw new \RuntimeException('OPS configuration file is missing.');
    }
    return $config ??= Config::load(dirname(__DIR__));
}

function opsCache(): Cache
{
    static $cache;
    return $cache ??= new Cache(opsConfig()->databaseDirectory());
}

function redirect(string $url): never
{
    if (wantsJson()) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['location' => $url], JSON_THROW_ON_ERROR);
        exit;
    }
    header('Location: ' . $url, true, 303);
    exit;
}

function wantsJson(): bool
{
    return ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
}

function respond(array $data): never
{
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

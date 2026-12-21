<?php
/**
 * Lightweight zero-dependency .env loader for SkillShareX backend.
 * Loads key=value pairs from the project root .env file without overriding
 * variables already present in the server environment.
 */

if (!function_exists('loadSkillShareXEnv')) {
    function loadSkillShareXEnv(?string $envFile = null): void
    {
        static $loaded = false;
        if ($loaded) {
            return;
        }
        $loaded = true;

        $path = $envFile ?? dirname(__DIR__) . '/.env';
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            $eqPos = strpos($line, '=');
            if ($eqPos === false) {
                continue;
            }

            $name = trim(substr($line, 0, $eqPos));
            $value = trim(substr($line, $eqPos + 1));

            if ($name === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                continue;
            }

            $len = strlen($value);
            if ($len >= 2) {
                $first = $value[0];
                $last = $value[$len - 1];
                if ($first === '"' && $last === '"') {
                    $value = substr($value, 1, -1);
                    $value = strtr($value, [
                        '\\n' => "\n",
                        '\\r' => "\r",
                        '\\t' => "\t",
                        '\\"' => '"',
                        '\\\\' => '\\',
                    ]);
                } elseif ($first === "'" && $last === "'") {
                    $value = substr($value, 1, -1);
                }
            }

            if (getenv($name) === false && !array_key_exists($name, $_ENV)) {
                putenv("{$name}={$value}");
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }
    }
}

if (!function_exists('env')) {
    function env(string $key, string $default = ''): string
    {
        loadSkillShareXEnv();

        if (array_key_exists($key, $_ENV)) {
            return (string) $_ENV[$key];
        }
        if (array_key_exists($key, $_SERVER)) {
            return (string) $_SERVER[$key];
        }
        $val = getenv($key);
        if ($val !== false) {
            return (string) $val;
        }
        return $default;
    }
}

loadSkillShareXEnv();

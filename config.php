<?php
declare(strict_types=1);

function env_value(string $name, string $default = ''): string
{
    $value = getenv($name);
    return $value === false ? $default : $value;
}

function setting_value(string $name, array $privateConfig, string $default = ''): string
{
    $value = getenv($name);
    if ($value !== false && trim($value) !== '') {
        return trim($value);
    }

    $value = $privateConfig[$name] ?? null;
    return is_string($value) && trim($value) !== '' ? trim($value) : $default;
}

$privateConfigPath = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'site-config.php';
$privateConfig = is_file($privateConfigPath) ? require $privateConfigPath : [];
if (!is_array($privateConfig)) {
    throw new RuntimeException('O ficheiro privado de configuração deve devolver um array.');
}

define('APP_NAME', 'Adriana Iria');
define('APP_URL', rtrim(setting_value('APP_URL', $privateConfig, 'http://localhost:8000'), '/'));
define('APP_TIMEZONE', env_value('APP_TIMEZONE', 'Europe/Lisbon'));
$localAppData = env_value('LOCALAPPDATA');
$defaultDatabaseDirectory = $localAppData !== ''
    ? $localAppData . DIRECTORY_SEPARATOR . 'Adriana Iria'
    : __DIR__ . DIRECTORY_SEPARATOR . 'data';
define('DATABASE_PATH', env_value('DATABASE_PATH', $defaultDatabaseDirectory . DIRECTORY_SEPARATOR . 'app.sqlite'));
define('STRIPE_SECRET_KEY', setting_value('STRIPE_SECRET_KEY', $privateConfig));
define('STRIPE_WEBHOOK_SECRET', setting_value('STRIPE_WEBHOOK_SECRET', $privateConfig));
define('RESET_EMAIL_FROM', setting_value('RESET_EMAIL_FROM', $privateConfig));
define('BOOKING_NOTIFICATION_EMAIL', setting_value('BOOKING_NOTIFICATION_EMAIL', $privateConfig, 'adrianairia@gmail.com'));
define('GOOGLE_SERVICE_ACCOUNT_FILE', env_value('GOOGLE_SERVICE_ACCOUNT_FILE'));
define('GOOGLE_CALENDAR_ID', env_value('GOOGLE_CALENDAR_ID', 'primary'));

date_default_timezone_set(APP_TIMEZONE);

<?php

declare(strict_types=1);

foreach (['http', 'https', 'ftp', 'ftps'] as $wrapper) {
    if (in_array($wrapper, stream_get_wrappers(), true)) {
        stream_wrapper_unregister($wrapper);
    }
}

if (PDO::getAvailableDrivers() !== ['sqlite'] || class_exists('mysqli') || extension_loaded('curl')
    || array_intersect(stream_get_wrappers(), ['http', 'https', 'ftp', 'ftps'])
    || function_exists('curl_exec') || function_exists('stream_socket_client')
    || getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite'
    || getenv('DB_DATABASE') !== ':memory:') {
    fwrite(STDERR, "SQLite-only offline test isolation could not be verified.\n");
    exit(9);
}

$_ENV['DB_URL'] = $_SERVER['DB_URL'] = '';
$_ENV['PHPRC'] = $_SERVER['PHPRC'] = getenv('SD_AUDIT_CHILD_INI');
putenv('PHPRC='.$_ENV['PHPRC']);

if (($argv[1] ?? null) === '--preflight') {
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $database = $app['db'];
    $pdo = $database->connection()->getPdo();
    $schemas = $pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
    if (! $app->environment('testing') || $database->getDefaultConnection() !== 'sqlite'
        || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
        || $database->connection()->getDatabaseName() !== ':memory:'
        || $schemas !== [['seq' => 0, 'name' => 'main', 'file' => '']]
        || array_keys($database->getConnections()) !== ['sqlite']
        || storage_path() !== getenv('LARAVEL_STORAGE_PATH')) {
        fwrite(STDERR, "Effective Laravel test configuration could not be verified.\n");
        exit(10);
    }

    echo 'APP_ENV=testing; PDO=SQLite; database=:memory:; network=blocked; storage=isolated', PHP_EOL;
    exit(0);
}

$directory = getenv('SD_AUDIT_RUN');
$arguments = [
    '--do-not-cache-result', '--colors=never', '--compact',
    '--log-junit', $directory.'/junit.xml',
    '--log-events-text', $directory.'/events.log',
];
if (getenv('SD_AUDIT_MODE') === 'Aleatoire') {
    $arguments[] = '--order-by=random';
    $arguments[] = '--random-order-seed='.(int) getenv('SD_AUDIT_SEED');
}
$selection = json_decode(getenv('SD_AUDIT_TESTS') ?: '[]', true, flags: JSON_THROW_ON_ERROR);
$filter = getenv('SD_AUDIT_FILTER');
if ($selection !== [] && is_string($filter) && $filter !== '') {
    $arguments[] = '--filter='.$filter;
}
foreach ($selection as $test) {
    if (! is_string($test) || ! preg_match('~\Atests/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+Test\.php\z~', $test)
        || ! is_file($test)) {
        fwrite(STDERR, "Invalid test selection.\n");
        exit(11);
    }
    $arguments[] = $test;
}
$_SERVER['argv'] = $argv = ['vendor/bin/pest', ...$arguments];
$_SERVER['argc'] = $argc = count($argv);
register_shutdown_function(static function () use ($directory): void {
    file_put_contents($directory.'/memory.txt', (string) memory_get_peak_usage(true));
});
require 'vendor/bin/pest';

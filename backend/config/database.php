<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

$reportingSqlServerOptions = [];
if (extension_loaded('pdo_sqlsrv') && defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
    $reportingSqlServerOptions[constant('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')] =
        (int) env('REPORTING_DB_QUERY_TIMEOUT', 5);
}

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

        'reporting' => [
            'driver' => 'sqlsrv',
            'url' => null,
            'host' => env('REPORTING_DB_HOST', 'sqlserver'),
            'port' => env('REPORTING_DB_PORT', '1433'),
            'database' => env('REPORTING_DB_DATABASE', 'ltidemo_reporting'),
            'username' => env('REPORTING_DB_USERNAME', 'ltidemo_reporting_reader'),
            'password' => env('REPORTING_DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'encrypt' => env('REPORTING_DB_ENCRYPT', 'yes'),
            'trust_server_certificate' => env('REPORTING_DB_TRUST_SERVER_CERTIFICATE', 'true'),
            'login_timeout' => (int) env('REPORTING_DB_LOGIN_TIMEOUT', 3),
            'options' => $reportingSqlServerOptions,
        ],

        'reporting_writer' => [
            'driver' => 'sqlsrv',
            'url' => null,
            'host' => env('REPORTING_DB_HOST', 'sqlserver'),
            'port' => env('REPORTING_DB_PORT', '1433'),
            'database' => env('REPORTING_DB_DATABASE', 'ltidemo_reporting'),
            'username' => env('REPORTING_WRITER_DB_USERNAME', 'ltidemo_reporting_writer'),
            'password' => env('REPORTING_WRITER_DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'encrypt' => env('REPORTING_DB_ENCRYPT', 'yes'),
            'trust_server_certificate' => env('REPORTING_DB_TRUST_SERVER_CERTIFICATE', 'true'),
            'login_timeout' => (int) env('REPORTING_DB_LOGIN_TIMEOUT', 3),
            'options' => $reportingSqlServerOptions,
        ],

        'reporting_admin' => [
            'driver' => 'sqlsrv',
            'url' => null,
            'host' => env('REPORTING_DB_HOST', 'sqlserver'),
            'port' => env('REPORTING_DB_PORT', '1433'),
            'database' => env('REPORTING_DB_DATABASE', 'ltidemo_reporting'),
            'username' => env('REPORTING_ADMIN_DB_USERNAME', 'ltidemo_reporting_admin'),
            'password' => env('REPORTING_ADMIN_DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'encrypt' => env('REPORTING_DB_ENCRYPT', 'yes'),
            'trust_server_certificate' => env('REPORTING_DB_TRUST_SERVER_CERTIFICATE', 'true'),
            'login_timeout' => (int) env('REPORTING_DB_LOGIN_TIMEOUT', 3),
            'options' => $reportingSqlServerOptions,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        'reporting_cache' => [
            'url' => null,
            'host' => env('REPORTING_CACHE_REDIS_HOST', '127.0.0.1'),
            'username' => env('REPORTING_CACHE_REDIS_USERNAME'),
            'password' => env('REPORTING_CACHE_REDIS_PASSWORD'),
            'port' => env('REPORTING_CACHE_REDIS_PORT', '6379'),
            'database' => env('REPORTING_CACHE_REDIS_DB', '0'),
            'timeout' => max(0.05, min(1.0, (float) env('REPORTING_CACHE_CONNECT_TIMEOUT_SECONDS', 0.25))),
            'read_timeout' => max(0.05, min(1.0, (float) env('REPORTING_CACHE_READ_TIMEOUT_SECONDS', 0.25))),
            'max_retries' => (int) env('REPORTING_CACHE_MAX_RETRIES', 0),
            'persistent' => false,
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];

<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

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

    // Default to SQLite ONLY for local dev (no DB host configured). If a
    // DB host is present (HostForge injects the managed PostgreSQL host/user/
    // pass/db but is not guaranteed to set DB_CONNECTION), resolve to pgsql.
    // Otherwise a missing DB_CONNECTION silently routes all writes to an
    // in-container database.sqlite that is recreated empty on every redeploy.
    'default' => env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite'),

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
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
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
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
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

        // Microservice/bounded-context DB connections.
        // Defaults point to the primary DB so nothing changes until envs are set.
        // Move a domain only when it owns its tables and has no cross-DB FK/transaction needs.
        'pgsql_reporting' => [
            'driver' => 'pgsql',
            'read' => [
                'host' => [env('REPORTING_DB_READ_HOST', env('REPORTING_DB_HOST', env('DB_HOST', '127.0.0.1')))],
            ],
            'write' => [
                'host' => [env('REPORTING_DB_HOST', env('DB_HOST', '127.0.0.1'))],
            ],
            'sticky' => true,
            'url' => env('REPORTING_DB_URL', env('DB_URL')),
            'port' => env('REPORTING_DB_PORT', env('DB_PORT', '5432')),
            'database' => env('REPORTING_DB_DATABASE', env('DB_DATABASE', 'laravel')),
            'username' => env('REPORTING_DB_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env('REPORTING_DB_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('REPORTING_DB_SSLMODE', env('DB_SSLMODE', 'prefer')),
        ],

        'pgsql_budget' => [
            'driver' => 'pgsql',
            'url' => env('BUDGET_DB_URL', env('DB_URL')),
            'host' => env('BUDGET_DB_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('BUDGET_DB_PORT', env('DB_PORT', '5432')),
            'database' => env('BUDGET_DB_DATABASE', env('DB_DATABASE', 'laravel')),
            'username' => env('BUDGET_DB_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env('BUDGET_DB_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('BUDGET_DB_SSLMODE', env('DB_SSLMODE', 'prefer')),
        ],

        'pgsql_security' => [
            'driver' => 'pgsql',
            'url' => env('SECURITY_DB_URL', env('DB_URL')),
            'host' => env('SECURITY_DB_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('SECURITY_DB_PORT', env('DB_PORT', '5432')),
            'database' => env('SECURITY_DB_DATABASE', env('DB_DATABASE', 'laravel')),
            'username' => env('SECURITY_DB_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env('SECURITY_DB_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('SECURITY_DB_SSLMODE', env('DB_SSLMODE', 'prefer')),
        ],

        'pgsql_finance' => [
            'driver' => 'pgsql',
            'url' => env('FINANCE_DB_URL', env('DB_URL')),
            'host' => env('FINANCE_DB_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('FINANCE_DB_PORT', env('DB_PORT', '5432')),
            'database' => env('FINANCE_DB_DATABASE', env('DB_DATABASE', 'laravel')),
            'username' => env('FINANCE_DB_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env('FINANCE_DB_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('FINANCE_DB_SSLMODE', env('DB_SSLMODE', 'prefer')),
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
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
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

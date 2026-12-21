<?php

return [
    // Physical split: financial_db, forecasting_db, ai_service_db.
    // Defaults keep everything on the primary DB until HostForge envs are set.
    'default' => env('DB_DOMAIN_DEFAULT', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),
    'financial' => env('DB_DOMAIN_FINANCIAL', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),
    'forecasting' => env('DB_DOMAIN_FORECASTING', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),
    'ai' => env('DB_DOMAIN_AI', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),

    // Compatibility aliases.
    'finance' => env('DB_DOMAIN_FINANCIAL', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),
    'security' => env('DB_DOMAIN_FINANCIAL', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),
    'budget' => env('DB_DOMAIN_FINANCIAL', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),
    'reporting' => env('DB_DOMAIN_FINANCIAL', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),
];

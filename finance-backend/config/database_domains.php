<?php

return [
    // Bounded-context connection mapping.
    // Keep defaults on the primary DB until a domain is extracted to its own DB/service.
    // When extracting, set the env to a dedicated connection name (e.g. pgsql_budget)
    // and move only that domain's tables/data.
    'default' => env('DB_DOMAIN_DEFAULT', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),
    'finance' => env('DB_DOMAIN_FINANCE', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),
    'security' => env('DB_DOMAIN_SECURITY', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),
    'reporting' => env('DB_DOMAIN_REPORTING', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite')),
    'budget' => env('DB_DOMAIN_BUDGET', env('DB_DOMAIN_FINANCE', env('DB_CONNECTION', env('DB_HOST') ? 'pgsql' : 'sqlite'))),
];

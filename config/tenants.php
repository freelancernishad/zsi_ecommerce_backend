<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Tenant Domains & Database Mapping
    |--------------------------------------------------------------------------
    |
    | Maps incoming domain hostnames (or X-Tenant-Domain headers) to target
    | database names configured in environment variables or default names.
    |
    */

    'domains' => [
        // GoldenMark Store
        'goldenmarkstore.com'        => env('DB_DATABASE_GOLDENMARK', 'mustgyyu_zsi_ecommerce_db'),
        'www.goldenmarkstore.com'    => env('DB_DATABASE_GOLDENMARK', 'mustgyyu_zsi_ecommerce_db'),
        'admin.goldenmarkstore.com'    => env('DB_DATABASE_GOLDENMARK', 'mustgyyu_zsi_ecommerce_db'),

        // Bismillah Fashion USA
        'bismillahfashionusa.com'    => env('DB_DATABASE_BISMILLAH', 'mustgyyu_bismillahfashionusa_db'),
        'www.bismillahfashionusa.com'=> env('DB_DATABASE_BISMILLAH', 'mustgyyu_bismillahfashionusa_db'),
        'admin.bismillahfashionusa.com'=> env('DB_DATABASE_BISMILLAH', 'mustgyyu_bismillahfashionusa_db'),


        // ebsdeals.com
        'ebsdeals.com'    => env('DB_DATABASE_EBSDEALS', 'mustgyyu_ebsdeals'),
        'www.ebsdeals.com'=> env('DB_DATABASE_EBSDEALS', 'mustgyyu_ebsdeals'),
        'admin.ebsdeals.com'=> env('DB_DATABASE_EBSDEALS', 'mustgyyu_ebsdeals'),



        // cheaperbro.com
        'cheaperbro.com'    => env('DB_DATABASE_CHEAPERBRO', 'mustgyyu_cheaperbro'),
        'www.cheaperbro.com'=> env('DB_DATABASE_CHEAPERBRO', 'mustgyyu_cheaperbro'),
        'admin.cheaperbro.com'=> env('DB_DATABASE_CHEAPERBRO', 'mustgyyu_cheaperbro'),



        // everythingpet.org
        'everythingpet.org'    => env('DB_DATABASE_EVERYTHINGPET', 'mustgyyu_everythingpet'),
        'www.everythingpet.org'=> env('DB_DATABASE_EVERYTHINGPET', 'mustgyyu_everythingpet'),
        'admin.everythingpet.org'=> env('DB_DATABASE_EVERYTHINGPET', 'mustgyyu_everythingpet'),


        
        // vercel and local
        'goldenmarkstorecom.vercel.app'    => env('DB_DATABASE_GOLDENMARK', 'mustgyyu_zsi_ecommerce_db'),
        'www.goldenmarkstorecom.vercel.app' => env('DB_DATABASE_GOLDENMARK', 'mustgyyu_zsi_ecommerce_db'),
        'ecommerce-admin-zsi.vercel.app' => env('DB_DATABASE_GOLDENMARK', 'mustgyyu_zsi_ecommerce_db'),
        'localhost:3000' => env('DB_DATABASE', 'goldenmarkstore_db'),
        'localhost:3001' => env('DB_DATABASE', 'goldenmarkstore_db'),
        'localhost'      => env('DB_DATABASE', 'goldenmarkstore_db'),
        '127.0.0.1:3000' => env('DB_DATABASE', 'goldenmarkstore_db'),
        '127.0.0.1:3001' => env('DB_DATABASE', 'goldenmarkstore_db'),
        '127.0.0.1'      => env('DB_DATABASE', 'goldenmarkstore_db'),

        // Local development hostnames
        'goldenmark.test'            => env('DB_DATABASE_GOLDENMARK', 'goldenmarkstore_db'),
        'bismillah.test'             => env('DB_DATABASE_BISMILLAH', 'bismillahfashionusa_db'),
        'everythingpet.test'         => env('DB_DATABASE_EVERYTHINGPET', 'mustgyyu_everythingpet'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Auth Cookie Domain per API Host
    |--------------------------------------------------------------------------
    |
    | Each store has its own api.* subdomain pointing at this same backend.
    | The auth cookie must be scoped to that store's parent domain so the
    | admin/storefront subdomains can see it. A browser rejects a cookie
    | whose Domain does not suffix-match the response host, so this must
    | be resolved per request host — never from the Origin header and
    | never one global value for all tenants.
    |
    */
    'cookie_domains' => [
        'api.goldenmarkstore.com'     => '.goldenmarkstore.com',
        'api.bismillahfashionusa.com' => '.bismillahfashionusa.com',
        'api.ebsdeals.com'            => '.ebsdeals.com',
        'api.cheaperbro.com'          => '.cheaperbro.com',
        'api.everythingpet.org'       => '.everythingpet.org',
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Fallback Database
    |--------------------------------------------------------------------------
    */
    'fallback' => env('DB_DATABASE', 'goldenmarkstore_db'),
];

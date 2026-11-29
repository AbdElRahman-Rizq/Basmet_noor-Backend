<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Provisional feature flags
    |--------------------------------------------------------------------------
    |
    | These flags only exist to unblock development before a client decision
    | is made. They must default to safe values outside local/testing.
    |
    */

    // D-058 / P-32: temporary email+password staff login. Enabled in
    // local/testing by default; production must opt in explicitly.
    //
    // `env('APP_ENV')` is used instead of `app()->environment()` because
    // config files are evaluated before the container's `env` binding exists.
    'provisional_login_enabled' => env(
        'PROVISIONAL_LOGIN_ENABLED',
        in_array(env('APP_ENV', 'production'), ['local', 'testing'], true),
    ),

];

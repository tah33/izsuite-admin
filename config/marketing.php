<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Campaign e-mails a minute (Doc 21 section 21.18, Phase C4a)
    |--------------------------------------------------------------------------
    |
    | izSuite's own rate limit: how many campaign e-mails one business's
    | campaigns hand the mail service in a minute, 50 at a time. Kept below
    | what the mail service accepts, so a large campaign does not crowd out
    | everyone else's e-mail.
    |
    */

    'per_minute' => (int) env('MARKETING_PER_MINUTE', 300),

];

<?php

declare(strict_types=1);

return [

    // How long audit rows stay in the database. The archive keeps them
    // for as long as its storage policy says; this only bounds the table.
    'retention_days' => (int) env('AUDIT_RETENTION_DAYS', 730),

];

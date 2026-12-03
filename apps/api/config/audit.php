<?php

declare(strict_types=1);

return [

    // How long audit rows stay in the database. The archive keeps them
    // for as long as its storage policy says; this only bounds the table.
    'retention_days' => (int) env('AUDIT_RETENTION_DAYS', 730),

    // After this many days an entry's IP address and the email, phone and
    // name in its details are removed; the entry itself stays (audit
    // NF-051). Never under 30 - the database refuses a shorter period.
    'personal_data_days' => (int) env('AUDIT_PERSONAL_DATA_DAYS', 90),

];

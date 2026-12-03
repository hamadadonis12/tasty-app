<?php

return [

    /*
     * How realtime events are pushed, on top of the durable feed every client
     * can poll.
     *
     *   redis   publish to Redis pub/sub. Nothing in this repository listens,
     *           so in practice clients poll. The default, because it needs no
     *           extra service.
     *   reverb  push over WebSockets through Laravel Reverb. Run the reverb
     *           service and set BROADCAST_CONNECTION=reverb with its keys.
     */
    'transport' => env('REALTIME_TRANSPORT', 'redis'),

    /*
     * How old an event must be before the polling cursor moves past it
     * (audit G-140). A transaction that is still writing can commit an event
     * with a lower id than one already read; newer events are delivered but
     * read again until they are this old. Longer than any transaction that
     * writes events; the app drops the repeats.
     */
    /*
     * The socket's public address, when it is not the API's own host
     * (audit G-20). Left empty, clients open wss://<api host>/app/<key>,
     * which is what deploy/Caddyfile serves.
     */
    'public_socket_url' => env('REALTIME_PUBLIC_SOCKET_URL', ''),

    'poll_settle_seconds' => (int) env('REALTIME_POLL_SETTLE_SECONDS', 30),

];

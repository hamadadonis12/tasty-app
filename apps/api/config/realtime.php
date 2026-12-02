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

];

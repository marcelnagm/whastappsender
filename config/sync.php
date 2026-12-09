<?php

return [
    // Contacts per queue job when synchronising with WhatsApp. Each block is a short job, so any number of contacts can be
    // synchronised: the blocks run in parallel on the `default` workers (see QUEUE_DEFAULT_WORKERS) and none gets near a timeout.
    'contacts_chunk' => max(50, (int) env('SYNC_CONTACTS_CHUNK', 300)),
];

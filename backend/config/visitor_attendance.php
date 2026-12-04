<?php

return [
    // A verified provider adapter and separate activation approval are also required.
    'enabled' => (bool) env('VISITOR_QR_CHECKIN_ENABLED', false),
];

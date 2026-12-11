<?php
return [
    'enabled' => (bool) env('VISITOR_TICKETS_ENABLED', false),
    'gate_enabled' => (bool) env('VISITOR_FIRST_PARTY_GATE_ENABLED', false),
];

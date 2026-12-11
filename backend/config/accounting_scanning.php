<?php
return [
 'enabled'=>env('ACCOUNTING_EVIDENCE_ENABLED',false),
 'scanner_verified'=>env('ACCOUNTING_SCANNER_VERIFIED',false),
 'host'=>env('ACCOUNTING_SCANNER_HOST'), 'port'=>(int)env('ACCOUNTING_SCANNER_PORT',0),
 'tls'=>true, 'cafile'=>env('ACCOUNTING_SCANNER_CA'),
 'client_certificate'=>env('ACCOUNTING_SCANNER_CLIENT_CERT'), 'client_key'=>env('ACCOUNTING_SCANNER_CLIENT_KEY'),
];

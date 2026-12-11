<?php
return [
 'workflow_enabled'=>env('ACCOUNTING_ETA_WORKFLOW_ENABLED',false),
 'signing_ca'=>env('ACCOUNTING_ETA_SIGNING_CA'),
 'environment'=>env('ACCOUNTING_ETA_ENVIRONMENT','preproduction'),
 'invoice'=>['enabled'=>env('ACCOUNTING_ETA_INVOICE_ENABLED',false),'issuer_verified'=>env('ACCOUNTING_ETA_ISSUER_VERIFIED',false),'client_id'=>env('ACCOUNTING_ETA_CLIENT_ID'),'client_secret'=>env('ACCOUNTING_ETA_CLIENT_SECRET')],
 'receipt'=>['enabled'=>env('ACCOUNTING_ETA_RECEIPT_ENABLED',false),'pos_verified'=>env('ACCOUNTING_ETA_POS_VERIFIED',false),'client_id'=>env('ACCOUNTING_ETA_POS_CLIENT_ID'),'client_secret'=>env('ACCOUNTING_ETA_POS_CLIENT_SECRET'),'serial'=>env('ACCOUNTING_ETA_POS_SERIAL'),'os_version'=>env('ACCOUNTING_ETA_POS_OS'),'model'=>env('ACCOUNTING_ETA_POS_MODEL'),'preshared_key'=>env('ACCOUNTING_ETA_POS_PRESHARED_KEY')],
];

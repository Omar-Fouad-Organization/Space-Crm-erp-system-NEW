<?php

// Child process used only by InvoiceReferenceConcurrencyTest, never by a web route.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || config('database.default') !== 'mysql'
    || config('database.connections.mysql.database') !== 'space_crm_test'
    || config('database.connections.mysql.host') !== '127.0.0.1') {
    fwrite(STDERR, 'Refusing non-local test database.'); exit(2);
}
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$barrier = stream_socket_client($input['barrier'], $errorCode, $errorText, 10);
if (!$barrier) exit(3);
fwrite($barrier, "ready\n");
if (trim(fgets($barrier)) !== 'go') exit(4);
fclose($barrier);
echo app(App\Services\CrmService::class)->save('invoices', [
    'deal_id' => $input['deal_id'],
    'due_date' => '2027-01-01',
    'request_key' => $input['request_key'],
], App\Models\User::findOrFail($input['user_id']))['name'];

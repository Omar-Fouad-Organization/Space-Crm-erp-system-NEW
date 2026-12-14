<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\B2BFixture;
use Tests\Support\IsolatedAccountingMigrations;
use Tests\TestCase;

class InvoiceReferenceConcurrencyTest extends TestCase
{
    use IsolatedAccountingMigrations;

    public function test_concurrent_retries_share_one_reference_and_separate_creates_get_distinct_numbers(): void
    {
        $f = B2BFixture::create();
        $deal = DB::table('deals')->where('exhibition_id', $f['event'])->value('id');
        $key = (string) Str::uuid();
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $address = 'tcp://'.stream_socket_get_name($server, false);
        $db = config('database.connections.mysql');
        $environment = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '',
            'DB_HOST' => $db['host'], 'DB_PORT' => (string) $db['port'], 'DB_DATABASE' => 'space_crm_test',
            'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => $db['password'], 'CACHE_STORE' => 'array',
            'GRANULAR_AUTHORIZATION_ENABLED' => 'true'];
        $workers = []; $connections = [];
        try {
            foreach ([$key, $key, (string) Str::uuid()] as $requestKey) {
                $worker = new Process([PHP_BINARY, base_path('tests/Support/create-invoice.php')], base_path(), $environment);
                $worker->setInput(json_encode(['barrier' => $address, 'user_id' => $f['user']->id, 'deal_id' => $deal, 'request_key' => $requestKey]));
                $worker->setTimeout(30); $worker->start(); $workers[] = $worker;
            }
            foreach ($workers as $worker) {
                $connection = stream_socket_accept($server, 15);
                $this->assertNotFalse($connection, 'Invoice workers must reach the barrier.');
                stream_set_timeout($connection, 10);
                $this->assertSame("ready\n", fgets($connection));
                $connections[] = $connection;
            }
            foreach ($connections as $connection) fwrite($connection, "go\n");
            $results = [];
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
                $results[] = trim($worker->getOutput());
            }
            $this->assertSame($results[0], $results[1]);
            $this->assertNotSame($results[0], $results[2]);
            foreach ($results as $name) $this->assertMatchesRegularExpression('/^INV-\d{4}-\d{6,}$/', $name);
            $this->assertDatabaseCount('invoices', 2);
            $this->assertEqualsCanonicalizing(array_unique($results), DB::table('invoices')->pluck('name')->all());
        } finally {
            foreach ($connections as $connection) fclose($connection);
            fclose($server);
            foreach ($workers as $worker) if ($worker->isRunning()) $worker->stop();
        }
    }
}

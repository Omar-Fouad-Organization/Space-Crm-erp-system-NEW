<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\ReadinessDocumentFixture as Fixture;
use Tests\TestCase;

class ReadinessDocumentConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        // This test's committed fixtures are exclusively in the guarded disposable database.
        if (DB::selectOne('SELECT DATABASE() AS name')->name === 'space_crm_test') {
            DB::table('readiness_document_submissions')->delete();
        }
        parent::tearDown();
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
    }

    public static function retries(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('retries')]
    public function test_independent_simultaneous_submissions_commit_one_evidence_revision(bool $sameCommand): void
    {
        $fixture = Fixture::create();
        $evidence = Fixture::evidence($fixture);
        $command = Fixture::command($fixture, $evidence);
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $address = 'tcp://'.stream_socket_get_name($server, false);
        $database = config('database.connections.mysql');
        $environment = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1',
            'DB_PORT' => (string) $database['port'], 'DB_DATABASE' => 'space_crm_test', 'DB_URL' => '',
            'DB_USERNAME' => $database['username'], 'DB_PASSWORD' => $database['password'], 'CACHE_STORE' => 'array'];
        $workers = [];
        $connections = [];
        try {
            for ($index = 0; $index < 2; $index++) {
                $request = $command;
                if (!$sameCommand && $index === 1) {
                    $request['command_id'] = (string) Str::uuid();
                }
                $worker = new Process([PHP_BINARY, base_path('tests/Support/readiness-document-worker.php')], base_path(), $environment);
                $worker->setInput(json_encode(['barrier' => $address, 'files' => [$evidence['file_id'] => $evidence], 'command' => $request]));
                $worker->setTimeout(45);
                $worker->start();
                $workers[] = $worker;
            }
            foreach ($workers as $worker) {
                $connection = stream_socket_accept($server, 20);
                $this->assertNotFalse($connection);
                stream_set_timeout($connection, 10);
                $this->assertSame("ready\n", fgets($connection));
                $connections[] = $connection;
            }
            foreach ($connections as $connection) {
                fwrite($connection, "go\n");
            }
            $results = [];
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            $statuses = array_column($results, 'status');
            sort($statuses);
            $this->assertSame($sameCommand ? [200, 200] : [200, 409], $statuses);
            if ($sameCommand) {
                $this->assertSame($results[0]['receipt'], $results[1]['receipt']);
            }
            $this->assertDatabaseCount('readiness_results', 1);
            $this->assertDatabaseCount('readiness_document_submissions', 1);
            $this->assertDatabaseCount('readiness_history', 1);
            $this->assertDatabaseCount('portal_commands', 1);
        } finally {
            foreach ($connections as $connection) {
                fclose($connection);
            }
            fclose($server);
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
        }
    }
}

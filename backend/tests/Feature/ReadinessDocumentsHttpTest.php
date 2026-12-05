<?php

namespace Tests\Feature;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\ReadinessDocumentFixture as Fixture;
use Tests\Support\ReadinessTestProcess;
use Tests\TestCase;

/** Real paired HTTP/session/signature/queue test; scanner is explicitly a TLS protocol double. */
class ReadinessDocumentsHttpTest extends TestCase
{
    use DatabaseMigrations;

    private array $processes = [];
    private array $media = [];
    private ?string $identity = null;

    private function progress(string $phase): void
    {
        file_put_contents(storage_path('p13-http-progress.json'), json_encode(['phase' => $phase, 'time' => gmdate('c')]));
    }

    protected function tearDown(): void
    {
        $this->progress('teardown-started');
        foreach (array_reverse($this->processes) as $process) {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
        if ($this->identity && config('database.connections.readiness_website')) {
            $web = DB::connection('readiness_website');
            $web->table('portal_scan_events')->whereIn('file_id', $this->media)->delete();
            $web->table('portal_media')->where('identity_id', $this->identity)->delete();
            $web->table('portal_outbox')->where('identity_id', $this->identity)->delete();
            $web->table('portal_devices')->where('identity_id', $this->identity)->delete();
            $web->table('portal_users')->where('id', $this->identity)->delete();
            DB::disconnect('readiness_website');
        }
        DB::table('readiness_document_submissions')->delete();
        parent::tearDown();
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
    }

    private function port(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        return $port;
    }

    private function process(array $command, string $directory, array $environment): ReadinessTestProcess
    {
        $process = new ReadinessTestProcess($command, $directory, $environment);
        $this->processes[] = $process;
        return $process;
    }

    private function server(string $directory, array $environment, int $port): void
    {
        $process = $this->process([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $directory.'/public',
            $directory.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'], $directory.'/public', $environment);
        $deadline = microtime(true) + 15;
        do {
            $socket = @stream_socket_client('tcp://127.0.0.1:'.$port, $code, $message, 0.2);
            if ($socket) {
                fclose($socket);
                return;
            }
            usleep(50000);
        } while ($process->isRunning() && microtime(true) < $deadline);
        $this->fail('Isolated HTTP server did not start: '.$process->getErrorOutput());
    }

    private function request(Client $client, string $method, string $path, array $options = [], int $expected = 200): array
    {
        $response = $client->request($method, $path, ['http_errors' => false, 'timeout' => 15] + $options);
        $body = (string) $response->getBody();
        $this->assertSame($expected, $response->getStatusCode(), $method.' '.$path.' '.substr($body, 0, 600));
        return json_decode($body, true) ?? ['raw' => $body];
    }

    public function test_actual_private_upload_scan_signed_submission_review_replacement_and_download(): void
    {
        $website = getenv('P13_WEBSITE_BACKEND') ?: dirname(base_path()).'/web';
        $this->assertFileExists($website.'/artisan', 'Pair the exact reviewed website checkout; no mocked gateway substitute.');
        $f = Fixture::create();
        DB::table('settings')->insert(['id' => 1, 'company_name' => 'SYNTHETIC HTTP workspace',
            'currency' => 'EGP', 'created_at' => now(), 'updated_at' => now()]);
        $password = 'SyntheticHttpDocument!2026';
        $f['user']->forceFill(['password' => Hash::make($password)])->save();
        $this->identity = $f['member']->identity_id;
        $parsed = is_file($website.'/.env.testing') ? \Dotenv\Dotenv::parse(file_get_contents($website.'/.env.testing')) : [];
        $websiteKey = $parsed['APP_KEY'] ?? config('app.key');
        $this->assertSame(32, strlen((string) base64_decode(substr($websiteKey, 7), true)), 'Use a valid disposable companion encryption key.');
        $this->assertNotSame(config('app.key'), $websiteKey, 'The paired test must preserve independent application keys.');
        $database = config('database.connections.mysql');
        $websiteDatabase = array_replace($database, ['database' => 'green_life_expo_test',
            'username' => $parsed['DB_USERNAME'] ?? $database['username'], 'password' => $parsed['DB_PASSWORD'] ?? $database['password']]);
        $this->assertSame('127.0.0.1', $websiteDatabase['host']);
        config(['database.connections.readiness_website' => $websiteDatabase]);
        $web = DB::connection('readiness_website');
        $this->assertSame('green_life_expo_test', $web->selectOne('SELECT DATABASE() AS name')->name);
        $this->progress('database-boundaries-verified');
        $erpPort = $this->port();
        $portalPort = $this->port();
        $mediaPort = $this->port();
        $scanPort = $this->port();
        $directory = sys_get_temp_dir().'/readiness-http-'.Str::uuid();
        mkdir($directory, 0700, true);
        $configuration = $directory.'/openssl.cnf';
        file_put_contents($configuration, "[req]\ndistinguished_name=dn\nx509_extensions=v3_req\n[dn]\n[v3_req]\nsubjectAltName=DNS:localhost,IP:127.0.0.1\nbasicConstraints=critical,CA:TRUE\nkeyUsage=digitalSignature,keyEncipherment,keyCertSign\nextendedKeyUsage=serverAuth\n");
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $configuration]);
        $this->assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => 'localhost'], $key, ['config' => $configuration, 'digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($csr, null, $key, 1, ['config' => $configuration, 'x509_extensions' => 'v3_req']);
        openssl_x509_export($certificate, $certificatePem);
        openssl_pkey_export($key, $keyPem, null, ['config' => $configuration]);
        file_put_contents($directory.'/certificate.pem', $certificatePem);
        file_put_contents($directory.'/private.pem', $keyPem);
        $this->progress('ephemeral-test-certificate-created');
        $realScannerFile = storage_path('p13-real-scanner.json');
        $realScanner = is_file($realScannerFile) ? json_decode(file_get_contents($realScannerFile), true, flags: JSON_THROW_ON_ERROR) : null;
        if ($realScanner) {
            $this->assertSame('127.0.0.1', $realScanner['host']);
            $this->assertGreaterThan(1024, $realScanner['port']);
            $this->assertLessThanOrEqual(65535, $realScanner['port']);
            foreach (['ca', 'certificate', 'key'] as $path) {
                $this->assertFileExists($realScanner[$path]);
            }
            $scanPort = $realScanner['port'];
            $this->progress('real-engine-through-private-loopback-tunnel');
        } else {
            $ready = $directory.'/ready';
            $scanner = $this->process([PHP_BINARY, base_path('tests/Support/readiness-scanner-double.php'), $directory.'/certificate.pem', $directory.'/private.pem', (string) $scanPort, $ready], base_path(), []);
            $deadline = microtime(true) + 10;
            while (!is_file($ready) && $scanner->isRunning() && microtime(true) < $deadline) {
                clearstatcache(true, $ready);
                usleep(50000);
            }
            $this->assertFileExists($ready, 'The isolated TLS protocol double must start within ten seconds.');
            $this->progress('tls-protocol-double-ready');
        }
        $baseEnvironment = ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '',
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $database['port'], 'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'file', 'SESSION_SECURE_COOKIE' => 'false', 'MAIL_MAILER' => 'array', 'BCRYPT_ROUNDS' => '4',
            'READINESS_DOCUMENTS_ENABLED' => 'true', 'PARTICIPANT_PORTAL_SERVICE_KEY' => str_repeat('p', 40),
            'PARTICIPANT_PORTAL_MEDIA_KEY' => str_repeat('m', 40)];
        $websiteEnvironment = $baseEnvironment + ['APP_KEY' => $websiteKey,
            'APP_URL' => 'http://127.0.0.1:'.$portalPort, 'DB_DATABASE' => 'green_life_expo_test',
            'DB_USERNAME' => $websiteDatabase['username'], 'DB_PASSWORD' => $websiteDatabase['password'],
            'PARTICIPANT_PORTAL_ENABLED' => 'true', 'PARTICIPANT_PORTAL_ERP_URL' => 'http://127.0.0.1:'.$erpPort,
            'PARTICIPANT_EVIDENCE_SCANNING_ENABLED' => 'true', 'PARTICIPANT_EVIDENCE_SCANNER_VERIFIED' => 'true',
            'PARTICIPANT_EVIDENCE_SCANNING_SANDBOX' => 'true', 'PARTICIPANT_EVIDENCE_SCANNER_HOST' => '127.0.0.1',
            'PARTICIPANT_EVIDENCE_SCANNER_PORT' => (string) $scanPort, 'PARTICIPANT_EVIDENCE_SCANNER_CA_FILE' => $directory.'/certificate.pem',
            'QUEUE_CONNECTION' => 'database'];
        if ($realScanner) {
            $websiteEnvironment = array_replace($websiteEnvironment, [
                'PARTICIPANT_EVIDENCE_SCANNER_CA_FILE' => $realScanner['ca'],
                'PARTICIPANT_EVIDENCE_SCANNER_CLIENT_CERT' => $realScanner['certificate'],
                'PARTICIPANT_EVIDENCE_SCANNER_CLIENT_KEY' => $realScanner['key'],
            ]);
        }
        $migrate = new Process([PHP_BINARY, 'artisan', 'migrate', '--force', '--no-interaction'], $website, $websiteEnvironment);
        $migrate->setTimeout(90);
        $this->assertSame(0, $migrate->run(), 'Only the verified disposable website database may be migrated.');
        $this->progress('website-schema-ready');
        $email = 'http-'.Str::uuid().'@example.test';
        $web->table('portal_users')->insert(['id' => $this->identity, 'name' => 'SYNTHETIC HTTP document owner',
            'email' => $email, 'password' => Hash::make($password), 'active' => true, 'email_verified_at' => now(), 'auth_version' => 1]);
        $erpEnvironment = $baseEnvironment + ['APP_KEY' => config('app.key'), 'APP_URL' => 'http://127.0.0.1:'.$erpPort,
            'DB_DATABASE' => 'space_crm_test', 'DB_USERNAME' => $database['username'], 'DB_PASSWORD' => $database['password'],
            'PARTICIPANT_PORTAL_API_ENABLED' => 'true', 'PARTICIPANT_PORTAL_WEBSITE_URL' => 'http://127.0.0.1:'.$mediaPort,
            'EXHIBITOR_READINESS_ENABLED' => 'true', 'B2B_ENABLED' => 'true', 'GRANULAR_AUTHORIZATION_ENABLED' => 'true',
            'SESSION_COOKIE' => 'space_readiness_http', 'QUEUE_CONNECTION' => 'sync'];
        $this->server(base_path(), $erpEnvironment, $erpPort);
        $this->progress('erp-http-ready');
        $this->server($website, $websiteEnvironment, $portalPort);
        $this->progress('portal-http-ready');
        $this->server($website, $websiteEnvironment, $mediaPort);
        $this->progress('media-http-ready');
        $portal = new Client(['base_uri' => 'http://127.0.0.1:'.$portalPort, 'cookies' => new CookieJar(), 'headers' => ['Accept' => 'application/json']]);
        $staff = new Client(['base_uri' => 'http://127.0.0.1:'.$erpPort, 'cookies' => new CookieJar(), 'headers' => ['Accept' => 'application/json']]);
        $token = $this->request($portal, 'GET', '/api/portal/csrf')['token'];
        $this->progress('portal-csrf-ready');
        $this->request($portal, 'POST', '/api/portal/login', ['headers' => ['X-CSRF-TOKEN' => $token], 'json' => ['email' => $email, 'password' => $password]]);
        $token = $this->request($portal, 'GET', '/api/portal/csrf')['token'];
        $staffToken = $this->request($staff, 'GET', '/api/session')['csrf_token'];
        $staffToken = $this->request($staff, 'POST', '/api/login', ['headers' => ['X-CSRF-TOKEN' => $staffToken],
            'json' => ['email' => $f['user']->email, 'password' => $password]])['csrf_token'];
        $before = array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(),
            ['clients', 'deals', 'booths', 'payments', 'payment_schedules', 'invoices', 'commissions', 'sponsor_deliverables', 'b2b_meetings', 'readiness_handovers']);
        $fields = ['membership_id' => $f['member']->id, 'exhibition_id' => $f['event']];
        $review = '/api/b2b/readiness/'.$f['event'].'/'.$f['deal']->id.'/review';
        $version = 0;
        $this->progress('sessions-authenticated');
        foreach ([false, true] as $replacement) {
            $multipart = [];
            foreach ($fields + ['kind' => 'evidence', 'requirement_id' => $f['requirement']->id, 'requirement_version' => 1, 'result_version' => $version] as $name => $value) {
                $multipart[] = ['name' => $name, 'contents' => (string) $value];
            }
            $multipart[] = ['name' => 'file', 'contents' => Fixture::Pdf, 'filename' => 'synthetic-proof.pdf', 'headers' => ['Content-Type' => 'application/pdf']];
            $uploaded = $this->request($portal, 'POST', '/api/portal/media', ['headers' => ['X-CSRF-TOKEN' => $token], 'multipart' => $multipart], 201);
            $this->media[] = $uploaded['id'];
            $this->progress('private-upload-quarantined');
            $query = '?'.http_build_query($fields);
            $this->assertFalse($this->request($portal, 'GET', '/api/portal/media/'.$uploaded['id'].'/status'.$query)['ready_for_submission']);
            $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'database', '--queue=participant-evidence', '--once', '--stop-when-empty', '--tries=1'], $website, $websiteEnvironment);
            $worker->setTimeout(30);
            $this->assertSame(0, $worker->run());
            $this->progress('bounded-test-scan-worker-finished');
            $this->assertTrue($this->request($portal, 'GET', '/api/portal/media/'.$uploaded['id'].'/status'.$query)['ready_for_submission']);
            $command = $fields + ['id' => (string) Str::uuid(), 'operation' => 'readiness.submit', 'payload' => ['requirement_id' => $f['requirement']->id,
                'requirement_version' => 1, 'version' => $version, 'media_id' => $uploaded['id']]];
            $receipt = $this->request($portal, 'POST', '/api/portal/commands', ['headers' => ['X-CSRF-TOKEN' => $token], 'json' => $command]);
            $this->assertSame('confirmed', $receipt['state']);
            $this->assertSame($receipt, $this->request($portal, 'POST', '/api/portal/commands', ['headers' => ['X-CSRF-TOKEN' => $token], 'json' => $command]));
            $version++;
            $decision = ['requirement_id' => $f['requirement']->id, 'requirement_version' => 1, 'version' => $version,
                'action' => $replacement ? 'approve' : 'request_changes', 'reason' => 'SYNTHETIC internal HTTP review', 'feedback' => 'Please revise the PDF'];
            $this->request($staff, 'POST', $review, ['headers' => ['X-CSRF-TOKEN' => $staffToken], 'json' => $decision]);
            $version++;
        }
        $projection = $this->request($portal, 'POST', '/api/portal/read', ['headers' => ['X-CSRF-TOKEN' => $token], 'json' => $fields + ['operation' => 'readiness']]);
        $this->assertSame('ready', $projection['readiness']['status'], json_encode($projection, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('internal HTTP review', json_encode($projection));
        $revision = DB::table('readiness_document_submissions')->orderByDesc('id')->value('id');
        $download = $this->request($staff, 'GET', '/api/b2b/readiness/'.$f['event'].'/'.$f['deal']->id.'/documents/'.$revision);
        $this->assertSame(Fixture::Pdf, $download['raw']);
        $browserTools = storage_path('p13-test-tools.json');
        if (is_file($browserTools)) {
            $tools = json_decode(file_get_contents($browserTools), true, flags: JSON_THROW_ON_ERROR);
            $browser = new Process([$tools['node'], base_path('tests/Support/readiness-browser.cjs')], base_path());
            $browser->setInput(json_encode(['tools' => $tools, 'erp' => 'http://127.0.0.1:'.$erpPort,
                'portal' => 'http://127.0.0.1:'.$portalPort, 'email' => $email, 'password' => $password,
                'staffEmail' => $f['user']->email, 'event' => $f['event'], 'requirement' => $f['requirement']->id,
                'client' => DB::table('clients')->where('id', $f['deal']->client_id)->value('name'),
                'booth' => DB::table('booths')->where('id', $f['deal']->booth_id)->value('name'),
                'pdf' => Fixture::Pdf, 'php' => PHP_BINARY, 'website' => $website,
                  'websiteEnvironment' => $websiteEnvironment, 'realScanner' => (bool) $realScanner], JSON_THROW_ON_ERROR));
            $browser->setTimeout(180);
            $this->progress('isolated-browser-started');
            $this->assertSame(0, $browser->run(), $browser->getErrorOutput());
            $this->assertSame('PASS', json_decode($browser->getOutput(), true)['status']);
            $this->progress('isolated-browser-passed');
        }
        $after = array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(),
            ['clients', 'deals', 'booths', 'payments', 'payment_schedules', 'invoices', 'commissions', 'sponsor_deliverables', 'b2b_meetings', 'readiness_handovers']);
        $this->assertSame($before, $after);
        $this->assertDatabaseCount('readiness_document_submissions', is_file($browserTools) ? 3 : 2);
    }
}

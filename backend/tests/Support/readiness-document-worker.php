<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || config('database.connections.mysql.database') !== 'space_crm_test'
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || Illuminate\Support\Facades\DB::selectOne('SELECT DATABASE() AS name')->name !== 'space_crm_test') {
    exit(2);
}
$input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
config(['b2b.readiness_enabled' => true, 'b2b.readiness_documents_enabled' => true,
    'participant_portal.enabled' => true, 'participant_portal.website_url' => 'http://127.0.0.1:19999',
    'participant_portal.media_key' => str_repeat('m', 40)]);
Tests\Support\ReadinessDocumentFixture::transport($input['files']);
$barrier = stream_socket_client($input['barrier'], $code, $text, 10);
if (!$barrier) {
    exit(3);
}
fwrite($barrier, "ready\n");
if (trim(fgets($barrier)) !== 'go') {
    exit(4);
}
fclose($barrier);
try {
    $receipt = app(App\Services\ParticipantAuthority::class)->execute($input['command']);
    echo json_encode(['status' => 200, 'receipt' => $receipt], JSON_THROW_ON_ERROR);
} catch (Symfony\Component\HttpKernel\Exception\HttpException $exception) {
    echo json_encode(['status' => $exception->getStatusCode()]);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Readiness worker failed: '.get_class($exception));
    exit(5);
}

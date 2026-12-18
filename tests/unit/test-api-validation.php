<?php
/**
 * Unit тест: валидация REST API ModuleBeepCall.
 * Невалидные номера отклоняются до создания call-файла.
 *
 * Запуск: php -f tests/unit/test-api-validation.php
 */

require_once 'Globals.php';
require_once __DIR__ . '/../lib/TestRunner.php';
require_once __DIR__ . '/../lib/ApiClient.php';

use Modules\ModuleBeepCall\Lib\BeepCallMain;
use Modules\ModuleBeepCall\Models\BeepCalls;

$config = require __DIR__ . '/../e2e-config.php';
$api = new ApiClient($config['api_url']);
$runner = new TestRunner('Unit: API validation');

$runner->run('Invalid numbers are rejected', function () use ($api) {
    $invalid = ['abc', '12', '123456789012345678901', '123abc', '12-34', '++79990000228'];
    foreach ($invalid as $number) {
        $result = $api->callGet($number);
        assertFalse($result['result'] ?? true, "Number '$number' rejected");
        assertEq('invalid_number', $result['data']['reason'] ?? '', "Reason invalid_number for '$number'");
    }
});

$runner->run('Empty number is rejected', function () use ($api) {
    $result = $api->callGet('');
    assertFalse($result['result'] ?? true, 'Empty number rejected');
});

$runner->run('Status of unknown request', function () use ($api) {
    $result = $api->status(999999999);
    assertFalse($result['result'] ?? true, 'Unknown id rejected');
});

$runner->run('Valid number format accepted by validator (no call created for short check)', function () use ($api) {
    // Номер заведомо без маршрута: call-файл создастся, но вызов не состоится.
    $number = '0000' . random_int(100000, 999999);
    $result = $api->callGet($number);
    assertTrue($result['result'] ?? false, "Valid number '$number' accepted");
    assertNotEmpty($result['data']['id'] ?? '', 'Request id returned');
    assertEq($number, $result['data']['number'] ?? '', 'Number echoed');

    // Cleanup: убираем тестовую запись и call-файл.
    $id = (int)($result['data']['id'] ?? 0);
    $record = BeepCalls::findFirstById($id);
    if ($record !== null) {
        $outgoingDir = BeepCallMain::getOutgoingDir();
        if ($record->callFile !== '' && file_exists($outgoingDir . '/' . $record->callFile)) {
            unlink($outgoingDir . '/' . $record->callFile);
        }
        $record->delete();
    }
});

exit($runner->exitCode());
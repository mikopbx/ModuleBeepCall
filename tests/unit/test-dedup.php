<?php
/**
 * Integration тест: защита от множественных call-файлов.
 * Использует номера без маршрута (0000xxxxxx) — вызов не состоится,
 * но call-файл создаётся и дедупликация работает в полную силу.
 *
 * Запуск: php -f tests/unit/test-dedup.php
 */

require_once 'Globals.php';
require_once __DIR__ . '/../lib/TestRunner.php';
require_once __DIR__ . '/../lib/ApiClient.php';

use Modules\ModuleBeepCall\Models\BeepCalls;
use Modules\ModuleBeepCall\Lib\BeepCallMain;

$config = require __DIR__ . '/../e2e-config.php';
$api = new ApiClient($config['api_url']);
$runner = new TestRunner('Integration: duplicate protection');

$createdIds = [];

$runner->run('Second request to the same number is rejected (cooldown)', function () use ($api, &$createdIds) {
    $number = '0000' . random_int(100000, 999999);
    $first = $api->callGet($number);
    assertTrue($first['result'] ?? false, 'First request accepted');
    $createdIds[] = (int)($first['data']['id'] ?? 0);

    $second = $api->callGet($number);
    assertFalse($second['result'] ?? true, 'Second request rejected');
    $reason = $second['data']['reason'] ?? '';
    assertTrue(in_array($reason, ['cooldown', 'already_queued', 'in_progress'], true), "Rejection reason is dedup (got: $reason)");
});

$runner->run('Parallel requests create exactly one call', function () use ($api, &$createdIds) {
    $number = '0000' . random_int(100000, 999999);
    $results = $api->callGetParallel($number, 3);
    $success = array_filter($results, function ($r) {
        return !empty($r['result']);
    });
    assertEq(1, count($success), 'Exactly one of 3 parallel requests accepted');
    foreach ($success as $r) {
        $createdIds[] = (int)($r['data']['id'] ?? 0);
    }
    foreach ($results as $r) {
        if (empty($r['result'])) {
            $reason = $r['data']['reason'] ?? '';
            assertTrue(in_array($reason, ['cooldown', 'already_queued', 'in_progress', 'busy'], true), "Rejection reason is dedup/busy (got: $reason)");
        }
    }
});

$runner->run('Idempotency-Key returns existing request', function () use ($api, &$createdIds) {
    $number = '0000' . random_int(100000, 999999);
    $key = 'test-key-' . time() . '-' . random_int(1000, 9999);
    $first = $api->callPost($number, $key);
    assertTrue($first['result'] ?? false, 'First POST accepted');
    $id = (int)($first['data']['id'] ?? 0);
    $createdIds[] = $id;

    $second = $api->callPost($number, $key);
    assertTrue($second['result'] ?? false, 'Repeat POST with same key accepted');
    assertEq($id, (int)($second['data']['id'] ?? 0), 'Same request id returned');
    assertTrue($second['data']['duplicate'] ?? false, 'Marked as duplicate');
});

$runner->run('Cleanup test records', function () use (&$createdIds) {
    $outgoingDir = BeepCallMain::getOutgoingDir();
    foreach ($createdIds as $id) {
        if ($id <= 0) {
            continue;
        }
        $record = BeepCalls::findFirstById($id);
        if ($record === null) {
            continue;
        }
        if ($record->callFile !== '' && file_exists($outgoingDir . '/' . $record->callFile)) {
            unlink($outgoingDir . '/' . $record->callFile);
        }
        $record->delete();
    }
    assertTrue(true, 'Test records removed');
});

exit($runner->exitCode());
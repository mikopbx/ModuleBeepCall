<?php
/**
 * E2E тест: beep-вызов через собственный временный транк.
 *
 * Сценарий:
 * 1. Создаётся временный SIP-транк + маршрут (префикс 998), PJSUA регистрируется.
 * 2. Настройки модуля: callerId='BEEP-TEST' (слово с '-'), dialPrefix='998'.
 * 3. GET /call/{number} -> вызов -> PJSUA отвечает -> beep -> отбой АТС.
 * 4. Повторный GET на тот же номер во время вызова отклоняется.
 * 5. Проверка CDR: src_num='BEEP-TEST' ("Кто"), dst_num='998'+номер ("Кому"),
 *    answer заполнен, disposition ANSWERED.
 * 6. Cleanup: удаление транка/маршрута, восстановление настроек.
 *
 * Запуск: php -f tests/e2e/test-beep-call.php
 */

require_once 'Globals.php';
require_once __DIR__ . '/../lib/TestRunner.php';
require_once __DIR__ . '/../lib/ApiClient.php';
require_once __DIR__ . '/../lib/PjsuaManager.php';
require_once __DIR__ . '/../lib/AmiHelper.php';
require_once __DIR__ . '/../lib/TestTrunk.php';

use MikoPBX\Common\Models\CallDetailRecords;
use MikoPBX\Core\System\PBX;
use Modules\ModuleBeepCall\Lib\BeepCallMain;
use Modules\ModuleBeepCall\Models\BeepCalls;
use Modules\ModuleBeepCall\Models\ModuleBeepCall;

$config = require __DIR__ . '/../e2e-config.php';
$api = new ApiClient($config['api_url']);
$runner = new TestRunner('E2E: Beep Call');
$timeouts = $config['timeouts'];

$runner->run('Beep call with word callerId and CDR verification', function () use ($api, $config, $timeouts) {
    $trunk = new TestTrunk();
    $pjsua = null;
    $ami = null;
    $settings = ModuleBeepCall::findFirst();
    $backup = $settings !== null ? $settings->toArray() : null;
    $createdIds = [];

    try {
        // 0. Временный транк + маршрут, затем регенерация диалплана модуля
        //    (последней — чтобы свежий CLI-конфиг не был перезаписан).
        assertTrue($trunk->provision(), 'Test trunk and route provisioned');
        PBX::dialplanReload();

        // 1. Настройки модуля: слово с '-' в качестве callerId.
        if ($settings === null) {
            $settings = new ModuleBeepCall();
        }
        $settings->callerId = 'BEEP-TEST';
        $settings->dialPrefix = $trunk->prefix;
        $settings->ringTimeout = 30;
        $settings->duplicateTimeout = 60;
        $settings->maxConcurrent = 5;
        assertTrue($settings->save(), 'Settings saved');

        // 2. PJSUA-клиент (регистрация как временный транк).
        $ami = new AmiHelper();
        $ami->connect();

        $pjsua = new PjsuaManager([
            'binary'      => $config['pjsua_binary'],
            'username'    => $trunk->username,
            'password'    => $trunk->secret,
            'registrar'   => 'sip:127.0.0.1',
            'local_port'  => 5080,
            'auto_answer' => 200,
            'duration'    => 60,
        ], 'client');
        assertTrue($pjsua->start(), 'Client PJSUA started');
        assertTrue($pjsua->waitForRegistration($timeouts['registration']), 'Client registered (test trunk)');
        $ami->qualifyEndpoint($trunk->username);

        // 3. Создание вызова.
        $result = $api->callGet($config['test_phone']);
        assertTrue($result['result'] ?? false, 'Call request accepted');
        $id = (int)($result['data']['id'] ?? 0);
        assertNotEmpty($id, 'Request id returned');
        $createdIds[] = $id;
        $dialNumber = $trunk->prefix . $config['test_phone'];
        assertEq($dialNumber, $result['data']['dialNumber'] ?? '', 'dialNumber = prefix + number');

        // 4. Повторный запрос во время вызова отклоняется.
        $duplicate = $api->callGet($config['test_phone']);
        assertFalse($duplicate['result'] ?? true, 'Duplicate request rejected');
        $reason = $duplicate['data']['reason'] ?? '';
        assertTrue(in_array($reason, ['cooldown', 'already_queued', 'in_progress'], true), "Rejection reason is dedup (got: $reason)");

        // 5. PJSUA отвечает, слышит beep, АТС кладёт трубку.
        assertTrue($pjsua->waitForIncomingCall($timeouts['call_start']), 'Incoming call received');
        assertTrue($pjsua->waitForHangup($timeouts['call_complete']), 'PBX hung up after beep');

        // 6. Статус запроса и CDR.
        $status = $api->pollStatusCompleted($id, $timeouts['poll_max_wait'], $timeouts['poll_interval']);
        assertEq('completed', $status['data']['state'] ?? '', 'Request completed');
        assertEq('BEEP-TEST', $status['data']['src_num'] ?? '', 'CDR src_num = callerId ("Кто")');
        assertEq($dialNumber, $status['data']['dst_num'] ?? '', 'CDR dst_num = dialed number ("Кому")');
        assertNotEmpty($status['data']['answer'] ?? '', 'CDR answer time set');
        assertEq('ANSWERED', $status['data']['disposition'] ?? '', 'CDR disposition ANSWERED');
        $linkedId = $status['data']['linkedid'] ?? '';
        assertNotEmpty($linkedId, 'linkedid returned');

        // 7. Прямая проверка истории звонков (cdr_general).
        $cdr = CallDetailRecords::findFirst([
            'conditions' => 'linkedid = :lid: AND dst_num = :num:',
            'bind'       => ['lid' => $linkedId, 'num' => $dialNumber],
        ]);
        assertTrue($cdr !== null, 'CDR record exists in call history');
        if ($cdr !== null) {
            assertEq('BEEP-TEST', $cdr->src_num, 'History "Кто" = BEEP-TEST');
            assertEq($dialNumber, $cdr->dst_num, 'History "Кому" = dialed number');
        }
    } finally {
        if ($pjsua !== null) {
            $pjsua->stop();
        }
        if ($ami !== null) {
            $ami->disconnect();
        }
        // Восстановление настроек.
        $current = ModuleBeepCall::findFirst();
        if ($current !== null && $backup !== null) {
            foreach ($backup as $key => $value) {
                $current->$key = $value;
            }
            $current->save();
        }
        // Уборка тестовых записей и call-файлов.
        $outgoingDir = BeepCallMain::getOutgoingDir();
        foreach ($createdIds as $reqId) {
            $record = BeepCalls::findFirstById($reqId);
            if ($record === null) {
                continue;
            }
            if ($record->callFile !== '' && file_exists($outgoingDir . '/' . $record->callFile)) {
                unlink($outgoingDir . '/' . $record->callFile);
            }
            $record->delete();
        }
        // Удаление временного транка и маршрута.
        $trunk->cleanup();
    }
});

exit($runner->exitCode());
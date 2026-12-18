<?php
/*
 * MikoPBX - free phone system for small business
 * Copyright © 2017-2026 Alexey Portnov and Nikolay Beketov
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with this program.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace Modules\ModuleBeepCall\Lib;

use MikoPBX\Core\Asterisk\Configs\ExtensionsConf;
use MikoPBX\Core\System\PBX;
use MikoPBX\Core\System\Util;
use MikoPBX\Core\Workers\Cron\WorkerSafeScriptsCore;
use MikoPBX\Modules\Config\ConfigClass;
use MikoPBX\PBXCoreREST\Lib\PBXApiResult;
use Modules\ModuleBeepCall\bin\WorkerBeepCall;
use Modules\ModuleBeepCall\Lib\RestAPI\Controllers\ApiController;

/**
 * Конфигурация модуля: диалплан Asterisk, маршруты REST API, воркер, cron.
 */
class BeepCallConf extends ConfigClass
{
    public const CONTEXT_OUTGOING = 'beep-call-outgoing';
    public const CONTEXT_PLAY     = 'beep-call-play';

    /**
     * Дополнительные контексты extensions.conf.
     *
     * [beep-call-outgoing] — обёртка над штатным контекстом outgoing:
     * фиксирует канал-источник (Local;1 call-файла) для корректного CDR.
     *
     * [beep-call-play] — выполняется после ответа абонента:
     * привязка linkedid, beep, завершение вызова.
     *
     * @return string
     */
    public function extensionGenContexts(): string
    {
        return '[' . self::CONTEXT_OUTGOING . ']' . PHP_EOL .
            'exten => ' . ExtensionsConf::ALL_EXTENSION . ',1,NoOp(--- ModuleBeepCall originate ---)' . PHP_EOL . "\t" .
            // Call-файл санитизирует Callerid (Asterisk срезает '-' и т.п.),
            // поэтому точное значение callerId задаём через переменную.
            'same => n,ExecIf($["${M_BEEP_CALLER_ID}x" != "x"]?Set(CALLERID(num)=${M_BEEP_CALLER_ID}))' . PHP_EOL . "\t" .
            'same => n,ExecIf($["${M_BEEP_CALLER_ID}x" != "x"]?Set(CALLERID(name)=${M_BEEP_CALLER_ID}))' . PHP_EOL . "\t" .
            'same => n,Set(__QUEUE_SRC_CHAN=${CHANNEL})' . PHP_EOL . "\t" .
            'same => n,Set(__FROM_CHAN=${CHANNEL})' . PHP_EOL . "\t" .
            'same => n,Goto(outgoing,${EXTEN},1)' . PHP_EOL .
            'exten => _[hit],1,Hangup()' . PHP_EOL . PHP_EOL .

            '[' . self::CONTEXT_PLAY . ']' . PHP_EOL .
            'exten => s,1,NoOp(--- ModuleBeepCall: play beep ---)' . PHP_EOL . "\t" .
            'same => n,Answer()' . PHP_EOL . "\t" .
            'same => n,AGI(' . $this->moduleDir . '/agi-bin/beep-call-state.php)' . PHP_EOL . "\t" .
            'same => n,Wait(0.5)' . PHP_EOL . "\t" .
            'same => n,Playback(beep)' . PHP_EOL . "\t" .
            'same => n,Hangup()' . PHP_EOL .
            'exten => _[hit],1,Hangup()' . PHP_EOL . PHP_EOL;
    }

    /**
     * После Dial в контексте провайдера: закрываем строку CDR с корректным
     * DIALSTATUS (паттерн AutoDialer::generateOutRoutAfterDialContext).
     * Гейт по M_BEEP_CALL_ID — для чужих вызовов поведение не меняется.
     *
     * @param array $rout
     * @return string
     */
    public function generateOutRoutAfterDialContext(array $rout): string
    {
        return "\t" . 'same => n,ExecIf($["${M_BEEP_CALL_ID}x" != "x"]?Gosub(hangup_chan,${EXTEN},1))' . PHP_EOL;
    }

    /**
     * Воркер модуля (root, единственный экземпляр): IPC + call-файлы + обслуживание.
     * @return array[]
     */
    public function getModuleWorkers(): array
    {
        return [
            [
                'type'   => WorkerSafeScriptsCore::CHECK_BY_BEANSTALK,
                'worker' => WorkerBeepCall::class,
            ],
        ];
    }

    /**
     * REST API модуля.
     * @return array[]
     */
    public function getPBXCoreRESTAdditionalRoutes(): array
    {
        return [
            [ApiController::class, 'getCallAction', '/pbxcore/api/module-beep-call/v1/call/{number}', 'get', '/', false],
            [ApiController::class, 'getCallAction', '/pbxcore/api/module-beep-call/v1/call', 'get', '/', false],
            [ApiController::class, 'postCallAction', '/pbxcore/api/module-beep-call/v1/call', 'post', '/', false],
            [ApiController::class, 'getStatusAction', '/pbxcore/api/module-beep-call/v1/status/{id}', 'get', '/', false],
        ];
    }

    /**
     * Обработка запросов ядра к модулю (CHECK — статус модуля в веб-интерфейсе).
     * Выполняется под root в WorkerApiCommands.
     *
     * @param array $request
     * @return PBXApiResult
     */
    public function moduleRestAPICallback(array $request): PBXApiResult
    {
        $result = new PBXApiResult();
        $result->processor = __METHOD__;
        $action = strtoupper((string)($request['action'] ?? ''));
        if ($action === 'CHECK') {
            $ping = WorkerBeepCall::invoke('ping', [], true, 5);
            $result->success = !empty($ping['result']);
            if (!$result->success) {
                $result->messages[] = 'WorkerBeepCall is not responding';
            }
            return $result;
        }
        $result->messages[] = "Unknown action '$action' in moduleRestAPICallback ModuleBeepCall";
        return $result;
    }

    /**
     * Cron: страховка от протухших call-файлов, если воркер недоступен.
     * Основная уборка выполняется в цикле воркера (maintenance).
     *
     * @param array $tasks
     * @return void
     */
    public function createCronTasks(&$tasks): void
    {
        $nicePath = Util::which('nice');
        $findPath = Util::which('find');
        $spoolDir = BeepCallMain::getOutgoingDir();
        $tasks[]  = "*/5 * * * * $nicePath -n 19 $findPath $spoolDir -maxdepth 1 -name 'beepcall-*.call' -mmin +15 -delete; > /dev/null 2>&1\n";
    }

    /**
     * Process after disable action in web interface.
     *
     * @return void
     */
    public function onAfterModuleDisable(): void
    {
        PBX::dialplanReload();
    }

    /**
     * Process after enable action in web interface.
     *
     * @return void
     */
    public function onAfterModuleEnable(): void
    {
        PBX::dialplanReload();
    }
}
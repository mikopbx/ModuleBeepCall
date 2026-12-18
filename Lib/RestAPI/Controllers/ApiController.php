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

namespace Modules\ModuleBeepCall\Lib\RestAPI\Controllers;

use MikoPBX\PBXCoreREST\Controllers\Modules\ModulesControllerBase;
use MikoPBX\PBXCoreREST\Lib\PBXApiResult;
use Modules\ModuleBeepCall\bin\WorkerBeepCall;

/**
 * REST API модуля ModuleBeepCall.
 *
 * Контроллер выполняется в www-контексте (php-fpm) и делегирует создание
 * call-файла root-воркеру WorkerBeepCall через Beanstalk IPC.
 *
 * GET  /pbxcore/api/module-beep-call/v1/call/{number} — создать beep-вызов
 * GET  /pbxcore/api/module-beep-call/v1/call?number=... — то же
 * POST /pbxcore/api/module-beep-call/v1/call — то же (рекомендуется для интеграций)
 * GET  /pbxcore/api/module-beep-call/v1/status/{id} — статус запроса
 */
class ApiController extends ModulesControllerBase
{
    /**
     * Создание beep-вызова (GET).
     *
     * curl 'http://127.0.0.1/pbxcore/api/module-beep-call/v1/call/79990000228'
     * curl 'http://127.0.0.1/pbxcore/api/module-beep-call/v1/call?number=79990000228'
     *
     * @param string $number номер телефона из пути запроса (или ?number=)
     * @return void
     */
    public function getCallAction($number = ''): void
    {
        $data = $this->request->getData();
        if (!is_array($data)) {
            $data = [];
        }
        // Path-параметр не попадает в getData() — передаём явно.
        if ((string)$number !== '') {
            $data['number'] = $number;
        }
        $this->invokeWorker('createCall', $data);
    }

    /**
     * Создание beep-вызова (POST, JSON или form-data).
     *
     * curl -X POST -d '{"number":"79990000228","idempotencyKey":"crm-42"}' \
     *      -H 'Content-Type: application/json' \
     *      'http://127.0.0.1/pbxcore/api/module-beep-call/v1/call'
     *
     * @return void
     */
    public function postCallAction(): void
    {
        $data = $this->request->getData();
        if (!is_array($data)) {
            $data = [];
        }
        $rawBody = $this->request->getRawBody();
        if ($rawBody !== '') {
            // Удаляем UTF-8 BOM (часто приходит из 1С)
            if (strncmp($rawBody, "\xEF\xBB\xBF", 3) === 0) {
                $rawBody = substr($rawBody, 3);
            }
            $json = json_decode($rawBody, true);
            if (is_array($json)) {
                $data = array_merge($data, $json);
            }
        }
        $this->invokeWorker('createCall', $data);
    }

    /**
     * Статус запроса на beep-вызов.
     *
     * curl 'http://127.0.0.1/pbxcore/api/module-beep-call/v1/status/1'
     *
     * @param string|int $id идентификатор запроса из ответа createCall
     * @return void
     */
    public function getStatusAction($id): void
    {
        $this->invokeWorker('getStatus', [(int)$id]);
    }

    /**
     * Вызов метода воркера и отправка ответа.
     * @param string $function
     * @param array $data
     * @return void
     */
    private function invokeWorker(string $function, array $data): void
    {
        $args = $function === 'createCall' ? [$data] : $data;
        $result = WorkerBeepCall::invoke($function, $args, true, 15);
        if (empty($result)) {
            $apiResult = new PBXApiResult();
            $apiResult->messages[] = 'ModuleBeepCall worker is not responding';
            $result = $apiResult->getResult();
        }
        $this->echoResponse($result);
        $this->response->sendRaw();
    }

    /**
     * Вывод ответа сервера в JSON (паттерн ModuleAutoDialer).
     * @param array $result
     * @return void
     */
    private function echoResponse(array $result): void
    {
        try {
            echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        } catch (\Exception $e) {
            echo json_encode(['result' => false, 'messages' => ['JSON encoding error']]);
        }
    }
}
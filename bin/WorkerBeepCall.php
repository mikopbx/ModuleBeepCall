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

namespace Modules\ModuleBeepCall\bin;

require_once 'Globals.php';

use MikoPBX\Common\Models\CallDetailRecords;
use MikoPBX\Core\System\BeanstalkClient;
use MikoPBX\Core\System\Util;
use MikoPBX\Core\Workers\WorkerBase;
use MikoPBX\PBXCoreREST\Lib\PBXApiResult;
use Modules\ModuleBeepCall\Lib\BeepCallConf;
use Modules\ModuleBeepCall\Lib\BeepCallMain;
use Modules\ModuleBeepCall\Lib\Logger;
use Modules\ModuleBeepCall\Models\BeepCalls;

/**
 * Единственный root-воркер модуля: IPC-обработчик REST-запросов,
 * дедупликация, создание call-файлов, обслуживание журнала.
 *
 * Все проверки "проверка+создание" выполняются в одном процессе последовательно —
 * гонки между параллельными запросами исключены. flock — страховка на случай
 * кратковременного сосуществования двух воркеров при перезапуске.
 */
class WorkerBeepCall extends WorkerBase
{
    private const ALLOWED_IPC_METHODS = ['createCall', 'linkCall', 'getStatus', 'ping'];

    // Причины отказа (машиночитаемые, для клиента API)
    public const REJECT_INVALID_NUMBER   = 'invalid_number';
    public const REJECT_INVALID_SETTINGS = 'invalid_settings';
    public const REJECT_ALREADY_QUEUED   = 'already_queued';
    public const REJECT_COOLDOWN         = 'cooldown';
    public const REJECT_IN_PROGRESS      = 'in_progress';
    public const REJECT_BUSY             = 'busy';
    public const REJECT_INVALID_KEY      = 'invalid_idempotency_key';

    private Logger $logger;
    /** @var \Phalcon\Db\Adapter\AdapterInterface Соединение с БД модуля */
    private $moduleDb;

    /**
     * Handles the received signal.
     *
     * @param int $signal The signal to handle.
     * @return void
     */
    public function signalHandler(int $signal): void
    {
        parent::signalHandler($signal);
        $title = cli_get_process_title();
        if (strncmp($title, 'SHUTDOWN_', 9) !== 0) {
            cli_set_process_title('SHUTDOWN_' . $title);
        }
    }

    /**
     * Старт воркера.
     * @param $argv
     * @return void
     */
    public function start($argv): void
    {
        $this->logger   = new Logger('WorkerBeepCall', 'ModuleBeepCall');
        $this->moduleDb = (new BeepCalls())->getWriteConnection();
        $this->logger->writeInfo('Starting...');
        $beanstalk = new BeanstalkClient(self::class);
        $beanstalk->subscribe(self::class, [$this, 'onEvents']);
        $beanstalk->subscribe($this->makePingTubeName(self::class), [$this, 'pingCallBack']);
        $lastMaintenance = 0;
        while ($this->needRestart === false) {
            $beanstalk->wait(1);
            if (time() - $lastMaintenance >= 60) {
                try {
                    $this->maintenance();
                } catch (\Throwable $e) {
                    $this->rollBackLeakedTransaction('maintenance');
                    $this->logger->writeError(['action' => 'maintenance', 'error' => $e->getMessage()]);
                }
                $lastMaintenance = time();
            }
            $this->logger->rotate();
        }
    }

    public function pingCallBack(BeanstalkClient $message): void
    {
        parent::pingCallBack($message);
    }

    /**
     * Обработка IPC-запросов (Beanstalk).
     * Тело сообщения: JSON или путь к tmp-файлу с JSON (паттерн ConnectorDB).
     * @param $tube
     * @return void
     */
    public function onEvents($tube): void
    {
        try {
            $body = $tube->getBody();
            if (file_exists($body)) {
                $data = json_decode(file_get_contents($body), true, 512, JSON_THROW_ON_ERROR);
                unlink($body);
            } else {
                $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            }
        } catch (\Throwable $e) {
            return;
        }
        if (($data['action'] ?? '') !== 'invoke') {
            return;
        }
        $res_data = [];
        $funcName = $data['function'] ?? '';
        if (in_array($funcName, self::ALLOWED_IPC_METHODS, true) && method_exists($this, $funcName)) {
            try {
                $res_data = $this->$funcName(...$data['args'] ?? []);
            } catch (\Throwable $e) {
                // Исключение между begin() и commit() замораживает SQLite для всех процессов.
                $this->rollBackLeakedTransaction($funcName);
                $this->logger->writeError(['action' => __FUNCTION__, 'function' => $funcName, 'error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
                $res_data = ['result' => false, 'messages' => [$e->getMessage()]];
            }
        }
        if ($res_data instanceof PBXApiResult) {
            $res_data = $res_data->getResult();
        }
        if (isset($data['need-ret'])) {
            $tube->reply(serialize($res_data));
        }
    }

    /**
     * Вызов метода воркера из другого процесса (REST-контроллер, AGI).
     * @param string $function
     * @param array $args
     * @param bool $retVal
     * @param int $timeout
     * @return array|bool|mixed
     */
    public static function invoke(string $function, array $args = [], bool $retVal = true, int $timeout = 15)
    {
        $req = [
            'action'   => 'invoke',
            'function' => $function,
            'args'     => $args,
        ];
        $client = new BeanstalkClient(self::class);
        try {
            if ($retVal) {
                $req['need-ret'] = true;
                $result = $client->request(json_encode($req, JSON_THROW_ON_ERROR), $timeout);
            } else {
                $client->publish(json_encode($req, JSON_THROW_ON_ERROR));
                return true;
            }
            $object = unserialize($result, ['allowed_classes' => []]);
            if (!is_array($object)) {
                $object = [];
            }
        } catch (\Throwable $e) {
            $object = [];
        }
        return $object;
    }

    /**
     * Пинг для проверки статуса модуля (moduleRestAPICallback CHECK).
     * @return array
     */
    public function ping(): array
    {
        return ['result' => true, 'data' => ['state' => 'ok']];
    }

    /**
     * Создание beep-вызова с защитой от дублей.
     *
     * Порядок проверок (все под per-number flock):
     * 1. Idempotency-Key уже использован -> вернуть существующую запись.
     * 2. Call-файл на этот номер ещё в очереди spool -> already_queued.
     * 3. Запрос на этот номер новее duplicateTimeout -> cooldown.
     * 4. Активный вызов на этот номер (CDR) -> in_progress.
     * 5. Глобальный лимит maxConcurrent -> busy.
     *
     * @param array $data {number, idempotencyKey?}
     * @return PBXApiResult
     */
    public function createCall(array $data): PBXApiResult
    {
        $result = new PBXApiResult();
        $result->processor = __METHOD__;

        $rawNumber = trim((string)($data['number'] ?? ''));
        if (!BeepCallMain::isValidNumber($rawNumber)) {
            return $this->reject($result, self::REJECT_INVALID_NUMBER, 'Invalid phone number. Expected 3-20 digits with optional leading "+"');
        }
        $number = BeepCallMain::normalizeNumber($rawNumber);

        $settings = BeepCallMain::getSettings();
        $callerId = trim((string)$settings->callerId);
        if (!BeepCallMain::isValidCallerId($callerId)) {
            return $this->reject($result, self::REJECT_INVALID_SETTINGS, 'Invalid callerId in module settings. Use digits or a word (letters, digits, +_-)');
        }
        $dialPrefix = (string)$settings->dialPrefix;
        if (!BeepCallMain::isValidDialPrefix($dialPrefix)) {
            return $this->reject($result, self::REJECT_INVALID_SETTINGS, 'Invalid dialPrefix in module settings. Use digits only');
        }
        $dialNumber       = $dialPrefix . $number;
        $ringTimeout      = max(5, min(600, (int)$settings->ringTimeout));
        $duplicateTimeout = max(0, (int)$settings->duplicateTimeout);
        $maxConcurrent    = max(1, (int)$settings->maxConcurrent);

        $idempotencyKey = trim((string)($data['idempotencyKey'] ?? ''));
        if (strlen($idempotencyKey) > 64 || preg_match('/[\x00-\x1f\x7f]/', $idempotencyKey) === 1) {
            return $this->reject($result, self::REJECT_INVALID_KEY, 'Invalid idempotencyKey: up to 64 printable characters');
        }

        // 1. Идемпотентность: повтор того же ключа возвращает существующий запрос.
        if ($idempotencyKey !== '') {
            $existing = BeepCalls::findFirst([
                'conditions' => 'idempotencyKey = :key:',
                'bind'       => ['key' => $idempotencyKey],
            ]);
            if ($existing !== null) {
                $result->success = true;
                $result->data = [
                    'id'         => (int)$existing->id,
                    'number'     => $existing->phone,
                    'dialNumber' => $existing->dialNumber,
                    'callerId'   => $existing->callerId,
                    'duplicate'  => true,
                ];
                return $result;
            }
        }

        // 2. Per-number flock (LOCK_NB + дедлайн) — страховка от дубля воркера.
        $lockDir = BeepCallMain::getModuleTempDir();
        if (!is_dir($lockDir)) {
            Util::mwMkdir($lockDir);
        }
        $lockFp = fopen($lockDir . '/lock-' . $dialNumber . '.lock', 'c');
        if ($lockFp === false) {
            return $this->reject($result, self::REJECT_BUSY, 'Cannot acquire lock');
        }
        $deadline = microtime(true) + 2;
        while (!flock($lockFp, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lockFp);
                return $this->reject($result, self::REJECT_BUSY, 'Number is locked by another request');
            }
            usleep(100000);
        }

        try {
            $outgoingDir = BeepCallMain::getOutgoingDir();

            // 3. Call-файл на этот номер ещё в очереди Asterisk.
            if ($this->findQueuedCallFile($outgoingDir, $dialNumber) !== '') {
                return $this->reject($result, self::REJECT_ALREADY_QUEUED, "Call to '$dialNumber' is already queued");
            }

            // 4. Cooldown: недавний запрос на тот же номер.
            if ($duplicateTimeout > 0) {
                $recent = BeepCalls::findFirst([
                    'conditions' => 'dialNumber = :num: AND state <> :failed: AND createdAt >= :since:',
                    'bind'       => [
                        'num'    => $dialNumber,
                        'failed' => BeepCalls::STATE_FAILED,
                        'since'  => date('Y-m-d H:i:s', time() - $duplicateTimeout),
                    ],
                    'order'      => 'id DESC',
                ]);
                if ($recent !== null) {
                    return $this->reject($result, self::REJECT_COOLDOWN, "Call to '$dialNumber' was requested less than {$duplicateTimeout}s ago (id={$recent->id})");
                }
            }

            // 5. Активный вызов на этот номер (любой, в т.ч. не модуля).
            if ($this->hasActiveCall($dialNumber)) {
                return $this->reject($result, self::REJECT_IN_PROGRESS, "Call to '$dialNumber' is in progress");
            }

            // 6. Глобальный лимит одновременных вызовов модуля.
            // Считаем только реально активные: файлы в очереди + идущие вызовы (CDR)
            // + совсем свежие запросы (grace на запуск, пока CDR ещё не появился).
            $activeCount = count($this->listModuleCallFiles($outgoingDir));
            $recent = BeepCalls::find([
                'conditions' => 'state = :pending: AND createdAt >= :since:',
                'bind'       => [
                    'pending' => BeepCalls::STATE_PENDING,
                    'since'   => date('Y-m-d H:i:s', time() - ($ringTimeout + 120)),
                ],
            ]);
            foreach ($recent as $row) {
                if ($row->callFile !== '' && file_exists($outgoingDir . '/' . $row->callFile)) {
                    continue; // файл в очереди — уже учтён
                }
                $rowLinkedId = (string)$row->linkedId;
                if ($rowLinkedId !== '') {
                    if ($this->isCallActiveByLinkedId($rowLinkedId)) {
                        $activeCount++;
                    }
                } elseif (strtotime((string)$row->createdAt) >= time() - 30) {
                    $activeCount++; // grace-окно запуска вызова
                }
            }
            if ($activeCount >= $maxConcurrent) {
                return $this->reject($result, self::REJECT_BUSY, "Too many active beep calls (limit $maxConcurrent)");
            }

            // 7. Журнал + call-файл.
            $record = new BeepCalls();
            $record->phone          = $number;
            $record->dialNumber     = $dialNumber;
            $record->callerId       = $callerId;
            $record->createdAt      = date('Y-m-d H:i:s');
            $record->state          = BeepCalls::STATE_PENDING;
            $record->idempotencyKey = $idempotencyKey !== '' ? $idempotencyKey : null;
            if (!$this->saveWithRetry($record)) {
                return $this->reject($result, self::REJECT_BUSY, 'Cannot save request to journal');
            }

            try {
                $callFile = $this->writeCallFile($dialNumber, $callerId, $ringTimeout, (int)$record->id);
            } catch (\Throwable $e) {
                $this->logger->writeError(['action' => 'writeCallFile', 'id' => $record->id, 'error' => $e->getMessage()]);
                $callFile = '';
            }
            if ($callFile === '') {
                $record->state = BeepCalls::STATE_FAILED;
                $record->error = 'Cannot create call file';
                $this->saveWithRetry($record);
                return $this->reject($result, self::REJECT_BUSY, 'Cannot create call file');
            }
            $record->callFile = basename($callFile);
            $this->saveWithRetry($record);

            $this->logger->writeInfo(['action' => 'createCall', 'id' => $record->id, 'dialNumber' => $dialNumber, 'callerId' => $callerId]);
            $result->success = true;
            $result->data = [
                'id'         => (int)$record->id,
                'number'     => $number,
                'dialNumber' => $dialNumber,
                'callerId'   => $callerId,
            ];
            return $result;
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    /**
     * Привязка linkedid вызова к записи журнала (вызывается из AGI после ответа).
     * @param int $id
     * @param string $linkedId
     * @return bool
     */
    public function linkCall(int $id, string $linkedId): bool
    {
        if ($id <= 0 || $linkedId === '') {
            return false;
        }
        $record = BeepCalls::findFirstById($id);
        if ($record === null) {
            return false;
        }
        $record->linkedId = $linkedId;
        return $this->saveWithRetry($record);
    }

    /**
     * Статус запроса: журнал + история звонков (CDR).
     * @param int $id
     * @return PBXApiResult
     */
    public function getStatus(int $id): PBXApiResult
    {
        $result = new PBXApiResult();
        $result->processor = __METHOD__;

        $record = BeepCalls::findFirstById($id);
        if ($record === null) {
            $result->messages[] = "Request '$id' not found";
            return $result;
        }

        $data = [
            'id'         => (int)$record->id,
            'number'     => $record->phone,
            'dialNumber' => $record->dialNumber,
            'callerId'   => $record->callerId,
            'createdAt'  => $record->createdAt,
            'state'      => 'pending',
        ];
        if ($record->state === BeepCalls::STATE_FAILED) {
            $data['state'] = 'failed';
            $data['error'] = (string)$record->error;
        } else {
            // Приоритет — истории звонков (CDR): она точнее наличия call-файла
            // (pbx_spool не всегда удаляет файл при Local-канале).
            $cdr = $this->findCdrForRecord($record);
            if ($cdr !== null) {
                $data['state']       = ($cdr->endtime !== '') ? 'completed' : 'in-progress';
                $data['disposition'] = $cdr->disposition;
                $data['dialstatus']  = $cdr->dialstatus;
                $data['src_num']     = $cdr->src_num;
                $data['dst_num']     = $cdr->dst_num;
                $data['start']       = $cdr->start;
                $data['answer']      = $cdr->answer;
                $data['endtime']     = $cdr->endtime;
                $data['linkedid']    = $cdr->linkedid;
            } elseif ($record->callFile !== '' && file_exists(BeepCallMain::getOutgoingDir() . '/' . $record->callFile)) {
                // Call-файл ещё в очереди Asterisk — вызов не начался.
                $data['state'] = 'pending';
            } else {
                // CDR ещё не сформирован (обработка событий занимает секунды)
                // либо вызов не состоялся.
                $data['state'] = 'unknown';
            }
        }

        $result->success = true;
        $result->data = $data;
        return $result;
    }

    /**
     * Обслуживание: TTL call-файлов, сброс зависших pending, чистка lock-файлов и журнала.
     * Вызывается из цикла воркера раз в минуту.
     * @return void
     */
    private function maintenance(): void
    {
        $settings    = BeepCallMain::getSettings();
        $ringTimeout = max(5, min(600, (int)$settings->ringTimeout));
        $outgoingDir = BeepCallMain::getOutgoingDir();

        // Протухшие call-файлы (защита от залпа старых вызовов при рестарте Asterisk).
        $ttl = $ringTimeout + 120;
        foreach ($this->listModuleCallFiles($outgoingDir) as $file) {
            $path = $outgoingDir . '/' . $file;
            if (filemtime($path) < time() - $ttl) {
                unlink($path);
                $this->logger->writeInfo(['action' => 'maintenance', 'removed stale call file' => $file]);
            }
        }

        // Зависшие pending-записи (потерянные события / Asterisk не забрал файл).
        $stuck = BeepCalls::find([
            'conditions' => 'state = :pending: AND createdAt < :before:',
            'bind'       => [
                'pending' => BeepCalls::STATE_PENDING,
                'before'  => date('Y-m-d H:i:s', time() - 300),
            ],
        ]);
        foreach ($stuck as $record) {
            $cdr = $this->findCdrForRecord($record);
            if ($cdr !== null && $cdr->endtime === '') {
                continue; // вызов ещё идёт
            }
            $record->state = BeepCalls::STATE_FAILED;
            $record->error = 'stuck timeout';
            $this->saveWithRetry($record);
        }

        // Старые lock-файлы.
        $lockDir = BeepCallMain::getModuleTempDir();
        if (is_dir($lockDir)) {
            foreach (scandir($lockDir) as $file) {
                if (strncmp($file, 'lock-', 5) === 0 && filemtime($lockDir . '/' . $file) < time() - 86400) {
                    unlink($lockDir . '/' . $file);
                }
            }
        }

        // Retention журнала — 30 дней.
        $old = BeepCalls::find([
            'conditions' => 'createdAt < :before:',
            'bind'       => ['before' => date('Y-m-d H:i:s', time() - 30 * 86400)],
        ]);
        foreach ($old as $record) {
            $record->delete();
        }
    }

    /**
     * Создание call-файла: tempnam прямо в spool/outgoing (без расширения .call —
     * Asterisk такой файл игнорирует), затем атомарный rename в целевое имя.
     * @param string $dialNumber
     * @param string $callerId
     * @param int $waitTime
     * @param int $callId
     * @return string полный путь или '' при ошибке
     */
    private function writeCallFile(string $dialNumber, string $callerId, int $waitTime, int $callId): string
    {
        $outgoingDir = BeepCallMain::getOutgoingDir();
        if (!is_dir($outgoingDir)) {
            Util::mwMkdir($outgoingDir);
        }
        // Временный файл создаётся ВНЕ spool: pbx_spool (inotify) реагирует на запись
        // в каталоге outgoing и удаляет нераспознанные файлы — это ломало rename.
        $tmpDir = BeepCallMain::getModuleTempDir();
        if (!is_dir($tmpDir)) {
            Util::mwMkdir($tmpDir);
        }
        $conf = 'Channel: Local/' . $dialNumber . '@' . BeepCallConf::CONTEXT_OUTGOING . PHP_EOL .
            'Callerid: "' . $callerId . '" <' . $callerId . '>' . PHP_EOL .
            'MaxRetries: 0' . PHP_EOL .
            'WaitTime: ' . $waitTime . PHP_EOL .
            'Context: ' . BeepCallConf::CONTEXT_PLAY . PHP_EOL .
            'Extension: s' . PHP_EOL .
            'Priority: 1' . PHP_EOL .
            'Archive: no' . PHP_EOL .
            'Setvar: __DISABLE_ANNONCE=1' . PHP_EOL .
            'Setvar: __M_BEEP_CALL_ID=' . $callId . PHP_EOL .
            'Setvar: __M_BEEP_CALLER_ID=' . $callerId . PHP_EOL .
            'Setvar: __M_BEEP_CALL_FILE=' . self::callFileName($callId, $dialNumber);

        $tmpFile = @tempnam($tmpDir, 'beep');
        if ($tmpFile === false || @file_put_contents($tmpFile, $conf) === false) {
            if ($tmpFile !== false) {
                @unlink($tmpFile);
            }
            return '';
        }
        $finalFile = $outgoingDir . '/' . self::callFileName($callId, $dialNumber);

        // Атомарный rename (одна ФС). Иначе — mv во временное имя в spool (без .call,
        // pbx_spool его игнорирует), затем атомарный rename в целевое .call.
        if (!@rename($tmpFile, $finalFile)) {
            $tmpInSpool = $outgoingDir . '/beepcall-' . $callId . '-' . $dialNumber . '.tmp';
            $mvPath     = Util::which('mv');
            Processes::mwExec($mvPath . ' ' . escapeshellarg($tmpFile) . ' ' . escapeshellarg($tmpInSpool));
            if (!file_exists($tmpInSpool) || !@rename($tmpInSpool, $finalFile)) {
                @unlink($tmpFile);
                @unlink($tmpInSpool);
                return '';
            }
        }
        return $finalFile;
    }

    /**
     * Имя call-файла для записи журнала/канала.
     * @param int $callId
     * @param string $dialNumber
     * @return string
     */
    public static function callFileName(int $callId, string $dialNumber): string
    {
        return 'beepcall-' . $callId . '-' . $dialNumber . '.call';
    }

    /**
     * Строгий поиск call-файла модуля на конкретный номер в очереди spool.
     * Не glob: точная регулярка исключает ложные срабатывания.
     * @param string $outgoingDir
     * @param string $dialNumber
     * @return string имя файла или ''
     */
    private function findQueuedCallFile(string $outgoingDir, string $dialNumber): string
    {
        $pattern = '/^beepcall-\d+-' . preg_quote($dialNumber, '/') . '\.call$/';
        foreach ($this->listModuleCallFiles($outgoingDir) as $file) {
            if (preg_match($pattern, $file) === 1) {
                return $file;
            }
        }
        return '';
    }

    /**
     * Все call-файлы модуля в очереди spool.
     * @param string $outgoingDir
     * @return string[]
     */
    private function listModuleCallFiles(string $outgoingDir): array
    {
        $files = [];
        if (!is_dir($outgoingDir)) {
            return $files;
        }
        foreach (scandir($outgoingDir) as $file) {
            if (preg_match('/^beepcall-\d+-\d+\.call$/', $file) === 1) {
                $files[] = $file;
            }
        }
        return $files;
    }

    /**
     * Есть ли активный (незавершённый) вызов на номер в CDR.
     * @param string $dialNumber
     * @return bool
     */
    private function hasActiveCall(string $dialNumber): bool
    {
        if (!class_exists(\MikoPBX\Common\Models\CallDetailRecordsTmp::class)) {
            return false;
        }
        $active = \MikoPBX\Common\Models\CallDetailRecordsTmp::findFirst([
            'conditions' => 'dst_num = :num: AND endtime = ""',
            'bind'       => ['num' => $dialNumber],
        ]);
        return $active !== null;
    }

    /**
     * Активен ли вызов с указанным linkedid (незавершённая строка CDR).
     * @param string $linkedId
     * @return bool
     */
    private function isCallActiveByLinkedId(string $linkedId): bool
    {
        if (!class_exists(\MikoPBX\Common\Models\CallDetailRecordsTmp::class)) {
            return false;
        }
        $active = \MikoPBX\Common\Models\CallDetailRecordsTmp::findFirst([
            'conditions' => 'linkedid = :lid: AND endtime = ""',
            'bind'       => ['lid' => $linkedId],
        ]);
        return $active !== null;
    }

    /**
     * Поиск записи CDR для запроса.
     * Приоритет — cdr_general (авторитетная история с disposition),
     * затем cdr (tmp, незавершённые/недавно завершённые вызовы).
     * По linkedId (точно), иначе по номеру+времени (эвристика).
     * @param BeepCalls $record
     * @return CallDetailRecords|\MikoPBX\Common\Models\CallDetailRecordsTmp|null
     */
    private function findCdrForRecord(BeepCalls $record)
    {
        // Сначала — авторитетная история (cdr_general), затем tmp.
        $models = [CallDetailRecords::class];
        if (class_exists(\MikoPBX\Common\Models\CallDetailRecordsTmp::class)) {
            $models[] = \MikoPBX\Common\Models\CallDetailRecordsTmp::class;
        }

        $linkedId = (string)$record->linkedId;
        if ($linkedId !== '') {
            foreach ($models as $model) {
                $cdr = $model::findFirst([
                    'conditions' => 'linkedid = :lid: AND dst_num = :num:',
                    'bind'       => ['lid' => $linkedId, 'num' => $record->dialNumber],
                ]);
                if ($cdr !== null) {
                    return $cdr;
                }
            }
        }

        // Эвристика до привязки linkedId: наш номер + наш callerId + время запроса.
        foreach ($models as $model) {
            $cdr = $model::findFirst([
                'conditions' => 'dst_num = :num: AND src_num = :cid: AND start >= :start:',
                'bind'       => [
                    'num'   => $record->dialNumber,
                    'cid'   => $record->callerId,
                    'start' => $record->createdAt,
                ],
                'order'      => 'start DESC',
            ]);
            if ($cdr !== null) {
                return $cdr;
            }
        }
        return null;
    }

    /**
     * Отказ с машиночитаемой причиной.
     * @param PBXApiResult $result
     * @param string $reason
     * @param string $message
     * @return PBXApiResult
     */
    private function reject(PBXApiResult $result, string $reason, string $message): PBXApiResult
    {
        $result->success = false;
        $result->messages[] = $message;
        $result->data = ['reason' => $reason];
        $this->logger->writeInfo(['action' => 'reject', 'reason' => $reason, 'message' => $message]);
        return $result;
    }

    /**
     * Сохранение модели с повторами (блокировка SQLite — временная ошибка).
     * @param \Phalcon\Mvc\ModelInterface $model
     * @return bool
     */
    private function saveWithRetry($model): bool
    {
        $result = false;
        $error  = '';
        for ($i = 1; $i <= 5; $i++) {
            try {
                $result = $model->save();
            } catch (\Throwable $e) {
                $result = false;
                $error  = $e->getMessage();
            }
            if ($result) {
                break;
            }
            if ($i < 5) {
                usleep(300000);
            }
        }
        if (!$result) {
            $this->logger->writeError(['action' => __FUNCTION__, 'state' => 'Fail save model', 'model' => get_class($model), 'error' => $error]);
        }
        return $result;
    }

    /**
     * Откат оставленной открытой транзакции — страховка от «замороженной» БД.
     * @param string $context
     * @return void
     */
    private function rollBackLeakedTransaction(string $context): void
    {
        if ($this->moduleDb === null || !$this->moduleDb->isUnderTransaction()) {
            return;
        }
        try {
            $this->moduleDb->rollback();
            $this->logger->writeError(['action' => __FUNCTION__, 'context' => $context, 'state' => 'Rolled back a leaked open transaction']);
        } catch (\Throwable $e) {
            $this->logger->writeError(['action' => __FUNCTION__, 'context' => $context, 'error' => 'Rollback failed: ' . $e->getMessage()]);
        }
    }
}

if (isset($argv) && count($argv) !== 1
    && Util::getFilePathByClassName(WorkerBeepCall::class) === $argv[0]) {
    // Start worker process
    WorkerBeepCall::startWorker($argv ?? []);
}
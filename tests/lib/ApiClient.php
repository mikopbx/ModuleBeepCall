<?php
/**
 * HTTP-клиент REST API ModuleBeepCall для тестов.
 * Запросы с localhost — авторизация не требуется (обход ядра).
 */

class ApiClient
{
    private string $baseUrl;

    public function __construct(string $baseUrl = 'http://127.0.0.1/pbxcore/api/module-beep-call/v1')
    {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * GET /call/{number}
     */
    public function callGet(string $number, string $idempotencyKey = ''): array
    {
        $url = $this->baseUrl . '/call/' . rawurlencode($number);
        if ($idempotencyKey !== '') {
            $url .= '?idempotencyKey=' . rawurlencode($idempotencyKey);
        }
        return $this->request('GET', $url);
    }

    /**
     * POST /call (JSON)
     */
    public function callPost(string $number, string $idempotencyKey = ''): array
    {
        $data = ['number' => $number];
        if ($idempotencyKey !== '') {
            $data['idempotencyKey'] = $idempotencyKey;
        }
        return $this->request('POST', $this->baseUrl . '/call', json_encode($data), ['Content-Type: application/json']);
    }

    /**
     * GET /status/{id}
     */
    public function status(int $id): array
    {
        return $this->request('GET', $this->baseUrl . '/status/' . $id);
    }

    /**
     * Параллельные GET /call/{number} (curl_multi).
     * @return array[] ответы в порядке запуска
     */
    public function callGetParallel(string $number, int $count): array
    {
        $url = $this->baseUrl . '/call/' . rawurlencode($number);
        $mh = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < $count; $i++) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_multi_add_handle($mh, $ch);
            $handles[] = $ch;
        }
        $running = null;
        do {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 0.1);
        } while ($running > 0);
        $results = [];
        foreach ($handles as $ch) {
            $body = curl_multi_getcontent($ch);
            $results[] = json_decode((string)$body, true) ?: [];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $results;
    }

    /**
     * Ожидание завершения вызова через /status.
     * Ждёт state=completed и непустой disposition — запись мигрировала
     * из cdr (tmp) в cdr_general (авторитетная история звонков).
     */
    public function pollStatusCompleted(int $id, int $maxWait = 60, int $interval = 3): array
    {
        $deadline = time() + $maxWait;
        $last = [];
        while (time() < $deadline) {
            $last = $this->status($id);
            $state = $last['data']['state'] ?? '';
            $disposition = $last['data']['disposition'] ?? '';
            if (in_array($state, ['completed', 'failed'], true) && ($disposition !== '' || $state === 'failed')) {
                return $last;
            }
            sleep($interval);
        }
        return $last;
    }

    private function request(string $method, string $url, string $body = '', array $headers = []): array
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        $response = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            return ['result' => false, 'messages' => ['curl error: ' . $error]];
        }
        $decoded = json_decode($response, true);
        return is_array($decoded) ? $decoded : ['result' => false, 'messages' => ['Invalid JSON response: ' . substr($response, 0, 200)]];
    }
}
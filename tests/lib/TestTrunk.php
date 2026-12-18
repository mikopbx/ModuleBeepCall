<?php
/**
 * Временный SIP-транк + исходящий маршрут для E2E тестов ModuleBeepCall.
 *
 * Создаётся через REST API v3 (localhost обходит авторизацию), чтобы тест
 * не зависел от состояния общего транка ModuleAutoDialer (SIP-1692280724),
 * который может быть занят сторонней регистрацией.
 *
 * PJSUA регистрируется как этот транк и получает исходящие вызовы модуля.
 */

class TestTrunk
{
    private string $apiBase;
    public string $uniqid = '';
    public string $username = '';
    public string $secret = '';
    public string $routeId = '';
    public string $prefix = '998';

    public function __construct(string $apiBase = 'http://127.0.0.1/pbxcore/api/v3')
    {
        $this->apiBase = rtrim($apiBase, '/');
        $this->username = 'beep-e2e-' . substr((string)time(), -6);
        $this->secret = 'beepe2e' . random_int(100000, 999999);
    }

    /**
     * Создаёт транк и маршрут, перезагружает конфиги Asterisk.
     */
    public function provision(): bool
    {
        // Транк (inbound-регистрация: PJSUA регистрируется на АТС).
        $resp = $this->request('POST', $this->apiBase . '/sip-providers', [
            'description'       => 'BeepCall E2E trunk',
            'registration_type' => 'inbound',
            'username'          => $this->username,
            'secret'            => $this->secret,
            'host'              => '',
            'port'              => 5060,
            'dtmfmode'          => 'auto',
            'qualify'           => true,
        ]);
        if (empty($resp['result'])) {
            echo "  [TestTrunk] create trunk failed: " . json_encode($resp['messages'] ?? []) . "\n";
            return false;
        }
        $this->uniqid = $resp['data']['id'];

        // Маршрут: префикс -> транк (срезаем префикс при наборе).
        $resp = $this->request('POST', $this->apiBase . '/outbound-routes', [
            'rulename'         => 'BeepCall E2E',
            'providerid'       => $this->uniqid,
            'priority'         => 1,
            'numberbeginswith' => $this->prefix,
            'restnumbers'      => -1,
            'trimfrombegin'    => strlen($this->prefix),
            'prepend'          => '',
        ]);
        if (empty($resp['result'])) {
            echo "  [TestTrunk] create route failed: " . json_encode($resp['messages'] ?? []) . "\n";
            return false;
        }
        $this->routeId = (string)$resp['data']['id'];

        $this->reload();
        return true;
    }

    /**
     * Перезагрузка конфигов Asterisk (pjsip + диалплан).
     * res_pjsip reload асинхронный — ждём фактического появления endpoint,
     * иначе REGISTER получает 404.
     */
    public function reload(): void
    {
        $asterisk = trim((string)shell_exec('which asterisk'));
        if ($asterisk === '') {
            $asterisk = 'asterisk';
        }
        shell_exec("$asterisk -rx 'module reload res_pjsip.so' > /dev/null 2>&1");
        shell_exec("$asterisk -rx 'dialplan reload' > /dev/null 2>&1");

        if ($this->username !== '') {
            $deadline = time() + 20;
            while (time() < $deadline) {
                $out = (string)shell_exec("$asterisk -rx 'pjsip show endpoint $this->username' 2>/dev/null");
                if (strpos($out, 'Unable to find object') === false && strpos($out, $this->username) !== false) {
                    return;
                }
                usleep(500000);
            }
        }
        sleep(2);
    }

    /**
     * Удаляет маршрут и транк, перезагружает конфиги.
     */
    public function cleanup(): void
    {
        if ($this->routeId !== '') {
            $this->request('DELETE', $this->apiBase . '/outbound-routes/' . $this->routeId);
        }
        if ($this->uniqid !== '') {
            $this->request('DELETE', $this->apiBase . '/sip-providers/' . $this->uniqid);
        }
        $this->reload();
    }

    private function request(string $method, string $url, array $data = []): array
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if (!empty($data)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
        $response = curl_exec($ch);
        curl_close($ch);
        $decoded = json_decode((string)$response, true);
        return is_array($decoded) ? $decoded : ['result' => false];
    }
}
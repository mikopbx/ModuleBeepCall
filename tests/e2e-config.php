<?php
/**
 * Конфигурация для тестов ModuleBeepCall.
 *
 * E2E переиспользует инфраструктуру тестов ModuleAutoDialer:
 * SIP-клиент регистрируется как SIP-транк (SIP-1692280724) — получает
 * исходящие вызовы через маршрут с префиксом 999.
 * Если модуль AutoDialer не установлен, тест создаёт временный маршрут сам.
 */

$arch = php_uname('m');
$pjsuaName = ($arch === 'aarch64' || $arch === 'arm64') ? 'pjsua-linux-aarch64' : 'pjsua-linux-x86_64';

// Бинарник pjsua: свой каталог или каталог тестов AutoDialer.
$pjsuaBinary = __DIR__ . '/bin/' . $pjsuaName;
if (!file_exists($pjsuaBinary)) {
    $pjsuaBinary = dirname(__DIR__, 2) . '/ModuleAutoDialer/tests/bin/' . $pjsuaName;
}

return [
    // REST API
    'api_url' => 'http://127.0.0.1/pbxcore/api/module-beep-call/v1',

    // PJSUA
    'pjsua_binary' => $pjsuaBinary,

    // SIP-клиент: регистрируется как SIP-транк, получает исходящие вызовы
    'sip_client' => [
        'username'   => 'SIP-1692280724',
        'password'   => '23e4d342e5033c5581a7aa2f4b8de33e',
        'registrar'  => 'sip:127.0.0.1',
        'local_port' => 5080,
    ],

    // Параметры вызова
    'dial_prefix' => '999',          // Префикс маршрута на транк
    'test_phone'  => '79990000228',  // Тестовый номер клиента

    // Паттерн канала транка
    'trunk_channel' => 'PJSIP/SIP-1692280724-',

    // Таймауты (секунды)
    'timeouts' => [
        'registration'   => 25,
        'call_start'     => 60,
        'call_complete'  => 30,
        'poll_max_wait'  => 90,
        'poll_interval'  => 3,
    ],
];
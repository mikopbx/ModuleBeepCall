# ModuleBeepCall — тестирование и развёртывание на стенд

## 1. Тесты

Тесты — PHP-скрипты без PHPUnit (собственный мини-фреймворк из ModuleAutoDialer:
`tests/lib/TestRunner.php`). Запускаются **на АТС** с установленным и включённым
модулем: они обращаются к REST API по `127.0.0.1` и к моделям через `Globals.php`.

| Файл | Тип | Что проверяет |
|---|---|---|
| `unit/test-api-validation.php` | unit | Отказ `invalid_number` для `abc`, `12`, 21 цифры, `123abc`, `12-34`, `++7999…`; пустой номер; статус несуществующего запроса; приём корректного номера |
| `unit/test-dedup.php` | integration | Повтор на тот же номер отклонён; 3 параллельных запроса → ровно 1 звонок; повтор с тем же `idempotencyKey` → тот же `id` и `duplicate: true` |
| `e2e/test-beep-call.php` | e2e | Реальный звонок: pjsua отвечает, АТС проигрывает beep и кладёт трубку; повтор во время звонка отклонён; в CDR `src_num = BEEP-TEST`, `dst_num = 998+номер`, `ANSWERED`, запись в `cdr_general` |

Номера вида `0000xxxxxx` в unit/integration-тестах не маршрутизируются: call-файл
создаётся и дедупликация работает полностью, но реального звонка нет. Тесты удаляют
свои записи журнала и call-файлы.

### Запуск

```bash
M=/storage/usbdisk1/mikopbx/custom_modules/ModuleBeepCall

ssh serber@boffart.miko.ru "php -f $M/tests/run-all.php 2>&1 | grep -v '^php.backend'"        # все
ssh serber@boffart.miko.ru "php -f $M/tests/run-all.php unit 2>&1 | grep -v '^php.backend'"   # unit + integration
ssh serber@boffart.miko.ru "php -f $M/tests/run-all.php e2e 2>&1 | grep -v '^php.backend'"    # e2e
ssh serber@boffart.miko.ru "php -f $M/tests/e2e/test-beep-call.php 2>&1 | grep -v '^php.backend'"  # один тест
```

Каждый тест выполняется в отдельном процессе; код выхода `run-all.php`: 0 — всё прошло.

Ожидаемый итог:

```
  [+] unit/test-api-validation.php: PASS
  [+] unit/test-dedup.php: PASS
  [+] e2e/test-beep-call.php: PASS
Total: 3 passed, 0 failed
```

### Как устроен E2E

Тест самодостаточен и не зависит от общих транков стенда:

1. `tests/lib/TestTrunk.php` через REST API v3 (localhost, без токена) создаёт
   SIP-провайдера с входящей регистрацией (`beep-e2e-<время>`) и исходящий маршрут:
   префикс `998` → этот провайдер, префикс срезается.
2. Перезагружает `res_pjsip` и ждёт, пока endpoint реально появится в Asterisk
   (перезагрузка асинхронная: без ожидания регистрация получает 404).
3. Перегенерирует план набора (`PBX::dialplanReload()`) — после создания транка,
   чтобы актуальная версия контекстов модуля не была перезаписана.
4. Настраивает модуль: `callerId = BEEP-TEST` (слово с дефисом — проверка 11.1 из
   [architecture.md](architecture.md)), `dialPrefix = 998`.
5. pjsua (`--null-audio --auto-answer=200`) регистрируется как этот провайдер на порту 5080.
6. `GET /call/79990000228` → звонок `99879990000228` уходит на pjsua → ответ → beep →
   отбой; повторный запрос во время звонка отклоняется.
7. Ждёт `state = completed` с непустым `disposition` и проверяет CDR.
8. В `finally`: останавливает pjsua, восстанавливает настройки, удаляет записи журнала,
   маршрут и провайдера.

Бинарник pjsua ищется в `tests/bin/pjsua-linux-<arch>`, затем в
`../ModuleAutoDialer/tests/bin/`.

Особенность pjsua: его stdout буферизуется блоками, и строки `CONFIRMED` и
`[DISCONNECTED]` могут прийти одним куском. Поэтому `PjsuaManager::waitForHangup()`
ищет признак отбоя от последнего `CONFIRMED`, а не от текущей позиции чтения.

## 2. Развёртывание на стенд

### Первая установка

```bash
cd /Volumes/DevDisk/apor/Developement/MikoPBX/Extensions/ModuleBeepCall
M=/storage/usbdisk1/mikopbx/custom_modules/ModuleBeepCall

rsync -az --delete --exclude '.DS_Store' --exclude '.git' ./ serber@boffart.miko.ru:$M/
ssh serber@boffart.miko.ru "sed -i 's/%ModuleVersion%/1.0/' $M/module.json"

ssh serber@boffart.miko.ru "php -r \"require_once 'Globals.php';
  \\\$s = new \Modules\ModuleBeepCall\Setup\PbxExtensionSetup('ModuleBeepCall');
  var_export(\\\$s->installDB()); var_export(\\\$s->installFiles());
  var_export((new \MikoPBX\Modules\PbxExtensionState('ModuleBeepCall'))->enableModule());\""
```

После включения воркер запускается ядром в течение минуты
(`ps aux | grep WorkerBeepCall`).

### Обновление файлов на стенде

На АТС OPcache не проверяет изменения файлов. После замены PHP-файлов:

```bash
# Воркер модуля — ядро перезапустит его в течение минуты
ssh serber@boffart.miko.ru "kill \$(pgrep -f WorkerBeepCall)"

# Если менялись Lib/ (конфиг-класс, REST-контроллер) — сбросить кэш php-fpm и API-воркеров
ssh serber@boffart.miko.ru "monit restart php-fpm; pkill -f WorkerApiCommands"

# Если менялся диалплан — перегенерировать (свежим процессом)
ssh serber@boffart.miko.ru "php -r \"require_once 'Globals.php'; \MikoPBX\Core\System\PBX::dialplanReload();\""
```

Без этого php-fpm может перегенерировать `extensions.conf` **старой** версией
конфиг-класса при любом изменении настроек АТС. Проверка:

```bash
ssh serber@boffart.miko.ru "asterisk -rx 'dialplan show beep-call-outgoing'"
```

### Если модуль отключился сам

Фатальная ошибка в коде модуля (например, вызов несуществующего метода в
REST-контроллере) приводит к автоматическому отключению модуля ядром. Причина
сохраняется в базе:

```bash
ssh serber@boffart.miko.ru "php -r \"require_once 'Globals.php';
  \\\$m = \MikoPBX\Common\Models\PbxExtensionModules::findFirstByUniqid('ModuleBeepCall');
  echo \\\$m->disabled, PHP_EOL, \\\$m->disableReason, PHP_EOL, \\\$m->disableReasonText;\""
```

После исправления — снова `enableModule()` (см. «Первая установка»).

## 3. Ручные проверки

```bash
B=http://127.0.0.1/pbxcore/api/module-beep-call/v1

# Создать запрос (номер без маршрута — звонка не будет)
ssh serber@boffart.miko.ru "curl -s $B/call/0000111222"
# Повтор — already_queued
ssh serber@boffart.miko.ru "curl -s $B/call/0000111222"
# Статус
ssh serber@boffart.miko.ru "curl -s $B/status/<id>"
# Извне без токена — 401
curl -s -o /dev/null -w '%{http_code}\n' https://boffart.miko.ru/pbxcore/api/module-beep-call/v1/status/1
```

Полезные команды Asterisk:

```bash
asterisk -rx 'dialplan show beep-call-outgoing'
asterisk -rx 'dialplan show beep-call-play'
asterisk -rx 'core show channels concise' | grep beep
grep -E 'beep-call-(outgoing|play)' /storage/usbdisk1/mikopbx/log/asterisk/verbose | tail
ls -la /storage/usbdisk1/mikopbx/astspool/outgoing/
```

# ModuleBeepCall — REST API

Руководство интегратора: как авторизоваться и запросить beep-вызов.

- [1. Общие сведения](#1-общие-сведения)
- [2. Авторизация](#2-авторизация)
- [3. Запрос звонка](#3-запрос-звонка)
- [4. Статус запроса](#4-статус-запроса)
- [5. Формат ответа и коды отказа](#5-формат-ответа-и-коды-отказа)
- [6. Защита от повторных звонков](#6-защита-от-повторных-звонков)
- [7. Примеры клиентов](#7-примеры-клиентов)
- [8. Рекомендации по интеграции](#8-рекомендации-по-интеграции)

---

## 1. Общие сведения

| Параметр | Значение |
|---|---|
| Базовый URL | `https://<адрес АТС>/pbxcore/api/module-beep-call/v1` |
| Формат | JSON (UTF-8) |
| Авторизация | `Authorization: Bearer <токен>` (раздел 2) |
| HTTP-код | `200` для любого обработанного запроса, в том числе отказа; `401` — нет авторизации |

| Метод | Путь | Назначение |
|---|---|---|
| `GET` | `/call/{number}` | Запросить звонок на номер |
| `GET` | `/call?number={number}` | То же, номер в параметре |
| `POST` | `/call` | То же, номер в теле (рекомендуется для интеграций) |
| `GET` | `/status/{id}` | Узнать, чем закончился звонок |

Все примеры ниже используют переменные:

```bash
PBX="https://pbx.example.com"                  # адрес АТС
API_KEY="d085dba69c221e95a72afa8d5fa77a45..."  # API-ключ (раздел 2.1)
```

> Если на АТС самоподписанный сертификат, добавьте к curl ключ `-k`
> (только для тестов; в боевой работе используйте доверенный сертификат).

---

## 2. Авторизация

Модуль не вводит собственной авторизации и использует штатную авторизацию REST API
MikoPBX. Маршруты модуля зарегистрированы как закрытые: запрос без действующего
токена получает **HTTP 401**:

```json
{"result":false,"data":[],"messages":{"error":["The user isn't authenticated."]}}
```

Есть три способа пройти авторизацию.

### 2.1. API-ключ (рекомендуется для CRM, 1С и скриптов)

Ключ долгоживущий, его не нужно обновлять.

**Создание в веб-интерфейсе:** «Система → API-ключи → Добавить»:

1. Описание — например, `CRM beep calls`.
2. Включите **«Полный доступ»** (`full_permissions`). См. важное примечание ниже.
3. При желании ограничьте ключ сетевым фильтром (доступ только с адресов CRM).
4. Сохраните и **скопируйте ключ сразу** — АТС хранит только его хеш и показать ключ
   повторно не сможет.

**Создание через REST API** (с самой АТС или с JWT администратора):

```bash
# 1. Сгенерировать значение ключа
curl -s -X POST "$PBX/pbxcore/api/v3/api-keys:generateKey" \
     -H "Authorization: Bearer $ADMIN_JWT"
# {"result":true,"data":{"key":"d085dba69c221e95a72afa8d5fa77a45d2fca66d34da84e14f2d106f0bbb6e56"}}

# 2. Сохранить ключ
curl -s -X POST "$PBX/pbxcore/api/v3/api-keys" \
     -H "Authorization: Bearer $ADMIN_JWT" \
     -H "Content-Type: application/json" \
     -d '{
           "description": "CRM beep calls",
           "key": "d085dba69c221e95a72afa8d5fa77a45d2fca66d34da84e14f2d106f0bbb6e56",
           "full_permissions": true,
           "networkfilterid": "none"
         }'
```

**Использование** — заголовок `Authorization: Bearer <ключ>` в каждом запросе:

```bash
curl -s -H "Authorization: Bearer $API_KEY" \
     "$PBX/pbxcore/api/module-beep-call/v1/call/79991234567"
```

> **Важно: ключ должен иметь «Полный доступ».** Ограниченные права ключа
> (`allowed_paths`) задаются только для путей вида `/api/v{N}/{ресурс}` — путь модуля
> `/pbxcore/api/module-beep-call/v1/...` под этот формат не подходит и в список прав
> не добавляется. Поэтому ключ с ограниченными правами получит **401** на запросы к
> модулю (проверено на стенде). Чтобы снизить риск полного ключа:
> - заведите для модуля **отдельный** ключ, а не используйте общий;
> - ограничьте ключ **сетевым фильтром** — адресами CRM / сервера интеграции;
> - храните ключ в секретах CRM, а не в коде.

### 2.2. JWT-токен администратора (для разовых проверок)

Короткоживущий токен (около 15 минут), выдаётся по логину и паролю администратора
веб-интерфейса:

```bash
ADMIN_JWT=$(curl -s -X POST "$PBX/pbxcore/api/v3/auth:login" \
     -H "Content-Type: application/json" \
     -d '{"login":"admin","password":"<пароль>"}' \
  | python3 -c 'import sys,json; print(json.load(sys.stdin)["data"]["accessToken"])')

curl -s -H "Authorization: Bearer $ADMIN_JWT" \
     "$PBX/pbxcore/api/module-beep-call/v1/status/1"
```

Ответ `auth:login` содержит `accessToken`, `tokenType: "Bearer"` и `expiresIn` (секунды).
По истечении срока нужно заново выполнить `auth:login`. Для постоянной интеграции
используйте API-ключ (2.1). При неверном пароле АТС считает попытки и временно
блокирует адрес (fail2ban) — не подбирайте пароль в цикле.

### 2.3. Запросы с самой АТС (localhost)

Запросы на `http://127.0.0.1/...`, выполненные на самой АТС (скрипты, cron, AGI),
проходят **без токена** — так устроено ядро MikoPBX:

```bash
curl -s "http://127.0.0.1/pbxcore/api/module-beep-call/v1/call/79991234567"
```

Это удобно для локальных сценариев, но означает, что любой процесс на АТС может
запросить звонок. Учитывайте это при установке сторонних скриптов.

### 2.4. Сводка

| Способ | Заголовок | Срок действия | Применение |
|---|---|---|---|
| API-ключ с полным доступом | `Authorization: Bearer <ключ>` | бессрочно, до удаления | CRM, 1С, внешние скрипты |
| JWT администратора | `Authorization: Bearer <accessToken>` | ~15 минут | ручные проверки, отладка |
| localhost | не нужен | — | скрипты на самой АТС |
| без токена извне | — | — | **401** |
| API-ключ с ограниченными правами | `Authorization: Bearer <ключ>` | — | **401** (см. 2.1) |

> Авторизация по API-ключам появилась в MikoPBX 2025.1. На более старых версиях ядра
> внешний доступ возможен только с сессией веб-интерфейса администратора; для
> интеграций на таких АТС вызывайте API с самой АТС (2.3) или обновите АТС.

---

## 3. Запрос звонка

АТС звонит на номер, после ответа абонента проигрывает beep и завершает вызов.

### 3.1. Параметры

| Параметр | Где | Обязательный | Описание |
|---|---|---|---|
| `number` | путь, query или тело | да | Номер телефона: 3–20 цифр, допускается один ведущий `+` (он отбрасывается) |
| `idempotencyKey` | query или тело | нет | Ключ идемпотентности: до 64 печатных символов. Повтор запроса с тем же ключом не создаёт новый звонок, а возвращает исходный (раздел 6) |

Фактически набирается **`dialPrefix` из настроек + номер**. Номер вызывающего
(«Кто») и время ожидания ответа берутся из настроек модуля — в запросе их не передают.

### 3.2. GET — номер в пути

```bash
curl -s -H "Authorization: Bearer $API_KEY" \
     "$PBX/pbxcore/api/module-beep-call/v1/call/79991234567"
```

### 3.3. GET — номер в параметре

```bash
curl -s -G -H "Authorization: Bearer $API_KEY" \
     --data-urlencode "number=+79991234567" \
     --data-urlencode "idempotencyKey=crm-order-42" \
     "$PBX/pbxcore/api/module-beep-call/v1/call"
```

> Знак `+` в query-параметре обязательно кодируйте (`%2B`), иначе он превратится
> в пробел. `--data-urlencode` делает это сам. В пути (3.2) `+` можно не передавать.

### 3.4. POST — номер в теле (рекомендуется)

```bash
curl -s -X POST -H "Authorization: Bearer $API_KEY" \
     -H "Content-Type: application/json" \
     -d '{"number":"79991234567","idempotencyKey":"crm-order-42"}' \
     "$PBX/pbxcore/api/module-beep-call/v1/call"
```

Тело может начинаться с UTF-8 BOM (типично для 1С) — он удаляется автоматически.
Поддерживается и form-data: `-d "number=79991234567"`.

Почему POST предпочтительнее GET: GET-запрос с побочным эффектом могут повторить
браузер, прокси или средство предпросмотра ссылок. От лишних звонков защищает
дедупликация (раздел 6), но POST с `idempotencyKey` надёжнее.

### 3.5. Успешный ответ

```json
{
    "result": true,
    "data": {
        "id": 36,
        "number": "79991234567",
        "dialNumber": "79991234567",
        "callerId": "beep"
    },
    "messages": [],
    "function": "",
    "processor": "Modules\\ModuleBeepCall\\bin\\WorkerBeepCall::createCall",
    "pid": 13493
}
```

| Поле | Описание |
|---|---|
| `data.id` | Идентификатор запроса — для `GET /status/{id}` |
| `data.number` | Номер из запроса без `+` |
| `data.dialNumber` | Фактически набираемый номер (префикс + номер) — он будет в поле «Кому» истории |
| `data.callerId` | Значение «Кто» на момент запроса |
| `data.duplicate` | `true`, если запрос распознан как повтор по `idempotencyKey` |

`result: true` означает, что звонок **поставлен в очередь** Asterisk, а не что абонент
ответил. Звонок начинается через доли секунды после ответа API.

### 3.6. Что происходит со звонком

```
Запрос API ──► call-файл в очередь Asterisk
               │
               ▼
АТС звонит на dialPrefix+number через исходящий маршрут (Кто = callerId)
               │ ожидание ответа до ringTimeout секунд
               ├── абонент не ответил / занято / нет маршрута ──► вызов завершён
               ▼
Абонент ответил ──► пауза 0,5 с ──► beep (~1 с) ──► АТС кладёт трубку
```

Время ответа абонента ограничено настройкой `ringTimeout` (по умолчанию 60 с).
Перезвона при неудаче нет.

---

## 4. Статус запроса

```bash
curl -s -H "Authorization: Bearer $API_KEY" \
     "$PBX/pbxcore/api/module-beep-call/v1/status/36"
```

### 4.1. Ответ во время вызова

```json
{
    "result": true,
    "data": {
        "id": 36,
        "number": "79991234567",
        "dialNumber": "79991234567",
        "callerId": "beep",
        "createdAt": "2026-12-18 12:46:07",
        "state": "in-progress",
        "disposition": "",
        "dialstatus": "",
        "src_num": "beep",
        "dst_num": "79991234567",
        "start": "2026-12-18 12:46:08.312",
        "answer": "",
        "endtime": "",
        "linkedid": "mikopbx-1797587167.97"
    }
}
```

### 4.2. Ответ после завершения

```json
{
    "result": true,
    "data": {
        "id": 37,
        "number": "79991234567",
        "dialNumber": "79991234567",
        "callerId": "BEEP-TEST",
        "createdAt": "2026-12-18 12:24:31",
        "state": "completed",
        "disposition": "ANSWERED",
        "src_num": "BEEP-TEST",
        "dst_num": "79991234567",
        "start": "2026-12-18 12:24:32.105",
        "answer": "2026-12-18 12:24:32.618",
        "endtime": "2026-12-18 12:24:34.011",
        "linkedid": "mikopbx-1797585872.53"
    }
}
```

### 4.3. Значения `state`

| `state` | Значение | Что делать |
|---|---|---|
| `pending` | Звонок в очереди Asterisk, ещё не начался | Подождать 1–2 с |
| `in-progress` | Идёт набор или разговор | Подождать |
| `completed` | Звонок завершён, итог в `disposition` | Готово |
| `unknown` | Запись в истории звонков ещё не сформирована (несколько секунд после завершения) или вызов не начался | Повторить через 3–5 с; если держится дольше `ringTimeout` + 30 с — звонок не состоялся |
| `failed` | Не удалось поставить звонок в очередь или запрос завис; причина в `error` | Проверить журнал модуля |

### 4.4. Значения `disposition` (история звонков АТС)

| `disposition` | Значение |
|---|---|
| `ANSWERED` | Абонент ответил, beep проигран |
| `NOANSWER` | Абонент не ответил за `ringTimeout` |
| `BUSY` | Занято |
| `FAILED` | Ошибка вызова (нет маршрута, отказ провайдера) |

Сразу после завершения `disposition` бывает пустым, пока запись переносится в
основную историю звонков (обычно 1–5 с). Ждите `completed` с непустым `disposition`.

### 4.5. Ошибки статуса

```json
{"result":false,"data":[],"messages":["Request '999999' not found"]}
```

Журнал запросов хранится **30 дней**, после этого `status` старых запросов вернёт
«not found» — итог по-прежнему виден в истории звонков АТС.

---

## 5. Формат ответа и коды отказа

### 5.1. Структура ответа

| Поле | Тип | Описание |
|---|---|---|
| `result` | bool | `true` — успех, `false` — отказ или ошибка |
| `data` | object | Данные ответа; при отказе — `{"reason": "<код>"}` |
| `messages` | array | Тексты ошибок для человека (язык — английский) |
| `processor`, `function`, `pid` | — | Служебные поля, на них не опирайтесь |

**HTTP-код при отказе — 200.** Так модуль совместим со старыми версиями ядра, где
нет кодов 4xx для модулей. Проверяйте `result` и `data.reason`.

### 5.2. Коды отказа (`data.reason`)

| `reason` | Причина | Повторить? |
|---|---|---|
| `invalid_number` | Номер не 3–20 цифр (с необязательным ведущим `+`) | Нет — исправить номер |
| `invalid_idempotency_key` | Ключ длиннее 64 символов или содержит управляющие символы | Нет — исправить ключ |
| `invalid_settings` | В настройках модуля некорректный `callerId` или `dialPrefix` | Нет — исправить настройки |
| `already_queued` | Звонок на этот номер уже в очереди Asterisk | Да, позже |
| `in_progress` | На этот номер уже идёт вызов | Да, после завершения |
| `cooldown` | С последнего запроса на этот номер прошло меньше `duplicateTimeout` | Да, после интервала |
| `busy` | Достигнут лимит одновременных звонков `maxConcurrent`, номер занят параллельным запросом или временная ошибка сохранения | Да, через несколько секунд |

### 5.3. Примеры отказов

Повторный запрос на тот же номер:

```json
{
    "result": false,
    "data": {"reason": "already_queued"},
    "messages": ["Call to '79991234567' is already queued"]
}
```

Некорректный номер:

```json
{
    "result": false,
    "data": {"reason": "invalid_number"},
    "messages": ["Invalid phone number. Expected 3-20 digits with optional leading \"+\""]
}
```

Интервал защиты:

```json
{
    "result": false,
    "data": {"reason": "cooldown"},
    "messages": ["Call to '79991234567' was requested less than 60s ago (id=36)"]
}
```

Модуль недоступен (воркер не запущен или перезапускается):

```json
{
    "result": false,
    "data": [],
    "messages": ["ModuleBeepCall worker is not responding"]
}
```

> Ответ «worker is not responding» после таймаута не гарантирует, что звонок не создан.
> Повторяйте такой запрос **с тем же `idempotencyKey`** — тогда второго звонка не будет.

---

## 6. Защита от повторных звонков

Модуль гарантирует: **на один номер — не больше одного звонка** за интервал защиты,
как бы часто и параллельно ни приходили запросы.

Проверки выполняются по порядку для каждого запроса:

| № | Проверка | Результат |
|---|---|---|
| 1 | `idempotencyKey` уже встречался | Возвращается исходный запрос (`duplicate: true`), звонок не создаётся |
| 2 | Номер занят параллельным запросом (блокировка не получена за 2 с) | `busy` |
| 3 | Звонок на этот номер ещё в очереди Asterisk | `already_queued` |
| 4 | Запрос на этот номер был меньше `duplicateTimeout` секунд назад | `cooldown` |
| 5 | На этот номер сейчас идёт любой вызов (по истории звонков) | `in_progress` |
| 6 | Активных звонков модуля уже `maxConcurrent` | `busy` |

Особенности:

- Сравнивается **набираемый номер** (`dialNumber`). `79991234567` и `+79991234567`
  считаются одним номером.
- Неудачные попытки поставить звонок (`state = failed`) не блокируют повтор.
- Проверка 5 учитывает любые вызовы на номер, а не только звонки модуля: если на
  номер сейчас звонит сотрудник, beep-звонок не начнётся.
- `duplicateTimeout = 0` отключает только проверку 4; проверки 3 и 5 работают всегда.

Идемпотентность на практике:

```bash
# Первый запрос — создаёт звонок
curl -s -X POST -H "Authorization: Bearer $API_KEY" -H "Content-Type: application/json" \
     -d '{"number":"79991234567","idempotencyKey":"crm-order-42"}' \
     "$PBX/pbxcore/api/module-beep-call/v1/call"
# {"result":true,"data":{"id":40,...}}

# Повтор (например, после таймаута сети) — тот же id, второго звонка нет
curl -s -X POST -H "Authorization: Bearer $API_KEY" -H "Content-Type: application/json" \
     -d '{"number":"79991234567","idempotencyKey":"crm-order-42"}' \
     "$PBX/pbxcore/api/module-beep-call/v1/call"
# {"result":true,"data":{"id":40,...,"duplicate":true}}
```

Ключ живёт столько же, сколько запись журнала (30 дней). Используйте ключ, однозначно
связанный с бизнес-событием: номер заказа, ID задачи CRM.

---

## 7. Примеры клиентов

### 7.1. Bash: звонок и ожидание итога

```bash
#!/bin/sh
PBX="https://pbx.example.com"
API_KEY="d085dba69c221e95a72afa8d5fa77a45..."
NUMBER="$1"

RESP=$(curl -s -X POST -H "Authorization: Bearer $API_KEY" \
       -H "Content-Type: application/json" \
       -d "{\"number\":\"$NUMBER\",\"idempotencyKey\":\"script-$NUMBER-$(date +%Y%m%d%H%M)\"}" \
       "$PBX/pbxcore/api/module-beep-call/v1/call")

ID=$(echo "$RESP" | python3 -c 'import sys,json; d=json.load(sys.stdin); print(d["data"].get("id","") if d.get("result") else "")')
if [ -z "$ID" ]; then
    echo "Отказ: $RESP"; exit 1
fi

for i in $(seq 1 30); do
    sleep 3
    ST=$(curl -s -H "Authorization: Bearer $API_KEY" "$PBX/pbxcore/api/module-beep-call/v1/status/$ID")
    STATE=$(echo "$ST" | python3 -c 'import sys,json; d=json.load(sys.stdin)["data"]; print(d.get("state",""), d.get("disposition",""))')
    case "$STATE" in
        "completed "?*) echo "Итог: $STATE"; exit 0 ;;
    esac
done
echo "Итог не получен: $ST"; exit 2
```

### 7.2. PHP

```php
<?php
function beepCall(string $pbx, string $apiKey, string $number, string $idempotencyKey = ''): array
{
    $ch = curl_init("$pbx/pbxcore/api/module-beep-call/v1/call");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => [
            "Authorization: Bearer $apiKey",
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode([
            'number'         => $number,
            'idempotencyKey' => $idempotencyKey,
        ]),
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code === 401) {
        throw new RuntimeException('PBX: неверный или ограниченный API-ключ');
    }
    $resp = json_decode((string)$body, true) ?: [];
    if (empty($resp['result'])) {
        $reason = $resp['data']['reason'] ?? 'unknown';
        throw new RuntimeException("PBX отказ: $reason — " . implode('; ', (array)($resp['messages'] ?? [])));
    }
    return $resp['data']; // ['id' => ..., 'dialNumber' => ..., 'callerId' => ...]
}

$call = beepCall('https://pbx.example.com', getenv('PBX_API_KEY'), '79991234567', 'crm-order-42');
echo "Запрос #{$call['id']} принят\n";
```

### 7.3. Python

```python
import time
import requests

PBX = "https://pbx.example.com"
HEADERS = {"Authorization": "Bearer d085dba69c221e95a72afa8d5fa77a45..."}

def beep_call(number: str, idempotency_key: str = "") -> int:
    r = requests.post(f"{PBX}/pbxcore/api/module-beep-call/v1/call",
                      json={"number": number, "idempotencyKey": idempotency_key},
                      headers=HEADERS, timeout=30)
    if r.status_code == 401:
        raise RuntimeError("неверный или ограниченный API-ключ")
    resp = r.json()
    if not resp.get("result"):
        raise RuntimeError(f"отказ {resp['data'].get('reason')}: {resp.get('messages')}")
    return resp["data"]["id"]

def wait_result(call_id: int, timeout: int = 120) -> dict:
    deadline = time.time() + timeout
    while time.time() < deadline:
        data = requests.get(f"{PBX}/pbxcore/api/module-beep-call/v1/status/{call_id}",
                            headers=HEADERS, timeout=30).json()["data"]
        if data.get("state") == "completed" and data.get("disposition"):
            return data
        if data.get("state") == "failed":
            return data
        time.sleep(3)
    raise TimeoutError("итог звонка не получен")

call_id = beep_call("79991234567", "crm-order-42")
print(wait_result(call_id)["disposition"])   # ANSWERED / NOANSWER / BUSY / FAILED
```

### 7.4. 1С:Предприятие

```bsl
Функция ЗапроситьBeepЗвонок(Номер, КлючИдемпотентности = "") Экспорт

    Соединение = Новый HTTPСоединение("pbx.example.com", 443,,,, 30,
        Новый ЗащищенноеСоединениеOpenSSL());

    Запрос = Новый HTTPЗапрос("/pbxcore/api/module-beep-call/v1/call");
    Запрос.Заголовки.Вставить("Authorization", "Bearer " + КлючAPI());
    Запрос.Заголовки.Вставить("Content-Type", "application/json");

    Параметры = Новый Структура("number, idempotencyKey", Номер, КлючИдемпотентности);
    Запись = Новый ЗаписьJSON;
    Запись.УстановитьСтроку();
    ЗаписатьJSON(Запись, Параметры);
    // BOM в начале тела допустим — модуль его удаляет
    Запрос.УстановитьТелоИзСтроки(Запись.Закрыть(), КодировкаТекста.UTF8);

    Ответ = Соединение.ОтправитьДляОбработки(Запрос);
    Если Ответ.КодСостояния = 401 Тогда
        ВызватьИсключение "АТС: неверный или ограниченный API-ключ";
    КонецЕсли;

    Чтение = Новый ЧтениеJSON;
    Чтение.УстановитьСтроку(Ответ.ПолучитьТелоКакСтроку());
    Результат = ПрочитатьJSON(Чтение, Истина);

    Если Не Результат["result"] Тогда
        ВызватьИсключение "АТС отказала: " + Результат["data"]["reason"];
    КонецЕсли;

    Возврат Результат["data"]["id"];

КонецФункции
```

---

## 8. Рекомендации по интеграции

1. **Всегда передавайте `idempotencyKey`**, связанный с бизнес-событием. Это
   единственная гарантия от двойного звонка при сетевых сбоях и повторах.
2. **Проверяйте `result`, а не HTTP-код.** Отказ приходит с HTTP 200.
3. **Различайте отказы.** `invalid_*` — ошибка данных, повторять бессмысленно.
   `already_queued`, `in_progress`, `cooldown`, `busy` — временные, можно повторить позже.
4. **Не опрашивайте статус чаще раза в 2–3 секунды.** Звонок длится несколько секунд,
   плюс до `ringTimeout` на ожидание ответа.
5. **Таймаут HTTP-клиента — не меньше 20 секунд.** Модуль ждёт ответа воркера до 15 с.
6. **Отдельный API-ключ с сетевым фильтром** для каждой интегрируемой системы.
7. **Ограничивайте поток на своей стороне.** Модуль отклонит лишние запросы (`busy`)
   сверх `maxConcurrent`, но не ставит их в свою очередь.

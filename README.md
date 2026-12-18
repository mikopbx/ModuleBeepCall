# ModuleBeepCall

Модуль MikoPBX: звонок по REST API — АТС звонит на указанный номер, после ответа
проигрывает **beep** и кладёт трубку.

Вызов отображается в истории звонков АТС как обычный исходящий:

- **«Кто»** — идентификатор из настроек модуля: цифровой номер или слово;
- **«Кому»** — набранный номер (префикс из настроек + номер из запроса).

## Быстрый старт

1. Установите и включите модуль, задайте в настройках «Кто звонит» и при необходимости
   префикс набора.
2. Создайте API-ключ с полным доступом: «Система → API-ключи».
3. Запросите звонок:

```bash
curl -H "Authorization: Bearer $API_KEY" \
     "https://pbx.example.com/pbxcore/api/module-beep-call/v1/call/79991234567"
```

```json
{"result": true, "data": {"id": 36, "number": "79991234567", "dialNumber": "79991234567", "callerId": "beep"}}
```

4. Узнайте итог:

```bash
curl -H "Authorization: Bearer $API_KEY" \
     "https://pbx.example.com/pbxcore/api/module-beep-call/v1/status/36"
# "state": "completed", "disposition": "ANSWERED", "src_num": "beep", "dst_num": "79991234567"
```

## REST API

| Метод | Путь | Назначение |
|---|---|---|
| `GET` | `/pbxcore/api/module-beep-call/v1/call/{number}` | Запросить звонок |
| `GET` | `/pbxcore/api/module-beep-call/v1/call?number=...` | То же |
| `POST` | `/pbxcore/api/module-beep-call/v1/call` | То же, `{"number": "...", "idempotencyKey": "..."}` |
| `GET` | `/pbxcore/api/module-beep-call/v1/status/{id}` | Итог звонка |

Авторизация: `Authorization: Bearer <API-ключ с полным доступом или JWT>`; без токена —
HTTP 401; запросы с самой АТС (127.0.0.1) — без токена.
Отказ приходит с HTTP 200, `result: false` и причиной в `data.reason`.

## Защита от повторных звонков

На один номер — не больше одного звонка: запрос отклоняется, если звонок на номер
уже в очереди (`already_queued`), идёт (`in_progress`) или с прошлого запроса прошло
меньше `duplicateTimeout` секунд (`cooldown`). Параллельные запросы на один номер
создают ровно один звонок. Повтор с тем же `idempotencyKey` возвращает исходный запрос.

## Документация

| Документ | Содержание |
|---|---|
| [docs/rest-api.md](docs/rest-api.md) | Авторизация, запрос звонка, статусы, коды отказа, примеры на curl / PHP / Python / 1С |
| [docs/user-guide.md](docs/user-guide.md) | Установка, настройки, журнал, типовые проблемы, логи |
| [docs/architecture.md](docs/architecture.md) | Устройство модуля, диалплан, CDR, защита от дублей, подводные камни |
| [docs/testing.md](docs/testing.md) | Тесты, развёртывание на стенд, отладка |

## Требования

- MikoPBX ≥ 2024.1.114 (API-ключи — с 2025.1), PHP 7.4+;
- исходящий маршрут для набираемых номеров;
- внешних зависимостей нет.

## Структура

| Каталог | Назначение |
|---|---|
| `Setup/` | Установка и удаление |
| `Lib/` | Конфиг-класс (диалплан, маршруты REST, воркер), утилиты, REST-контроллер |
| `bin/WorkerBeepCall.php` | Фоновый процесс (root): проверки, call-файлы, обслуживание |
| `agi-bin/beep-call-state.php` | После ответа: привязка вызова к журналу, удаление call-файла |
| `Models/` | Настройки `m_ModuleBeepCall`, журнал `m_BeepCalls` |
| `App/`, `public/`, `Messages/` | Веб-интерфейс и переводы (ru, en) |
| `docs/` | Документация |
| `tests/` | Unit, integration, e2e |

Лицензия — GPL-3.0-or-later.

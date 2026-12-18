# ModuleBeepCall — архитектура и ключевые решения

Документ для разработчика: как устроен модуль, почему он устроен именно так и какие
неочевидные особенности Asterisk/MikoPBX учтены. Каждое решение ниже подтверждено
на стенде (MikoPBX 2026.10, PHP 8.4).

- [1. Состав модуля](#1-состав-модуля)
- [2. Поток вызова](#2-поток-вызова)
- [3. Права доступа: почему отдельный root-воркер](#3-права-доступа-почему-отдельный-root-воркер)
- [4. Воркер WorkerBeepCall](#4-воркер-workerbeepcall)
- [5. Call-файл](#5-call-файл)
- [6. Диалплан](#6-диалплан)
- [7. История звонков (CDR)](#7-история-звонков-cdr)
- [8. Защита от дублей](#8-защита-от-дублей)
- [9. Данные](#9-данные)
- [10. Обслуживание и самовосстановление](#10-обслуживание-и-самовосстановление)
- [11. Неочевидные особенности (подводные камни)](#11-неочевидные-особенности-подводные-камни)
- [12. Совместимость](#12-совместимость)

---

## 1. Состав модуля

```
ModuleBeepCall/
├── module.json                      описание модуля (min_pbx_version 2024.1.114)
├── composer.json                    PSR-4: Modules\ModuleBeepCall\ → /
├── Setup/PbxExtensionSetup.php      установка: таблицы из аннотаций, регистрация, меню
├── Lib/
│   ├── BeepCallConf.php             конфиг-класс ядра: диалплан, REST-маршруты, воркер, cron
│   ├── BeepCallMain.php             утилиты: настройки, валидация, нормализация, пути
│   ├── Logger.php                   лог с ротацией (10 MB × 5), без внешних зависимостей
│   ├── MikoPBXVersion.php           совместимость Phalcon 4/5
│   └── RestAPI/Controllers/
│       └── ApiController.php        REST-контроллер (www) → IPC воркеру
├── bin/WorkerBeepCall.php           root-воркер: IPC, дедупликация, call-файлы, обслуживание
├── agi-bin/beep-call-state.php      AGI после ответа: linkedid + удаление call-файла
├── Models/
│   ├── ModuleBeepCall.php           настройки (m_ModuleBeepCall)
│   └── BeepCalls.php                журнал запросов (m_BeepCalls)
├── App/                             веб-интерфейс: контроллер, форма, Volt, провайдеры
├── Messages/                        переводы ru, en
├── public/assets/                   логотип, JS формы
├── db/                              module.db (SQLite модуля)
├── docs/                            документация
└── tests/                           unit, integration, e2e
```

Конфиг-класс ядро находит по соглашению: `Modules\{ID}\Lib\{ID без "Module"}Conf` →
`Modules\ModuleBeepCall\Lib\BeepCallConf`. Переименовывать класс нельзя.

## 2. Поток вызова

```
Клиент ──HTTP──► nginx ──► php-fpm (пользователь www)
                             │ ApiController::getCallAction / postCallAction
                             │ Beanstalk IPC, ожидание ответа до 15 с
                             ▼
                 WorkerBeepCall (root, один процесс)
                             │ 1. валидация номера и настроек
                             │ 2. защита от дублей (раздел 8)
                             │ 3. запись в журнал m_BeepCalls (state=pending)
                             │ 4. call-файл → astspool/outgoing/beepcall-{id}-{номер}.call
                             ▼
                 Asterisk pbx_spool
                             │ Local/{номер}@beep-call-outgoing  (нога ;2 — наружу)
                             ▼
     [beep-call-outgoing] CALLERID ← M_BEEP_CALLER_ID ──► [outgoing] ──► маршрут провайдера
                             │ Dial(PJSIP/...) ── абонент ответил
                             ▼
     нога ;1 → [beep-call-play]: Answer → AGI → Wait(0.5) → Playback(beep) → Hangup
                             │ AGI: linkCall(id, linkedid) + удаление call-файла
                             ▼
     события ядра (dial, dial_answer, hangup_chan) ──► CDR: cdr (tmp) ──► cdr_general
```

Канал call-файла — `Local`: у него две ноги. Нога `;2` исполняет `[beep-call-outgoing]`
и через штатный `[outgoing]` набирает внешний номер. Когда абонент отвечает, нога `;1`
попадает в контекст из call-файла (`Context: beep-call-play`) и проигрывает beep в
сторону абонента через мост Local-канала.

Так вызов идёт **через обычные исходящие маршруты**: работают выбор провайдера,
обработка префиксов, кастомные контексты (`all-outgoing-custom` и т.п.) и, главное,
**штатная запись в историю звонков** — модуль ничего не пишет в CDR сам.

## 3. Права доступа: почему отдельный root-воркер

Проверено на стенде:

| Объект | Владелец / права | Кто может писать |
|---|---|---|
| `{astspooldir}/outgoing` | `root:root 755` | только root |
| php-fpm (REST-контроллеры модулей) | пользователь `www` | — |
| `WorkerApiCommands` (обработчик `moduleRestAPICallback`) | root | — |
| Воркеры модулей (запускает `WorkerSafeScriptsCore`) | root | — |
| `cdr.db` (история звонков) | `root:root 644`, WAL | www не может даже читать |

Следствия:

1. REST-контроллер (www) **не может** создать call-файл — нужна передача в root.
2. Есть два root-пути: `moduleRestAPICallback` через `WorkerApiCommands` или
   собственный воркер. Выбран **собственный воркер**:
   - `WorkerApiCommands` — несколько параллельных процессов (3 на стенде), а запись в
     SQLite модуля из нескольких писателей — путь к «замороженной» базе (известный
     инцидент ModuleAutoDialer, 17 часов без записи);
   - один воркер выполняет проверки «нет ли дубля» и создание звонка **строго
     последовательно** — гонки исключены самой архитектурой;
   - механизм Beanstalk одинаков на старых и новых ядрах (`WorkerApiCommands` в 2025
     перешёл на Redis и изменил поведение).
3. Чтение истории звонков (`status`, проверка активного вызова) тоже выполняет
   воркер — у www нет прав на `cdr.db`.

`moduleRestAPICallback` оставлен только для действия `CHECK` (ядро проверяет статус
модуля в веб-интерфейсе): он пингует воркер.

## 4. Воркер WorkerBeepCall

- Регистрация: `BeepCallConf::getModuleWorkers()` → `CHECK_BY_BEANSTALK`. Ядро
  (`WorkerSafeScriptsCore`) запускает воркер и перезапускает при падении (проверено:
  после `kill` воркер поднимается в течение минуты).
- IPC: очередь Beanstalk с именем класса. `WorkerBeepCall::invoke($func, $args, $wait, $timeout)`
  отправляет JSON, воркер отвечает `serialize()` массива. Ответ десериализуется с
  `allowed_classes => []` — объекты из ответа не создаются.
- Белый список методов IPC: `createCall`, `linkCall`, `getStatus`, `ping`.
- Любое исключение в методе ловится в `onEvents()`: незакрытая транзакция
  откатывается (`rollBackLeakedTransaction`), ошибка пишется в лог, клиент получает
  `result: false`. Исключение не может «повесить» базу или уронить воркер.
- Сохранение моделей — `saveWithRetry()`: 5 попыток с паузой 0,3 с (блокировка
  SQLite — временная ошибка).
- Раз в минуту из главного цикла — `maintenance()` (раздел 10).
- Лог: `{logDir}/ModuleBeepCall/WorkerBeepCall.log`.

## 5. Call-файл

```
Channel: Local/{dialNumber}@beep-call-outgoing
Callerid: "{callerId}" <{callerId}>
MaxRetries: 0
WaitTime: {ringTimeout}
Context: beep-call-play
Extension: s
Priority: 1
Archive: no
Setvar: __DISABLE_ANNONCE=1
Setvar: __M_BEEP_CALL_ID={id}
Setvar: __M_BEEP_CALLER_ID={callerId}
Setvar: __M_BEEP_CALL_FILE=beepcall-{id}-{dialNumber}.call
```

| Строка | Назначение |
|---|---|
| `MaxRetries: 0` | Без повторов: один запрос — одна попытка. Проверено: при удерживаемом файле вызов не повторяется |
| `WaitTime` | Ограничивает ожидание ответа. В контексте провайдера `Dial` вызывается с таймаутом 600 с, поэтому фактический предел — `ringTimeout` |
| `Callerid` | Нужен для имени/номера Local-канала, но **точное** значение «Кто» задаётся в диалплане (см. 11.1) |
| `__DISABLE_ANNONCE` | Отключает оповещение о записи разговора для этих вызовов |
| `__M_BEEP_CALL_ID` | Связь канала с записью журнала; признак «это вызов модуля» для хуков диалплана |
| `__M_BEEP_CALLER_ID` | Точное значение «Кто» для `CALLERID(num)` |
| `__M_BEEP_CALL_FILE` | Имя файла для удаления в AGI после ответа |

Префикс `__` делает переменную наследуемой всеми порождёнными каналами.

**Создание файла** (`WorkerBeepCall::writeCallFile`):

1. `tempnam()` в `{core.tempDir}/ModuleBeepCall/` — **вне** каталога spool (см. 11.3).
2. `rename()` в `outgoing/beepcall-{id}-{dialNumber}.call` — атомарно, если каталоги
   на одной файловой системе (на стенде — да).
3. Если `rename()` не удался (разные ФС): `mv` во временное имя `*.tmp` внутри spool
   (pbx_spool берёт только `*.call`), затем атомарный `rename()` в `.call`.
4. При любой ошибке запись журнала получает `state = failed`, временные файлы
   удаляются, клиент получает `busy`.

## 6. Диалплан

Генерируется в `BeepCallConf::extensionGenContexts()`:

```
[beep-call-outgoing]
exten => _[0-9*#+a-zA-Z]!,1,NoOp(--- ModuleBeepCall originate ---)
    same => n,ExecIf($["${M_BEEP_CALLER_ID}x" != "x"]?Set(CALLERID(num)=${M_BEEP_CALLER_ID}))
    same => n,ExecIf($["${M_BEEP_CALLER_ID}x" != "x"]?Set(CALLERID(name)=${M_BEEP_CALLER_ID}))
    same => n,Set(__QUEUE_SRC_CHAN=${CHANNEL})
    same => n,Set(__FROM_CHAN=${CHANNEL})
    same => n,Goto(outgoing,${EXTEN},1)
exten => _[hit],1,Hangup()

[beep-call-play]
exten => s,1,NoOp(--- ModuleBeepCall: play beep ---)
    same => n,Answer()
    same => n,AGI({moduleDir}/agi-bin/beep-call-state.php)
    same => n,Wait(0.5)
    same => n,Playback(beep)
    same => n,Hangup()
exten => _[hit],1,Hangup()
```

И хук после `Dial` в каждом контексте провайдера
(`BeepCallConf::generateOutRoutAfterDialContext()`):

```
same => n,ExecIf($["${M_BEEP_CALL_ID}x" != "x"]?Gosub(hangup_chan,${EXTEN},1))
```

| Элемент | Зачем |
|---|---|
| `Set(CALLERID...)` | Восстанавливает точный `callerId` (11.1) |
| `QUEUE_SRC_CHAN`, `FROM_CHAN` | Ядро по ним определяет канал-источник для CDR (паттерн ModuleAutoDialer `dialer-out-originate-outgoing`) |
| `Goto(outgoing,...)` | Штатный исходящий контекст: маршруты, префиксы, CDR |
| `_[hit]` | Корректно завершает служебные расширения `h`, `i`, `t` |
| `Wait(0.5)` | Даёт медиа-потоку установиться — иначе начало сигнала может обрезаться |
| `Playback(beep)` | Стандартный звук Asterisk; есть в `ru-ru` и `en-en`, язык берётся из настроек АТС |
| Хук `hangup_chan` | Закрывает строку CDR с корректным статусом набора; гейт по `M_BEEP_CALL_ID` не затрагивает чужие вызовы |

Диалплан перегенерируется ядром при включении/выключении модуля
(`onAfterModuleEnable` / `onAfterModuleDisable` → `PBX::dialplanReload()`) и при любых
изменениях конфигурации АТС.

## 7. История звонков (CDR)

Модуль **не пишет в CDR**. Запись создают штатные Lua-обработчики ядра
(`extensions.lua`) и `WorkerCallEvents`:

| Событие | Где | Что пишется |
|---|---|---|
| `event_dial` | `Gosub(dial)` в контексте провайдера | `src_num = CALLERID(num)` → **«Кто»**, `dst_num = EXTEN` → **«Кому»**, `start`, `linkedid` |
| `event_dial_answer` | `U(dial_answer)` в `Dial` | `answer` (модуль **не** ставит `OFF_ANSWER_SUB`, иначе время ответа не фиксируется) |
| `hangup_chan` | hangup-handler канала провайдера + хук модуля | `endtime`, статус |
| `LINKEDID_END` | ядро | финализация, перенос `cdr` → `cdr_general` |

Проверено в E2E: `src_num = BEEP-TEST`, `dst_num = 998 + номер`, `disposition = ANSWERED`,
запись есть в `cdr_general` с тем же `linkedid`.

`CALLERID(num)` на исходящем пути ядро не перезаписывает (`set_from_peer` вызывается
только во входящих и внутренних контекстах), поэтому значение из
`[beep-call-outgoing]` доходит до `event_dial` без изменений. Провайдер может
подменить номер **на сигнальном уровне** (в SIP), но в истории АТС останется значение
модуля.

`GET /status/{id}` ищет запись так:

1. По `linkedid` (его сохраняет AGI после ответа) — точное совпадение.
2. Если `linkedid` нет (абонент не ответил) — по `dst_num = dialNumber`,
   `src_num = callerId`, `start >= createdAt`.
3. Сначала в `cdr_general` (там есть `disposition`), затем в `cdr` (tmp: идущие и
   только что завершённые вызовы — у них `disposition` ещё пустой).

## 8. Защита от дублей

Реализована в `WorkerBeepCall::createCall()`. Порядок проверок:

```
нормализация номера (срезать ведущий +) → dialNumber = dialPrefix + number
│
├─ 1. idempotencyKey найден в журнале ─────────────► вернуть исходный id (duplicate:true)
├─ 2. flock(LOCK_EX|LOCK_NB) на lock-{dialNumber},
│     повтор 100 мс, дедлайн 2 с ─────── не взят ──► busy
├─ 3. в spool есть ^beepcall-\d+-{dialNumber}\.call$ ► already_queued
├─ 4. журнал: dialNumber, state≠failed,
│     createdAt ≥ now − duplicateTimeout ───────────► cooldown
├─ 5. cdr (tmp): dst_num = dialNumber, endtime = '' ► in_progress
├─ 6. активных звонков модуля ≥ maxConcurrent ─────► busy
│
└─ журнал (pending) → call-файл → ответ {id}
```

Почему так:

| Решение | Причина |
|---|---|
| Один воркер | Главная гарантия: проверки и создание выполняются последовательно, гонки невозможны |
| `flock` | Страховка на случай, когда при перезапуске кратковременно живут два воркера. `LOCK_NB` с дедлайном — чтобы никогда не ждать бесконечно |
| Регулярка вместо `glob()` | `glob("beepcall-*-123.call")` ложно совпадёт с `beepcall-7-999123.call`; префикс с `*`/`#` сломал бы шаблон. Поэтому префикс — только цифры, а сравнение — по точной регулярке |
| Нормализация `+` | Контекст `[outgoing]` срезает ведущий `+`; без нормализации журнал, дедупликация и CDR работали бы с разными строками |
| Cooldown по журналу | Закрывает окно «call-файл уже забран Asterisk, а строки CDR ещё нет» и защищает от повторного звонка сразу после завершения |
| Проверка CDR по номеру | Не звонить на номер, с которым уже идёт любой разговор |
| Подсчёт активных для `maxConcurrent` | Файлы в spool + записи с активным вызовом по `linkedid` + свежие записи (30 с) без `linkedid`. Завершённые звонки не считаются (иначе лимит «залипал» на 5 минут) |
| `failed` не блокирует | Ошибка создания не должна запрещать повтор |

Проверено тестами: повтор на тот же номер → `already_queued`; 3 параллельных
запроса → ровно 1 звонок; повтор с тем же `idempotencyKey` → тот же `id`.

## 9. Данные

### m_ModuleBeepCall — настройки (пишет веб-интерфейс)

| Поле | Тип | По умолчанию | Ограничения |
|---|---|---|---|
| `callerId` | string | `beep` | `^[0-9a-zA-Zа-яА-ЯёЁ+_-]{1,32}$` — без пробелов, кавычек, переводов строки (защита от инъекции в call-файл) |
| `dialPrefix` | string | пусто | `^[0-9]{0,10}$` — только цифры; некорректное значение отклоняется, а не «чистится» |
| `ringTimeout` | int | 60 | приводится к 5…600 |
| `duplicateTimeout` | int | 60 | ≥ 0, 0 — отключить cooldown |
| `maxConcurrent` | int | 5 | ≥ 1 |

### m_BeepCalls — журнал запросов (пишет только воркер)

| Поле | Описание |
|---|---|
| `id` | идентификатор запроса (возвращается клиенту) |
| `phone` | номер из запроса без `+` |
| `dialNumber` | префикс + номер (индекс) |
| `callerId` | «Кто» на момент запроса |
| `createdAt` | `Y-m-d H:i:s` (индекс) |
| `callFile` | имя call-файла |
| `state` | `pending` / `failed` |
| `error` | причина `failed` |
| `idempotencyKey` | ключ идемпотентности (уникальный индекс, NULL если не передан) |
| `linkedId` | `linkedid` вызова Asterisk (заполняет AGI после ответа) |

Итог звонка в журнале не дублируется — он берётся из истории звонков АТС.

Схема создаётся из аннотаций моделей (`createSettingsTableByModelsAnnotations`);
SQL-миграций нет. Новое поле — аннотация в модели + переустановка/обновление модуля.

## 10. Обслуживание и самовосстановление

`WorkerBeepCall::maintenance()`, раз в минуту:

| Задача | Условие | Действие |
|---|---|---|
| Протухшие call-файлы | файл модуля старше `ringTimeout + 120` с | удалить — иначе после рестарта Asterisk он «выстрелил» бы старым звонком |
| Зависшие запросы | `pending` старше 300 с и нет активного вызова | `state = failed`, `error = stuck timeout` |
| Lock-файлы | старше суток | удалить |
| Журнал | старше 30 дней | удалить |

Дополнительно cron (страховка, если воркер не работает), каждые 5 минут:

```
find {astspooldir}/outgoing -maxdepth 1 -name 'beepcall-*.call' -mmin +15 -delete
```

## 11. Неочевидные особенности (подводные камни)

Всё ниже найдено при отладке на стенде; без этих решений модуль работал неправильно.

### 11.1. Asterisk «чистит» Callerid в call-файле

Поле `Callerid: "BEEP-TEST" <BEEP-TEST>` Asterisk разбирает как телефонный номер и
выбрасывает недопустимые символы — в истории получалось `BEEPTEST`.
**Решение:** точное значение передаётся переменной `M_BEEP_CALLER_ID` и
устанавливается в `[beep-call-outgoing]` через `Set(CALLERID(num)=...)`. Проверено:
`src_num = BEEP-TEST`.

### 11.2. pbx_spool не всегда удаляет call-файл при Local-канале

После успешного звонка файл оставался в `outgoing` с временем изменения в будущем
(pbx_spool держит его под возможный повтор). Повторного звонка нет (`MaxRetries: 0`),
но «висящий» файл давал ложный `already_queued` и вечный `pending` в статусе.
**Решение:** AGI `beep-call-state.php` удаляет файл сразу после ответа абонента;
`status` опирается в первую очередь на историю звонков, а не на наличие файла;
для неотвеченных звонков файл убирает `maintenance()` по TTL.

### 11.3. pbx_spool удаляет «чужие» файлы в каталоге outgoing

Сначала временный файл создавался прямо в `outgoing` и переименовывался в `.call`.
Под нагрузкой pbx_spool (следит за каталогом через inotify) успевал удалить временный
файл до `rename()` — запрос падал. **Решение:** временный файл создаётся вне spool
(`{core.tempDir}/ModuleBeepCall/`), в spool попадает только готовый `.call`.

### 11.4. Ограниченные API-ключи не работают с маршрутами модуля

Права ключа (`allowed_paths`) задаются только путями формата `/api/v{N}/{ресурс}`.
Путь модуля `/pbxcore/api/module-beep-call/v1/...` этому формату не соответствует —
ключ с ограниченными правами получает 401. Нужен ключ с полным доступом
(подробности и меры снижения риска — [rest-api.md, 2.1](rest-api.md#21-api-ключ-рекомендуется-для-crm-1с-и-скриптов)).
Перевод на формат `/pbxcore/api/v3/modules/...` (ApiResource) позволил бы ограничивать
ключи, но потребовал бы min_pbx_version ≥ 2025.

### 11.5. `echoResponse` — не метод базового контроллера

В ModuleAutoDialer `echoResponse()` — собственный приватный метод, а не метод
`ModulesControllerBase`. Вызов несуществующего метода — фатальная ошибка, после
которой **ядро автоматически отключает модуль** (`disableReason = DisabledByException`).
В модуле метод реализован в `ApiController`.

### 11.6. NULL из базы и строгая типизация PHP 8

Пустые поля SQLite приходят в модель как `null`; передача `null` в параметр `string`
в PHP 8 — `TypeError`. Везде, где поле модели идёт в типизированный метод,
стоит явное `(string)`.

### 11.7. OPcache при обновлении файлов «на горячую»

На АТС `opcache.validate_timestamps` выключен. После замены PHP-файлов модуля
долгоживущие процессы (php-fpm, `WorkerApiCommands`, воркеры) продолжают исполнять
старый код — в том числе **перегенерируют extensions.conf старой версией** конфиг-класса
при любом изменении конфигурации АТС. При обновлении через установку модуля ядро
перезапускает всё само; при ручной заливке файлов нужен перезапуск
(см. [testing.md](testing.md#обновление-файлов-на-стенде)).

### 11.8. Валидация до нормализации

`ltrim($number, '+')` срезает все плюсы подряд, и `++7999...` проходил проверку.
Номер проверяется регуляркой `^\+?[0-9]{3,20}$` **до** нормализации.

## 12. Совместимость

| Аспект | Решение |
|---|---|
| PHP | Код совместим с 7.4: нет `match`, `?->`, `str_starts_with`, `readonly`, `enum` |
| Phalcon 4 / 5 | `Lib/MikoPBXVersion.php` выбирает классы DI и Logger по версии АТС |
| Модели CDR | `CallDetailRecordsTmp` используется через `class_exists()` |
| HTTP-коды | Отказы — HTTP 200 + `result:false`: в старых ядрах у модулей нет `httpCode` |
| Авторизация | API-ключи — с MikoPBX 2025.1; на старых ядрах — сессия администратора или localhost |
| Звук | `beep` из стандартного набора звуков Asterisk |
| Внешние зависимости | Нет (`vendor/` не нужен) |

Стенд для проверки — MikoPBX 2026.10.17 / PHP 8.4. Минимальная версия 2024.1.114
заявлена по совместимости используемых механизмов (воркеры модулей, Beanstalk IPC,
`getPBXCoreRESTAdditionalRoutes`, `generateOutRoutAfterDialContext`), на стенде этой
версии модуль не проверялся.

# LLGW — LLM API Proxy с динамическим роутингом

OpenAI-совместимый прокси, который распределяет запросы между несколькими
провайдерами/ключами по приоритетам, отслеживает rate limit и автоматически
делает failover.

**Точка входа:** <http://localhost:8100> (nginx). Всё остальное — внутренние
сервисы docker compose.

---

## Что реализовано

### Backend (Symfony 7.4, PHP 8.3, Doctrine ORM 3, Percona 8)

- Сущности `Provider`, `ApiKey`, `ModelConfig` + миграция.
- `RouterService` — выбор кандидатов по правилам:
  1. глобальный `provider.priority` (меньше — выше);
  2. `model_config.priority` (меньше — выше);
  3. наименьший `rate_limit_remaining` (неизвестный лимит — в конце);
  4. внутри провайдера ключи — по порядку создания: работаем основным ключом,
     пока он не исчерпает лимит, затем переходим к следующему.
- `ChatCompletionProxy`:
  - `model: "auto"` — выбирает лучшего кандидата и подменяет модель в запросе;
  - `429` → ключ помечается `exhausted`, пробуется следующий ключ;
  - время сброса лимита берётся из `Retry-After` / `X-RateLimit-Reset`, а если в теле
    ошибки есть точная дата («next 7-day period starts on 27 Oct 2026 at 09:17 UTC») —
    из неё; выбирается более позднее из двух значений;
  - все ключи провайдера исчерпаны → следующий провайдер;
  - `5xx`/транспортные ошибки → retry с экспоненциальным backoff, затем failover;
  - **ошибки внутри успешного ответа (HTTP 200)**: если SSE-поток начинается с события
    `data: {"error":{...}}` или JSON-тело содержит топ-уровневое поле `"error"`,
    прокси распознаёт это как ошибку, логировает реальный статус из тела (502 и т.п.),
    пробрасывает failover; при исчерпании всех кандидатов возвращает нормализованную
    ошибку 5xx вместо «все провайдеры исчерпаны» (429);
  - успешный ответ → разбор `X-RateLimit-*` / `Retry-After` в БД;
  - `stream: true` → SSE-проксирование (`X-Accel-Buffering: no`).
  - у провайдера можно выключить reasoning: `openai` (`reasoning_effort: none`),
    `openrouter` (`reasoning.enabled: false`), `qwen` (`enable_thinking: false`),
    `glm` (`thinking.type: disabled`) или произвольный JSON; настройка провайдера
    переопределяет reasoning-поля клиента;
  - заголовки ответа провайдера с префиксом `X-*` (rate limit, request id) пробрасываются
    клиенту; прокси добавляет свои `X-Llgw-Provider` и `X-Llgw-Model`.
- OpenAI API: `POST /v1/chat/completions`, `GET /v1/models`.
- Лог обращений к провайдерам: статус, модель, ключ, длительность пишутся всегда,
  тело ответа — только при ошибке (см. `request_log`).
- Admin API: полный CRUD провайдеров, моделей, ключей + `exhaust`/`reset` + метрики + лог запросов
  + прямой чат с выбранным провайдером для UI-плейграунда.
- Health check с проверкой БД.
- Unit-тесты на роутинг, failover, парсинг лимитов и шифрование ключей (99 тестов).

### Frontend (React 18 + Vite 5 + TypeScript)

- `Dashboard` — провайдеры, модели, ключи, rate limit (зелёный/жёлтый/красный),
  автообновление каждые 10 секунд.
- `Провайдеры` — создание/удаление, переход к настройкам.
- `Провайдер` — редактирование, модели (приоритет, streaming), ключи
  (маска, статус, остаток, reset), кнопки Exhaust / Reset для тестов,
  лог запросов (статус, модель, длительность, тело ответа при ошибке).
- `Чаты` — песочница: выбор провайдера, загрузка всех его моделей по API-ключу
  с фильтром, добавление выбранной модели в пул и диалог с ней. История живёт
  только в памяти вкладки и исчезает после перезагрузки страницы; есть кнопка
  сброса чата и несколько параллельных диалогов.

### Инфраструктура

- `docker-compose.yml`: backend (PHP-FPM), frontend (Vite), db (Percona 8.4), nginx.
- Исходники монтируются volume, vendor/node_modules живут в контейнерах.
- Backend запускается от UID хоста (`${UID:-1000}`), чтобы файлы не принадлежали root.
- OpenAPI-спека: [`openapi.yaml`](./openapi.yaml) — доступна по `http://localhost:8100/openapi.yaml`.

---

## Быстрый старт

```bash
# 1. Собрать и поднять всё (при первом старте entrypoint сам выполнит
#    composer install и применит миграции)
docker compose up -d --build

# 2. Открыть UI
xdg-open http://localhost:8100
```

Если зависимости/миграции нужно обновить вручную:

```bash
docker compose exec backend composer install
docker compose exec backend php bin/console doctrine:migrations:migrate --no-interaction
```

Проверка:

```bash
curl http://localhost:8100/health
# {"status":"ok","database":"ok","time":"..."}
```

Порты:

| Сервис            | Порт                      |
|-------------------|---------------------------|
| nginx (вход)      | `8100`                    |
| backend PHP-FPM   | только внутри сети (`9000`) |
| frontend Vite     | только внутри сети (`3000`) |
| Percona           | только внутри сети (`3306`) |

Остановить: `docker compose down` (данные БД сохраняются в volume `percona_data`).

---

## Использование через UI

1. **Провайдеры → + Добавить провайдера**: имя, base URL, приоритет.
   `base_url` можно указывать в любом из трёх форматов:

   | Что ввели | Куда пойдёт запрос |
   |---|---|
   | `https://api.openai.com` (корень) | `https://api.openai.com/v1/chat/completions` |
   | `https://api.z.ai/api/paas/v4` (база с версией) | `https://api.z.ai/api/paas/v4/chat/completions` |
   | `https://api.z.ai/api/paas/v4/chat/completions` (готовый endpoint) | используется как есть |

   Версионные базы (`/v1`, `/v4`, `/v1beta/openai`) распознаются автоматически:
   к ним добавляется только `/chat/completions`, без лишнего `/v1`.
2. Внутри провайдера добавьте **модель** (`model_name`, приоритет, streaming).
3. Добавьте **ключ** (хранится зашифрованным, отображается маской).
4. Повторите для второго провайдера с другим приоритетом — можно проверить failover.
5. Запросы:

```bash
curl http://localhost:8100/v1/chat/completions \
  -H 'Content-Type: application/json' \
  -d '{"model":"auto","messages":[{"role":"user","content":"Привет"}]}'
```

```bash
# Стриминг
curl -N http://localhost:8100/v1/chat/completions \
  -H 'Content-Type: application/json' \
  -d '{"model":"auto","messages":[{"role":"user","content":"Привет"}],"stream":true}'
```

```bash
# Список моделей
curl http://localhost:8100/v1/models
```

Заголовки ответа: провайдерские `X-*` (`X-RateLimit-*`, `X-Request-Id` и т.п.)
пробрасываются как есть, плюс прокси добавляет свои:

```bash
curl -sD - -o /dev/null http://localhost:8100/v1/chat/completions \
  -H 'Content-Type: application/json' \
  -d '{"model":"auto","messages":[{"role":"user","content":"Привет"}]}' \
  | grep -i '^x-'
# X-Llgw-Provider: OpenAI
# X-Llgw-Model: gpt-4o
# x-ratelimit-remaining: 42
```

---

## Локальная проверка failover (mock-провайдер)

В репозитории есть готовый mock: `backend/tests/mock/provider.php`.

```bash
# запустить mock внутри backend-контейнера на 9099
docker compose exec -d backend php -S 0.0.0.0:9099 tests/mock/provider.php
```

Поведение по ключу:

| Ключ            | Ответ                                            |
|-----------------|--------------------------------------------------|
| `key-a-1`       | `429` + `Retry-After: 30`                        |
| `key-a-2`       | `200`, `X-RateLimit-Remaining: 42`               |
| `key-b-1`       | `200`, `X-RateLimit-Remaining: 7`                |
| `key-500-1`     | `500` (проверка retry)                           |
| `key-free-tier` | `429` + `Retry-After: 3600`, точное время сброса — только в теле ответа |
| `key-sse-error` | `200 SSE с ошибкой в первом событии (Routeway)` |
| `key-json-error`| `200 JSON с ошибкой в теле`                      |

Пример сценария:

```bash
# провайдер A (priority 10) с ключами key-a-1 и key-a-2
# провайдер B (priority 50) с ключом key-b-1
# оба с моделью mock-gpt

curl -s localhost:8100/v1/chat/completions -H 'Content-Type: application/json' \
  -d '{"model":"auto","messages":[{"role":"user","content":"hi"}]}'
```

Ожидаемо: `key-a-1` получает 429 и уходит в `exhausted`, ответ отдаёт `key-a-2`.
Если исчерпать оба ключа A (`POST /admin/providers/{id}/keys/{keyId}/exhaust`),
запрос обслуживает провайдер B.

Проверка точного сброса: ключ `key-free-tier` отвечает 429 с `Retry-After: 3600`,
но в теле указано точное начало следующего 7-дневного окна. Ключ уйдёт в `exhausted`
до времени из текста, а не на час, — это видно в админке в колонке «Сброс»
(точная дата показывается во всплывающей подсказке).

---

## Реальный провайдер на хосте (LM Studio / Ollama / llama.cpp)

Контейнер backend видит хост через `host.docker.internal` (в compose добавлен
`extra_hosts: host-gateway`). Но сервер на хосте должен слушать не только loopback:

```bash
# LM Studio: разрешить подключения из docker-сети
lms server start --bind 0.0.0.0 --port 8001
```

Затем в UI добавьте провайдера:

- **Base URL:** `http://host.docker.internal:8001`
- **Модель:** например `gemma4-e2b-microfantasy-v1`, streaming — включить
- **Ключ:** любой, который принимает сервер (`123` для LM Studio)

Проверка:

```bash
curl http://localhost:8100/v1/models
curl http://localhost:8100/v1/chat/completions \
  -H 'Content-Type: application/json' \
  -d '{"model":"auto","messages":[{"role":"user","content":"Say hi"}],"max_tokens":128}'
```

Если сервер отвечает `connection refused` из контейнера — проверьте, что он
слушает `0.0.0.0`, а не `127.0.0.1` (`ss -ltnp | grep <port>`).

---

## Admin API

Полное описание — в `openapi.yaml`. Кратко:

| Метод | Путь | Назначение |
|-------|------|-----------|
| GET/POST | `/admin/providers` | список / создание |
| GET/PATCH/DELETE | `/admin/providers/{id}` | чтение / обновление / удаление |
| GET/POST | `/admin/providers/{id}/models` | модели провайдера |
| PATCH/DELETE | `/admin/providers/{id}/models/{modelId}` | изменение / удаление модели |
| GET/POST | `/admin/providers/{id}/keys` | ключи провайдера |
| DELETE | `/admin/providers/{id}/keys/{keyId}` | удалить ключ |
| POST | `/admin/providers/{id}/keys/{keyId}/exhaust` | пометить exhausted (`{"seconds":60}`) |
| POST | `/admin/providers/{id}/keys/{keyId}/reset` | сбросить лимит |
| GET | `/admin/providers/{id}/logs` | лог обращений (`limit`, `only_errors`) |
| DELETE | `/admin/providers/{id}/logs` | очистить лог провайдера |
| POST | `/admin/providers/{id}/chat/completions` | прямой чат с провайдером (playground, `model` может быть вне пула) |
| GET | `/admin/metrics` | сводка для dashboard |

Пример:

```bash
# создать провайдера
curl -X POST localhost:8100/admin/providers -H 'Content-Type: application/json' \
  -d '{"name":"OpenAI","base_url":"https://api.openai.com","priority":10}'

# добавить модель (id из ответа выше)
curl -X POST localhost:8100/admin/providers/<id>/models -H 'Content-Type: application/json' \
  -d '{"model_name":"gpt-4o","priority":10,"supports_streaming":true}'

# добавить ключ
curl -X POST localhost:8100/admin/providers/<id>/keys -H 'Content-Type: application/json' \
  -d '{"key":"sk-..."}'
```

---

## Тесты

```bash
docker compose exec backend vendor/bin/phpunit
```

Покрыто:

- сортировка кандидатов по приоритетам провайдера/модели;
- пропуск неактивных провайдеров и провайдеров без доступных ключей;
- фильтрация по модели и поддержке streaming;
- порядок ключей по `created_at` (основной ключ работает до исчерпания лимита)
  и автоматическое «оживание» после reset;
- 429 → exhausted → следующий ключ → следующий провайдер;
- retry на 5xx;
- `model: auto` → подмена модели в запросе к провайдеру;
- разбор `X-RateLimit-*`, `Retry-After`, `anthropic-ratelimit-*`;
- время сброса из тела ошибки: человекочитаемые даты, ISO 8601, JSON-поля
  (`resets_at`, `retry_after`), относительные «in 2 hours», выбор более позднего
  из заголовка и тела;
- шифрование/дешифрование ключей.

---

## Структура проекта

```
llgw/
├── backend/                 # Symfony
│   ├── src/
│   │   ├── Controller/
│   │   │   ├── V1/          # /v1/chat/completions, /v1/models, /health
│   │   │   └── Admin/       # /admin/*
│   │   ├── Entity/          # Provider, ApiKey, ModelConfig, RequestLog
│   │   ├── Repository/
│   │   ├── Service/         # RouterService, ChatCompletionProxy, UpstreamClient,
│   │   │                    # RateLimitParser, KeyCipher, ApiPresenter, RequestLogger
│   │   ├── EventListener/   # JSON-ошибки для /v1 и /admin
│   │   └── Kernel.php
│   ├── config/
│   ├── migrations/
│   ├── tests/
│   │   ├── Service/         # unit-тесты
│   │   └── mock/provider.php
│   └── Dockerfile
├── docker/
│   └── nginx.conf           # fastcgi, SSE без буферизации, / -> Vite
├── frontend/                # React + Vite + TS
│   └── src/{pages,components}
├── openapi.yaml
├── docker-compose.yml
└── Makefile
```

---

## Важные решения и ограничения

- **Ключи провайдеров.** В ТЗ сказано хранить только `key_hash`, но без самого
  ключа прокси не может авторизоваться у провайдера. Поэтому в БД хранятся:
  SHA-256 хеш (для поиска/отображения) и шифротекст (sodium secretbox, ключ
  выводится из `APP_SECRET`). Открытый ключ есть только в памяти процесса.
  Смена `APP_SECRET` делает сохранённые ключи нечитаемыми — их нужно перезалить.
- **Admin API без аутентификации** — рассчитан на локальный/dev-запуск за nginx.  Для продакшена стоит закрыть `/admin/*` basic-auth на nginx или добавить токен.
- **Rate limit по умолчанию неизвестен (`-1`)**: ключ считается доступным, пока
  провайдер не пришлёт `remaining = 0` или не ответит 429. После `rate_limit_reset`
  ключ автоматически снова доступен.
- **Точное время сброса лимита.** `Retry-After` у многих провайдеров — грубая оценка
  (Token Harbor отдаёт `3600`, хотя бесплатный лимит сбрасывается позже). Поэтому
  при 429 дополнительно парсится тело ошибки: ISO 8601, «27 Oct 2026 at 09:17 UTC»,
  JSON-поля `resets_at` / `retry_after`, «in N hours». Из заголовка и тела берётся
  **более позднее** время, чтобы не дёргать провайдера раньше срока. Даты в прошлом,
  без времени и дальше 32 дней игнорируются (защита от ложных срабатываний).
- **Один ключ за раз.** Внутри провайдера выбирается основной ключ (старейший
  по `created_at`) и используется, пока доступен: переключение на следующий
  происходит только при 429 / `remaining = 0` / `is_exhausted`. После сброса
  лимита основной ключ снова становится первым. `last_used_at` теперь только
  для статистики в UI.
- **Конкурентные запросы.** Обновление `last_used_at` и лимитов не использует
  оптимистичные блокировки — при высокой нагрузке возможны гонки (как и в ТЗ,
  это запланировано к усилению). «Липкий» выбор ключа этот риск снижает:
  параллельные запросы и так идут в один и тот же ключ.
- **Лог запросов к провайдерам.** Каждое обращение (включая служебную загрузку
  списка моделей) пишется в `request_log`: действие, модель, HTTP-статус,
  длительность, маска ключа. Тело ответа сохраняется только для не-2xx и
  обрезается до 4000 символов. Записи старше `REQUEST_LOG_RETENTION_DAYS`
  (по умолчанию 7) чистятся при открытии лога в карточке провайдера.
- **Авто-модель** выбирает кандидата по приоритетам, а не по имени модели клиента:
  провайдеру уходит его собственное имя модели из `model_config`.
- **Vite доступен только через nginx** на порту 8100; отдельный порт 3000 наружу
  не публикуется, чтобы не дублировать точку входа и HMR-прокси.

---

## Полезные команды

```bash
docker compose logs -f backend        # логи PHP
docker compose exec backend php bin/console debug:router
docker compose exec backend php bin/console doctrine:migrations:status
docker compose exec db mysql -uroot -psecret llgw_db -e 'select * from provider;'
make test                             # phpunit
make migrate                          # миграции
```

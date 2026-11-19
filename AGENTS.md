PLAN — LLM API Proxy with Dynamic Routing
1. Архитектура и стек
Стек
- Backend: Symfony (PHP) — чистый REST, без API Platform
- Frontend: React + Vite + TypeScript
- Database: Percona 8 (XtraDB)
- Reverse Proxy: Nginx с X-Accel-Buffering: no для стримов
Два отдельных проекта
llgw/
├── backend/          # Symfony API
├── frontend/         # React Admin UI
└── docker-compose.yml  # Общий compose для обоих проектов
2. Сущности (Database Schema)
Provider
Поле	Тип	Описание
id	UUID	PK
name	string(100)	Название провайдера
base_url	string(500)	URL для /v1/completions (без trailing slash)
priority	int	Глобальный приоритет провайдера (меньше = выше)
is_active	bool	Включён в пул или нет
ApiKey
Поле	Тип	Описание
id	UUID	PK
provider_id	UUID	FK → Provider
key_hash	string(64)	Хеш ключа (SHA-256), в БД не хранить сам ключ
last_used_at	datetime	Только для статистики/отображения (на выбор ключа не влияет)
rate_limit_remaining	int	Текущее оставшееся лимитирование
rate_limit_reset	datetime	Время сброса лимита
is_exhausted	bool	Помечен как исчерпанный (все ключи exhausted = failover)
ModelConfig
Поле	Тип	Описание
id	UUID	PK
provider_id	UUID	FK → Provider
model_name	string(100)	Название модели (e.g., "gpt-4o")
priority	int	Приоритет конкретной модели у провайдера
supports_streaming	bool	Поддерживает ли стриминг
3. Роутинговая логика
Алгоритм выбора при model: auto
1. Фильтрация по модели — собираем всех активных провайдеров, поддерживающих запрашиваемую модель
2. Сортировка:
- Сначала по глобальному priority провайдера (ascending)
- Затем по priority конкретной модели у этого провайдера (ascending)
3. Выбор ключа — внутри провайдера работаем основным ключом (старейший по created_at), пока он не исчерпает лимит; затем переходим к следующему
Обработка rate_limit и failover
Запрос к /v1/chat/completions:
  ↓
model = "auto" ? → фильтруем по модели ↑ : используем model из запроса
  ↓
Сортируем провайдеров (глобальный + модельный приоритет)
  ↓
Берём основной ключ провайдера (старейший доступный); при исчерпании — следующий
  ↓
Отправляем запрос к base_url + /v1/chat/completions
  ↓
Получили ответ:
  - 200 OK → парсим X-RateLimit-* заголовки, сохраняем в БД
  - 429 Rate Limit → помечаем ключ exhausted, пробуем следующий ключ у того же провайдера
  - Все ключи exhausted → переключаемся на следующего провайдера из отсортированного списка
Приоритеты (как выбиралось при равенстве)
- Глобальный приоритет провайдера — первый критерий
- Модельный приоритет у провайдера — второй критерий
- Наименьший rate_limit_remaining — третий критерий (при равенстве первых двух)
4. API Surface
OpenAI-compatible endpoints (/v1/*)
Endpoint	Method	Описание
/v1/chat/completions	POST	Основной endpoint с model: auto или конкретной моделью
/v1/models	GET	Список доступных моделей (агрегировано от всех провайдеров)
/health	GET	Health check
Admin API (/admin/*)
Endpoint	Method	Описание
POST /admin/providers	—	Создать/обновить провайдера (name, base_url, priority)
GET /admin/providers	—	Список всех провайдеров с их моделями и ключами
DELETE /admin/providers/{id}	—	Удалить провайдера
POST /admin/providers/{id}/keys	—	Добавить API key к провайдеру (key_hash, supports_streaming)
GET /admin/providers/{id}/keys	—	Список ключей у провайдера
DELETE /admin/providers/{id}/keys/{key_id}	—	Удалить ключ
POST /admin/providers/{id}/keys/{key_id}/exhaust	—	Принудительно пометить ключ как exhausted (для тестов)
5. Поддержка стриминга
SSE (Server-Sent Events) для /v1/chat/completions?stream=true
// Пример обработки stream в Symfony
public function handleStream(Request $request): Response
{
    $response = $this->provider->streamCompletion($request);
    
    return response()->stream(function () use ($response) {
        while (!$response->isDone()) {
            echo $response->nextChunk();
            flush();
            usleep(10000); // 10ms delay для совместимости с SSE
        }
    }, 200, [
        'Content-Type' => 'text/event-stream',
        'Cache-Control' => 'no-cache',
        'Connection' => 'keep-alive',
        'X-Accel-Buffering' => 'no', // nginx: disable buffering для стримов
    ]);
}
Nginx конфигурация (для стримов)
location /v1/chat/completions {
    proxy_pass http://backend;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    
    # Отключаем буферизацию для SSE
    proxy_buffering off;
    proxy_request_buffering off;
}

# Для фронтенда (React dev server)
location / {
    proxy_pass http://frontend:3000;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
}
6. Фазы разработки
Фаза 1: Базовая инфраструктура (2 дня)
- Инициализация Symfony проекта с Composer
- Настройка Doctrine + Percona 8 в Docker Compose
- Создание миграций для сущностей Provider, ApiKey, ModelConfig
- Инициализация React приложения (Vite + TypeScript)
Фаза 2: Backend — API endpoints (/v1/*) (3 дня)
- Контроллер /health — простой health check
- Контроллер /v1/models — агрегация моделей от всех провайдеров с приоритетами
- Роутинговая логика в RouterService.php:
- getBestProviderForModel(string $modelName): ProviderEntity
- getNextKey(ProviderEntity $provider): ApiKeyEntity
- updateRateLimits(array $keys, array $limits) — обновление rate_limit из ответов
- Контроллер /v1/chat/completions:
- Обработка model: auto и конкретной модели
- Интеграция с RouterService для выбора провайдера + ключа
- Отправка запросов к base_url + /v1/chat/completions
- Парсинг rate_limit заголовков (X-RateLimit-Limit, X-RateLimit-Remaining, X-RateLimit-Reset)
Фаза 3: Backend — Admin API (/admin/*) (2 дня)
- Контроллер CRUD для Providers
- Контроллер CRUD для ApiKeys (с хешированием ключей при сохранении)
- Контроллер ModelConfig CRUD
- Endpoint принудительного exhaustion для тестов
Фаза 4: Frontend — Admin UI (3 дня)
- Настройка Vite + React + TypeScript
- Layout с sidebar и navigation
- Providers — список, форма создания/редактирования, глобальный приоритет
- Models — добавление моделей к провайдеру с модельным приоритетом и флагом streaming
- Keys — таблица ключей, статистика использования, кнопка "Exhaust" для тестов
- Metrics — текущий статус rate_limit по всем ключам (зелёный/жёлтый/красный)
Фаза 5: Тесты и полировка (2 дня)
- Unit тесты для RouterService (выбор провайдера, выбор ключа, failover)
- Integration тесты с mock провайдерами (например, через guzzlehttp/guzzle + моки)
- Stress test на rate_limit scenarios:
- Один провайдер исчерпал все ключи → переключение на другого
- Несколько провайдеров с разными rate_limit → правильный выбор по наименьшему остатку
7. Docker Compose (общий для обоих проектов)
version: '3.9'

services:
  # Backend — Symfony + PHP-FPM
  backend:
    build: ./backend
    ports: ["8080:80"]
    depends_on: [db]
    environment:
      - DB_HOST=db
      - DB_PORT=3306
      - DB_USER=root
      - DB_PASSWORD=secret

  # Frontend — React dev server
  frontend:
    build: ./frontend
    ports: ["3000:3000"]
    volumes:
      - /tmp/react:/app/node_modules/.vite

  # Database — Percona 8 (XtraDB)
  db:
    image: percona/percona-server:8.4
    volumes:
      - percona_data:/var/lib/mysql
    environment:
      - MYSQL_ROOT_PASSWORD=secret

  # Reverse Proxy — Nginx
  nginx:
    image: nginx:alpine
    ports: ["80:80"]
    volumes:
      - ./nginx.conf:/etc/nginx/nginx.conf
    depends_on: [backend, frontend]

volumes:
  percona_data:
Nginx.conf (упрощённый)
events { worker_connections 1024; }

http {
    server {
        listen 80;

        # Frontend dev server
        location / {
            proxy_pass http://frontend:3000;
            proxy_set_header Host $host;
            proxy_set_header X-Real-IP $remote_addr;
        }

        # Backend API — с отключением буферизации для стримов
        location /v1/ {
            proxy_pass http://backend:8080;
            proxy_set_header Host $host;
            proxy_set_header X-Real-IP $remote_addr;
            proxy_buffering off;
            proxy_request_buffering off;
        }

        # Health check
        location /health {
            proxy_pass http://backend:8080/health;
        }
    }
}
8. OpenAPI Spec (выходной документ)
На выходе должен быть openapi.yaml в корне проекта, описывающий:
- /v1/chat/completions — POST с параметрами model, messages, stream
- /v1/models — GET возвращает список моделей с их приоритетами и поддерживаемым стримингом
- /admin/* — все админ endpoints с описанием параметров
9. Критерии готовности (Definition of Done)
Backend
- Запрос к /v1/chat/completions?model=auto корректно выбирает провайдера + ключ по приоритетам
- При rate_limit от провайдера — ключ помечается exhausted, следующий ключ пробуются автоматически
- При исчерпании всех ключей одного провайдера — переключение на другого провайдера
- Стриминг работает корректно (SSE) с X-Accel-Buffering: no в Nginx
Frontend
- Можно добавить/редактировать/удалить Provider через UI
- Можно добавить/удалить ModelConfig к провайдеру
- Можно добавлять API keys, видеть статистику использования
- Dashboard показывает текущий статус rate_limit (зелёный/жёлтый/красный)
Инфраструктура
- Docker Compose запускает все сервисы без ошибок
- Migrations применяются корректно на Percona 8
- OpenAPI spec генерируется и валидируется
10. Риски и mitigation
Риск	Mitigation
Rate_limit заголовки не приходят от провайдера	Логировать отсутствие заголовков, fallback к дефолтным значениям
Конкуренция на выбор ключа (race condition)	Использовать last_used_at + оптимистичная блокировка в БД при обновлении rate_limit
Нестабильность провайдера (5xx ошибки)	Добавить retry logic с экспоненциальным backoff, затем failover к следующему ключу/провайдеру
Утечка API keys в логах	Хешировать ключи при сохранении, маскировать в логировании (key_hash: abc123...)
11. Следующие шаги (MVP)
1. Сегодня: Создать репозитории llgw-backend и llgw-frontend, настроить Docker Compose с Percona 8
2. Завтра: Написать миграции для Provider, ApiKey, ModelConfig — проверить валидацию данных
3. День 3-4: Реализовать RouterService + контроллер /v1/chat/completions с mock провайдерами
4. День 5-6: Frontend — Providers и Keys CRUD
5. День 7: Тесты на rate_limit failover scenarios

ВАЖНО: при разработке всё выполняется через docker-compose и его контейнеры. Точка входа проекта - всегда через nginx на 8100 порту. dockerfile и конфиги лежат отдельно, сорсы отдельно. Код в конейтнеры маунтится через volumes. Для php - php-fpm.

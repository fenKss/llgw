.PHONY: up down build install migrate test logs ps shell backup restore

# --- Бэкап / восстановление ---
BACKUP_DIR       ?= backups
BACKUP_STAMP     ?= $(shell date +%Y%m%d_%H%M%S)
BACKUP_NAME      ?= llgw_backup_$(BACKUP_STAMP).tar.gz
BACKUP_PATH       = $(BACKUP_DIR)/$(BACKUP_NAME)
BACKUP_TMP        = $(BACKUP_DIR)/.tmp_$(BACKUP_STAMP)
# По умолчанию берём самый свежий бэкап
BACKUP           ?= $(shell ls -t $(BACKUP_DIR)/llgw_backup_*.tar.gz 2>/dev/null | head -1)
DB_NAME          ?= llgw_db
DB_ROOT_PASSWORD ?= secret
RESTORE_ENV      ?= 1

up: ## Поднять все сервисы и собрать образы
	docker compose up -d --build

down: ## Остановить сервисы (данные БД сохраняются)
	docker compose down

build:
	docker compose build

install: ## composer install
	docker compose exec backend composer install

migrate: ## Применить миграции
	docker compose exec backend php bin/console doctrine:migrations:migrate --no-interaction

test: ## PHPUnit
	docker compose exec backend vendor/bin/phpunit

logs:
	docker compose logs -f backend nginx

ps:
	docker compose ps

shell:
	docker compose exec backend sh

backup: ## Бэкап БД и backend/.env в backups/llgw_backup_<дата>.tar.gz
	@mkdir -p "$(BACKUP_DIR)"
	@rm -rf "$(BACKUP_TMP)" && mkdir -p "$(BACKUP_TMP)"
	@echo "Дамплю $(DB_NAME)..."
	@docker compose exec -T db mysqldump -uroot -p$(DB_ROOT_PASSWORD) \
		--single-transaction --routines --triggers --events \
		--default-character-set=utf8mb4 --no-tablespaces \
		$(DB_NAME) | gzip > "$(BACKUP_TMP)/llgw_db.sql.gz"
	@cp backend/.env "$(BACKUP_TMP)/backend.env"
	@tar czf "$(BACKUP_PATH)" -C "$(BACKUP_TMP)" .
	@rm -rf "$(BACKUP_TMP)"
	@echo "Бэкап готов: $(BACKUP_PATH)"

restore: ## Восстановить БД и .env: make restore [BACKUP=...] [RESTORE_ENV=0]
	@test -f "$(BACKUP)" || { echo "Бэкап не найден. Укажите BACKUP=path/to/llgw_backup_*.tar.gz"; exit 1; }
	@echo "Восстанавливаю из $(BACKUP)"
	docker compose up -d db
	@echo "Ожидание готовности БД..."
	@until docker compose exec -T db mysqladmin ping -h 127.0.0.1 -uroot -p$(DB_ROOT_PASSWORD) --silent >/dev/null 2>&1; do sleep 1; done
	@rm -rf "$(BACKUP_TMP)" && mkdir -p "$(BACKUP_TMP)"
	@tar xzf "$(BACKUP)" -C "$(BACKUP_TMP)"
	docker compose exec -T db mysql -uroot -p$(DB_ROOT_PASSWORD) \
		-e "CREATE DATABASE IF NOT EXISTS \`$(DB_NAME)\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
	@echo "Импортирую дамп в $(DB_NAME)..."
	@gunzip -c "$(BACKUP_TMP)/llgw_db.sql.gz" | docker compose exec -T db mysql -uroot -p$(DB_ROOT_PASSWORD) $(DB_NAME)
	@if [ "$(RESTORE_ENV)" = "1" ] && [ -f "$(BACKUP_TMP)/backend.env" ]; then \
		if [ -f backend/.env ]; then \
			cp backend/.env "backend/.env.bak.$(BACKUP_STAMP)"; \
			echo "Текущий .env сохранён: backend/.env.bak.$(BACKUP_STAMP)"; \
		fi; \
		cp "$(BACKUP_TMP)/backend.env" backend/.env; \
		echo "backend/.env восстановлен"; \
	fi
	@rm -rf "$(BACKUP_TMP)"
	docker compose up -d
	@docker compose exec -T backend php bin/console cache:clear --no-warmup >/dev/null 2>&1 || true
	@echo "Готово. Проверка: curl -s http://localhost:8100/health"

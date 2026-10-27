.PHONY: up down build install migrate test logs ps shell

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

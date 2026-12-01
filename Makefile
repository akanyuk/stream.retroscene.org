.PHONY: all up down logs sh record-cut admin-init help

all: up

up: ## Build and start containers
	docker compose up --build -d

down: ## Stop and remove containers
	docker compose down

logs: ## Follow container logs
	docker compose logs -f

sh: ## Open a shell in the PHP container
	docker compose exec php sh

record-cut: ## Force-save the current fragment and start a new one (local only)
	docker compose exec -T recorder /usr/local/bin/record-cut

admin-init: ## Create site-config.php and grant write access to PHP (local dev only)
	cp -n site-config.example.php site-config.php
	chmod 666 site-config.php
	chmod 777 rec

help: ## Display available commands
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-30s\033[0m %s\n", $$1, $$2}'

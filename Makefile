.PHONY: all up down logs sh record-cut admin-init stream-stop stream-start restream-up restream-down help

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

stream-stop: ## Stop the local stream and recorder, then delete HLS files (offline test)
	docker compose stop stream
	docker compose stop recorder
	docker compose run --rm --no-deps --entrypoint sh stream -c 'rm -f /hls/main.m3u8 /hls/segment_*.ts'
	@echo "Stream stopped; HLS files removed. Open http://localhost:8082/"

stream-start: ## Start the local stream and recorder again
	docker compose up -d stream recorder
	@echo "Starting stream; check http://localhost:8082/hls/main.m3u8 in a few seconds."

restream-up: ## Start the optional local restream sidecar
	docker compose --profile restream up -d --build restream
	@echo "Restream sidecar started; enable it in /admin → Restream."

restream-down: ## Stop the local restream sidecar
	docker compose --profile restream stop restream

admin-init: ## Create site-config.php and grant write access to PHP (local dev only)
	cp -n site-config.example.php site-config.php
	chmod 666 site-config.php
	chmod 777 rec
	mkdir -p var/restream
	chmod 777 var/restream

help: ## Display available commands
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-30s\033[0m %s\n", $$1, $$2}'

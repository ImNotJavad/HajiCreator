.PHONY: help demo build test test-rust test-php lint fmt docker-up docker-down docker-logs

help:
	@echo "HajiCreator Hybrid Rust + Laravel Commands:"
	@echo "  make demo         Seed a 60-second local sandbox demo workspace (no Telegram token needed)"
	@echo "  make test         Run Rust + Laravel PHPUnit test suites"
	@echo "  make lint         Run rustfmt, clippy (-D warnings), and Laravel Pint checks"
	@echo "  make build        Build release Rust binary and Vite production assets"
	@echo "  make docker-up    Build and start Docker Compose stack (MySQL)"
	@echo "  make docker-down  Stop Docker Compose stack"
	@echo "  make docker-logs  Follow Docker Compose logs"

demo:
	cd hajibot && php artisan migrate --force && php artisan db:seed --class=DemoSeeder

test: test-rust test-php

test-rust:
	cd engine && cargo test --workspace --locked

test-php:
	cd hajibot && php vendor/bin/phpunit

lint:
	cd engine && cargo fmt --all -- --check && cargo clippy --workspace --all-targets --locked -- -D warnings
	cd hajibot && php vendor/bin/pint --test

fmt:
	cd engine && cargo fmt --all
	cd hajibot && php vendor/bin/pint

build:
	cd engine && cargo build --release --locked --bin haji-engine
	cd hajibot && npm run build

docker-up:
	docker compose --env-file hajibot/.env -f deploy/docker-compose.yml up -d --build

docker-down:
	docker compose --env-file hajibot/.env -f deploy/docker-compose.yml down

docker-logs:
	docker compose --env-file hajibot/.env -f deploy/docker-compose.yml logs -f --tail=100

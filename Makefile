.PHONY: up test shell

up:
	docker compose up -d --wait

test:
	docker compose exec -T app php artisan test

shell:
	docker compose exec app bash

.PHONY: up seed test shell

up:
	docker compose run --rm setup
	docker compose up -d --wait

seed:
	docker compose exec -T app php artisan migrate --seed

test:
	docker compose exec -T app php artisan test

shell:
	docker compose exec app bash
